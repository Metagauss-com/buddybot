<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Collector;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Stages\Collect_Stage;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeStepHandler;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Collect stage: paging with spawn, stats, empty sites, fetch delegation; orchestrator order and
 * quarantine.
 *
 * @covers-req PIP-030
 * @covers-req PIP-031
 * @covers-req PIP-001
 * @covers-req PIP-004
 * @covers-req PIP-006
 */
class CollectorTest extends RunnerTestCase {

	public function set_up() {
		parent::set_up();
		PipelineKit::wipe_posts();
	}

	public function tear_down() {
		PipelineKit::wipe_posts();
		parent::tear_down();
	}

	private function orchestrator( $kit ) {
		return new Orchestrator( new Collector( new DigestRepository(), $kit->runs ), $kit->runs, new NullLogger() );
	}

	public function test_paging_spawns_and_records() {
		$kit = $this->kit( array() );
		self::factory()->post->create_many( 201, array( 'post_status' => 'publish' ) );
		$draft = PipelineKit::post( 'd', array( 'post_status' => 'draft' ) );
		$pw    = PipelineKit::post( 'p', array( 'post_password' => 'x' ) );
		$this->orchestrator( $kit )->register_handlers( $kit->handlers );
		$run = $kit->run( 'dry_run', 'running' );
		$kit->advancer->advance( $run );
		$h   = $kit->handlers->get( 'collect' );
		$this->assertInstanceOf( Collect_Stage::class, $h );
		$job = $kit->jobs->claim( (int) $run['id'], 60 );
		$this->assertSame( 'posts:1', $job['item_key'] );
		$ctx = new Step_Context( $kit->runs->find( $run['id'] ), 'cli', microtime( true ) + 60, 30, new NullLogger() );
		$r   = $h->handle( $job, $ctx );
		$this->assertSame( Step_Result::SPAWN, $r->kind() );
		$this->assertSame( 'posts:2', $r->items()[0]['item_key'] );
		$kit->runner->persist( (int) $run['id'], $job, $r );
		$job2 = $kit->jobs->claim( (int) $run['id'], 60 );
		$r2   = $h->handle( $job2, $ctx );
		$this->assertSame( Step_Result::SUCCEEDED, $r2->kind() );
		$stats = $kit->runs->find( $run['id'] )['stats_json'];
		$this->assertSame( 201, $stats['eligible'] );
		$this->assertSame( 1, $stats['excluded'] );
		$repo = new DigestRepository();
		$this->assertSame( 'excluded', $repo->find( $pw )['status'] );
		$this->assertNull( $repo->find( $draft ) );
		$this->assertSame( 201, count( $repo->list_dirty( 200 ) ) + 1 );
	}

	public function test_empty_site_completes_with_note_and_fetch_is_delegated() {
		$spy = new FakeStepHandler( 'collect', array( array( 'item_key' => 'fetch:1' ) ), null );
		$kit = $this->kit( array() );
		$kit->handlers->register( $spy );
		$this->orchestrator( $kit )->register_handlers( $kit->handlers );
		$run = $kit->run( 'refresh', 'queued' );
		for ( $i = 0; $i < 5; $i++ ) {
			$kit->runner->tick( 'cli' );
		}
		$run = $kit->runs->find( $run['id'] );
		$this->assertSame( 'completed', $run['status'] );
		$this->assertSame( 0, $run['stats_json']['eligible'] );
		$keys = array_column( $kit->job_rows( $run['id'] ), 'item_key' );
		$this->assertContains( 'fetch:1', $keys );
		$this->assertContains( 'posts:1', $keys );
		$this->assertNotEmpty( $spy->calls, 'fetch item went to the WP-12 handler' );
		$out = array();
		foreach ( $kit->job_rows( $run['id'] ) as $row ) {
			if ( 'posts:1' === $row['item_key'] ) {
				$out = json_decode( $row['output_json'], true );
			}
		}
		$this->assertSame( 'no_eligible_content', $out['note'] );
	}

	public function test_stage_order_and_quarantine_is_idempotent() {
		$this->assertSame( array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' ), Orchestrator::stage_order( 'analysis' ) );
		$this->assertSame( array( 'collect' ), Orchestrator::stage_order( 'dry_run' ) );
		$kit   = $this->kit( array() );
		$o     = $this->orchestrator( $kit );
		$run   = $kit->run( 'analysis', 'running' );
		$id    = PipelineKit::post( 'x' );
		$fired = 0;
		$cb    = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'bbai_post_quarantined', $cb );
		$o->quarantine( $id, 'digest', (int) $run['id'] );
		$o->quarantine( $id, 'digest', (int) $run['id'] );
		remove_action( 'bbai_post_quarantined', $cb );
		$this->assertSame( 1, $fired );
		$meta = get_post_meta( $id, Options::POST_META_QUARANTINE, true );
		$this->assertSame( array( 'digest', (int) $run['id'] ), array( $meta['stage'], $meta['run_id'] ) );
		$this->assertSame( 1, $kit->runs->find( $run['id'] )['stats_json']['quarantined'] );
	}
}
