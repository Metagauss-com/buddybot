<?php
/**
 * The only module class that reads the core plugin surface (ARC-112, ARC-161).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only bridge to Download Plugin core. A standalone extraction stubs this class.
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
	 * On non-admin requests the core function dpwap_is_pro_active() is not defined,
	 * so this returns false there. Entitlements must use the stored licence status
	 * instead (ARC-138, WP-11).
	 *
	 * @return bool
	 */
	public static function is_pro_active(): bool {
		return function_exists( 'dpwap_is_pro_active' ) ? (bool) dpwap_is_pro_active() : false;
	}

	/**
	 * Core free download counter (read-only).
	 *
	 * @return int
	 */
	public static function free_download_count(): int {
		return (int) get_option( 'dpwap_free_download_count', 0 );
	}
}
