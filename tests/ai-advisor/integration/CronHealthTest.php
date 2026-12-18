<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\Cron_Health;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Health\Loopback_Check;
use BuddyBot\Advisor\Jobs\Piggyback;
use BuddyBot\Advisor\Jobs\Runner_State;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Cron staleness, loopback check and admin piggyback (JOB-155, JOB-162, JOB-014).
 *
 * @covers-req JOB-155
 * @covers-req JOB-162
 * @covers-req JOB-014
 */
class CronHealthTest extends RunnerTestCase {

	private $kit;

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		_set_cron_array( array() );
		delete_option( Options::RUNNER_STATE );
		$this->kit = $this->kit( array( 'digest' => $this->items( 'p', 1 ) ) );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no HTTP' );
		remove_all_actions( 'shutdown' );
		set_current_screen( 'front' );
		_set_cron_array( array() );
		parent::tear_down();
	}

	private function health( $disabled = false ) {
		return new Cron_Health(
			$this->kit->runs,
			$this->kit->clock->now_fn(),
			function () use ( $disabled ) {
				return $disabled;
			}
		);
	}

	public function test_stale_cases() {
		$h = $this->health();
		$this->assertFalse( $h->stale(), 'no work, no events' );
		$this->kit->run( 'analysis', 'running' );
		$this->assertTrue( $h->stale(), 'work pending and never ticked' );
		Runner_State::update( array( 'last_tick_gmt' => gmdate( 'Y-m-d H:i:s', $this->kit->clock->now() ) ) );
		$this->assertFalse( $h->stale() );
		$this->kit->clock->advance( 901 );
		$this->assertTrue( $h->stale(), 'no tick for 15 min' );
	}

	public function test_overdue_event_is_stale_and_status_shape() {
		wp_schedule_single_event( $this->kit->clock->now() - 1000, CronQueue::DIRTY );
		$h = $this->health( true );
		$this->assertTrue( $h->stale() );
		$s = $h->status();
		$this->assertSame( 1, $s['overdue_events'] );
		$this->assertTrue( $s['disable_wp_cron'] );
		foreach ( array( 'next_daily', 'last_tick_gmt', 'last_daily_gmt', 'alternate_wp_cron', 'stale' ) as $k ) {
			$this->assertArrayHasKey( $k, $s );
		}
		$r = ( new Loopback_Check( $h ) )->run()->to_array();
		$this->assertSame( array( 'loopback', 'warn', 'AI-SYS-004' ), array( $r['id'], $r['status'], $r['code'] ) );
	}

	public function test_loopback_ok_when_fresh() {
		$r = ( new Loopback_Check( $this->health() ) )->run()->to_array();
		$this->assertSame( 'ok', $r['status'] );
	}

	/**
	 * @covers-req JOB-014
	 */
	public function test_piggyback_once_per_300s_only_when_stale_with_work() {
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$h   = $this->health();
		$now = $this->kit->clock->now();
		$this->assertFalse( Piggyback::maybe_register( $h, $now ), 'no work' );
		$this->kit->run( 'analysis', 'running' );
		$this->assertTrue( Piggyback::maybe_register( $h, $now ) );
		$this->assertNotFalse( has_action( 'shutdown', array( Piggyback::class, 'run' ) ) );
		$this->assertFalse( Piggyback::maybe_register( $h, $now + 100 ), 'within 300 s' );
		$this->assertTrue( Piggyback::maybe_register( $h, $now + 301 ) );
	}

	public function test_piggyback_never_on_ajax_or_for_non_managers() {
		set_current_screen( 'dashboard' );
		$this->kit->run( 'analysis', 'running' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Piggyback::maybe_register( $this->health(), $this->kit->clock->now() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertFalse( Piggyback::maybe_register( $this->health(), $this->kit->clock->now() ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
	}
}
