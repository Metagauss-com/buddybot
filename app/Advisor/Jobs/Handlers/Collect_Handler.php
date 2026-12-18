<?php
/**
 * `collect` stage: drives the WP-10 Google fetch job one step per job (SRS 08 JOB-011 step 4).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs\Handlers;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each job (`fetch:<n>`) runs one Fetch_Job::step() within the slice budget: `running` spawns the
 * next job `fetch:<n+1>` (so a long backfill never exhausts one job's attempts), `waiting` /
 * `retry_later` retry at `wait_until`, `done` succeeds, `failed` or an error fails the job. A
 * `refresh` run gets one first item; other modes collect nothing.
 */
final class Collect_Handler implements StepHandler {

	public const EXPECTED  = 20; // JOB-111 local default.
	public const MAX_STEPS = 200;

	/**
	 * Fetch job factory: fn(): object with step( float ): array|WP_Error.
	 *
	 * @var callable
	 */
	private $fetch;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable      $fetch Fetch job factory.
	 * @param callable|null $now   Unix time.
	 */
	public function __construct( callable $fetch, ?callable $now = null ) {
		$this->fetch = $fetch;
		$this->now   = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return 'collect';
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return self::EXPECTED;
	}

	/**
	 * One fetch step.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		$budget = max( 1.0, min( (float) self::EXPECTED, $ctx->remaining_seconds() ) );
		$out    = call_user_func( $this->fetch )->step( $budget );
		if ( $out instanceof \WP_Error ) {
			if ( in_array( $out->get_error_code(), array( 'fetch_locked', 'dpwap_ai_fetch_locked' ), true ) ) {
				return Step_Result::retry( 60, 'fetch_locked' );
			}
			return Step_Result::error( $out );
		}
		$state = (string) ( $out['state'] ?? '' );
		$n     = (int) preg_replace( '/\D/', '', (string) ( $job['item_key'] ?? '' ) );
		if ( 'running' === $state ) {
			if ( $n >= self::MAX_STEPS ) {
				return Step_Result::failed( 'collect_too_long', 'Fetch did not finish within the step limit.' );
			}
			return Step_Result::spawn( 'collect', array( array( 'item_key' => 'fetch:' . ( $n + 1 ) ) ) );
		}
		if ( 'waiting' === $state || 'retry_later' === $state ) {
			$delay = max( 30, (int) ( $out['wait_until'] ?? 0 ) - (int) call_user_func( $this->now ) );
			return Step_Result::retry( $delay, 'fetch_' . $state );
		}
		if ( 'done' === $state ) {
			return Step_Result::succeeded(
				array(
					'done_units'    => count( (array) ( $out['done_units'] ?? array() ) ),
					'missing_units' => count( (array) ( $out['missing_units'] ?? array() ) ),
				)
			);
		}
		return Step_Result::failed( 'collect_failed', 'Fetch step failed.' );
	}

	/**
	 * Fetch steps cannot be split.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * One first item for a refresh run.
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		$items = 'refresh' === ( $run['mode'] ?? '' ) && '' === $cursor ? array( array( 'item_key' => 'fetch:1' ) ) : array();
		return array(
			'items'  => $items,
			'cursor' => '',
		);
	}

	/**
	 * Not batchable.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
