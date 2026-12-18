<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Tests\Doubles\FakeUsageRepository;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Throttle-not-disable (AC-11-B, LIC-060..066). Now = Wed 2027-01-20 12:00 UTC, site zone New York.
 *
 * @covers-req LIC-060
 * @covers-req LIC-061
 * @covers-req LIC-062
 * @covers-req LIC-063
 * @covers-req LIC-064
 * @covers-req LIC-065
 * @covers-req LIC-066
 * @covers-req AC-11-B
 */
class EntitlementsThrottleTest extends TestCase {

	private $now;
	/** @var FakeUsageRepository */
	private $usage;
	/** @var NullLogger */
	private $log;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array( 'timezone_string' => 'America/New_York' );
		$GLOBALS['dpwap_test_filter_returns'] = array();
		$this->now   = strtotime( '2027-01-20 12:00:00 UTC' );
		$this->usage = new FakeUsageRepository();
		$this->log   = new NullLogger();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function ent( string $plan = 'free' ): Entitlements {
		return new Entitlements( new SnapshotStore(), new LimitConfig(), $this->usage, new Capability_Registry(), array(), $this->log, fn() => $this->now, fn() => array( 'free' === $plan ? null : $plan, true ) );
	}

	public function test_free_month_used_up_defers_to_next_month_start() {
		$this->usage->add( '2027-01-05 12:00:00', 'edit_existing', 10 );
		$d = $this->ent()->reserve( 'suggestions', 3 );
		$this->assertSame( 0, $d->granted() );
		$this->assertSame( 'monthly', $d->limiting_factor() );
		$this->assertSame( 'AI-LIC-001', $d->reason_code() );
		$this->assertSame( '2027-02-01 05:00:00', $d->deferred_until_gmt() ); // Feb 1 00:00 New York.
		$this->assertStringContainsString( 'resume on', $d->message() );
		$this->assertNotSame( '', $d->reservation_id() );
	}

	public function test_week_pace_stops_after_three_in_iso_week() {
		$this->usage->add( '2027-01-18 06:00:00', 'edit_existing', 3 ); // Monday local.
		$d = $this->ent()->reserve( 'suggestions', 3 );
		$this->assertSame( 0, $d->granted() );
		$this->assertSame( 'weekly_pace', $d->limiting_factor() );
		$this->assertSame( '2027-01-25 05:00:00', $d->deferred_until_gmt() );
		// Sunday 2027-01-17 local belongs to the previous ISO week.
		$this->usage = new FakeUsageRepository();
		$this->usage->add( '2027-01-18 04:59:59', 'edit_existing', 3 );
		$this->assertSame( 3, $this->ent()->reserve( 'suggestions', 3 )->granted() );
	}

	public function test_per_run_cap() {
		$d = $this->ent( 'plus' )->reserve( 'suggestions', 12 ); // Plus: 10 per run, 14 per week.
		$this->assertSame( 10, $d->granted() );
		$this->assertSame( 'per_run', $d->limiting_factor() );
		$this->assertNull( $d->deferred_until_gmt() );
		$this->assertSame( 'AI-RUN-012', $d->reason_code() );
		$d = $this->ent()->reserve( 'suggestions', 2 );
		$this->assertSame( array( 2, 'none', '' ), array( $d->granted(), $d->limiting_factor(), $d->reason_code() ) );
	}

	public function test_interval_blocks_second_generating_run() {
		$this->usage->runs = array( '2027-01-19 00:00:00' );
		foreach ( array( 'suggestions', 'runs' ) as $meter ) {
			$d = $this->ent()->reserve( $meter, 1 );
			$this->assertSame( 0, $d->granted(), $meter );
			$this->assertSame( 'interval', $d->limiting_factor() );
			$this->assertSame( '2027-01-26 00:00:00', $d->deferred_until_gmt() );
			$this->assertSame( 'AI-LIC-001', $d->reason_code() );
		}
		$this->assertSame( 1, $this->ent( 'pro' )->reserve( 'runs', 1 )->granted(), 'pro: 24 h' );
		// The asking run itself is excluded via run_started_gmt.
		$this->usage->runs = array( '2027-01-01 00:00:00', '2027-01-20 11:00:00' );
		$this->assertSame( 0, $this->ent()->reserve( 'suggestions', 1 )->granted() );
		$this->assertSame( 1, $this->ent()->reserve( 'suggestions', 1, array( 'run_started_gmt' => '2027-01-20 11:00:00' ) )->granted() );
		$u = $this->ent()->usage( 'runs' );
		$this->assertSame( array( 1, 1 ), array( $u->used(), $u->limit() ) );
	}

	public function test_edits_preferred_when_allowance_is_one() {
		$this->usage->add( '2027-01-05 12:00:00', 'edit_existing', 9 );
		$d = $this->ent()->reserve( 'suggestions', 2, array( 'new_posts' => 1 ) );
		$this->assertSame( 1, $d->granted() );
		$this->assertSame( array( 'new_posts' => 1 ), $d->trimmed() );
		$this->assertSame( 'monthly', $d->limiting_factor() );
	}

	public function test_new_post_sub_caps() {
		$d = $this->ent( 'plus' )->reserve( 'suggestions', 5, array( 'new_posts' => 4 ) );
		$this->assertSame( 3, $d->granted() ); // 1 edit + 2 new posts (plus: 2 per run).
		$this->assertSame( array( 'new_posts' => 2 ), $d->trimmed() );
		$this->assertSame( 'new_posts_run', $d->limiting_factor() );
		$this->assertNull( $d->deferred_until_gmt() );
		$this->usage->add( '2027-01-02 12:00:00', 'new_post', 15 );
		$d = $this->ent( 'plus' )->reserve( 'suggestions', 2, array( 'new_posts' => 2 ) );
		$this->assertSame( 0, $d->granted() );
		$this->assertSame( 'new_posts_month', $d->limiting_factor() );
		$this->assertSame( '2027-02-01 05:00:00', $d->deferred_until_gmt() );
		$this->assertSame( 'AI-LIC-001', $d->reason_code() );
	}

	public function test_unlimited() {
		$c = require dirname( __DIR__, 3 ) . '/app/Advisor/Licensing/plans.php';
		foreach ( array( 'suggestions_per_month', 'suggestions_per_week_pace', 'suggestions_per_run', 'new_posts_per_month', 'runs_min_interval_hours' ) as $k ) {
			$c['plans']['free']['limits'][ $k ] = -1;
		}
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_plan_config'] = $c;
		$this->usage->add( '2027-01-20 00:00:00', 'edit_existing', 500 );
		$this->usage->runs = array( '2027-01-20 11:59:00' );
		$d = $this->ent()->reserve( 'suggestions', 400, array( 'new_posts' => 1 ) );
		$this->assertSame( 400, $d->granted() );
		$this->assertSame( 'none', $d->limiting_factor() );
		$u = $this->ent()->usage( 'suggestions' );
		$this->assertSame( array( -1, 0, false ), array( $u->remaining(), $u->percent(), $u->crossed_80() ) );
	}

	public function test_clock_moved_backwards_frees_nothing() {
		$this->usage->add( '2027-01-20 10:00:00', 'edit_existing', 10 );
		$this->usage->runs = array( '2027-01-20 10:00:00' );
		$this->now         = strtotime( '2026-12-15 12:00:00 UTC' );
		$d                 = $this->ent()->reserve( 'suggestions', 3 );
		$this->assertSame( 0, $d->granted() );
		$this->assertSame( 'interval', $d->limiting_factor() );
		$this->usage->runs = array();
		$this->assertSame( 0, $this->ent()->reserve( 'suggestions', 3 )->granted() );
	}

	public function test_consume_idempotent_and_release_returns_units() {
		$e  = $this->ent();
		$d1 = $e->reserve( 'suggestions', 3 );
		$this->assertSame( 3, $d1->granted() );
		$this->assertSame( 0, $e->reserve( 'suggestions', 3 )->granted(), 'week pace minus open reservation' );
		$e->release( $d1 );
		$d2 = $e->reserve( 'suggestions', 3 );
		$this->assertSame( 3, $d2->granted(), 'released units are free again' );
		$this->usage->add( '2027-01-20 12:00:00' ); // Row of suggestion 7.
		$e->consume( 'suggestions', 1, 7 );
		$e->consume( 'suggestions', 1, 7 );
		$this->assertSame( 0, $e->reserve( 'suggestions', 1 )->granted(), 'used 1 + open 2 = 3' );
	}

	public function test_80_percent_flag_and_usage_windows() {
		$this->usage->add( '2027-01-05 12:00:00', 'edit_existing', 8 );
		$u = $this->ent()->usage( 'suggestions' );
		$this->assertSame( array( 8, 10, 80, true ), array( $u->used(), $u->limit(), $u->percent(), $u->crossed_80() ) );
		$this->assertSame( array( '2027-01-01 05:00:00', '2027-02-01 05:00:00' ), array( $u->window_start_gmt(), $u->window_end_gmt() ) );
		$this->assertFalse( $this->ent()->usage( 'new_posts' )->crossed_80() );
	}

	public function test_unknown_meter_not_limited_with_warning() {
		$d = $this->ent()->reserve( 'tokens', 7 );
		$this->assertSame( 7, $d->granted() );
		$this->assertSame( 'warning', $this->log->lines[0][0] );
		$this->assertSame( -1, $this->ent()->usage( 'tokens' )->limit() );
		$this->assertSame( 0, $this->ent()->reserve( 'suggestions', -4 )->granted() );
	}
}
