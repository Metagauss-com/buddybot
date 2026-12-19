<?php
/**
 * Admin run control: pause, resume, cancel, retry failed, finish (SRS 08 5.2 Runs, JOB-105,
 * JOB-153; 03 section 8.2 run state machine; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\JobQueue;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every status change goes through RunRepository::transition() (compare-and-set) and fires
 * `bbai_run_status_changed( $id, $to, $from )`. No second state machine: the allowed sources
 * below are the 03 section 8.2 edges an admin may take. Never deletes suggestions.
 */
final class Run_Control {

	/**
	 * Allowed source statuses per action.
	 */
	public const FROM = array(
		'pause'        => array( 'queued', 'running', 'waiting' ),
		'resume'       => array( 'paused' ),
		'cancel'       => array( 'queued', 'running', 'paused', 'waiting' ),
		'retry_failed' => array( 'queued', 'running', 'paused', 'waiting' ),
		'finish'       => array( 'running', 'paused', 'waiting' ),
	);

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Queue.
	 *
	 * @var JobQueue
	 */
	private JobQueue $queue;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Resume check: fn( array $run ): ?\WP_Error (budget and circuit).
	 *
	 * @var callable
	 */
	private $resume_check;

	/**
	 * Expires a run's open suggestion rows on cancel without keep_ready: fn( int $run_id ): int.
	 *
	 * @var callable|null
	 */
	private $expire_rows;

	/**
	 * Early finish: turns the finished items of a run into suggestion rows: fn( array $run ): int (WP-21a, H-02).
	 *
	 * @var callable|null
	 */
	private $finalizer;

	/**
	 * Constructor.
	 *
	 * @param RunRepository $runs         Runs.
	 * @param JobRepository $jobs         Jobs.
	 * @param JobQueue      $queue        Queue.
	 * @param Logger        $logger       Logger.
	 * @param callable      $resume_check fn( array $run ): ?\WP_Error.
	 * @param callable|null $expire_rows  fn( int $run_id ): int.
	 * @param callable|null $finalizer    fn( array $run ): int, runs the pending finalize jobs.
	 */
	public function __construct( RunRepository $runs, JobRepository $jobs, JobQueue $queue, Logger $logger, callable $resume_check, ?callable $expire_rows = null, ?callable $finalizer = null ) {
		$this->runs         = $runs;
		$this->jobs         = $jobs;
		$this->queue        = $queue;
		$this->logger       = $logger;
		$this->resume_check = $resume_check;
		$this->expire_rows  = $expire_rows;
		$this->finalizer    = $finalizer;
	}

	/**
	 * Default resume check: no cap (run/day/month) already reached and no open provider circuit.
	 *
	 * @param \BuddyBot\Advisor\Providers\Budget_Guard    $budget  Budget guard.
	 * @param \BuddyBot\Advisor\Providers\Circuit_Breaker $circuit Circuits.
	 * @return callable fn( array $run ): ?\WP_Error
	 */
	public static function default_resume_check( $budget, $circuit ): callable {
		return static function ( array $run ) use ( $budget, $circuit ) {
			$caps  = \BuddyBot\Advisor\Providers\Budget_Guard::settings();
			$spent = $budget->spent( (int) $run['id'], 'usd_micros' );
			foreach ( \BuddyBot\Advisor\Providers\Budget_Guard::CAPS as $cap ) {
				if ( (int) ( $spent[ $cap ] ?? 0 ) >= (int) $caps[ $cap . '_cap_micros' ] ) {
					return Run_Errors::make(
						'budget_exceeded',
						array(
							'status' => 409,
							'scope'  => $cap,
						)
					);
				}
			}
			foreach ( array( 'anthropic', 'openai', 'gemini', 'compat', 'wp_client', 'google' ) as $pid ) {
				if ( $circuit->is_open( $pid ) ) {
					return Run_Errors::make( 'circuit_open', array( 'status' => 503 ) );
				}
			}
			return null;
		};
	}

	/**
	 * Pause (reason `admin`).
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error Run row.
	 */
	public function pause( int $id ) {
		$run = $this->load( $id, 'pause' );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$stats = array( 'paused_gmt' => Clock::now_gmt() );
		return $this->move(
			$run,
			'paused',
			array(
				'pause_reason' => 'admin',
				'stats_json'   => array_merge( self::stats( $run ), $stats ),
			)
		);
	}

	/**
	 * Resume after the budget and circuit re-check; schedules the next slice.
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error
	 */
	public function resume( int $id ) {
		$run = $this->load( $id, 'resume' );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$refused = call_user_func( $this->resume_check, $run );
		if ( $refused instanceof \WP_Error ) {
			return $refused;
		}
		$out = $this->move( $run, 'running', array( 'pause_reason' => '' ) );
		if ( ! is_wp_error( $out ) ) {
			$this->queue->schedule_tick( $id, self::slice( $out ) + 1, 0 );
		}
		return $out;
	}

	/**
	 * Cancel. keep_ready true keeps every suggestion row; false expires the run's open rows
	 * (proposed / needs_input) through the suggestion state machine. Rows are never deleted.
	 *
	 * @param int  $id         Run id.
	 * @param bool $keep_ready Keep ready suggestions.
	 * @return array|\WP_Error
	 */
	public function cancel( int $id, bool $keep_ready = true ) {
		$run = $this->load( $id, 'cancel' );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$out = $this->move(
			$run,
			'cancelled',
			array(
				'pause_reason' => '',
				'finished_gmt' => Clock::now_gmt(),
			)
		);
		if ( ! is_wp_error( $out ) ) {
			$this->queue->cancel_ticks( $id );
			if ( ! $keep_ready && null !== $this->expire_rows ) {
				call_user_func( $this->expire_rows, $id );
			}
		}
		return $out;
	}

	/**
	 * Retry failed jobs (JOB-105): failed jobs only go back to pending with attempts 0; a log row.
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error
	 */
	public function retry_failed( int $id ) {
		$run = $this->load( $id, 'retry_failed' );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$n = $this->jobs->reset_failed( $id );
		if ( $n < 1 ) {
			return Run_Errors::make( 'invalid_transition', array( 'status' => 409 ) );
		}
		$this->runs->set_progress( $id, (int) $run['jobs_total'], (int) $run['jobs_done'], max( 0, (int) $run['jobs_failed'] - $n ) );
		$this->logger->info(
			'Failed jobs were queued again.',
			array(
				'channel' => 'runner',
				'code'    => 'AI-RUN-005',
				'run_id'  => $id,
				'jobs'    => $n,
			)
		);
		if ( 'paused' !== $run['status'] ) {
			$this->queue->schedule_tick( $id, self::slice( $run ) + 1, 0 );
		}
		$row = $this->runs->find( $id );
		return null === $row ? Run_Errors::make( 'not_found', array( 'status' => 404 ) ) : $row;
	}

	/**
	 * "Finish with current results" (JOB-153): completed_with_errors, open jobs left unclaimed.
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error
	 */
	public function finish( int $id ) {
		$run = $this->load( $id, 'finish' );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$out = $this->move(
			$run,
			'completed_with_errors',
			array(
				'pause_reason' => '',
				'finished_gmt' => Clock::now_gmt(),
				'stats_json'   => array_merge( self::stats( $run ), array( 'note' => 'finished_by_admin' ) ),
			)
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$this->queue->cancel_ticks( $id );
		return $this->finalize_early( $out );
	}

	/**
	 * H-02: an early-finished run keeps what it already generated. The run has left `running`, so the
	 * runner claims nothing more; the finalize jobs still waiting turn into suggestion rows, then
	 * `bbai_run_completed` fires once. A second finish is refused by load() (status is final).
	 *
	 * @param array $run Run row after the move.
	 * @return array
	 */
	private function finalize_early( array $run ): array {
		$id = (int) $run['id'];
		if ( null !== $this->finalizer ) {
			call_user_func( $this->finalizer, $run );
		}
		$this->runs->merge_stats( $id, array( 'counts' => $this->jobs->counts_by_status( $id ) ) );
		$fresh = $this->runs->find( $id );
		$fresh = null === $fresh ? $run : $fresh;
		do_action( 'bbai_run_completed', $fresh );
		$after = $this->runs->find( $id );
		return null === $after ? $fresh : $after;
	}

	/**
	 * Loads a run and checks the action's source status.
	 *
	 * @param int    $id     Run id.
	 * @param string $action Key of FROM.
	 * @return array|\WP_Error
	 */
	private function load( int $id, string $action ) {
		$run = $this->runs->find( $id );
		if ( null === $run ) {
			return Run_Errors::make( 'not_found', array( 'status' => 404 ) );
		}
		if ( ! in_array( (string) $run['status'], self::FROM[ $action ], true ) ) {
			return Run_Errors::make( 'invalid_transition', array( 'status' => 409 ) );
		}
		return $run;
	}

	/**
	 * Compare-and-set move plus the status action.
	 *
	 * @param array  $run Run row.
	 * @param string $to  New status.
	 * @param array  $set Other columns.
	 * @return array|\WP_Error
	 */
	private function move( array $run, string $to, array $set ) {
		$id   = (int) $run['id'];
		$from = (string) $run['status'];
		if ( ! $this->runs->transition( $id, $from, $to, $set ) ) {
			return Run_Errors::make( 'invalid_transition', array( 'status' => 409 ) ); // Someone else moved it.
		}
		do_action( 'bbai_run_status_changed', $id, $to, $from );
		$this->logger->info(
			'An admin changed a run status.',
			array(
				'channel' => 'runner',
				'code'    => 'AI-RUN-005',
				'run_id'  => $id,
				'from'    => $from,
				'to'      => $to,
				'user_id' => get_current_user_id(),
			)
		);
		$row = $this->runs->find( $id );
		return null === $row ? Run_Errors::make( 'not_found', array( 'status' => 404 ) ) : $row;
	}

	/**
	 * Stats array of a row.
	 *
	 * @param array $run Run.
	 * @return array
	 */
	private static function stats( array $run ): array {
		return is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
	}

	/**
	 * Current slice number.
	 *
	 * @param array $run Run.
	 * @return int
	 */
	private static function slice( array $run ): int {
		return is_array( $run['cursor_json'] ?? null ) ? (int) ( $run['cursor_json']['slice_no'] ?? 0 ) : 0;
	}
}
