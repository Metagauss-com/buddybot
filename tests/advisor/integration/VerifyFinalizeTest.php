<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EditStageTest.php';
require_once __DIR__ . '/GenerationGolden.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Reasoning_Composer;
use BuddyBot\Advisor\Pipeline\Verify_Checks;
use BuddyBot\Advisor\Pipeline\Verify_Router;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

/**
 * Verify checks, critique, routing, regeneration and suggestion rows (WP-14 steps 6-7).
 *
 * @covers-req PIP-150 PIP-151 PIP-152 PIP-153 PIP-154 PIP-160 PIP-161 PIP-163 PIP-104 LIC-064
 */
class VerifyFinalizeTest extends EditStageTest {

	use GenerationGolden;

	protected function run3( $st ) {
		return $st->kit->runs->create(
			array(
				'trigger_type' => 'manual',
				'mode'         => 'analysis',
				'status'       => 'queued',
				'scope_json'   => array( 'stages' => array( 'candidates', 'plan', 'execute', 'verify', 'finalize' ) ),
			)
		);
	}

	public static function verdict( $v = 'pass', array $over = array() ) {
		return array(
			'json'  => $over + array(
				'verdict'                 => $v,
				'tone_match'              => 'matches',
				'tone_notes'              => '',
				'duplicate_risk'          => 'none',
				'duplicate_with_post_ids' => array(),
				'cannibalisation_risk'    => 'none',
				'fact_flags'              => array(),
				'unsupported_numbers'     => array(),
				'generic_passages'        => array(),
				'eeat_gaps'               => array(),
				'scaled_content_risk'     => 'low',
				'reasoning_quality'       => 'clear',
				'revision_instructions'   => 'revise' === $v ? 'Make the first paragraph more specific.' : '',
				'injection_suspected'     => false,
			),
			'usage' => array( 'input' => 1200, 'output' => 200 ),
		);
	}

	protected function one_edit() {
		list( $st, $run, $pred ) = $this->setup_run( 1 );
		$edit = array_values(
			array_filter(
				$pred,
				static function ( $c ) {
					return 'new_post' !== $c['kind'];
				}
			)
		);
		$st->provider->queue( $this->plan_json( array( $edit[0] ) ) );
		return array( $st, $run, $edit[0] );
	}

	protected function answer( $pid ) {
		$ix = Block_Index::build( get_post( $pid ) );
		foreach ( $ix as $n => $leaf ) {
			if ( 'core/paragraph' === $leaf['name'] ) {
				return array(
					'json'  => EditValidatorTest::answer( array( EditValidatorTest::op( 'replace_block', $n, $leaf['hash'], '<p>Clean the widget parts with a soft cloth once a week and dry them well.</p>' ) ) ),
					'usage' => array( 'input' => 2000, 'output' => 400 ),
				);
			}
		}
	}

	public function test_pass_creates_one_suggestion() {
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$ready = array();
		add_action(
			'bbai_suggestion_ready',
			function ( $row ) use ( &$ready ) {
				$ready[] = $row;
			}
		);
		$done  = $st->drain( (int) $run['id'] );
		$calls = $st->provider->calls();
		$this->assertSame( array( 'plan', 'generate', 'verify' ), array_map( function ( $r ) { return $r->stage; }, $calls ) );
		$this->assertSame( array( 'analysis', 0.2, 1500, 'bbai_verify_v1' ), array( $calls[2]->tier, $calls[2]->temperature, $calls[2]->max_output_tokens, $calls[2]->schema_name ) );
		$this->assertContains( 'CHECKS', array_column( $calls[2]->user_blocks, 'label' ) );
		$this->assertSame( 'completed', $done['status'] );
		$rows = ( new SuggestionRepository() )->list( array( 'run_id' => (int) $run['id'] ), 'id', 'asc', 10, 0 );
		$this->assertCount( 1, $rows );
		$r = $rows[0];
		$this->assertSame( 'edit_existing', $r['type'] );
		$this->assertSame( 'proposed', $r['status'] );
		$this->assertSame( $c['candidate_id'], $r['plan_item_key'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $r['base_hash'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $r['fp_exact'] );
		$this->assertNotEmpty( $r['payload']['ops'][0]['hash'] );
		$note = json_decode( $r['reasoning'], true );
		$this->assertSame( 'E1', $note['evidence'][0]['key'] );
		// WP-QA-d7b: structured extras ride on the first stored record only; the note and the model never see them.
		$this->assertSame( array( 'key', 'text' ), array_keys( $note['evidence'][0] ) );
		$this->assertSame( array( 'key', 'text', 'primary_query', 'metrics' ), array_keys( $r['evidence'][0] ) );
		$this->assertSame( array( 'impressions', 'clicks', 'position', 'ctr' ), array_keys( $r['evidence'][0]['metrics'] ) );
		$this->assertNotSame( '', $r['evidence'][0]['primary_query'] );
		$this->assertTrue( \BuddyBot\Advisor\Suggestions\ReasoningSchema::valid( $r['reasoning'], $r['evidence'] ) );
		$this->assertCount( 1, $ready );
		$this->assertSame( 1, (int) $done['stats_json']['generation']['created'] );
		$this->assertArrayNotHasKey( 'throttle', $done['stats_json'], 'no plan allowance is reserved or released (F-01)' );
	}

	/**
	 * H-02: finish on a run whose verified item has a pending finalize job keeps the suggestion.
	 */
	public function test_h02_early_finish_runs_finalize_once() {
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$id = (int) $run['id'];
		add_filter(
			'bbai_slice_max_items',
			static function () {
				return 1;
			}
		);
		for ( $i = 0; $i < 30 && array() === $st->kit->jobs->in_stage( $id, 'finalize' ); $i++ ) {
			$st->kit->runner->tick( 'cli' );
			$st->kit->clock->advance( 5 );
		}
		remove_all_filters( 'bbai_slice_max_items' );
		$repo = new SuggestionRepository();
		$this->assertCount( 1, $st->kit->jobs->in_stage( $id, 'finalize' ), 'verified item waits for finalize' );
		$this->assertCount( 0, $repo->list( array( 'run_id' => $id ), 'id', 'asc', 10, 0 ) );
		$this->assertSame( 'running', $st->kit->runs->find( $id )['status'] );

		$completed = 0;
		add_action(
			'bbai_run_completed',
			static function () use ( &$completed ) {
				++$completed;
			},
			30
		);
		$ctl = new \BuddyBot\Advisor\Jobs\Run_Control(
			$st->kit->runs,
			$st->kit->jobs,
			new \BuddyBot\Advisor\Jobs\CronQueue(),
			$st->kit->logger,
			static function () {
				return null;
			},
			null,
			static function ( array $r ) use ( $st ) {
				return ( new \BuddyBot\Advisor\Jobs\Run_Finalizer( $st->kit->jobs, $st->kit->handlers, $st->kit->runner, $st->kit->logger ) )->run( $r );
			}
		);
		$out = $ctl->finish( $id );
		$this->assertFalse( is_wp_error( $out ) );
		$this->assertSame( 'completed_with_errors', $out['status'] );
		$rows = $repo->list( array( 'run_id' => $id ), 'id', 'asc', 10, 0 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'proposed', $rows[0]['status'] );
		$this->assertSame( 1, $completed, 'bbai_run_completed fires once' );
		$this->assertSame( 'succeeded', $st->kit->jobs->in_stage( $id, 'finalize' )[0]['status'] );

		$again = $ctl->finish( $id );
		$this->assertTrue( is_wp_error( $again ) );
		$this->assertCount( 1, $repo->list( array( 'run_id' => $id ), 'id', 'asc', 10, 0 ), 'no duplicate suggestions' );
		$this->assertSame( 1, $completed );
	}

	public function test_revise_regenerates_once_then_drops() {
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'revise' ) );
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'revise' ) );
		$done  = $st->drain( (int) $run['id'] );
		$calls = $st->provider->calls();
		$this->assertSame( array( 'plan', 'generate', 'verify', 'generate', 'verify' ), array_map( function ( $r ) { return $r->stage; }, $calls ) );
		$this->assertContains( 'EDITOR_FEEDBACK', array_column( $calls[3]->user_blocks, 'label' ) );
		$this->assertSame( array(), ( new SuggestionRepository() )->list( array( 'run_id' => (int) $run['id'] ), 'id', 'asc', 10, 0 ) );
		$this->assertSame( 'completed_with_errors', $done['stats_json']['generation'] ? $st->kit->runs->find( (int) $run['id'] )['status'] : '' );
		$this->assertSame( 1, (int) $done['stats_json']['generation']['dropped']['rejected_by_verify'] );
		$this->assertSame( 1, (int) $done['stats_json']['generation']['regenerated'] );
	}

	public function test_reject_creates_no_row() {
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'reject' ) );
		$st->drain( (int) $run['id'] );
		$this->assertSame( array(), ( new SuggestionRepository() )->list( array( 'run_id' => (int) $run['id'] ), 'id', 'asc', 10, 0 ) );
		$this->assertContains( 'rejected_by_verify', array_column( $st->kit->runs->find( (int) $run['id'] )['stats_json']['skipped'], 'reason' ) );
	}

	public function test_edit_and_verify_goldens() {
		list( $st, $run, $c ) = $this->one_edit();
		$st->provider->queue( $this->answer( (int) $c['post_id'] ) );
		$st->provider->queue( self::verdict( 'pass' ) );
		$st->drain( (int) $run['id'] );
		$calls = $st->provider->calls();
		$this->golden_compare( 'edit.v1', 'block', $calls[1] );
		$this->golden_compare( 'verify.v1', 'edit', $calls[2] );
	}

	public function test_router_rules() {
		$this->assertSame( 'create', Verify_Router::route( array(), self::verdict()['json'], 'edit' )['decision'] );
		$this->assertSame( 'drop', Verify_Router::route( array(), self::verdict( 'pass', array( 'scaled_content_risk' => 'high' ) )['json'], 'new_post' )['decision'] );
		$this->assertSame( 'regenerate', Verify_Router::route( array(), self::verdict( 'pass', array( 'scaled_content_risk' => 'high' ) )['json'], 'edit' )['decision'] );
		$this->assertSame( 'drop', Verify_Router::route( array(), self::verdict( 'pass', array( 'duplicate_risk' => 'high_overlap' ) )['json'], 'new_post' )['decision'] );
		$this->assertSame( 'create', Verify_Router::route( array(), self::verdict( 'pass', array( 'duplicate_risk' => 'high_overlap' ) )['json'], 'edit' )['decision'] );
		$this->assertSame( 'regenerate', Verify_Router::route( array(), self::verdict( 'pass', array( 'reasoning_quality' => 'weak' ) )['json'], 'edit' )['decision'] );
		$fail = array( Verify_Checks::row( 'tokens', 'fail', 'x' ) );
		$this->assertSame( 'regenerate', Verify_Router::route( $fail, array(), 'edit', 1 )['decision'] );
		$this->assertSame( 'drop', Verify_Router::route( $fail, array(), 'edit', 2 )['decision'] );
		$this->assertSame( 'injection_suspected', Verify_Router::route( array(), self::verdict( 'pass', array( 'injection_suspected' => true ) )['json'], 'edit' )['reason'] );
	}

	public function test_checks_catch_seeded_defects() {
		$by = static function ( $checks ) {
			return array_column( $checks, 'status', 'id' );
		};
		$text = 'Delve into this seamless game-changer; in conclusion, look no further. ' . NewPostFlowTest::words( 1, 80 );
		$c    = $by( Verify_Checks::run( array( 'kind' => 'edit', 'changed' => $text, 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ), array( 'lang' => 'en' ) ) );
		$this->assertSame( 'fail', $c['banned_phrases'] );
		$copy = NewPostFlowTest::words( 2, 60 );
		$c    = $by( Verify_Checks::run( array( 'kind' => 'edit', 'changed' => $copy ), array( 'lang' => 'en', 'compare' => array( 9 => $copy ) ) ) );
		$this->assertSame( 'fail', $c['duplicate_content'] );
		$c = $by( Verify_Checks::run( array( 'kind' => 'edit', 'changed' => 'Sales rose 47% in 2019.' ), array( 'lang' => 'en', 'sources' => array( 'nothing' ) ) ) );
		$this->assertSame( 'warn', $c['number_provenance'] );
		$c = $by( Verify_Checks::run( array( 'kind' => 'edit', 'link_ids' => array( 999999 ) ), array( 'lang' => 'en' ) ) );
		$this->assertSame( 'fail', $c['links_resolve'] );
		$c = $by( Verify_Checks::run( array( 'kind' => 'new_post', 'content' => '<p>[[INPUT:a]]</p>', 'inputs' => array() ), array( 'lang' => 'en' ) ) );
		$this->assertSame( 'fail', $c['tokens'] );
		$c = $by( Verify_Checks::run( array( 'kind' => 'edit', 'reasoning' => array( 'This will rank first.' ) ), array( 'lang' => 'de' ) ) );
		$this->assertSame( 'fail', $c['reasoning_claims'] );
		$this->assertArrayHasKey( 'language_scope', $c );
		$c = $by( Verify_Checks::run( array( 'kind' => 'edit', 'seo_title' => 'SHORT' ), array( 'lang' => 'en' ) ) );
		$this->assertSame( 'fail', $c['meta'] );
		$c = $by( Verify_Checks::run( array( 'kind' => 'new_post', 'headings' => array( 'Tools you need', 'Steps each week' ), 'inputs' => array( 'a' ), 'content' => '<p>[[INPUT:a]]</p>' ), array( 'lang' => 'en', 'recent' => array( array( 'id' => 3, 'headings' => array( 'Tools you need', 'Steps each week' ) ) ) ) ) );
		$this->assertSame( 'fail', $c['structural_similarity'] );
	}

	public function test_banned_phrase_option_and_filter() {
		update_option( 'bbai_banned_phrases', array( 'en' => array( 'add' => array( 'widget magic' ), 'remove' => array( 'delve' ) ) ), false );
		$list = Verify_Checks::phrases( 'en' );
		$this->assertContains( 'widget magic', $list );
		$this->assertNotContains( 'delve', $list );
		delete_option( 'bbai_banned_phrases' );
	}

	public function test_reasoning_composer() {
		$ev   = array( array( 'key' => 'E1', 'text' => 'The post had 2,000 impressions.' ) );
		$note = Reasoning_Composer::compose( array( 'why_this_post' => 'It is close to page one [E1].', 'what_changes' => 'Intro', 'expected_benefit' => 'Clearer', 'evidence_refs' => array( 'E1', 'E9' ), 'risks' => '' ), $ev, array(), true );
		$this->assertSame( 'It is close to page one.', $note['why_this_post'] );
		$this->assertSame( array( 'E1', 'B' ), array_column( $note['evidence'], 'key' ) );
		$this->assertSame( Reasoning_Composer::RUNG_B, $note['evidence'][1]['text'] );
		$this->assertNull( Reasoning_Composer::compose( array( 'why_this_post' => '', 'what_changes' => 'x' ), $ev, array(), false ) );
		$this->assertNull( Reasoning_Composer::compose( array( 'why_this_post' => 'y', 'what_changes' => 'x', 'expected_benefit' => 'This will rank well', 'evidence_refs' => array( 'E1' ) ), $ev, array(), false ) );
	}

	// Inherited edit tests run in EditStageTest.
	public function test_edit_items_call_draft_tier_and_enqueue_verify() {
		$this->assertTrue( true );
	}

	public function test_bad_hash_is_repaired_once() {
		$this->assertTrue( true );
	}

	public function test_meta_only_level_sends_no_body_text() {
		$this->assertTrue( true );
	}
}
