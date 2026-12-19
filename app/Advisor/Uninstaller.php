<?php
/**
 * BuddyBot module uninstaller, called by uninstall.php and `wp bbai purge`.
 *
 * PHP 5.6-SAFE FILE (ARC-120, ARC-151): no dependency on the rest of the module,
 * and it runs even when the module kill switch is on (ARC-143). No HTTP calls (D-067(3)).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes module data on plugin uninstall (SRS 03 DAT-140..144, SRS 02 ARC-172..175).
 */
final class Uninstaller {

	const TABLES         = array( 'page_map', 'snapshots', 'digests', 'suggestions', 'discards', 'runs', 'jobs', 'ledger', 'notices', 'log' );
	const SECRET_OPTIONS = array( 'bbai_provider_keys', 'bbai_google_sa', 'bbai_google_relay', 'bbai_webhook_url', 'bbai_consent' );
	const STATE_OPTIONS  = array( 'bbai_fetch_state', 'bbai_prune_cursor', 'bbai_plan_snapshot' ); // Plan snapshot is a cache: purged always (D-088).
	const CRON_HOOKS     = array( 'bbai_daily', 'bbai_tick', 'bbai_process_dirty', 'bbai_notify_digest', 'bbai_digest' );
	const DELETE_DATA    = 'bbai_delete_data_on_uninstall';
	// Freemius SDK state (WP-20d). The SDK keeps one set of options per site shared by every Freemius product on it, and its own
	// uninstall hook never runs (WordPress runs uninstall.php instead) and would only call the API. Purged only with delete-data on
	// AND when BuddyBot is the only Freemius product on the site (or network).
	const FS_SLUG    = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
	const FS_PRODUCT = '48886';
	const FS_OPTIONS = array( 'fs_accounts', 'fs_active_plugins', 'fs_api_cache', 'fs_debug_mode', 'fs_gdpr' );
	const INCOMPLETE = 'bbai_uninstall_incomplete';
	const TIME_BOX   = 25;

	/**
	 * Number of run() calls in this request.
	 *
	 * @var int
	 */
	private static $runs = 0;

	/**
	 * Counts of the last run().
	 *
	 * @var array
	 */
	private static $report = array();

	/**
	 * Purges module data on this site or every site of the network. Idempotent; never throws.
	 *
	 * @return void
	 */
	public static function run() {
		++self::$runs;
		self::$report = array(
			'sites'      => 0,
			'incomplete' => array(),
		);
		try {
			if ( ! is_multisite() ) {
				if ( self::has_data() ) {
					self::add_counts( self::purge_site() );
					self::$report['sites'] = 1;
				}
				return;
			}
			self::run_network();
		} catch ( \Exception $e ) {
			self::$report['error'] = get_class( $e );
		} catch ( \Error $e ) {
			self::$report['error'] = get_class( $e );
		}
	}

	/**
	 * Multisite: every site, time-boxed; user meta once (it is network-wide).
	 *
	 * @return void
	 */
	private static function run_network() {
		$start      = microtime( true );
		$offset     = 0;
		$left       = array();
		$all_delete = true;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				if ( microtime( true ) - $start > self::TIME_BOX ) {
					$left[] = (int) $id;
					continue;
				}
				switch_to_blog( $id );
				try {
					if ( self::has_data() ) {
						$all_delete = $all_delete && '1' === (string) get_option( self::DELETE_DATA, '0' );
						self::add_counts( self::purge_site( null, false ) );
						++self::$report['sites'];
					}
				} catch ( \Exception $e ) {
					self::$report['error'] = get_class( $e );
				}
				restore_current_blog();
			}
			$offset += 100;
			$page    = count( $ids );
		} while ( 100 === $page );

		self::add_counts( array( 'usermeta' => self::purge_user_meta() ) );
		if ( array() === $left && $all_delete && self::fs_is_sole_product( get_site_option( 'fs_accounts' ), get_site_option( 'fs_active_plugins' ) ) ) {
			foreach ( self::FS_OPTIONS as $name ) {
				if ( delete_site_option( $name ) ) {
					self::add_counts( array( 'options' => 1 ) );
				}
			}
		}
		if ( array() === $left ) {
			delete_site_option( self::INCOMPLETE );
		} else {
			update_site_option( self::INCOMPLETE, $left );
		}
		self::$report['incomplete'] = $left;
	}

	/**
	 * Purges one site.
	 *
	 * @param bool|null $delete_data True to also drop tables/settings; null reads the option.
	 * @param bool      $user_meta   Also delete module user meta (single site).
	 * @return array Counts.
	 */
	public static function purge_site( $delete_data = null, $user_meta = true ) {
		global $wpdb;
		if ( null === $delete_data ) {
			$delete_data = '1' === (string) get_option( self::DELETE_DATA, '0' );
		}
		$counts = array(
			'options'    => 0,
			'transients' => 0,
			'usermeta'   => 0,
			'cron'       => 0,
			'folder'     => 0,
			'tables'     => 0,
			'postmeta'   => 0,
		);

		// Always: secrets and consent, resumable job state (WP-10), locks and circuits.
		foreach ( array_merge( self::SECRET_OPTIONS, self::STATE_OPTIONS ) as $name ) {
			if ( delete_option( $name ) ) {
				++$counts['options'];
			}
		}
		foreach ( array( 'bbai_lock_', 'bbai_circuit_' ) as $prefix ) {
			foreach ( self::option_names( $wpdb->esc_like( $prefix ) . '%' ) as $name ) {
				if ( delete_option( $name ) ) {
					++$counts['options'];
				}
			}
		}

		// Always: transients (and site transients stored in options or sitemeta).
		foreach ( self::option_names( $wpdb->esc_like( '_transient_bbai_' ) . '%' ) as $name ) {
			if ( delete_transient( substr( $name, strlen( '_transient_' ) ) ) ) {
				++$counts['transients'];
			}
		}
		foreach ( self::option_names( $wpdb->esc_like( '_site_transient_bbai_' ) . '%' ) as $name ) {
			if ( delete_site_transient( substr( $name, strlen( '_site_transient_' ) ) ) ) {
				++$counts['transients'];
			}
		}
		foreach ( self::option_names( $wpdb->esc_like( '_transient_timeout_bbai_' ) . '%' ) as $name ) {
			delete_option( $name ); // Orphaned timeouts.
		}
		if ( is_multisite() ) {
			$keys = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_site_transient_bbai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, no WP API lists site transients
			foreach ( (array) $keys as $key ) {
				if ( delete_site_transient( substr( $key, strlen( '_site_transient_' ) ) ) ) {
					++$counts['transients'];
				}
			}
		}

		// Always: user meta (network-wide; the network loop does it once).
		if ( $user_meta ) {
			$counts['usermeta'] = self::purge_user_meta();
		}

		// Always: cron events.
		$counts['cron'] = self::purge_cron();

		// Always: uploads/bbai/ (also holds any file log sink).
		$counts['folder'] = self::purge_folder();

		if ( $delete_data ) {
			foreach ( self::TABLES as $name ) {
				$table = $wpdb->prefix . 'bbai_' . $name;
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dbDelta/DROP on module-owned table during install/uninstall; identifier from Uninstaller::TABLES, not request data
				++$counts['tables'];
			}
			foreach ( self::option_names( $wpdb->esc_like( 'bbai_' ) . '%' ) as $name ) {
				if ( self::DELETE_DATA !== $name && delete_option( $name ) ) {
					++$counts['options'];
				}
			}
			$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_bbai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, deletion itself uses delete_post_meta_by_key()
			foreach ( (array) $keys as $key ) {
				if ( delete_post_meta_by_key( $key ) ) {
					++$counts['postmeta'];
				}
			}
			if ( delete_option( self::DELETE_DATA ) ) {
				++$counts['options'];
			}
			$counts['options'] += self::purge_freemius();
		}
		return $counts;
	}

	/**
	 * Removes the Freemius SDK options, cron events and transients of this site, only when BuddyBot is the only
	 * Freemius product here. Never makes a call to the SDK or the network.
	 *
	 * @return int Options removed.
	 */
	private static function purge_freemius() {
		global $wpdb;
		if ( ! self::fs_is_sole_product( get_option( 'fs_accounts' ), get_option( 'fs_active_plugins' ) ) ) {
			return 0;
		}
		$n = 0;
		foreach ( self::FS_OPTIONS as $name ) {
			if ( delete_option( $name ) ) {
				++$n;
			}
		}
		foreach ( array( '_transient_fs_', '_transient_timeout_fs_', '_transient__fs_', '_transient_timeout__fs_' ) as $prefix ) {
			foreach ( self::option_names( $wpdb->esc_like( $prefix ) . '%' ) as $name ) {
				delete_option( $name );
			}
		}
		$crons = _get_cron_array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $ts => $hooks ) {
				foreach ( (array) $hooks as $hook => $events ) {
					$flat = str_replace( '-', '_', (string) $hook );
					if ( 0 !== strpos( $flat, 'fs_' ) || ( 'fs_debug_turn_off_logging_hook' !== $flat && false === strpos( $flat, str_replace( '-', '_', self::FS_SLUG ) ) && false === strpos( $flat, self::FS_PRODUCT ) ) ) {
						continue;
					}
					foreach ( (array) $events as $event ) {
						wp_unschedule_event( $ts, $hook, isset( $event['args'] ) ? $event['args'] : array() );
					}
				}
			}
		}
		return $n;
	}

	/**
	 * True when the Freemius state names no product other than BuddyBot (or holds no product at all).
	 *
	 * @param mixed $accounts Value of fs_accounts.
	 * @param mixed $active   Value of fs_active_plugins.
	 * @return bool
	 */
	private static function fs_is_sole_product( $accounts, $active ) {
		$accounts = is_object( $accounts ) ? get_object_vars( $accounts ) : $accounts;
		if ( is_array( $accounts ) ) {
			foreach ( array( 'plugins', 'plugin_data', 'themes', 'theme_data', 'addons', 'file_slug_map', 'id_slug_type_path_map' ) as $key ) {
				if ( empty( $accounts[ $key ] ) ) {
					continue;
				}
				$map = is_object( $accounts[ $key ] ) ? get_object_vars( $accounts[ $key ] ) : (array) $accounts[ $key ];
				foreach ( array_keys( $map ) as $k ) {
					if ( self::FS_SLUG !== (string) $k && self::FS_PRODUCT !== (string) $k && self::FS_SLUG . '/buddybot.php' !== (string) $k ) {
						return false;
					}
				}
			}
		}
		$list = is_object( $active ) && isset( $active->plugins ) ? $active->plugins : array();
		foreach ( (array) $list as $entry ) {
			$path = is_object( $entry ) && isset( $entry->plugin_path ) ? (string) $entry->plugin_path : ( is_array( $entry ) && isset( $entry['plugin_path'] ) ? (string) $entry['plugin_path'] : '' );
			if ( '' !== $path && self::FS_SLUG . '/buddybot.php' !== $path ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether this site has any module data (options, tables or user meta).
	 *
	 * @return bool
	 */
	public static function has_data() {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( 'bbai_' ) . '%';
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $like ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check by prefix, no WP API exists
			return true;
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bbai_' ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check of module-owned tables
			return true;
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->usermeta} WHERE meta_key LIKE %s LIMIT 1", $wpdb->esc_like( 'bbai_' ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check by prefix, no WP API exists
			return true;
		}
		return false !== wp_next_scheduled( 'bbai_daily' ) || false !== wp_next_scheduled( 'bbai_tick' );
	}

	/**
	 * `wp bbai purge --yes`: same code path as uninstall.
	 *
	 * Honours option bbai_delete_data_on_uninstall. To drop tables and settings too, first run
	 * `wp option update bbai_delete_data_on_uninstall 1`.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Confirm the purge.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bbai purge --yes
	 *     wp option update bbai_delete_data_on_uninstall 1 && wp bbai purge --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function cli_purge( $args, $assoc_args ) {
		if ( empty( $assoc_args['yes'] ) ) {
			\WP_CLI::error( __( 'This deletes BuddyBot data. Run again with --yes to confirm.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		self::run();
		$r     = self::$report;
		$parts = array();
		foreach ( array( 'sites', 'options', 'transients', 'usermeta', 'cron', 'folder', 'tables', 'postmeta' ) as $k ) {
			$parts[] = $k . '=' . ( isset( $r[ $k ] ) ? (int) $r[ $k ] : 0 );
		}
		if ( ! empty( $r['incomplete'] ) ) {
			$parts[] = 'incomplete_sites=' . implode( ',', $r['incomplete'] );
		}
		/* translators: %s: counts of removed items, e.g. "options=3 tables=10". */
		\WP_CLI::success( sprintf( __( 'BuddyBot data purged: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), implode( ' ', $parts ) ) );
	}

	/**
	 * Counts of the last run().
	 *
	 * @return array
	 */
	public static function last_report() {
		return self::$report;
	}

	/**
	 * Number of run() calls.
	 *
	 * @internal tests only.
	 * @return int
	 */
	public static function run_count() {
		return self::$runs;
	}

	/**
	 * Adds counts to the report.
	 *
	 * @param array $counts Counts.
	 * @return void
	 */
	private static function add_counts( $counts ) {
		foreach ( $counts as $k => $v ) {
			self::$report[ $k ] = ( isset( self::$report[ $k ] ) ? self::$report[ $k ] : 0 ) + (int) $v;
		}
	}

	/**
	 * Option names matching a LIKE pattern (already esc_like'd).
	 *
	 * @param string $like Pattern.
	 * @return string[]
	 */
	private static function option_names( $like ) {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, deletion itself uses delete_option()
		return array_map( 'strval', (array) $names );
	}

	/**
	 * Deletes every bbai_* user meta key through the metadata API (keeps caches right).
	 *
	 * @return int Keys removed.
	 */
	private static function purge_user_meta() {
		global $wpdb;
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'bbai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, deletion itself uses delete_metadata()
		$n    = 0;
		foreach ( (array) $keys as $key ) {
			if ( delete_metadata( 'user', 0, $key, '', true ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Unschedules every bbai_* cron event (any args).
	 *
	 * @return int Events removed.
	 */
	private static function purge_cron() {
		$n = 0;
		foreach ( self::CRON_HOOKS as $hook ) {
			$r  = wp_clear_scheduled_hook( $hook );
			$n += is_int( $r ) ? $r : 0;
		}
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			return $n;
		}
		foreach ( $crons as $ts => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( 0 !== strpos( (string) $hook, 'bbai_' ) ) {
					continue;
				}
				foreach ( (array) $events as $event ) {
					if ( wp_unschedule_event( $ts, $hook, isset( $event['args'] ) ? $event['args'] : array() ) ) {
						++$n;
					}
				}
			}
		}
		return $n;
	}

	/**
	 * Deletes uploads/bbai/ through WP_Filesystem; skipped silently when credentials are needed.
	 *
	 * @return int 1 when removed.
	 */
	private static function purge_folder() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return 0;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'bbai/';
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! WP_Filesystem() ) {
			return 0;
		}
		global $wp_filesystem;
		return $wp_filesystem->delete( $dir, true ) ? 1 : 0;
	}
}
