<?php
/**
 * Integration (L2) bootstrap: real WordPress via the WP test library (dev only, not shipped).
 *
 * Needs WP_TESTS_DIR (a wordpress-tests-lib containing includes/functions.php) and a
 * disposable database named in the tests config. Never point it at a real site database.
 */

$dpwap_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $dpwap_tests_dir || ! is_readable( rtrim( $dpwap_tests_dir, '/' ) . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WP_TESTS_DIR not set; integration suite skipped.\n" );
	exit( '1' === getenv( 'DPWAP_ALLOW_SKIP_INTEGRATION' ) ? 0 : 1 );
}
$dpwap_tests_dir = rtrim( $dpwap_tests_dir, '/' );

$dpwap_polyfills = getenv( 'DPWAP_TEST_POLYFILLS' );
if ( ! $dpwap_polyfills ) {
	$dpwap_polyfills = getenv( 'DPWAP_POLYFILLS' ); // Legacy name, still honoured.
}
if ( ! $dpwap_polyfills ) {
	$dpwap_polyfills = dirname( __DIR__, 6 ) . '/.tools/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}
if ( ! is_readable( $dpwap_polyfills ) ) {
	fwrite( STDERR, "PHPUnit polyfills not found. Set DPWAP_TEST_POLYFILLS to phpunitpolyfills-autoload.php.\n" );
	exit( 1 );
}
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( $dpwap_polyfills ) );

require_once $dpwap_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__, 3 ) . '/download-plugin.php';
	}
);

require $dpwap_tests_dir . '/includes/bootstrap.php';

require_once dirname( __DIR__ ) . '/NetworkGuard.php';
\DPWAP\AIAdvisor\Tests\NetworkGuard::install();

require_once __DIR__ . '/RealTablesTestCase.php';
