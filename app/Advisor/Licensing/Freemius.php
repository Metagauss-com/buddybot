<?php
/**
 * BuddyBot's Freemius accessor (SRS 11 LIC-033; WP-20a). Loaded by Licensing\FreemiusSdk::init().
 *
 * @package BuddyBot\Advisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'bbai_fs' ) ) {
	/**
	 * The Freemius SDK instance (global `$bbai_fs`), or null when the SDK is not loaded.
	 *
	 * @return object|null
	 */
	function bbai_fs() {
		global $bbai_fs;
		if ( ! is_object( $bbai_fs ) && class_exists( '\BuddyBot\Advisor\Licensing\FreemiusSdk' ) ) {
			\BuddyBot\Advisor\Licensing\FreemiusSdk::init();
		}
		return is_object( $bbai_fs ) ? $bbai_fs : null;
	}
}
