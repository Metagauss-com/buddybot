<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Outcomes\OutcomeMeasurer;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;

/**
 * SUG-170 outcome measurement (TST-155): fixture weekly snapshots, fake clock, no network, no AI.
 *
 * @covers-req SUG-170
 * @covers-req TST-155
 */
class OutcomeMeasurerTest extends SuggestionsTestCase {

	/** @var SnapshotRepository */
	private $snaps;

	/** @var int Applied at (midnight UTC, now - 45 days). */
	private $applied;

	public function set_up() {
		parent::set_up();
		$this->snaps   = new SnapshotRepository();
		$this->applied = strtotime( '2026-12-01 00:00:00 UTC' );
	}

	public function tear_down() {
		remove_all_filters( 'bbai_outcome_thresholds' );
		parent::tear_down();
	}

	private function measurer( $seconds = null ) {
		return new OutcomeMeasurer( $this->repo, $this->snaps, $this->log, $seconds );
	}

	private function post() {
		global $wpdb;
		$pid = self::factory()->post->create( array( 'post_title' => 'Widget care' ) );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2026-11-01 00:00:00' ), array( 'ID' => $pid ) ); // Before every fixture apply.
		clean_post_cache( $pid );
		return $pid;
	}

	/** Four weekly page rows starting at $start, each with $clicks clicks (and optional query rows). */
	private function weeks( $pid, $start, $clicks, $query = '' ) {
		$rows = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$s      = $start + $i * 7 * DAY_IN_SECONDS;
			$base   = array(
				'source'       => 'gsc',
				'period_type'  => 'week',
				'period_start' => gmdate( 'Y-m-d', $s ),
				'period_end'   => gmdate( 'Y-m-d', $s + 6 * DAY_IN_SECONDS ),
				'post_id'      => $pid,
				'page_id'      => $pid,
				'clicks'       => $clicks,
				'impressions'  => $clicks * 10,
				'position'     => 5.0,
			);
			$rows[] = $base + array( 'row_kind' => 'page' );
			if ( '' !== $query ) {
				$rows[] = array(
					'row_kind'   => 'query',
					'query'      => $query,
					'query_hash' => sha1( $query ),
				) + $base;
			}
		}
		$this->snaps->upsert_many( $rows );
	}

	private function around( $pid, $before, $after, $query = '' ) {
		$this->weeks( $pid, $this->applied - 28 * DAY_IN_SECONDS, $before, $query );
		$this->weeks( $pid, $this->applied, $after, $query );
	}

	private function applied_row( $pid, array $over = array() ) {
		$at = gmdate( 'Y-m-d H:i:s', $this->applied );
		return $this->repo->insert(
			$over + array(
				'run_id'          => 1,
				'plan_item_key'   => 'c' . wp_rand(),
				'type'            => 'edit_existing',
				'status'          => 'applied',
				'post_id'         => $pid,
				'payload'         => array( 'mode' => 'blocks' ),
				'decided_gmt'     => $at,
				'decided_by'      => 1,
				'applied_gmt'     => $at,
				'outcome_due_gmt' => gmdate( 'Y-m-d H:i:s', $this->applied + 31 * DAY_IN_SECONDS ),
			)
		);
	}

	private function outcome( $id ) {
		return $this->repo->find( $id )['outcome_json'];
	}

	private function verdict_for( $before, $after, $other_before, $other_after ) {
		$pid   = $this->post();
		$other = $this->post();
		$this->around( $pid, $before, $after, 'clean widgets' );
		$this->around( $other, $other_before, $other_after );
		$id  = $this->applied_row( $pid );
		$res = $this->measurer()->run();
		$this->assertSame( 1, $res['measured'] );
		return $this->outcome( $id );
	}

	public function test_improved_with_queries_metrics_and_fixed_confounders() {
		$o = $this->verdict_for( 100, 150, 1000, 1000 );
		$this->assertSame( 'improved', $o['verdict'] );
		$this->assertSame( 28, $o['window_days'] );
		$this->assertSame( 'blocks', $o['change_kind'] );
		$this->assertEqualsWithDelta( 400.0, $o['before']['clicks'], 0.01 );
		$this->assertEqualsWithDelta( 600.0, $o['after']['clicks'], 0.01 );
		$this->assertEqualsWithDelta( 0.1, $o['after']['ctr'], 0.0001 );
		$this->assertEqualsWithDelta( 5.0, $o['after']['position'], 0.01 );
		$this->assertEqualsWithDelta( 4.55, $o['site_trend_pct'], 0.01 );
		$this->assertSame( array( 'seasonality_unknown', 'algorithm_update_unknown' ), $o['confounders'] );
		$this->assertCount( 1, $o['queries'] );
		$this->assertSame( sha1( 'clean widgets' ), $o['queries'][0]['query_hash'] );
		$this->assertEqualsWithDelta( 600.0, $o['queries'][0]['after']['clicks'], 0.01 );
		$this->assertSame( '2027-01-15 08:00:00', $o['measured_gmt'] );
	}

	public function test_declined() {
		$this->assertSame( 'declined', $this->verdict_for( 100, 50, 1000, 1000 )['verdict'] );
	}

	public function test_flat_when_page_change_equals_site_trend() {
		$o = $this->verdict_for( 100, 110, 1000, 1100 );
		$this->assertSame( 'flat', $o['verdict'] );
		$this->assertEqualsWithDelta( 10.0, $o['site_trend_pct'], 0.01 );
	}

	public function test_thresholds_filterable() {
		add_filter(
			'bbai_outcome_thresholds',
			static function () {
				return array(
					'improved' => 60.0,
					'declined' => -60.0,
				);
			}
		);
		$this->assertSame( 'flat', $this->verdict_for( 100, 150, 1000, 1000 )['verdict'] );
	}

	public function test_insufficient_data_without_rows() {
		$id = $this->applied_row( $this->post() );
		$this->measurer()->run();
		$o = $this->outcome( $id );
		$this->assertSame( 'insufficient_data', $o['verdict'] );
		$this->assertSame( array(), $o['queries'] );
	}

	public function test_post_edited_again_confounder() {
		global $wpdb;
		$pid = $this->post();
		$this->around( $pid, 100, 100 );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $this->applied + 5 * DAY_IN_SECONDS ) ), array( 'ID' => $pid ) );
		clean_post_cache( $pid );
		$id = $this->applied_row( $pid );
		$this->measurer()->run();
		$this->assertSame( 'post_edited_again', $this->outcome( $id )['confounders'][0] );
	}

	public function test_undone_not_due_and_measured_rows_are_skipped() {
		$pid    = $this->post();
		$undone = $this->applied_row( $pid, array( 'undone_gmt' => gmdate( 'Y-m-d H:i:s', $this->applied + DAY_IN_SECONDS ) ) );
		$future = $this->applied_row( $pid, array( 'outcome_due_gmt' => '2027-02-01 00:00:00' ) );
		$this->assertSame( 0, $this->measurer()->run()['measured'] );
		$this->assertNull( $this->outcome( $undone ) );
		$this->assertNull( $this->outcome( $future ) );
		$this->applied_row( $pid );
		$this->assertSame( 1, $this->measurer()->run()['measured'] );
		$this->assertSame( 0, $this->measurer()->run()['measured'], 'measured once' );
	}

	public function test_new_post_starts_at_first_indexed_week() {
		$pid   = $this->post();
		$apply = strtotime( '2026-10-01 00:00:00 UTC' );
		$first = $apply + 14 * DAY_IN_SECONDS;
		$this->weeks( $pid, $first, 10 );
		$this->weeks( $pid, $first + 28 * DAY_IN_SECONDS, 30 );
		$at = gmdate( 'Y-m-d H:i:s', $apply );
		$id = $this->applied_row(
			0,
			array(
				'type'            => 'new_post',
				'created_post_id' => $pid,
				'applied_gmt'     => $at,
				'decided_gmt'     => $at,
				'outcome_due_gmt' => gmdate( 'Y-m-d H:i:s', $apply + 31 * DAY_IN_SECONDS ),
			)
		);
		$this->measurer()->run();
		$o = $this->outcome( $id );
		$this->assertEqualsWithDelta( 40.0, $o['before']['clicks'], 0.01 );
		$this->assertEqualsWithDelta( 120.0, $o['after']['clicks'], 0.01 );
	}

	public function test_new_post_waits_then_insufficient_after_90_days() {
		$pid  = $this->post();
		$mk   = function ( $apply ) use ( $pid ) {
			$at = gmdate( 'Y-m-d H:i:s', $apply );
			return $this->applied_row(
				0,
				array(
					'type'            => 'new_post',
					'created_post_id' => $pid,
					'applied_gmt'     => $at,
					'decided_gmt'     => $at,
					'outcome_due_gmt' => '2027-01-01 00:00:00',
				)
			);
		};
		$recent = $mk( strtotime( '2026-12-20 00:00:00 UTC' ) );
		$old    = $mk( strtotime( '2026-09-01 00:00:00 UTC' ) );
		$res    = $this->measurer()->run();
		$this->assertSame( 1, $res['measured'] );
		$this->assertSame( 1, $res['waiting'] );
		$this->assertNull( $this->outcome( $recent ) );
		$this->assertSame( 'insufficient_data', $this->outcome( $old )['verdict'] );
	}

	public function test_manual_task_window_starts_at_done_time() {
		$pid = $this->post();
		$this->around( $pid, 100, 200 );
		$this->around( $this->post(), 1000, 1000 );
		$id = $this->applied_row(
			$pid,
			array(
				'type'            => 'manual_task',
				'applied_gmt'     => null,
				'outcome_due_gmt' => null,
				'payload'         => array(),
			)
		);
		$this->measurer()->run();
		$o = $this->outcome( $id );
		$this->assertSame( 'improved', $o['verdict'] );
		$this->assertSame( 'manual_task', $o['change_kind'] );
		$this->assertEqualsWithDelta( 800.0, $o['after']['clicks'], 0.01 );
	}

	public function test_batch_resume_under_time_budget_and_no_ai_call() {
		$ledger = new LedgerRepository();
		$before = $ledger->count_rows();
		$pid    = $this->post();
		for ( $i = 0; $i < 60; $i++ ) {
			$this->applied_row( $pid );
		}
		$t     = 0.0;
		$clock = static function () use ( &$t ) {
			$now = $t;
			$t  += 1.0;
			return $now;
		};
		$first = $this->measurer( $clock )->run( 1.5 );
		$this->assertSame( 50, $first['measured'] );
		$this->assertFalse( $first['done'] );
		$second = $this->measurer()->run();
		$this->assertSame( 10, $second['measured'] );
		$this->assertTrue( $second['done'] );
		$this->assertSame( $before, $ledger->count_rows(), 'no provider call, no ledger row' );
	}

	public function test_daily_task_registered_through_filter() {
		$tasks = OutcomeMeasurer::add_task( array( 'reap' => 'x' ) );
		$this->assertSame( array( OutcomeMeasurer::class, 'run_task' ), $tasks['measure_outcomes'] );
	}

	public function test_cli_outcome_show() {
		$pid = $this->post();
		$id  = $this->applied_row( $pid );
		$cli = '\\BuddyBot\\Advisor\\Cli\\Suggestion_Commands';
		$this->assertSame( 'not_measured', $cli::outcome_show_data( $id )['verdict'] );
		$this->measurer()->run();
		$out = $cli::outcome_show_data( $id );
		$this->assertSame( 'insufficient_data', $out['verdict'] );
		$this->assertSame( 0, $out['queries'] );
		$this->assertSame( 'not_found', $cli::outcome_show_data( 999999 )['error'] );
	}
}
