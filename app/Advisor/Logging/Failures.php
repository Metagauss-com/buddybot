<?php
/**
 * Failing-sink counter (LOG-021).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Increments transient dpwap_ai_log_failures at most once per request per sink; there is no PHP error-log fallback (A-05-5).
 */
final class Failures {

	/**
	 * Sinks already counted in this request.
	 *
	 * @var array<string,bool>
	 */
	private static array $counted = array();

	/**
	 * Records one failure for a sink.
	 *
	 * @param string $sink Sink id.
	 * @return void
	 */
	public static function record( string $sink ): void {
		if ( isset( self::$counted[ $sink ] ) ) {
			return;
		}
		self::$counted[ $sink ] = true;
		try {
			$n = (int) get_transient( Options::TRANSIENT_LOG_FAILURES );
			set_transient( Options::TRANSIENT_LOG_FAILURES, $n + 1, DAY_IN_SECONDS );
		} catch ( \Throwable $e ) {
			unset( $e ); // Never break the request.
		}
	}

	/**
	 * Failures counted today.
	 *
	 * @return int
	 */
	public static function count(): int {
		return (int) get_transient( Options::TRANSIENT_LOG_FAILURES );
	}

	/**
	 * Clears the per-request memory.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$counted = array();
	}
}
