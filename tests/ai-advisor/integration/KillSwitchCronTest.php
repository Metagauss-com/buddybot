<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Storage\Options;

/**
 * Kill switch and consent with cron (JOB-024, ARC-140; A-12-6).
 *
 * @covers-req JOB-024
 * @covers-req ARC-140
 */
class KillSwitchCronTest extends RunnerTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_enabled' );
		_set_cron_array( array() );
		parent::tear_down();
	}

	public function test_module_off_tick_is_noop_and_nothing_unscheduled() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 1 ) ) );
		$run = $kit->run( 'analysis' );
		$q   = new CronQueue( $kit->clock->now_fn() );
		$q->ensure_daily();
		$q->schedule_tick( (int) $run['id'], 1 );
		add_filter( 'dpwap_ai_enabled', '__return_false' );
		$t = $kit->runner->tick( 'cron' );
		$this->assertSame( 'disabled', $t->status() );
		$this->assertSame( 'queued', $kit->runs->find( $run['id'] )['status'] );
		$this->assertCount( 1, CronQueue::events( CronQueue::DAILY ) );
		$this->assertCount( 1, CronQueue::events( CronQueue::TICK ) );
		remove_all_filters( 'dpwap_ai_enabled' );
		// Back on: exactly one daily, the in-flight run is continued.
		wp_schedule_event( $kit->clock->now() + 99, 'daily', CronQueue::DAILY );
		$q->ensure_daily();
		$this->assertCount( 1, CronQueue::events( CronQueue::DAILY ) );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}

	public function test_consent_revoked_clears_work_and_pauses_run() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 2 ) ) );
		$run = $kit->run( 'analysis', 'running' );
		$q   = new CronQueue( $kit->clock->now_fn() );
		$q->ensure_daily();
		$q->schedule_tick( (int) $run['id'], 1 );
		$q->schedule_dirty( 600 );
		ConsentGate::revoke( 1 );
		$this->assertSame( 2, $q->clear_work() );
		$kit->runner->pause( (int) $run['id'], 'consent_revoked' );
		$this->assertSame( 'consent_revoked', $kit->runs->find( $run['id'] )['pause_reason'] );
		$this->assertCount( 1, CronQueue::events( CronQueue::DAILY ), 'daily stays' );
		$this->assertSame( array(), CronQueue::events( CronQueue::TICK ) );
		unset( $run );
		$this->assertSame( 'dpwap_ai_lock_', Options::LOCK_PREFIX );
	}
}
