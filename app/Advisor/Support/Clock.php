<?php
/**
 * Clock with a test freeze (all module timestamps are UTC).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Current time in seconds and GMT strings.
 */
final class Clock {

	/**
	 * Frozen timestamp, or null when the real clock is used.
	 *
	 * @var int|null
	 */
	private static ?int $frozen = null;

	/**
	 * Current Unix timestamp.
	 *
	 * @return int
	 */
	public static function now(): int {
		return null === self::$frozen ? time() : self::$frozen;
	}

	/**
	 * Current GMT datetime, optionally shifted.
	 *
	 * @param int $offset Seconds to add (may be negative).
	 * @return string 'Y-m-d H:i:s'.
	 */
	public static function now_gmt( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', self::now() + $offset );
	}

	/**
	 * Current GMT date.
	 *
	 * @return string 'Y-m-d'.
	 */
	public static function today_gmt(): string {
		return gmdate( 'Y-m-d', self::now() );
	}

	/**
	 * Freezes the clock.
	 *
	 * @internal tests only.
	 * @param int|null $ts Timestamp, or null to unfreeze.
	 * @return void
	 */
	public static function freeze( ?int $ts ): void {
		self::$frozen = $ts;
	}
}
