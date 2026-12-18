<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/FetchTestCase.php';

use BuddyBot\Advisor\Google\Fetch_Job;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeGoogleSource;

/**
 * @covers-req GOO-080
 * @covers-req GOO-081
 * @covers-req GOO-082
 * @covers-req GOO-083
 * @covers-req GOO-084
 * @covers-req GOO-086
 * @covers-req DAT-020
 * @covers-req NFR-093
 * @covers-req NFR-097
 * @covers-req TST-059
 */
class FetchJobTest extends FetchTestCase {

	private function script( $family, $name ) {
		FakeGoogleSource::$script[ $family ] = array_merge( FakeGoogleSource::$script[ $family ], FakeGoogleSource::fixture( $name )['responses'] );
	}

	// FetchPlanTest part (GOO-080/082, DAT-020).

	public function test_plan_weeks_pt_boundary_and_backfill() {
		$this->assertSame( '2026-12-13', Fetch_Job::last_week_end( '2026-12-17' ) );
		$this->assertSame( '2026-12-13', Fetch_Job::last_week_end( '2026-12-16' ), 'Wednesday: Sunday is exactly today - 3' );
		$this->assertSame( '2026-12-06', Fetch_Job::last_week_end( '2026-12-15' ), 'Tuesday: last Sunday not final yet' );
		$job   = $this->job();
		$this->assertSame( '2026-12-17', $job->today_pt() );
		$weeks = Fetch_Job::weeks( '2026-12-17' );
		$this->assertCount( 17, $weeks );
		$this->assertSame( array( '2026-12-07', '2026-12-13', 'W0' ), array_values( $weeks[0] ) );
		$this->assertSame( array( '2026-09-14', '2026-09-20', 'W90' ), array_values( $weeks[12] ) );
		$this->assertSame( array( '2025-12-08', '2025-12-14', 'WY' ), array_values( $weeks[13] ) );
		foreach ( $weeks as $w ) {
			$this->assertSame( '1', gmdate( 'N', strtotime( $w['start'] ) ), 'ISO week starts Monday' );
			$this->assertGreaterThanOrEqual( '2025-08-17', $w['start'], 'inside 16 months' );
		}
		$plan = $job->plan( '2026-12-17' );
		$this->assertCount( 34, $plan );
		$this->assertSame( 'gsc_page:2026-12-07', $plan[0]['key'] );
		$this->assertFalse( get_option( Options::FETCH_STATE ), 'plan() writes nothing' );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'fake', 'ga4' => 'fake' ), false );
		$this->assertCount( 51, $job->plan( '2026-12-17' ) );
	}

	public function test_done_weeks_not_refetched_and_next_week_only() {
		$this->run_to_done( $this->job() );
		$calls = count( FakeGoogleSource::$calls );
		$this->assertSame( 34, $calls );
		$this->assertSame( array(), $this->job()->plan() );
		$this->assertSame( 'done', $this->job()->step( 20 )['state'] );
		$this->assertCount( $calls, FakeGoogleSource::$calls, 'nothing re-fetched' );
		$this->set_now( self::NOW + 7 * DAY_IN_SECONDS );
		$plan = $this->job()->plan();
		$this->assertSame( array( 'gsc_page:2026-12-14', 'gsc_query:2026-12-14', 'gsc_page:2025-12-15', 'gsc_query:2025-12-15' ), array_column( $plan, 'key' ), 'only the new finalised week (and its WY counterpart)' );
	}

	public function test_two_page_week_writes_mapped_rows() {
		$this->script( 'gsc', 'two_page_week' );
		$this->script( 'gsc', 'two_page_week' );
		$r = $this->job()->step( 20 );
		$this->assertSame( 'done', $r['state'] );
		$this->assertSame( 'fake', $r['stats']['source_used']['gsc'] );
		$this->assertSame( 1, $r['stats']['unmapped_material'] );
		$this->assertSame( 2, $r['stats']['rows_dropped_pii'] );
		$pages = $this->snap_rows( "row_kind = 'page' AND period_start = '2026-12-07'" );
		$this->assertCount( 3, $pages );
		$by = array_column( $pages, 'post_id' );
		$this->assertContains( (string) $this->posts['widget-guide'], $by );
		$this->assertContains( '0', $by, 'URL not in WordPress kept with post_id 0' );
		$this->assertCount( 4, $this->snap_rows( "row_kind = 'query' AND period_start = '2026-12-07'" ) );
		$this->assertSame( 100000, FakeGoogleSource::$calls[1][4] );
		$this->assertSame( array( 'page', 'query' ), FakeGoogleSource::$calls[1][3] );
	}

	public function test_row_cap_truncated_partial_and_filter() {
		add_filter( 'dpwap_ai_gsc_max_rows', fn() => 50 );
		$this->script( 'gsc', 'row_cap' );
		$r = $this->job()->step( 20 );
		$this->assertSame( 1, $r['stats']['truncated'] );
		$this->assertSame( 'partial', $this->job()->state()['weeks']['gsc_page:2026-12-07'] );
		$this->assertSame( 50, FakeGoogleSource::$calls[0][4] );
	}

	public function test_429_retry_after_3_waits_without_sleep() {
		$this->script( 'gsc', '429_retry_after_3' );
		$t = microtime( true );
		$r = $this->job()->step( 20 );
		$this->assertLessThan( 1.0, microtime( true ) - $t, 'no sleep' );
		$this->assertSame( 'waiting', $r['state'] );
		$this->assertSame( self::NOW + 3, $r['wait_until'] );
		$this->assertSame( 'waiting', $this->job()->step( 20 )['state'] );
		$this->assertCount( 1, FakeGoogleSource::$calls, 'no call while waiting' );
		$this->set_now( self::NOW + 3 );
		$this->assertSame( 'done', $this->job()->step( 20 )['state'] );
		$this->assertCount( 3, $this->snap_rows( "row_kind = 'page' AND period_start = '2026-12-07'" ) );
	}

	public function test_backoff_delays_then_retry_later_then_missing() {
		$this->jitter = 0.5;
		$wk0          = '2026-12-07';
		FakeGoogleSource::$fallback['gsc'] = function ( $w, $dims ) use ( $wk0 ) {
			return $w->start === $wk0 && array( 'page' ) === $dims ? FakeGoogleSource::fixture( '429_x5' )['responses'][0] : null;
		};
		$job    = $this->job();
		$delays = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$r        = $job->step( 20 );
			$delays[] = $r['wait_until'] - $this->now;
			$states[] = $r['state'];
			$this->set_now( $r['wait_until'] );
		}
		$this->assertSame( array( 3, 5, 9, 17, 900 ), $delays, '2/4/8/16 s + jitter (ceil), then 15 min' );
		$this->assertSame( array( 'waiting', 'waiting', 'waiting', 'waiting', 'retry_later' ), $states );
		$this->assertSame( 1, $job->state()['requeues'] );
		$r = $this->run_to_done( $job );
		$this->assertSame( array( 'gsc_page:' . $wk0 ), $r['missing_units'] );
		$calls = array_filter(
			FakeGoogleSource::$calls,
			function ( $c ) use ( $wk0 ) {
				return $c[1] === $wk0 && array( 'page' ) === $c[3];
			}
		);
		$this->assertCount( 35, $calls, '5 attempts x (1 + 6 re-queues)' );
	}

	public function test_503_then_ok() {
		$this->script( 'gsc', '503_then_ok' );
		$r = $this->job()->step( 20 );
		$this->assertSame( array( 'waiting', self::NOW + 2 ), array( $r['state'], $r['wait_until'] ) );
		$this->set_now( self::NOW + 2 );
		$this->assertSame( 'done', $this->job()->step( 20 )['state'] );
	}

	public function test_ga4_quota_pauses_ga4_for_the_hour_gsc_continues() {
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'fake', 'ga4' => 'fake' ), false );
		$this->script( 'ga4', 'ga4_quota_low' );
		$r = $this->job()->step( 20 );
		$this->assertSame( 'waiting', $r['state'] );
		$this->assertTrue( $r['stats']['ga4_paused'] );
		$this->assertSame( self::NOW + 3600, $r['wait_until'] );
		$ga4 = array_filter( FakeGoogleSource::$calls, fn( $c ) => 'ga4' === $c[0] );
		$gsc = array_filter( FakeGoogleSource::$calls, fn( $c ) => 'gsc' === $c[0] );
		$this->assertCount( 1, $ga4 );
		$this->assertCount( 34, $gsc );
		$row = $this->snap_rows( "source = 'ga4'" );
		$this->assertCount( 1, $row );
		$this->assertSame( (string) $this->posts['widget-guide'], $row[0]['post_id'] );
		$this->assertTrue( json_decode( $row[0]['extra'], true )['thresholded'] );
		$this->set_now( self::NOW + 3600 );
		$this->assertSame( 'done', $this->job()->step( 20 )['state'] );
	}

	public function test_lock_held_returns_fetch_locked_and_lock_released_after_step() {
		$lock  = new Lock( new LockRepository(), fn() => $this->now );
		$owner = $lock->try_acquire( 'fetch', 60 );
		$this->assertNotNull( $owner );
		$e     = $this->job()->step( 20 );
		$this->assertWPError( $e );
		$this->assertSame( 'dpwap_ai_fetch_locked', $e->get_error_code() );
		$lock->release( $owner );
		$this->job()->step( 20 );
		$this->assertFalse( get_option( 'dpwap_ai_lock_fetch' ) );
		$this->assertSame( 'dpwap_ai_lock_fetch', Lock::option( 'fetch' ) );
		$this->assertSame( Options::LOCK_FETCH, Lock::option( 'fetch' ) );
	}

	public function test_non_transient_error_falls_back_to_csv() {
		( new SnapshotRepository() )->upsert_many(
			array(
				array( 'source' => 'csv', 'period_type' => 'week', 'period_start' => '2026-12-07', 'period_end' => '2026-12-13', 'page_id' => 0, 'post_id' => $this->posts['about'], 'query_hash' => sha1( 'page:https://example.test/about/' ), 'row_kind' => 'page', 'impressions' => 10, 'clicks' => 1, 'extra' => array( 'origin' => 'gsc', 'page_url' => 'https://example.test/about/' ) ),
			)
		);
		FakeGoogleSource::$fallback['gsc'] = FakeGoogleSource::fixture( 'google_auth' )['responses'][0];
		$r = $this->run_to_done( $this->job() );
		$this->assertSame( 'csv', $r['stats']['source_used']['gsc'] ?? $this->job()->state()['weeks']['gsc_page:2026-12-07'] );
		$st = $this->job()->state()['weeks'];
		$this->assertSame( 'done', $st['gsc_page:2026-12-07'] );
		$this->assertSame( 'missing', $st['gsc_query:2026-12-07'], 'CSV has no page-query pairs' );
		$this->assertContains( 'gsc_query:2026-12-07', $r['missing_units'] );
	}

	public function test_no_data_week_done_empty() {
		$this->script( 'gsc', 'no_data' );
		$this->job()->step( 20 );
		$this->assertSame( 'done', $this->job()->state()['weeks']['gsc_page:2026-12-07'] );
		$this->assertSame( array(), $this->snap_rows() );
	}

	public function test_budget_exhaustion_persists_and_resumes_without_duplicates() {
		$this->tick_step                   = 1.0;
		FakeGoogleSource::$fallback['gsc'] = FakeGoogleSource::fixture( 'two_page_week' )['responses'][0];
		$job   = $this->job();
		$r     = $job->step( 2.5 );
		$this->assertSame( 'running', $r['state'] );
		$first = $r['done_units'];
		$this->assertNotEmpty( $first );
		$this->assertLessThan( 34, count( $first ) );
		$seen  = $first;
		$steps = 1;
		do {
			$r     = $job->step( 2.5 );
			$seen  = array_merge( $seen, $r['done_units'] );
			++$steps;
		} while ( 'done' !== $r['state'] && $steps < 100 );
		$this->assertSame( 'done', $r['state'] );
		$this->assertSame( count( $seen ), count( array_unique( $seen ) ), 'no unit twice' );
		$this->assertCount( 34, $seen );
		$this->assertCount( 34, FakeGoogleSource::$calls );
		$before = count( $this->snap_rows() );
		$job->reset();
		$this->run_to_done( $job );
		$this->assertSame( $before, count( $this->snap_rows() ), 'idempotent rerun (natural key + fetch_id replace)' );
	}

	public function test_old_array_lock_value_is_taken_over() {
		add_option( Options::LOCK_FETCH, array( 'owner' => 'abc', 'expires' => $this->now + 600 ), '', 'no' );
		$this->assertIsArray( $this->job()->step( 20 ) );
		$this->assertFalse( get_option( Options::LOCK_FETCH ) );
	}

	public function test_reset_clears_state_and_lock() {
		$this->job()->step( 20 );
		$this->assertNotNull( ( new Lock( new LockRepository() ) )->try_acquire( 'fetch', 60 ) );
		$this->job()->reset();
		$this->assertFalse( get_option( Options::FETCH_STATE ) );
		$this->assertFalse( get_option( Options::LOCK_FETCH ) );
	}
}
