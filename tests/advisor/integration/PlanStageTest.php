<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Plan_Items;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;

/**
 * @covers-req PIP-070
 * @covers-req PIP-071
 * @covers-req PIP-072
 * @covers-req PIP-074
 * @covers-req PIP-075
 * @covers-req PIP-076
 * @covers-req PIP-077
 * @covers-req PIP-008
 * @covers-req DAT-067
 * @covers-req TST-025
 * @covers-req TST-031
 */
class PlanStageTest extends PlanTestCase {

	public function test_valid_plan_stored_with_one_call_and_request_shape() {
		$this->seed_posts( 3 );
		$st   = $this->part2( array() );
		$run  = $this->new_run( $st );
		$pred = $this->predict( $st, $run );
		$this->assertCount( 3, $pred['candidates'] );
		$st->provider->queue( $this->plan_json( $pred['candidates'] ) );
		$ready = array();
		add_action(
			'bbai_plan_ready',
			function ( $id, $n ) use ( &$ready ) {
				$ready[] = array( $id, $n );
			},
			10,
			2
		);
		$done = $st->drain( (int) $run['id'] );
		$this->assertSame( 'completed', $done['status'] );
		$calls = $st->provider->calls();
		$this->assertCount( 1, $calls );
		$r = $calls[0];
		$this->assertSame( array( 'analysis', 'plan', 'bbai_plan_v1', 7000 ), array( $r->tier, $r->stage, $r->schema_name, $r->max_output_tokens ) );
		$this->assertStringContainsString( 'TASK: PLAN', $r->system );
		$this->assertStringNotContainsString( '{{', $r->system );
		$this->assertSame( array( 'SITE_FACTS' ), array_column( $r->prefix_blocks, 'label' ) );
		$this->assertSame( array( 'CANDIDATES', 'CANDIDATES', 'CANDIDATES', 'INSTRUCTION' ), $this->labels( $r ) );
		foreach ( array_slice( $r->user_blocks, 0, 3 ) as $b ) {
			$this->assertGreaterThan( 0, $b['post_id'] );
		}
		$plan = $done['stats_json']['plan'];
		$this->assertCount( 3, $plan['items'] );
		$this->assertSame( array( 1, 2, 3 ), array_column( $plan['items'], 'priority' ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $plan['items'][0]['fp_exact'] );
		$this->assertSame( array( array( (int) $run['id'], 3 ) ), $ready );
		$this->assertCount( 1, $this->ledger( $run['id'] ) );
		$items = ( new Plan_Items( $st->kit->runs ) )->for_run( (int) $run['id'] );
		$this->assertSame( $pred['candidates'][0]['candidate_id'], $items[0]['candidate_id'] );
	}

	public function test_invented_post_id_repaired_then_failure() {
		$this->seed_posts( 2 );
		$st   = $this->part2( array() );
		$run  = $this->new_run( $st );
		$c    = $this->predict( $st, $run )['candidates'];
		$bad  = $this->plan_json( $c, array( $c[0]['candidate_id'] => array( 'target_post_id' => 999999 ) ) );
		$st->provider->queue( $bad );
		$st->provider->queue( $this->plan_json( $c ) );
		$done = $st->drain( (int) $run['id'] );
		$this->assertCount( 2, $st->provider->calls() );
		$this->assertStringContainsString( 'unknown_post', wp_json_encode( $st->provider->calls()[1]->user_blocks ) );
		$this->assertCount( 2, $done['stats_json']['plan']['items'] );

		$this->seed_posts( 2 );
		$st2  = $this->part2( array() );
		$run2 = $this->new_run( $st2 );
		$c2   = $this->predict( $st2, $run2 )['candidates'];
		$bad2 = $this->plan_json( $c2, array( $c2[0]['candidate_id'] => array( 'target_post_id' => 999999 ) ) );
		$st2->provider->queue( $bad2 );
		$st2->provider->queue( $bad2 );
		$done2 = $st2->drain( (int) $run2['id'] );
		$this->assertCount( 2, $st2->provider->calls() );
		$this->assertArrayNotHasKey( 'plan', $done2['stats_json'] );
		$this->assertTrue( $done2['stats_json']['plan_failed'] );
		$this->assertNotSame( 'completed', $done2['status'] );
	}

	public function test_number_not_in_evidence_and_missing_ref_repair() {
		$this->seed_posts( 1 );
		$st  = $this->part2( array() );
		$run = $this->new_run( $st );
		$c   = $this->predict( $st, $run )['candidates'];
		$st->provider->queue( $this->plan_json( $c, array( $c[0]['candidate_id'] => array( 'rationale' => 'This post could gain 5,000 extra clicks per month if the title and the intro are rewritten for the query.' ) ) ) );
		$st->provider->queue( $this->plan_json( $c ) );
		$st->drain( (int) $run['id'] );
		$this->assertCount( 2, $st->provider->calls() );
		$repair = wp_json_encode( $st->provider->calls()[1]->user_blocks );
		$this->assertStringContainsString( 'number_not_in_evidence', $repair );
		$this->assertStringContainsString( 'no_evidence_ref', $repair );
	}

	public function test_truncation_halves_and_lists_skipped() {
		$this->seed_posts( 4 );
		$st  = $this->part2( array() );
		$run = $this->new_run( $st );
		$c   = $this->predict( $st, $run )['candidates'];
		$st->provider->queue( array( 'text' => '{"opportunities":[', 'finish_reason' => 'truncated', 'usage' => array( 'input' => 100, 'output' => 7000 ) ) );
		$st->provider->queue( $this->plan_json( array_slice( $c, 0, 2 ) ) );
		$done = $st->drain( (int) $run['id'] );
		$this->assertCount( 2, $st->provider->calls() );
		$this->assertSame( array( 'CANDIDATES', 'CANDIDATES', 'INSTRUCTION' ), $this->labels( $st->provider->calls()[1] ) );
		$plan = $done['stats_json']['plan'];
		$this->assertCount( 2, $plan['items'] );
		$this->assertSame( array( $c[2]['candidate_id'], $c[3]['candidate_id'] ), array_column( $plan['skipped'], 'candidate_id' ) );
		$this->assertSame( 'Not enough room in this run', $plan['skipped'][0]['reason'] );
	}

	public function test_edit_cap_is_the_suggestions_per_run_setting() {
		$this->seed_posts( 3 );
		$st  = $this->part2( array() );
		$run = $this->new_run( $st );
		$c   = $this->predict( $st, $run )['candidates'];
		$this->assertCount( 3, $c );
		update_option( \BuddyBot\Advisor\Storage\Options::SETTINGS, array( \BuddyBot\Advisor\Storage\Options::SET_MAX_CANDIDATES => 2 ) ); // The setting, not the plan (F-01).
		$data = $this->plan_json( $c )['json'];
		$plan = $st->plan->postprocess( (int) $run['id'], array(), array( 1 => array( 'data' => $data, 'skip' => array() ) ) );
		$this->assertSame( array( 'edit', 'edit', 'ignore' ), array_column( $plan['items'], 'action' ) );
		$this->assertSame( 'per-run edit limit', $plan['items'][2]['skip_reason'] );
	}

	public function test_discard_place_two_and_injection() {
		$this->seed_posts( 3 );
		$st                                              = $this->part2( array() );
		$run                                             = $this->new_run( $st );
		$c                                               = $this->predict( $st, $run )['candidates'];
		$item = $this->opp( $c[1], 2 );
		$fp   = Fingerprinter::for_item( $item, get_bloginfo( 'language' ) );
		( new DiscardRepository() )->insert( array( 'scope' => 'idea', 'post_id' => $c[0]['post_id'], 'type' => 'edit_existing', 'fp_exact' => sha1( 'other' ), 'tokens' => 'en|zzz', 'title' => 'Old idea', 'reason_code' => 'not_relevant', 'reason_note' => 'SECRET NOTE' ) );
		( new DiscardRepository() )->insert( array( 'scope' => 'variant', 'post_id' => $c[1]['post_id'], 'type' => 'edit_existing', 'fp_exact' => $fp['fp_exact'], 'fp_topic' => '', 'tokens' => $fp['tokens'], 'simhash' => $fp['simhash'], 'title' => 'Old idea', 'reason_code' => 'not_relevant', 'reason_note' => 'SECRET NOTE' ) );
		$st->provider->queue( $this->plan_json( $c, array(), array( 'injection_suspected' => true ) ) );
		$done = $st->drain( (int) $run['id'] );
		$req  = $st->provider->calls()[0];
		$this->assertContains( 'DISCARDS', $this->labels( $req ) );
		$this->assertStringNotContainsString( 'SECRET NOTE', wp_json_encode( $req->user_blocks ) );
		$plan = $done['stats_json']['plan'];
		$this->assertSame( 1, $plan['blocked_by_memory'] );
		$this->assertNotContains( $c[1]['candidate_id'], array_column( $plan['items'], 'candidate_id' ) );
		$this->assertTrue( $plan['injection_suspected'] );
		$this->assertTrue( $plan['items'][0]['needs_review_injection'] );
	}

	public function test_shards_and_reuse_by_hash() {
		add_filter(
			'bbai_stage_budgets',
			function ( $b ) {
				$b['plan']['input_cap'] = 10000;
				return $b;
			}
		);
		$this->seed_posts( 25 );
		$st  = $this->part2( array() );
		$run = $this->new_run( $st );
		$c   = $this->predict( $st, $run )['candidates'];
		$this->assertCount( 25, $c );
		foreach ( array_chunk( $c, 10 ) as $chunk ) {
			$st->provider->queue( $this->plan_json( $chunk ) );
		}
		$done = $st->drain( (int) $run['id'], 80 );
		$this->assertSame( 'completed', $done['status'] );
		$this->assertCount( 3, $st->provider->calls() );
		$this->assertCount( 3, $this->ledger( $run['id'] ) );
		$prios = array_column( $done['stats_json']['plan']['items'], 'priority' );
		$this->assertSame( range( 1, 25 ), $prios );

		// A second run over the same data reuses the shard jobs by input hash: no calls, no ledger rows.
		$run2  = $this->new_run( $st );
		$done2 = $st->drain( (int) $run2['id'], 80 );
		$this->assertCount( 3, $st->provider->calls() );
		$this->assertCount( 0, $this->ledger( $run2['id'] ) );
		$this->assertCount( 25, $done2['stats_json']['plan']['items'] );
		$this->assertStringStartsWith( 'c' . $run2['id'] . '-', $done2['stats_json']['plan']['items'][0]['candidate_id'] );
	}
}
