<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/VerifyFinalizeTest.php';

use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Jobs\RegenerateJob;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Capabilities;

/**
 * Admin regenerate end to end (SUG-090..093, PIP-154): a post run with execute, verify and
 * finalize only; feedback in the request; new version row; parent superseded; zero HTTP.
 * Extends the WP-14 verify/finalize fixture (its inherited tests run again, as in WP-14).
 *
 * @covers-req SUG-090
 * @covers-req SUG-091
 * @covers-req SUG-092
 * @covers-req SUG-093
 */
class RegenerateEndToEndTest extends VerifyFinalizeTest {

	public static function regen_job( $st, $limit = 2 ) {
		$repo    = new SuggestionRepository();
		$machine = new SuggestionStateMachine( $repo, $st->kit->logger );
		$ent     = new class( $limit ) {
			private $n;
			public function __construct( $n ) {
				$this->n = $n;
			}
			public function limit( $key ) {
				return 'regenerate_per_suggestion' === $key ? $this->n : false;
			}
		};
		$lazy    = static function ( $id ) use ( $st, $repo, $machine, $ent ) {
			switch ( $id ) {
				case 'discards':
					return new DiscardService( $repo, new DiscardRepository(), $machine, $st->kit->logger );
				case 'factory':
					return $st->kit->factory;
				case 'edit':
					return $st->edit;
				default:
					return $ent;
			}
		};
		return new RegenerateJob( $repo, $st->kit->runs, $st->kit->jobs, $machine, $st->kit->logger, $lazy );
	}

	public function test_regenerate_end_to_end() {
		if ( false === has_filter( 'map_meta_cap', array( Capabilities::class, 'map' ) ) ) {
			Capabilities::register();
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$st->drain( (int) $run['id'] );
		$repo   = new SuggestionRepository();
		$parent = $repo->list( array( 'run_id' => (int) $run['id'] ), 'id', 'asc', 10, 0 )[0];
		$repo->set_fields( (int) $parent['id'], array( 'input_values' => array( 'n1' => 'kept' ) ) );
		$job = self::regen_job( $st );
		$st->kit->handlers->register( Orchestrator::with_regenerate_seed( $st->execute, array( $job, 'seed' ) ) );
		add_action( 'bbai_suggestion_ready', array( $job, 'on_ready' ) );
		add_action( 'bbai_run_completed', array( $job, 'on_run_completed' ) );
		$before_calls = count( $st->provider->calls() );
		$consumed     = count( $st->kit->entitlement->consumed );

		$res = $job->request( (int) $parent['id'], array( 'too_generic' ), 'Name the cloth type.', $admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'regenerate_requested', $repo->find( (int) $parent['id'] )['status'] );
		$this->assertSame( 1, $job->queued_for_user( $admin ) );
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$done  = $st->drain( (int) $res['run_id'] );
		$calls = array_slice( $st->provider->calls(), $before_calls );
		$this->assertSame( 'completed', $done['status'] );
		$this->assertSame( array( 'generate', 'verify' ), array_map( function ( $r ) { return $r->stage; }, $calls ) );
		$labels = array_column( $calls[0]->user_blocks, 'label' );
		$this->assertContains( 'EDITOR_FEEDBACK', $labels );
		$fb = $calls[0]->user_blocks[ array_search( 'EDITOR_FEEDBACK', $labels, true ) ]['text'];
		$this->assertStringContainsString( 'too generic', $fb );
		$this->assertStringContainsString( 'Name the cloth type.', $fb );
		$this->assertStringContainsString( RegenerateJob::FEEDBACK_LAST, $fb );
		foreach ( array( 'digest', 'candidates', 'plan' ) as $stage ) { // collect (WP-12 wrap, untouched) still does its cheap pass.
			$this->assertSame( array(), $st->kit->jobs->in_stage( (int) $res['run_id'], $stage ), $stage );
		}
		$this->assertSame( array( 'execute', 'verify', 'finalize' ), Orchestrator::stage_order( 'post', $done['settings_json'] ) );
		$new = $repo->list( array( 'run_id' => (int) $res['run_id'] ), 'id', 'asc', 10, 0 );
		$this->assertCount( 1, $new );
		$this->assertSame( 'regenerate', $new[0]['origin'] );
		$this->assertSame( (int) $parent['id'], (int) $new[0]['parent_id'] );
		$this->assertSame( 2, (int) $new[0]['version'] );
		$this->assertSame( (int) $parent['regen_count'] + 1, (int) $new[0]['regen_count'] );
		$this->assertSame( array( 'n1' => 'kept' ), $new[0]['input_values'] );
		$this->assertSame( 'superseded', $repo->find( (int) $parent['id'] )['status'] );
		$this->assertSame( $consumed + 1, count( $st->kit->entitlement->consumed ) );
		$this->assertSame( 0, $job->queued_for_user( $admin ) );
	}

	public function test_failed_regeneration_returns_parent() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$st->drain( (int) $run['id'] );
		$repo   = new SuggestionRepository();
		$parent = $repo->list( array( 'run_id' => (int) $run['id'] ), 'id', 'asc', 10, 0 )[0];
		$job    = self::regen_job( $st );
		$st->kit->handlers->register( Orchestrator::with_regenerate_seed( $st->execute, array( $job, 'seed' ) ) );
		add_action( 'bbai_run_completed', array( $job, 'on_run_completed' ) );
		$res = $job->request( (int) $parent['id'], array( 'other' ), '', $admin );
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'reject' ) );
		$st->drain( (int) $res['run_id'] );
		$row = $repo->find( (int) $parent['id'] );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertSame( 'regen_failed', $row['last_error'] );
	}
}
