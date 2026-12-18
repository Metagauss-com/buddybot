<?php
/**
 * The only module class that reads the optional Download Plugin surface (ARC-112, ARC-161).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only, optional bridge to Download Plugin. Every method detects the plugin at
 * call time and returns a neutral value when it is absent (BuddyBot runs standalone).
 */
final class CoreBridge {

	/**
	 * Whether Download Plugin core is loaded.
	 *
	 * @return bool
	 */
	public static function core_present(): bool {
		return defined( 'DPWAP_VERSION' );
	}

	/**
	 * Core version, or '' when core is absent.
	 *
	 * @return string
	 */
	public static function core_version(): string {
		return defined( 'DPWAP_VERSION' ) ? (string) DPWAP_VERSION : '';
	}

	/**
	 * Whether the paid Pro add-on is active.
	 *
	 * Only answered in wp-admin: outside admin the Download Plugin function loads
	 * wp-admin/includes/plugin.php, so entitlements must use the stored licence
	 * status instead (ARC-138, WP-11). False when Download Plugin is absent.
	 *
	 * @return bool
	 */
	public static function is_pro_active(): bool {
		return function_exists( 'dpwap_is_pro_active' ) && is_admin() ? (bool) dpwap_is_pro_active() : false;
	}

	/**
	 * Download Plugin free download counter (read-only); 0 when it is absent.
	 *
	 * @return int
	 */
	public static function free_download_count(): int {
		return self::core_present() ? (int) get_option( 'dpwap_free_download_count', 0 ) : 0;
	}
}
