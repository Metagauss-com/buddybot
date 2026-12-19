<?php
/**
 * Read access to module settings keys stored in `bbai_settings` (SRS 03 section 4; WP-10 2.4).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Values with defaults and bounds; the SRS 08 filters of the same name may override.
 */
final class Settings {

	public const SNAPSHOT_TOP_N       = 'bbai_snapshot_top_n';
	public const MIN_IMPRESSIONS      = 'bbai_min_impressions';
	public const RETENTION_SNAPSHOTS  = 'bbai_retention_snapshots_days';
	public const SNAPSHOT_MAX_ROWS    = 'snapshot_max_rows';
	public const SIGNALS_ENABLED      = 'bbai_signals_enabled';
	public const RETENTION_MAX_DAYS   = 485;
	public const DEFAULT_TOP_N        = 25;
	public const DEFAULT_RETENTION    = 180;
	public const DEFAULT_HISTORY_DAYS = 90;
	public const DEFAULT_MAX_ROWS     = 400000;
	public const DEFAULT_MIN_IMPRESS  = 5;

	/**
	 * Raw value or default.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$all = get_option( Options::SETTINGS, array() );
		return is_array( $all ) && array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Top N queries per page per week (DAT-021), 1..1000, filter `bbai_snapshot_top_n`.
	 *
	 * @return int
	 */
	public static function top_n(): int {
		$v = (int) apply_filters( 'bbai_snapshot_top_n', (int) self::get( self::SNAPSHOT_TOP_N, self::DEFAULT_TOP_N ) );
		return max( 1, min( 1000, $v ) );
	}

	/**
	 * Minimum impressions per week (DAT-021), >= 0, filter `bbai_min_impressions`.
	 *
	 * @return int
	 */
	public static function min_impressions(): int {
		return max( 0, (int) apply_filters( 'bbai_min_impressions', (int) self::get( self::MIN_IMPRESSIONS, self::DEFAULT_MIN_IMPRESS ) ) );
	}

	/**
	 * Snapshot retention days (DAT-023): setting, then `bbai_retention['snapshots']`, then
	 * filter `bbai_retention_snapshots_days`; clamped to 1..485 in code.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		$v   = (int) self::get( self::RETENTION_SNAPSHOTS, self::DEFAULT_RETENTION );
		$all = apply_filters( 'bbai_retention', array( 'snapshots' => $v ) );
		if ( is_array( $all ) && isset( $all['snapshots'] ) && is_numeric( $all['snapshots'] ) ) {
			$v = (int) $all['snapshots'];
		}
		$v = (int) apply_filters( 'bbai_retention_snapshots_days', $v );
		return max( 1, min( self::RETENTION_MAX_DAYS, $v ) );
	}

	/**
	 * History retention days: a user setting on every plan, default 90, clamped to 7..730.
	 *
	 * @return int
	 */
	public static function history_retention_days(): int {
		$v = (int) self::get( Options::SET_HISTORY_RETENTION, self::DEFAULT_HISTORY_DAYS );
		return max( 7, min( 730, $v ) );
	}

	/**
	 * Hard snapshot row cap (DAT-024), >= 1000.
	 *
	 * @return int
	 */
	public static function max_rows(): int {
		return max( 1000, (int) self::get( self::SNAPSHOT_MAX_ROWS, self::DEFAULT_MAX_ROWS ) );
	}

	/**
	 * Enabled signal ids, or null for "all registered" (GOO-093).
	 *
	 * @return string[]|null
	 */
	public static function signals_enabled(): ?array {
		$v = self::get( self::SIGNALS_ENABLED, null );
		return is_array( $v ) ? array_values( array_map( 'strval', $v ) ) : null;
	}
}
