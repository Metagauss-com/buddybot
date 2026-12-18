<?php
/**
 * Health check: daily cron.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Support\Clock;

/**
 * Daily event dpwap_ai_daily scheduled in the future and last run within 36 h. The last run time is recorded by
 * WP-12; until then the check is skip. WP-12 replaces it through dpwap_ai_health_checks.
 */
final class CronCheck implements Check {

	public const MAX_AGE = 129600;

	/**
	 * Returns the last daily run (unix, 0 = unknown).
	 *
	 * @var callable|null
	 */
	private $last_run;

	/**
	 * Constructor.
	 *
	 * @param callable|null $last_run Returns the last daily run time.
	 */
	public function __construct( ?callable $last_run = null ) {
		$this->last_run = $last_run;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'cron';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		$next = wp_next_scheduled( 'dpwap_ai_daily' );
		$last = null === $this->last_run ? 0 : (int) call_user_func( $this->last_run );
		$now  = Clock::now();
		$data = array(
			'next'            => false === $next ? 0 : (int) $next,
			'last'            => $last,
			'disable_wp_cron' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
		if ( 0 === $last ) {
			return new Result( 'cron', 'skip', '', $data );
		}
		if ( false === $next || $now - $last > self::MAX_AGE ) {
			return new Result( 'cron', 'warn', 'AI-SYS-004', $data );
		}
		return new Result( 'cron', 'ok', '', $data );
	}
}
