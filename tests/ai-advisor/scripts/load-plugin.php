<?php
/**
 * Subprocess runner for KillSwitchMatrixTest (dev only, not shipped).
 *
 * Loads the plugin through tests/ai-advisor/bootstrap.php (env DPWAP_TEST_PLUGIN_FILE,
 * DPWAP_TEST_PRESET) and prints one JSON line describing the registered hooks.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', 'stderr' );

require dirname( __DIR__ ) . '/bootstrap.php';

$hooks  = array();
$loader = false;
foreach ( $GLOBALS['dpwap_test_hooks'] as $h ) {
	$cb = isset( $h[2] ) ? $h[2] : null;
	if ( is_array( $cb ) ) {
		$cb = ( is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0] ) . '::' . $cb[1];
	}
	$hooks[] = $h[0] . ':' . ( is_string( $h[1] ) ? basename( $h[1] ) : '' ) . ':' . ( is_string( $cb ) ? $cb : '' );
	if ( 'plugins_loaded' === $h[1] && 'BuddyBot\Advisor\Loader::boot' === $cb ) {
		$loader = true;
	}
}

echo json_encode(
	array(
		'hooks'              => $hooks,
		'loader_registered'  => $loader,
		'main_file_loaded'   => defined( 'DPWAP_AI_PLUGIN_FILE' ),
	)
), "\n";
