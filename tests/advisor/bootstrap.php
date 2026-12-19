<?php
/**
 * WP-less unit bootstrap for BuddyBot (dev only, not shipped).
 *
 * Loads the polyfills, stubs the WordPress functions the module touches, loads
 * buddybot.php (or the file named by BBAI_TEST_PLUGIN_FILE) like WordPress would,
 * then installs the network guard and the test autoloader.
 */

$bbai_polyfills = getenv( 'BBAI_TEST_POLYFILLS' );
if ( ! $bbai_polyfills ) {
	$bbai_polyfills = getenv( 'BBAI_POLYFILLS' ); // Legacy name, still honoured.
}
if ( ! $bbai_polyfills ) {
	// Default: the dev site's tools dir (wp-content/plugins/<slug>/tests/advisor -> site root).
	$bbai_polyfills = dirname( __DIR__, 5 ) . '/.tools/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}
if ( ! is_readable( $bbai_polyfills ) ) {
	fwrite( STDERR, "PHPUnit polyfills not found. Set BBAI_TEST_POLYFILLS to phpunitpolyfills-autoload.php.\n" );
	exit( 1 );
}
require_once $bbai_polyfills;

define( 'ABSPATH', sys_get_temp_dir() . '/bbai-abspath/' );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
// WP-20a: the real Freemius SDK is never required in tests; FreemiusBootstrapTest injects a fake SDK.
define( 'BBAI_FREEMIUS_DISABLE', true );

class BbaiDie extends Exception {
	public $response = 0;
}

$GLOBALS['bbai_caps']       = array();   // cap => bool for the current user.
$GLOBALS['bbai_denied_ids'] = array();   // 'edit_post:5' => true when denied per object.
$GLOBALS['bbai_test_hooks'] = array();

function is_admin() { return '0' !== getenv( 'BBAI_TEST_IS_ADMIN' ); }
function plugin_dir_url( $f ) { return 'http://example.test/'; }
function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() ); }
function add_action( $hook, $cb = null, $prio = 10, $args = 1 ) { $GLOBALS['bbai_test_hooks'][] = array( 'action', $hook, $cb, $prio ); return true; }
function add_filter( $hook, $cb = null, $prio = 10, $args = 1 ) { $GLOBALS['bbai_test_hooks'][] = array( 'filter', $hook, $cb, $prio ); return true; }
function register_activation_hook( $file = null, $cb = null ) { $GLOBALS['bbai_test_hooks'][] = array( 'activation', $file, $cb ); }
function register_deactivation_hook( $file = null, $cb = null ) { $GLOBALS['bbai_test_hooks'][] = array( 'deactivation', $file, $cb ); }
function register_uninstall_hook( $file = null, $cb = null ) { $GLOBALS['bbai_test_hooks'][] = array( 'uninstall', $file, $cb ); }
function plugin_basename( $f ) { return basename( $f ); }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function absint( $v ) { return abs( (int) $v ); }
function current_user_can( $cap, $id = null ) {
	if ( null !== $id && ! empty( $GLOBALS['bbai_denied_ids'][ $cap . ':' . $id ] ) ) {
		return false;
	}
	return ! empty( $GLOBALS['bbai_caps'][ $cap ] );
}
function wp_die( $msg = '', $title = '', $args = array() ) {
	$e           = new BbaiDie( (string) $msg );
	$e->response = isset( $args['response'] ) ? $args['response'] : 0;
	throw $e;
}
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }

require __DIR__ . '/stubs.php';

// Module classes (PSR-4 mapping for app/).
spl_autoload_register(
	function ( $class ) {
		$prefix = 'BuddyBot\\Advisor\\';
		if ( 0 !== strpos( $class, $prefix ) || 0 === strpos( $class, $prefix . 'Tests\\' ) ) {
			return;
		}
		$file = dirname( __DIR__, 2 ) . '/app/Advisor/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Load the plugin main file the way WordPress does.
require getenv( 'BBAI_TEST_PLUGIN_FILE' ) ? getenv( 'BBAI_TEST_PLUGIN_FILE' ) : dirname( __DIR__, 2 ) . '/buddybot.php';

require_once __DIR__ . '/NetworkGuard.php';

spl_autoload_register(
	function ( $class ) {
		$prefix = 'BuddyBot\\Advisor\\Tests\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

\BuddyBot\Advisor\Tests\NetworkGuard::install();
