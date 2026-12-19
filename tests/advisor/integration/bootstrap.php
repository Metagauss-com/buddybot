<?php
/**
 * Integration (L2) bootstrap: real WordPress via the WP test library (dev only, not shipped).
 *
 * Needs WP_TESTS_DIR (a wordpress-tests-lib containing includes/functions.php) and a
 * disposable database named in the tests config. Never point it at a real site database.
 */

$bbai_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $bbai_tests_dir || ! is_readable( rtrim( $bbai_tests_dir, '/' ) . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WP_TESTS_DIR not set; integration suite skipped.\n" );
	exit( '1' === getenv( 'BBAI_ALLOW_SKIP_INTEGRATION' ) ? 0 : 1 );
}
$bbai_tests_dir = rtrim( $bbai_tests_dir, '/' );

$bbai_polyfills = getenv( 'BBAI_TEST_POLYFILLS' );
if ( ! $bbai_polyfills ) {
	$bbai_polyfills = getenv( 'BBAI_POLYFILLS' ); // Legacy name, still honoured.
}
if ( ! $bbai_polyfills ) {
	$bbai_polyfills = dirname( __DIR__, 6 ) . '/.tools/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}
if ( ! is_readable( $bbai_polyfills ) ) {
	fwrite( STDERR, "PHPUnit polyfills not found. Set BBAI_TEST_POLYFILLS to phpunitpolyfills-autoload.php.\n" );
	exit( 1 );
}
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( $bbai_polyfills ) );

require_once $bbai_tests_dir . '/includes/functions.php';

// WP-20a: the real Freemius SDK is never required in tests (no SDK options, no requests); tests inject a fake SDK.
define( 'BBAI_FREEMIUS_DISABLE', true );

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__, 3 ) . '/buddybot.php';
	}
);

require $bbai_tests_dir . '/includes/bootstrap.php';

require_once dirname( __DIR__ ) . '/NetworkGuard.php';
\BuddyBot\Advisor\Tests\NetworkGuard::install();

require_once __DIR__ . '/RealTablesTestCase.php';
