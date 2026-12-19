<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Health\Checks\CronCheck;
use BuddyBot\Advisor\Jobs\Daily_Dispatcher;
use BuddyBot\Advisor\Jobs\Runner_State;
use BuddyBot\Advisor\Storage\Options;

/**
 * Daily dispatcher (TST-059, JOB-011; D-094 missing-week re-plan).
 *
 * @covers-req JOB-011
 * @covers-req TST-059
 * @covers-req JOB-153
 */
class DailyDispatcherTest extends RunnerTestCase {

	private $kit;
	private $spy;

	public function set_up() {
		parent::set_up();
		delete_option( Options::RUNNER_STATE );
		delete_option( Options::FETCH_STATE );
		delete_option( Options::SETTINGS );
	}

	public function tear_down() {
		remove_all_filters( 'bbai_daily_tasks' );
		delete_option( Options::FETCH_STATE );
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	private function dispatcher() {
		$this->kit = $this->kit( array() );
		$this->spy = new class() {
			public $calls = array();
			public function prune( $b = null ) {
				$this->calls[] = 'prune';
				return array();
			}
			public function void_stale( $now = null ) {
				$this->calls[] = 'void_stale';
				return 0;
			}
			public function rollup( $now = null ) {
				$this->calls[] = 'rollup';
				return 0;
			}
		};
		$spy       = $this->spy;
		$k         = $this->kit;
		return new Daily_Dispatcher(
			$k->runs,
			$k->jobs,
			$k->lock,
			$k->factory,
			$k->runner,
			$k->host,
			$k->logger,
			array(
				'pruner'     => function () use ( $spy ) {
					return $spy;
				},
				'log_pruner' => function () use ( $spy ) {
					return $spy;
				},
				'ledger'     => function () use ( $spy ) {
					return $spy;
				},
				'queue'      => $k->queue,
			),
			$k->clock->now_fn(),
			$k->clock->seconds_fn()
		);
	}

	private function finish( $id, $status = 'completed' ) {
		$run = $this->kit->runs->find( $id );
		$this->assertTrue( $this->kit->runs->transition( $id, $run['status'], $status, array( 'finished_gmt' => gmdate( 'Y-m-d H:i:s', $this->kit->clock->now() ) ) ) );
	}

	public function test_task_order_prune_calls_and_last_daily_read_by_cron_check() {
		$d   = $this->dispatcher();
		$out = $d->run();
		$this->assertSame( array( 'reap', 'resume', 'dirty', 'google_refresh', 'scheduled', 'prune', 'host_profile', 'suggestions_expire', 'suggestions_unstick', 'suggestions_reasoning', 'measure_outcomes', 'license', 'notices_watch', 'notices_prune' ), array_column( $out, 'id' ) ); // WP-15a tasks + WP-16c measure_outcomes + WP-17e notices via bbai_daily_tasks.
		$this->assertSame( array( 'prune', 'prune', 'void_stale', 'rollup' ), $this->spy->calls );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->kit->clock->now() ), Runner_State::get()['last_daily_gmt'] );
		$check = new CronCheck(
			function () {
				return Runner_State::ts( 'last_daily_gmt' );
			}
		);
		$this->assertSame( $this->kit->clock->now(), $check->run()->to_array()['data']['last'] );
	}

	public function test_daily_tasks_filter_adds_tasks() {
		add_filter(
			'bbai_daily_tasks',
			function ( $t ) {
				$t['outcomes'] = function () {
					return 'x';
				};
				return $t;
			}
		);
		$out = $this->dispatcher()->run();
		$ids = array_column( $out, 'id' );
		$this->assertSame( array( 'outcomes', 'license', 'notices_watch', 'notices_prune' ), array_slice( $ids, -4 ) ); // WP-20a license at 15, WP-17e tasks at 20.
		$this->assertSame( 'x', $out[ array_search( 'outcomes', $ids, true ) ]['result'] );
	}

	public function test_refresh_run_once_per_day() {
		$d = $this->dispatcher();
		$r = $d->task_google_refresh();
		$this->assertStringStartsWith( 'run:', $r['created'] );
		$id = (int) substr( $r['created'], 4 );
		$this->finish( $id );
		$r2 = $d->task_google_refresh();
		$this->assertSame( 'run:' . $id, $r2['created'], 'same idempotency key refresh:<date>' );
		$this->kit->clock->advance( 86400 );
		$r3 = $d->task_google_refresh();
		$this->assertNotSame( 'run:' . $id, $r3['created'] );
	}

	public function test_weekly_cadence_one_analysis_per_iso_week_with_gates() {
		update_option( Options::SETTINGS, array( 'schedule' => array( 'cadence' => 'weekly', 'weekday' => 1 ) ) );
		$d = $this->dispatcher();
		$this->assertSame( 'no_recent_refresh', $d->task_cadence() );
		$r = $d->task_google_refresh();
		$this->assertSame( 'run_active', $d->task_cadence() );
		$this->finish( (int) substr( $r['created'], 4 ) );
		$a = $d->task_cadence();
		$this->assertStringStartsWith( 'run:', $a );
		$this->finish( (int) substr( $a, 4 ) );
		$this->assertSame( $a, $d->task_cadence(), 'second dispatcher run in the same ISO week: same run' );
		$this->kit->clock->advance( 8 * 86400 );
		$this->assertSame( 'no_recent_refresh', $d->task_cadence(), 'refresh older than 7 days' );
	}

	public function test_scheduled_throttled_is_deferred_and_not_retried_before_deferral() {
		update_option( Options::SETTINGS, array( 'schedule' => array( 'cadence' => 'daily' ) ) );
		$d = $this->dispatcher();
		$r = $d->task_google_refresh();
		$this->finish( (int) substr( $r['created'], 4 ) );
		$this->kit->entitlement->grant['runs'] = 0;
		$this->assertSame( 'bbai_throttled', $d->task_cadence() );
		$this->assertSame( 'deferred', $d->task_cadence() );
		$this->assertNull( $this->kit->runs->active() );
	}

	public function test_budget_day_pause_resumes_after_day_change() {
		$d   = $this->dispatcher();
		$run = $this->kit->runs->create( array( 'trigger_type' => 'schedule', 'idempotency_key' => 'sched:bd', 'mode' => 'analysis', 'status' => 'running' ) );
		$this->kit->runner->pause( (int) $run['id'], 'budget_day' );
		$this->assertSame( 'paused', $d->task_resume() );
		$this->kit->clock->advance( 86400 );
		$this->assertSame( 'resumed', $d->task_resume() );
		$this->assertSame( 'running', $this->kit->runs->find( $run['id'] )['status'] );
		$this->assertNotEmpty( $this->kit->queue->ticks );
	}

	/**
	 * @covers-req GOO-086
	 */
	public function test_missing_weeks_replanned_after_seven_days() {
		update_option(
			Options::FETCH_STATE,
			array(
				'weeks'  => array(
					'gsc_page:2026-12-28'  => 'missing',
					'gsc_query:2026-12-28' => 'done',
				),
				'cursor' => 'x',
			),
			false
		);
		$d = $this->dispatcher();
		$this->assertSame( 0, $d->replan_missing() );
		$this->assertArrayHasKey( 'gsc_page:2026-12-28', Runner_State::get()['missing_seen'] );
		$this->kit->clock->advance( 6 * 86400 );
		$this->assertSame( 0, $d->replan_missing() );
		$this->assertSame( 'missing', get_option( Options::FETCH_STATE )['weeks']['gsc_page:2026-12-28'] );
		$this->kit->clock->advance( 86400 );
		$this->assertSame( 1, $d->replan_missing() );
		$state = get_option( Options::FETCH_STATE );
		$this->assertArrayNotHasKey( 'gsc_page:2026-12-28', $state['weeks'], 'mark cleared so Fetch_Job::plan() plans it again' );
		$this->assertSame( 'done', $state['weeks']['gsc_query:2026-12-28'] );
		$this->assertSame( 'x', $state['cursor'] );
		$this->assertSame( array(), Runner_State::get()['missing_seen'] );
	}

	public function test_replan_skips_while_fetch_lock_held() {
		update_option( Options::FETCH_STATE, array( 'weeks' => array( 'ga4:2026-12-28' => 'missing' ) ), false );
		$d     = $this->dispatcher();
		$owner = $this->kit->lock->try_acquire( 'fetch', 60 );
		$this->assertNotNull( $owner );
		$this->assertSame( 0, $d->replan_missing() );
		$this->assertSame( array(), Runner_State::get()['missing_seen'] );
		$this->kit->lock->release( $owner );
	}
}
