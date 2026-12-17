<?php
/**
 * Daily dispatcher: ordered, time-boxed, idempotent tasks (SRS 08 JOB-011; D-094).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Jobs;

use DPWAP\AIAdvisor\Contracts\Logger;
use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Storage\Repository\JobRepository;
use DPWAP\AIAdvisor\Storage\Repository\RunRepository;
use DPWAP\AIAdvisor\Support\Clock;
use DPWAP\AIAdvisor\Support\Lock as Fetch_Lock;
use DPWAP\AIAdvisor\Triggers\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks: reap, resume, dirty, google_refresh (with the D-094 missing-week re-plan), scheduled,
 * prune, host_profile; more through filter dpwap_ai_daily_tasks. Each task is skippable; a failing
 * task is logged and the next one runs.
 */
final class Daily_Dispatcher {

	public const BUDGET          = 20.0;
	public const MISSING_COOLOFF = 604800;
	public const REFRESH_MAX_AGE = 604800;
	public const HOST_EVERY      = 604800;
	public const FETCH_LOCK      = 'fetch';

	/**
	 * Services: runs, jobs, lock, factory, runner, host, logger (objects) and optional callables
	 * pruner, log_pruner, ledger (fn(): object|null).
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Unix clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Seconds clock.
	 *
	 * @var callable
	 */
	private $seconds;

	/**
	 * Constructor.
	 *
	 * @param RunRepository $runs     Runs.
	 * @param JobRepository $jobs     Jobs.
	 * @param Lock          $lock     Locks.
	 * @param Run_Factory   $factory  Run factory.
	 * @param Runner        $runner   Runner.
	 * @param HostProfile   $host     Host profile.
	 * @param Logger        $logger   Logger.
	 * @param array         $lazy     pruner, log_pruner, ledger: fn(): object|null.
	 * @param callable|null $now      Unix time seam.
	 * @param callable|null $seconds  Float clock seam.
	 */
	public function __construct( RunRepository $runs, JobRepository $jobs, Lock $lock, Run_Factory $factory, Runner $runner, HostProfile $host, Logger $logger, array $lazy = array(), ?callable $now = null, ?callable $seconds = null ) {
		$this->s       = array(
			'runs'    => $runs,
			'jobs'    => $jobs,
			'lock'    => $lock,
			'factory' => $factory,
			'runner'  => $runner,
			'host'    => $host,
			'logger'  => $logger,
		) + $lazy;
		$this->now     = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->seconds = null === $seconds ? static function () {
			return microtime( true );
		} : $seconds;
	}

	/**
	 * Task list (id => callable), filterable.
	 *
	 * @return array<string,callable>
	 */
	public function tasks(): array {
		$tasks = array(
			'reap'           => array( $this, 'task_reap' ),
			'resume'         => array( $this, 'task_resume' ),
			'dirty'          => array( $this, 'task_dirty' ),
			'google_refresh' => array( $this, 'task_google_refresh' ),
			'scheduled'      => array( $this, 'task_scheduled' ),
			'prune'          => array( $this, 'task_prune' ),
			'host_profile'   => array( $this, 'task_host_profile' ),
		);
		$f     = apply_filters( 'dpwap_ai_daily_tasks', $tasks );
		return is_array( $f ) ? $f : $tasks;
	}

	/**
	 * Runs the tasks in order within the budget.
	 *
	 * @param float|null $budget Seconds.
	 * @return array[] {id, ran, ms, result}
	 */
	public function run( ?float $budget = null ): array {
		$budget = null === $budget ? self::BUDGET : max( 1.0, $budget );
		$t0     = $this->seconds();
		$out    = array();
		foreach ( $this->tasks() as $id => $task ) {
			$start = $this->seconds();
			if ( $start - $t0 >= $budget || ! is_callable( $task ) ) {
				$out[] = array(
					'id'     => (string) $id,
					'ran'    => false,
					'ms'     => 0,
					'result' => 'skipped',
				);
				continue;
			}
			try {
				$result = call_user_func( $task, $this );
			} catch ( \Throwable $e ) {
				$result = 'error';
				$this->s['logger']->warning(
					'Daily task stopped by an internal error.',
					array(
						'channel' => 'runner',
						'task'    => (string) $id,
						'error'   => get_class( $e ),
					)
				);
			}
			$out[] = array(
				'id'     => (string) $id,
				'ran'    => true,
				'ms'     => (int) round( ( $this->seconds() - $start ) * 1000 ),
				'result' => $result,
			);
		}
		Runner_State::update( array( 'last_daily_gmt' => gmdate( 'Y-m-d H:i:s', $this->now() ) ) );
		return $out;
	}

	/**
	 * (1) Reapers: expired job leases and stale named locks.
	 *
	 * @return array
	 */
	public function task_reap(): array {
		$jobs  = $this->s['jobs']->release_expired();
		$locks = 0;
		foreach ( Options::LOCK_NAMES as $name ) {
			$locks += $this->s['lock']->reap( $name ) ? 1 : 0;
		}
		return array(
			'jobs'  => $jobs,
			'locks' => $locks,
		);
	}

	/**
	 * (2) Resume: a paused run whose reason cleared (budget day/month, circuit), under the runner lock.
	 *
	 * @return string
	 */
	public function task_resume(): string {
		$run = $this->s['runs']->active();
		if ( null === $run || 'paused' !== $run['status'] ) {
			return 'none';
		}
		$h = $this->s['lock']->try_acquire( Runner::LOCK, 30 );
		if ( null === $h ) {
			return 'locked';
		}
		try {
			$fresh = $this->s['runs']->find( (int) $run['id'] );
			if ( null !== $fresh && 'paused' === $fresh['status'] && $this->s['runner']->maybe_resume( $fresh ) ) {
				$this->queue_tick( (int) $run['id'] );
				return 'resumed';
			}
			return 'paused';
		} finally {
			$this->s['lock']->release( $h );
		}
	}

	/**
	 * (3) Dirty sweep entry: the dpwap_ai_dirty_processor seam (none until WP-13; rows stay dirty).
	 *
	 * @return string
	 */
	public function task_dirty(): string {
		$p = apply_filters( 'dpwap_ai_dirty_processor', null );
		if ( ! is_callable( $p ) ) {
			return 'no_processor';
		}
		call_user_func( $p, 5.0 );
		return 'ran';
	}

	/**
	 * (4) Google data check: re-plan old missing weeks (D-094), then one refresh run per day.
	 *
	 * @return array
	 */
	public function task_google_refresh(): array {
		$replanned = $this->replan_missing();
		$created   = '';
		if ( null === $this->s['runs']->active() ) {
			$r       = $this->s['factory']->create( 'daily', 'refresh' );
			$created = is_array( $r ) ? 'run:' . (int) $r['id'] : $r->get_error_code();
		}
		return array(
			'replanned' => $replanned,
			'created'   => $created,
		);
	}

	/**
	 * D-094: a week marked `missing` for more than 7 days loses its mark so Fetch_Job plans it again.
	 * First sight is recorded in runner state `missing_seen` (key => unix time). Edits FETCH_STATE
	 * under the fetch job's own lock.
	 *
	 * @return int Weeks cleared.
	 */
	public function replan_missing(): int {
		$lock  = new Fetch_Lock( $this->now );
		$owner = $lock->acquire( self::FETCH_LOCK, 30 );
		if ( null === $owner ) {
			return 0;
		}
		try {
			$now   = $this->now();
			$state = get_option( Options::FETCH_STATE, array() );
			$state = is_array( $state ) ? $state : array();
			$weeks = isset( $state['weeks'] ) && is_array( $state['weeks'] ) ? $state['weeks'] : array();
			$seen  = Runner_State::get()['missing_seen'];
			$seen  = is_array( $seen ) ? $seen : array();
			$next  = array();
			$clear = 0;
			foreach ( $weeks as $key => $status ) {
				if ( 'missing' !== $status ) {
					continue;
				}
				$first = isset( $seen[ $key ] ) ? (int) $seen[ $key ] : $now;
				if ( $now - $first >= self::MISSING_COOLOFF ) {
					unset( $weeks[ $key ] );
					++$clear;
					continue;
				}
				$next[ $key ] = $first;
			}
			if ( $clear > 0 ) {
				$state['weeks'] = $weeks;
				update_option( Options::FETCH_STATE, $state, false );
				$this->s['logger']->info(
					'Missing analytics weeks queued for another fetch.',
					array(
						'channel' => 'runner',
						'weeks'   => $clear,
					)
				);
			}
			Runner_State::update( array( 'missing_seen' => $next ) );
			return $clear;
		} finally {
			$lock->release( self::FETCH_LOCK, $owner );
		}
	}

	/**
	 * (5) Scheduled analysis when due: no active run, a refresh within 7 days, not throttled.
	 *
	 * @return string
	 */
	public function task_scheduled(): string {
		$key = Dispatcher::scheduled_due( $this->now() );
		if ( null === $key ) {
			return 'not_due';
		}
		if ( null !== $this->s['runs']->active() ) {
			return 'run_active';
		}
		$state = Runner_State::get();
		if ( '' !== $state['deferred_until_gmt'] && $this->now() < Runner_State::ts( 'deferred_until_gmt' ) ) {
			return 'deferred';
		}
		$refresh = $this->s['runs']->latest_by_mode( 'refresh' );
		$at      = null === $refresh ? false : strtotime( (string) ( $refresh['finished_gmt'] ?? '' ) . ' UTC' );
		if ( null === $refresh || ! in_array( $refresh['status'], array( 'completed', 'completed_with_errors' ), true ) || false === $at || $this->now() - $at > self::REFRESH_MAX_AGE ) {
			return 'no_recent_refresh';
		}
		$r = $this->s['factory']->create( 'schedule', 'analysis', array( 'key' => $key ) );
		return is_array( $r ) ? 'run:' . (int) $r['id'] : $r->get_error_code();
	}

	/**
	 * (6) Prune under the prune lock: snapshots, logs, stale reservations, ledger rollup.
	 *
	 * @return array|string
	 */
	public function task_prune() {
		$h = $this->s['lock']->try_acquire( 'prune', 120 );
		if ( null === $h ) {
			return 'locked';
		}
		$out = array();
		try {
			$p = $this->lazy( 'pruner' );
			if ( null !== $p ) {
				$out['snapshots'] = $p->prune( 5.0 );
			}
			$lp = $this->lazy( 'log_pruner' );
			if ( null !== $lp ) {
				$out['log'] = $lp->prune();
			}
			$l = $this->lazy( 'ledger' );
			if ( null !== $l ) {
				$out['void_stale'] = $l->void_stale( $this->now() );
				$out['rollup']     = $l->rollup( $this->now() );
			}
		} finally {
			$this->s['lock']->release( $h );
		}
		return $out;
	}

	/**
	 * (10) Host profile re-measured weekly.
	 *
	 * @return string
	 */
	public function task_host_profile(): string {
		$p  = $this->s['host']->get();
		$at = '' === (string) ( $p['measured_gmt'] ?? '' ) ? false : strtotime( $p['measured_gmt'] . ' UTC' );
		if ( false !== $at && $this->now() - $at < self::HOST_EVERY ) {
			return 'fresh';
		}
		$this->s['host']->measure();
		return 'measured';
	}

	/**
	 * Schedules a continuation through the runner's queue seam.
	 *
	 * @param int $run_id Run id.
	 * @return void
	 */
	private function queue_tick( int $run_id ): void {
		$q = $this->lazy( 'queue' );
		if ( null !== $q ) {
			$run = $this->s['runs']->find( $run_id );
			$q->schedule_tick( $run_id, (int) ( $run['cursor_json']['slice_no'] ?? 0 ) + 1, 0 );
		}
	}

	/**
	 * Lazy service.
	 *
	 * @param string $id Id.
	 * @return object|null
	 */
	private function lazy( string $id ) {
		if ( ! isset( $this->s[ $id ] ) ) {
			return null;
		}
		$v = $this->s[ $id ];
		return $v instanceof \Closure ? call_user_func( $v ) : $v;
	}

	/**
	 * Now.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}

	/**
	 * Float seconds.
	 *
	 * @return float
	 */
	private function seconds(): float {
		return (float) call_user_func( $this->seconds );
	}
}
