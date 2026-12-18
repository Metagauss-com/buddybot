<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\Clock;

/**
 * Base for tests that need real module tables (dev only).
 *
 * WP_UnitTestCase turns CREATE/DROP TABLE into TEMPORARY tables through its 'query' filter and
 * wraps each test in a transaction. DDL commits implicitly in MySQL, so these tests remove the
 * filters, never rely on rollback, and clean up module tables and dpwap_ai_* rows explicitly.
 */
abstract class RealTablesTestCase extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Clock::freeze( null );
		Migrator::override_for_tests( null );
		Schema::drop_all();
		self::purge_module_rows();
	}

	public function tear_down() {
		Clock::freeze( null );
		Migrator::override_for_tests( null );
		Schema::drop_all();
		self::purge_module_rows();
		parent::tear_down();
	}

	/**
	 * Removes every dpwap_ai_* option/transient, user meta, post meta and cron event.
	 */
	public static function purge_module_rows() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%dpwap\\_ai\\_%'" );
		$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'dpwap\\_ai\\_%'" );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_dpwap\\_ai\\_%'" );
		if ( is_multisite() ) {
			$wpdb->query( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%dpwap\\_ai\\_%'" );
		}
		wp_cache_flush();
		$crons = _get_cron_array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $ts => $hooks ) {
				foreach ( array_keys( (array) $hooks ) as $hook ) {
					if ( 0 === strpos( $hook, 'dpwap_ai_' ) ) {
						unset( $crons[ $ts ][ $hook ] );
					}
				}
				if ( empty( $crons[ $ts ] ) ) {
					unset( $crons[ $ts ] );
				}
			}
			_set_cron_array( $crons );
		}
	}

	/**
	 * Module tables present in the database for the current blog.
	 *
	 * @return string[]
	 */
	protected function existing_tables() {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'dpwap_ai_' ) . '%' ) );
	}

	/**
	 * Module option names present.
	 *
	 * @return string[]
	 */
	protected function module_options() {
		global $wpdb;
		return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%dpwap\\_ai\\_%'" );
	}

	/**
	 * Hooks of scheduled events starting with dpwap_ai_.
	 *
	 * @return string[]
	 */
	protected function module_cron_hooks() {
		$out = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( 0 === strpos( $hook, 'dpwap_ai_' ) ) {
					$out[] = $hook;
				}
			}
		}
		return $out;
	}
}
