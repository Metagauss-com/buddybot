<?php
/**
 * AI Content Automator module uninstaller, called by core seam S1-U.
 *
 * PHP 5.6-SAFE FILE (ARC-120, ARC-151): no dependency on the rest of the module,
 * and it runs even when the module kill switch is on.
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes module data on plugin uninstall.
 */
final class Uninstaller {

	/**
	 * Number of run() calls in this request.
	 *
	 * @var int
	 */
	private static $runs = 0;

	/**
	 * Purges module data. Idempotent.
	 *
	 * @return void
	 */
	public static function run() {
		++self::$runs;

		if ( false === get_option( 'dpwap_ai_db_version', false ) && false === get_option( 'dpwap_ai_module_enabled', false ) ) {
			return;
		}

		// WP-03 implements the full routine (DAT-140..144, ARC-172..174).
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
}
