<?php
/**
 * Runner state option (SRS 03 section 4 `dpwap_ai_runner_state`).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * { last_tick_gmt, last_daily_gmt, last_piggyback_gmt, last_trigger, ticks, last_slice_ms,
 *   deferred_until_gmt, deferred_reason, missing_seen } (autoload no). Timestamps and counters only.
 */
final class Runner_State {

	public const KEYS = array( 'last_tick_gmt', 'last_daily_gmt', 'last_piggyback_gmt', 'last_trigger', 'ticks', 'last_slice_ms', 'deferred_until_gmt', 'deferred_reason', 'missing_seen' );

	/**
	 * State with defaults.
	 *
	 * @return array
	 */
	public static function get(): array {
		$s = get_option( Options::RUNNER_STATE, array() );
		$s = is_array( $s ) ? $s : array();
		return array_intersect_key( $s, array_flip( self::KEYS ) ) + array(
			'last_tick_gmt'      => '',
			'last_daily_gmt'     => '',
			'last_piggyback_gmt' => '',
			'last_trigger'       => '',
			'ticks'              => 0,
			'last_slice_ms'      => 0,
			'deferred_until_gmt' => '',
			'deferred_reason'    => '',
			'missing_seen'       => array(),
		);
	}

	/**
	 * Merges keys and saves.
	 *
	 * @param array $set Keys.
	 * @return void
	 */
	public static function update( array $set ): void {
		$s = array_merge( self::get(), array_intersect_key( $set, array_flip( self::KEYS ) ) );
		update_option( Options::RUNNER_STATE, $s, false );
	}

	/**
	 * Unix time of a stored GMT key (0 = never).
	 *
	 * @param string $key Key.
	 * @return int
	 */
	public static function ts( string $key ): int {
		$v = (string) ( self::get()[ $key ] ?? '' );
		if ( '' === $v ) {
			return 0;
		}
		$t = strtotime( $v . ' UTC' );
		return false === $t ? 0 : (int) $t;
	}

	/**
	 * Last daily dispatcher run (unix, 0 = never); read by the cron health check.
	 *
	 * @return int
	 */
	public static function last_daily_ts(): int {
		return self::ts( 'last_daily_gmt' );
	}
}
