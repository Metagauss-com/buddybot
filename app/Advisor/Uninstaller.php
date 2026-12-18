<?php
/**
 * BuddyBot module uninstaller, called by uninstall.php and `wp dpwap-ai purge`.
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
	const SECRET_OPTIONS = array( 'dpwap_ai_provider_keys', 'dpwap_ai_google_sa', 'dpwap_ai_google_relay', 'dpwap_ai_consent' );
	const STATE_OPTIONS  = array( 'dpwap_ai_fetch_state', 'dpwap_ai_prune_cursor', 'dpwap_ai_plan_snapshot' ); // Plan snapshot is a cache: purged always (D-088).
	const CRON_HOOKS     = array( 'dpwap_ai_daily', 'dpwap_ai_tick', 'dpwap_ai_process_dirty', 'dpwap_ai_notify_digest' );
	const DELETE_DATA    = 'dpwap_ai_delete_data_on_uninstall';
	const INCOMPLETE     = 'dpwap_ai_uninstall_incomplete';
	const TIME_BOX       = 25;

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
		$start  = microtime( true );
		$offset = 0;
		$left   = array();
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
		foreach ( array( 'dpwap_ai_lock_', 'dpwap_ai_circuit_' ) as $prefix ) {
			foreach ( self::option_names( $wpdb->esc_like( $prefix ) . '%' ) as $name ) {
				if ( delete_option( $name ) ) {
					++$counts['options'];
				}
			}
		}

		// Always: transients (and site transients stored in options or sitemeta).
		foreach ( self::option_names( $wpdb->esc_like( '_transient_dpwap_ai_' ) . '%' ) as $name ) {
			if ( delete_transient( substr( $name, strlen( '_transient_' ) ) ) ) {
				++$counts['transients'];
			}
		}
		foreach ( self::option_names( $wpdb->esc_like( '_site_transient_dpwap_ai_' ) . '%' ) as $name ) {
			if ( delete_site_transient( substr( $name, strlen( '_site_transient_' ) ) ) ) {
				++$counts['transients'];
			}
		}
		foreach ( self::option_names( $wpdb->esc_like( '_transient_timeout_dpwap_ai_' ) . '%' ) as $name ) {
			delete_option( $name ); // Orphaned timeouts.
		}
		if ( is_multisite() ) {
			$keys = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_site_transient_dpwap_ai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, no WP API lists site transients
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

		// Always: uploads/dpwap-ai/ (also holds any file log sink).
		$counts['folder'] = self::purge_folder();

		if ( $delete_data ) {
			foreach ( self::TABLES as $name ) {
				$table = $wpdb->prefix . 'dpwap_ai_' . $name;
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dbDelta/DROP on module-owned table during install/uninstall; identifier from Uninstaller::TABLES, not request data
				++$counts['tables'];
			}
			foreach ( self::option_names( $wpdb->esc_like( 'dpwap_ai_' ) . '%' ) as $name ) {
				if ( self::DELETE_DATA !== $name && delete_option( $name ) ) {
					++$counts['options'];
				}
			}
			$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_dpwap_ai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, deletion itself uses delete_post_meta_by_key()
			foreach ( (array) $keys as $key ) {
				if ( delete_post_meta_by_key( $key ) ) {
					++$counts['postmeta'];
				}
			}
			if ( delete_option( self::DELETE_DATA ) ) {
				++$counts['options'];
			}
		}
		return $counts;
	}

	/**
	 * Whether this site has any module data (options, tables or user meta).
	 *
	 * @return bool
	 */
	public static function has_data() {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( 'dpwap_ai_' ) . '%';
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $like ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check by prefix, no WP API exists
			return true;
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'dpwap_ai_' ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check of module-owned tables
			return true;
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->usermeta} WHERE meta_key LIKE %s LIMIT 1", $wpdb->esc_like( 'dpwap_ai_' ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall check by prefix, no WP API exists
			return true;
		}
		return false !== wp_next_scheduled( 'dpwap_ai_daily' ) || false !== wp_next_scheduled( 'dpwap_ai_tick' );
	}

	/**
	 * `wp dpwap-ai purge --yes`: same code path as uninstall.
	 *
	 * Honours option dpwap_ai_delete_data_on_uninstall. To drop tables and settings too, first run
	 * `wp option update dpwap_ai_delete_data_on_uninstall 1`.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Confirm the purge.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dpwap-ai purge --yes
	 *     wp option update dpwap_ai_delete_data_on_uninstall 1 && wp dpwap-ai purge --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function cli_purge( $args, $assoc_args ) {
		if ( empty( $assoc_args['yes'] ) ) {
			\WP_CLI::error( __( 'This deletes AI Content Automator data. Run again with --yes to confirm.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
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
		\WP_CLI::success( sprintf( __( 'AI Content Automator data purged: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), implode( ' ', $parts ) ) );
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
	 * Deletes every dpwap_ai_* user meta key through the metadata API (keeps caches right).
	 *
	 * @return int Keys removed.
	 */
	private static function purge_user_meta() {
		global $wpdb;
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'dpwap_ai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep by prefix, deletion itself uses delete_metadata()
		$n    = 0;
		foreach ( (array) $keys as $key ) {
			if ( delete_metadata( 'user', 0, $key, '', true ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Unschedules every dpwap_ai_* cron event (any args).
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
				if ( 0 !== strpos( (string) $hook, 'dpwap_ai_' ) ) {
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
	 * Deletes uploads/dpwap-ai/ through WP_Filesystem; skipped silently when credentials are needed.
	 *
	 * @return int 1 when removed.
	 */
	private static function purge_folder() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return 0;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'dpwap-ai/';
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
