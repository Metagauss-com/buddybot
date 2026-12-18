<?php
/**
 * Stub page-cache plugin functions for CachePurgerTest (WP-16c, TST-156). Each call is counted in
 * $GLOBALS['bbai_test_purges'][ <purger id> ].
 */

if ( ! function_exists( 'rocket_clean_post' ) ) {
	function rocket_clean_post( $id ) {
		$GLOBALS['bbai_test_purges']['wp_rocket'][] = $id;
		return true;
	}
}
if ( ! function_exists( 'w3tc_flush_post' ) ) {
	function w3tc_flush_post( $id ) {
		$GLOBALS['bbai_test_purges']['w3_total_cache'][] = $id;
		return true;
	}
}
if ( ! function_exists( 'wpsc_delete_post_cache' ) ) {
	function wpsc_delete_post_cache( $id ) {
		$GLOBALS['bbai_test_purges']['wp_super_cache'][] = $id;
		return true;
	}
}
