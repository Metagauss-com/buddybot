<?php
/**
 * Subprocess runner for KillSwitchMatrixTest (dev only, not shipped).
 *
 * Loads the plugin through tests/bootstrap.php (env DPWAP_TEST_PLUGIN_FILE, DPWAP_TEST_SOURCE,
 * DPWAP_TEST_PRESET) and prints one JSON line describing the registered hooks.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', 'stderr' );

require dirname( __DIR__, 2 ) . '/bootstrap.php';

$hooks  = array();
$loader = false;
$main   = false;
foreach ( $GLOBALS['dpwap_test_hooks'] as $h ) {
	$cb = isset( $h[2] ) ? $h[2] : null;
	if ( is_array( $cb ) ) {
		$cb = ( is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0] ) . '::' . $cb[1];
	}
	$hooks[] = $h[0] . ':' . ( is_string( $h[1] ) ? basename( $h[1] ) : '' ) . ':' . ( is_string( $cb ) ? $cb : '' );
	if ( 'plugins_loaded' === $h[1] && 'DPWAP\AIAdvisor\Loader::boot' === $cb ) {
		$loader = true;
	}
	if ( 'plugins_loaded' === $h[1] && 'dpwap_plugin_loaded' === $cb ) {
		$main = true;
	}
}

echo json_encode(
	array(
		'hooks'              => $hooks,
		'loader_registered'  => $loader,
		'main_hooks_present' => $main,
	)
), "\n";
