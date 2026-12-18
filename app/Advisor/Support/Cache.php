<?php
/**
 * Object-cache helper for module tables (SRS 03 DAT-042/043).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-through cache in group dpwap_ai with a per-table "last changed" token.
 * Never relied on for correctness: locks, job claims and budget guards read the database.
 */
final class Cache {

	public const GROUP = 'dpwap_ai';

	/**
	 * Cache key for a table-scoped value; changes whenever the table is written.
	 *
	 * @param string $table Schema name (e.g. 'page_map').
	 * @param string $key   Key inside the table scope.
	 * @return string
	 */
	public static function key( string $table, string $key ): string {
		return $table . ':' . $key . ':' . self::last_changed( $table );
	}

	/**
	 * Reads a cached value.
	 *
	 * @param string    $table Schema name.
	 * @param string    $key   Key.
	 * @param bool|null $found Set to whether the key was found.
	 * @return mixed
	 */
	public static function get( string $table, string $key, &$found = null ) {
		$found = false;
		return wp_cache_get( self::key( $table, $key ), self::GROUP, false, $found );
	}

	/**
	 * Stores a value.
	 *
	 * @param string $table Schema name.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   Seconds.
	 * @return void
	 */
	public static function set( string $table, string $key, $value, int $ttl ): void {
		wp_cache_set( self::key( $table, $key ), $value, self::GROUP, $ttl );
	}

	/**
	 * Invalidates every cached value of a table. Called by every repository write.
	 *
	 * @param string $table Schema name.
	 * @return void
	 */
	public static function bump( string $table ): void {
		wp_cache_set( 'last_changed_' . $table, microtime(), self::GROUP );
	}

	/**
	 * The table's last-changed token (created on first use).
	 *
	 * @param string $table Schema name.
	 * @return string
	 */
	public static function last_changed( string $table ): string {
		$token = wp_cache_get( 'last_changed_' . $table, self::GROUP );
		if ( false === $token || ! is_string( $token ) ) {
			$token = microtime();
			wp_cache_set( 'last_changed_' . $table, $token, self::GROUP );
		}
		return $token;
	}
}
