<?php
/**
 * Stage handler contract (SRS 08 JOB-100; A-12-5; D-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One handler per stage, registered through Jobs\Handler_Registry (filter dpwap_ai_step_handlers).
 * Jobs are repository row arrays. A handler performs at most one provider call or one local step
 * per handle() and must be idempotent by natural key (JOB-101): a crash after a side effect re-runs.
 */
interface StepHandler {

	/**
	 * Stage this handler serves (one of JobRepository::STAGES).
	 *
	 * @return string
	 */
	public function stage(): string;

	/**
	 * Predicted seconds for one handle() of this job (JOB-111, JOB-121).
	 *
	 * @param array                               $job Job row.
	 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): int;

	/**
	 * Runs one job. A finished batch result for this job arrives as $ctx->batch_result() (D-093).
	 *
	 * @param array                               $job Job row.
	 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
	 * @return \BuddyBot\Advisor\Jobs\Step_Result
	 */
	public function handle( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): \BuddyBot\Advisor\Jobs\Step_Result;

	/**
	 * Smaller items that replace a job too long for any budget (06 PIP-008; [] = cannot split).
	 *
	 * @param array                               $job Job row.
	 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
	 * @return array[] Items for JobRepository::enqueue_many().
	 */
	public function split( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): array;

	/**
	 * Work items of this stage for a run, one page at a time (D-093; JOB-103 lazy fan-out).
	 * Called by StageAdvancer when the run enters (or keeps filling) this stage.
	 *
	 * @param array  $run    Run row.
	 * @param string $cursor '' on the first page, else the cursor this method returned.
	 * @param int    $limit  Page size (100).
	 * @return array{items:array[],cursor:string} cursor '' = no more pages.
	 */
	public function next_items( array $run, string $cursor, int $limit ): array;

	/**
	 * Provider request for this job when it runs as part of a batch (null = not batchable).
	 * The request's custom_id is set by Batch_Driver.
	 *
	 * @param array                               $job Job row.
	 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
	 * @return \BuddyBot\Advisor\Providers\Request|null
	 */
	public function batch_request( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): ?\BuddyBot\Advisor\Providers\Request;
}
