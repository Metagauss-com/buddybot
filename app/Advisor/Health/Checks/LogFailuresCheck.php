<?php
/**
 * Health check: failing log sinks.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Logging\Failures;

/**
 * Warn AI-SYS-007 when transient dpwap_ai_log_failures is above zero (LOG-021).
 */
final class LogFailuresCheck implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'log_failures';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		$n = Failures::count();
		return $n > 0 ? new Result( 'log_failures', 'warn', 'AI-SYS-007', array( 'count' => $n ) ) : new Result( 'log_failures', 'ok' );
	}
}
