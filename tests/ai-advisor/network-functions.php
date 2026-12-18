<?php
/**
 * Stubbed HTTP functions that record and throw (unit process only).
 */

foreach ( array( 'wp_remote_request', 'wp_remote_get', 'wp_remote_post', 'wp_remote_head', 'wp_safe_remote_request', 'wp_safe_remote_get', 'wp_safe_remote_post' ) as $dpwap_fn ) {
	if ( ! function_exists( $dpwap_fn ) ) {
		eval( 'function ' . $dpwap_fn . '( $url, $args = array() ) { \BuddyBot\Advisor\Tests\NetworkGuard::record( (string) $url ); throw new \BuddyBot\Advisor\Tests\NetworkBlockedException( "Network call blocked in tests: " . $url ); }' ); // phpcs:ignore Squiz.PHP.Eval -- dev-only test stub generator.
	}
}
