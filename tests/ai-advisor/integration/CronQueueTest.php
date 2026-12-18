<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\FakeClock;

/**
 * WP-Cron queue (TST-016, JOB-010, JOB-040, JOB-160).
 *
 * @covers-req JOB-160
 * @covers-req JOB-010
 * @covers-req TST-016
 */
class CronQueueTest extends RunnerTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( Options::DAILY_OFFSET );
	}

	public function tear_down() {
		_set_cron_array( array() );
		remove_all_filters( 'dpwap_ai_debounce_seconds' );
		parent::tear_down();
	}

	public function test_one_pending_tick_per_run_with_slice_no() {
		$clock = new FakeClock();
		$q     = new CronQueue( $clock->now_fn() );
		$this->assertTrue( $q->schedule_tick( 7, 3 ) );
		$this->assertTrue( $q->schedule_tick( 7, 4 ) );
		$this->assertTrue( $q->schedule_tick( 8, 1, 0 ) );
		$ev = CronQueue::events( CronQueue::TICK );
		$this->assertCount( 2, $ev );
		$this->assertContains( array( $clock->now() + 60, array( 7, 3 ) ), $ev );
		$this->assertTrue( $q->has_pending_tick( 8 ) );
		$this->assertSame( 1, $q->cancel_ticks( 7 ) );
		$this->assertFalse( $q->has_pending_tick( 7 ) );
		$this->assertSame( 1, $q->cancel_ticks() );
	}

	public function test_daily_once_at_three_site_time_plus_offset() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		update_option( Options::DAILY_OFFSET, 120 );
		$clock = new FakeClock();
		$q     = new CronQueue( $clock->now_fn() );
		$this->assertTrue( $q->ensure_daily() );
		$this->assertTrue( $q->ensure_daily() );
		$ev = CronQueue::events( CronQueue::DAILY );
		$this->assertCount( 1, $ev );
		$at = ( new \DateTimeImmutable( '@' . $ev[0][0] ) )->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) );
		$this->assertSame( '03:02:00', $at->format( 'H:i:s' ) );
		$this->assertGreaterThan( $clock->now(), $ev[0][0] );
		// A duplicate (e.g. after a kill-switch period) is dropped.
		wp_schedule_event( $ev[0][0] + 10, 'daily', CronQueue::DAILY );
		$q->ensure_daily();
		$this->assertCount( 1, CronQueue::events( CronQueue::DAILY ) );
		update_option( 'timezone_string', '' );
	}

	public function test_offset_created_once_in_range() {
		$a = CronQueue::offset();
		$this->assertGreaterThanOrEqual( 0, $a );
		$this->assertLessThanOrEqual( 3599, $a );
		$this->assertSame( $a, CronQueue::offset() );
	}

	public function test_dirty_only_if_none_pending_and_debounce_clamped() {
		$q = new CronQueue( ( new FakeClock() )->now_fn() );
		$this->assertTrue( $q->schedule_dirty( 600 ) );
		$this->assertTrue( $q->schedule_dirty( 600 ) );
		$this->assertCount( 1, CronQueue::events( CronQueue::DIRTY ) );
		add_filter(
			'dpwap_ai_debounce_seconds',
			function () {
				return 5;
			}
		);
		$this->assertSame( 300, CronQueue::debounce() );
	}

	public function test_clear_all_and_clear_work() {
		$q = new CronQueue( ( new FakeClock() )->now_fn() );
		$q->ensure_daily();
		$q->schedule_tick( 1, 1 );
		$q->schedule_dirty( 600 );
		$this->assertSame( 2, $q->clear_work() );
		$this->assertCount( 1, CronQueue::events( CronQueue::DAILY ) );
		$q->schedule_tick( 1, 1 );
		$this->assertSame( 2, $q->clear_all() );
		$this->assertSame( array(), CronQueue::events( CronQueue::DAILY ) );
	}

	public function test_no_spawn_cron_in_module() {
		$src = '';
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/{Jobs,Triggers}/*.php', GLOB_BRACE ) as $f ) {
			$src .= file_get_contents( $f );
		}
		$this->assertStringNotContainsString( 'spawn_cron(', $src );
	}
}
