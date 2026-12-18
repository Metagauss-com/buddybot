<?php
/**
 * Stage barrier, lazy fan-out and run completion (SRS 08 JOB-102..104; D-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Called by the runner while it holds the runner lock. A stage without a registered handler is
 * skipped (WP-12 registers only `collect`, so a refresh run ends after collect and other runs end
 * at once). Next-stage jobs come from the handler's next_items() in pages of 100 (stage_cursor);
 * runs.stage and cursor_json change by compare-and-set on the stage. After the last stage the run
 * becomes completed / completed_with_errors and dpwap_ai_run_completed fires.
 */
final class StageAdvancer {

	public const PAGE = 100;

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
	 * Handlers.
	 *
	 * @var Handler_Registry
	 */
	private Handler_Registry $handlers;

	/**
	 * Backoff (per-stage max attempts).
	 *
	 * @var Backoff
	 */
	private Backoff $backoff;

	/**
	 * Constructor.
	 *
	 * @param RunRepository    $runs     Runs.
	 * @param JobRepository    $jobs     Jobs.
	 * @param Handler_Registry $handlers Handlers.
	 * @param Backoff          $backoff  Backoff.
	 */
	public function __construct( RunRepository $runs, JobRepository $jobs, Handler_Registry $handlers, Backoff $backoff ) {
		$this->runs     = $runs;
		$this->jobs     = $jobs;
		$this->handlers = $handlers;
		$this->backoff  = $backoff;
	}

	/**
	 * Asks the stage's handler for its next page of work items (D-093) and enqueues them.
	 *
	 * @param array  $run    Run row.
	 * @param string $stage  Stage.
	 * @param string $cursor Page cursor ('' = first page).
	 * @return array{added:int,cursor:string}
	 */
	public function next_items( array $run, string $stage, string $cursor ): array {
		$h = $this->handlers->get( $stage );
		if ( null === $h ) {
			return array(
				'added'  => 0,
				'cursor' => '',
			);
		}
		$page  = $h->next_items( $run, $cursor, self::PAGE );
		$items = is_array( $page['items'] ?? null ) ? array_slice( $page['items'], 0, self::PAGE ) : array();
		$added = array() === $items ? 0 : $this->jobs->enqueue_many( (int) $run['id'], $stage, $items );
		if ( $added > 0 ) {
			$this->jobs->set_max_attempts( (int) $run['id'], $stage, $this->backoff->max_attempts( $stage ) );
		}
		return array(
			'added'  => $added,
			'cursor' => is_string( $page['cursor'] ?? null ) ? $page['cursor'] : '',
		);
	}

	/**
	 * Advances as far as the barrier allows. Returns the run's stage afterwards ('' once final).
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	public function advance( array $run ): string {
		$id = (int) $run['id'];
		for ( $guard = 0; $guard < 20; $guard++ ) {
			$run = $this->runs->find( $id );
			if ( null === $run || ! in_array( $run['status'], array( 'running', 'waiting' ), true ) ) {
				return '';
			}
			$stage  = (string) ( $run['stage'] ?? '' );
			$cursor = is_array( $run['cursor_json'] ?? null ) ? $run['cursor_json'] : array();
			if ( '' !== $stage ) {
				$more = (string) ( $cursor['stage_cursor'] ?? '' );
				if ( '' !== $more && $this->jobs->open_in_stage( $id, $stage ) < self::PAGE ) {
					$page                   = $this->next_items( $run, $stage, $more );
					$cursor['stage_cursor'] = $page['cursor'];
					$this->runs->set_cursor( $id, $cursor );
					return $stage;
				}
				if ( '' !== $more || $this->jobs->open_in_stage( $id, $stage ) > 0 ) {
					return $stage; // Barrier (JOB-102).
				}
			}
			$next = $this->next_stage( $stage );
			if ( '' === $next ) {
				$this->finalize( $run );
				return '';
			}
			$page                   = $this->next_items( $run, $next, '' );
			$cursor['stage']        = $next;
			$cursor['stage_cursor'] = $page['cursor'];
			if ( ! $this->runs->advance_stage( $id, $stage, $next, $cursor ) ) {
				return (string) ( $this->runs->find( $id )['stage'] ?? '' ); // Someone else moved it.
			}
			if ( $page['added'] > 0 || '' !== $page['cursor'] || $this->jobs->open_in_stage( $id, $next ) > 0 ) {
				return $next;
			}
		}
		return (string) ( $this->runs->find( $id )['stage'] ?? '' );
	}

	/**
	 * Next stage that has a handler.
	 *
	 * @param string $stage Current stage ('' = before the first).
	 * @return string '' when none.
	 */
	public function next_stage( string $stage ): string {
		$stages = $this->handlers->stages();
		if ( '' === $stage ) {
			return $stages[0] ?? '';
		}
		$pos = array_search( $stage, JobRepository::STAGES, true );
		foreach ( $stages as $s ) {
			if ( array_search( $s, JobRepository::STAGES, true ) > $pos ) {
				return $s;
			}
		}
		return '';
	}

	/**
	 * Final status, stats and the completed action (JOB-104).
	 *
	 * @param array $run Run row.
	 * @return void
	 */
	private function finalize( array $run ): void {
		$id     = (int) $run['id'];
		$counts = $this->jobs->counts_by_status( $id );
		$failed = (int) ( $counts['failed'] ?? 0 );
		$total  = array_sum( $counts );
		$done   = (int) ( $counts['succeeded'] ?? 0 ) + (int) ( $counts['skipped'] ?? 0 );
		$to     = $failed > 0 ? 'completed_with_errors' : 'completed';
		$stats  = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$stats  = array_merge(
			$stats,
			array(
				'counts'     => $counts,
				'tokens_in'  => (int) ( $run['tokens_in'] ?? 0 ),
				'tokens_out' => (int) ( $run['tokens_out'] ?? 0 ),
			)
		);
		$ok     = $this->runs->transition(
			$id,
			(string) $run['status'],
			$to,
			array(
				'stats_json'   => $stats,
				'jobs_total'   => $total,
				'jobs_done'    => $done,
				'jobs_failed'  => $failed,
				'finished_gmt' => Clock::now_gmt(),
				'pause_reason' => '',
			)
		);
		if ( $ok ) {
			do_action( 'dpwap_ai_run_status_changed', $id, $to, (string) $run['status'] );
			do_action( 'dpwap_ai_run_completed', $this->runs->find( $id ) );
		}
	}
}
