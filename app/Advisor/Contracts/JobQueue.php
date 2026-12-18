<?php
/**
 * JobQueue contract.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background scheduling of runner slices, dirty processing and the daily dispatcher (SRS 08
 * JOB-010, JOB-040, JOB-160/161). Implemented by Jobs\CronQueue (WP-Cron); never spawns cron or
 * makes a loopback request.
 */
interface JobQueue {

	/**
	 * Schedules the next slice of a run; at most one pending per run.
	 *
	 * @param int $run_id   Run id.
	 * @param int $slice_no Monotonic slice number (event args [ run_id, slice_no ]).
	 * @param int $delay    Seconds from now.
	 * @return bool True when an event is pending afterwards.
	 */
	public function schedule_tick( int $run_id, int $slice_no, int $delay = 60 ): bool;

	/**
	 * Whether a slice is pending for a run.
	 *
	 * @param int $run_id Run id.
	 * @return bool
	 */
	public function has_pending_tick( int $run_id ): bool;

	/**
	 * Unschedules slices.
	 *
	 * @param int $run_id Run id; 0 = all runs.
	 * @return int Events removed.
	 */
	public function cancel_ticks( int $run_id = 0 ): int;

	/**
	 * Schedules the dirty processor only if none is pending.
	 *
	 * @param int $delay Seconds from now.
	 * @return bool True when an event is pending afterwards.
	 */
	public function schedule_dirty( int $delay ): bool;

	/**
	 * Ensures exactly one recurring daily event.
	 *
	 * @return bool
	 */
	public function ensure_daily(): bool;

	/**
	 * Removes every module event.
	 *
	 * @return int Events removed.
	 */
	public function clear_all(): int;
}
