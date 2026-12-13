<?php
/**
 * Extra WordPress stubs for the module unit tests (dev only, not shipped).
 *
 * Every stub is guarded so the legacy tests/bootstrap.php definitions win.
 */

$GLOBALS['dpwap_test_options']       = array();
$GLOBALS['dpwap_test_transients']    = array();
$GLOBALS['dpwap_test_option_writes'] = array();
$GLOBALS['dpwap_test_actions']       = array();
$GLOBALS['dpwap_test_filter_returns'] = array();
$GLOBALS['dpwap_test_ctx']           = array();

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value = null ) {
		if ( array_key_exists( $hook, $GLOBALS['dpwap_test_filter_returns'] ) ) {
			return $GLOBALS['dpwap_test_filter_returns'][ $hook ];
		}
		return $value;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook ) {
		$GLOBALS['dpwap_test_actions'][] = func_get_args();
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['dpwap_test_options'] ) ? $GLOBALS['dpwap_test_options'][ $k ] : $d;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v ) {
		$GLOBALS['dpwap_test_options'][ $k ]  = $v;
		$GLOBALS['dpwap_test_option_writes'][] = array( $k, $v );
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) {
		unset( $GLOBALS['dpwap_test_options'][ $k ] );
		return true;
	}
}
if ( ! function_exists( 'wp_load_alloptions' ) ) {
	function wp_load_alloptions() {
		return $GLOBALS['dpwap_test_options'];
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) {
		return array_key_exists( $k, $GLOBALS['dpwap_test_transients'] ) ? $GLOBALS['dpwap_test_transients'][ $k ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $exp = 0 ) {
		$GLOBALS['dpwap_test_transients'][ $k ] = $v;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $k ) {
		unset( $GLOBALS['dpwap_test_transients'][ $k ] );
		return true;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return isset( $GLOBALS['dpwap_test_user_id'] ) ? (int) $GLOBALS['dpwap_test_user_id'] : 0;
	}
}
if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() {
		return ! empty( $GLOBALS['dpwap_test_ctx']['ajax'] );
	}
}
if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return ! empty( $GLOBALS['dpwap_test_ctx']['cron'] );
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $s = '' ) {
		if ( 'version' === $s ) {
			return isset( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '7.2';
		}
		return '';
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		if ( ! is_array( $args ) ) {
			return $url;
		}
		$sep = false === strpos( $url, '?' ) ? '?' : '&';
		return $url . $sep . http_build_query( $args );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}

// WP-01 additions (guarded; no effect on the core tests).
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
$GLOBALS['dpwap_test_get_plugins_calls'] = 0;
if ( ! function_exists( 'get_plugins' ) ) {
	function get_plugins( $folder = '' ) {
		++$GLOBALS['dpwap_test_get_plugins_calls'];
		return array();
	}
}
// Subprocess runners (tests/ai-advisor/scripts/) preset stub state before the plugin loads.
if ( getenv( 'DPWAP_TEST_PRESET' ) ) {
	$dpwap_preset = json_decode( (string) getenv( 'DPWAP_TEST_PRESET' ), true );
	if ( isset( $dpwap_preset['options'] ) ) {
		$GLOBALS['dpwap_test_options'] = $dpwap_preset['options'];
	}
	if ( isset( $dpwap_preset['filter_returns'] ) ) {
		$GLOBALS['dpwap_test_filter_returns'] = $dpwap_preset['filter_returns'];
	}
	if ( ! empty( $dpwap_preset['disable_constant'] ) && ! defined( 'DPWAP_AI_DISABLE' ) ) {
		define( 'DPWAP_AI_DISABLE', true );
	}
}

// WP-03 additions (guarded): in-memory object cache for Support\Cache.
$GLOBALS['dpwap_test_cache'] = array();
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		$found = isset( $GLOBALS['dpwap_test_cache'][ $group ] ) && array_key_exists( $key, $GLOBALS['dpwap_test_cache'][ $group ] );
		return $found ? $GLOBALS['dpwap_test_cache'][ $group ][ $key ] : false;
	}
}
if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
		$GLOBALS['dpwap_test_cache'][ $group ][ $key ] = $value;
		return true;
	}
}
