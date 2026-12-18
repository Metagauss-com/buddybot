<?php
/**
 * Lock rows in the options table with true compare-and-delete / compare-and-swap (SRS 08 JOB-130..133, A-12-2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The options API has no compare-and-set, and add_option() is an INSERT ... ON DUPLICATE KEY UPDATE
 * (two racing processes can both "win"). This repository uses INSERT IGNORE for the acquire and
 * exact-value DELETE/UPDATE for release, takeover and heartbeat. Rows are autoload 'no'. Object
 * cache entries are dropped after every write so the options API never serves a stale lock.
 * The only $wpdb->options user outside the Uninstaller.
 */
class LockRepository {

	/**
	 * Database (resolved on first use, so building a lock costs nothing).
	 *
	 * @var \wpdb|null
	 */
	private ?\wpdb $db;

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $db Database; defaults to the global one.
	 */
	public function __construct( ?\wpdb $db = null ) {
		$this->db = $db;
	}

	/**
	 * Database.
	 *
	 * @return \wpdb
	 */
	private function db(): \wpdb {
		if ( null === $this->db ) {
			$this->db = $GLOBALS['wpdb'];
		}
		return $this->db;
	}

	/**
	 * Inserts the row only when no row of that name exists.
	 *
	 * @param string $option_name Option name.
	 * @param string $json        Value.
	 * @return bool True when this call created the row.
	 */
	public function insert( string $option_name, string $json ): bool {
		$wpdb = $this->db();
		$n    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $option_name, $json, 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row needs an atomic insert-if-absent; add_option() upserts; caches cleared below
		$this->forget( $option_name );
		return 1 === (int) $n;
	}

	/**
	 * Reads the stored value from the database (object cache bypassed).
	 *
	 * @param string $option_name Option name.
	 * @return string|null Raw value, or null when absent.
	 */
	public function read_fresh( string $option_name ): ?string {
		$this->forget( $option_name );
		$wpdb = $this->db();
		$v    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock state must be read past any object cache
		return null === $v ? null : (string) $v;
	}

	/**
	 * Deletes the row only when it still holds the expected value.
	 *
	 * @param string $name     Option name.
	 * @param string $expected Exact stored value.
	 * @return bool True when exactly one row was deleted.
	 */
	public function compare_and_delete( string $name, string $expected ): bool {
		$wpdb = $this->db();
		$n    = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $expected ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete has no options API; caches cleared below
		$this->forget( $name );
		return 1 === (int) $n;
	}

	/**
	 * Replaces the value only when it still holds the expected value.
	 *
	 * @param string $name     Option name.
	 * @param string $expected Exact stored value.
	 * @param string $replacement New value.
	 * @return bool True when exactly one row changed.
	 */
	public function compare_and_swap( string $name, string $expected, string $replacement ): bool {
		$wpdb = $this->db();
		$n    = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $replacement, $name, $expected ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap has no options API; caches cleared below
		$this->forget( $name );
		return 1 === (int) $n;
	}

	/**
	 * Lock rows by prefix (CLI and diagnostics).
	 *
	 * @param string $prefix Name prefix.
	 * @param int    $limit  Max rows (1..200).
	 * @return array<int,array{name:string,value:string}>
	 */
	public function list_prefixed( string $prefix, int $limit = 50 ): array {
		$wpdb = $this->db();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT %d", $wpdb->esc_like( $prefix ) . '%', max( 1, min( 200, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostics listing by prefix; no options API lists names
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'name'  => (string) $r['option_name'],
				'value' => (string) $r['option_value'],
			);
		}
		return $out;
	}

	/**
	 * Drops cached copies (options group and the notoptions list).
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private function forget( string $name ): void {
		wp_cache_delete( $name, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
	}
}
