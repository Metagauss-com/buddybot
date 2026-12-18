<?php
/**
 * WP-less unit bootstrap for BuddyBot (dev only, not shipped).
 *
 * Loads the polyfills, stubs the WordPress functions the module touches, loads
 * buddybot.php (or the file named by DPWAP_TEST_PLUGIN_FILE) like WordPress would,
 * then installs the network guard and the test autoloader.
 */

$dpwap_polyfills = getenv( 'DPWAP_TEST_POLYFILLS' );
if ( ! $dpwap_polyfills ) {
	$dpwap_polyfills = getenv( 'DPWAP_POLYFILLS' ); // Legacy name, still honoured.
}
if ( ! $dpwap_polyfills ) {
	// Default: the dev site's tools dir (wp-content/plugins/<slug>/tests/ai-advisor -> site root).
	$dpwap_polyfills = dirname( __DIR__, 5 ) . '/.tools/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}
if ( ! is_readable( $dpwap_polyfills ) ) {
	fwrite( STDERR, "PHPUnit polyfills not found. Set DPWAP_TEST_POLYFILLS to phpunitpolyfills-autoload.php.\n" );
	exit( 1 );
}
require_once $dpwap_polyfills;

define( 'ABSPATH', sys_get_temp_dir() . '/dpwap-abspath/' );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

class DpwapDie extends Exception {
	public $response = 0;
}

$GLOBALS['dpwap_caps']       = array();   // cap => bool for the current user.
$GLOBALS['dpwap_denied_ids'] = array();   // 'edit_post:5' => true when denied per object.
$GLOBALS['dpwap_test_hooks'] = array();

function is_admin() { return '0' !== getenv( 'DPWAP_TEST_IS_ADMIN' ); }
function plugin_dir_url( $f ) { return 'http://example.test/'; }
function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() ); }
function add_action( $hook, $cb = null, $prio = 10, $args = 1 ) { $GLOBALS['dpwap_test_hooks'][] = array( 'action', $hook, $cb, $prio ); return true; }
function add_filter( $hook, $cb = null, $prio = 10, $args = 1 ) { $GLOBALS['dpwap_test_hooks'][] = array( 'filter', $hook, $cb, $prio ); return true; }
function register_activation_hook( $file = null, $cb = null ) { $GLOBALS['dpwap_test_hooks'][] = array( 'activation', $file, $cb ); }
function register_deactivation_hook( $file = null, $cb = null ) { $GLOBALS['dpwap_test_hooks'][] = array( 'deactivation', $file, $cb ); }
function register_uninstall_hook( $file = null, $cb = null ) { $GLOBALS['dpwap_test_hooks'][] = array( 'uninstall', $file, $cb ); }
function plugin_basename( $f ) { return basename( $f ); }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function absint( $v ) { return abs( (int) $v ); }
function current_user_can( $cap, $id = null ) {
	if ( null !== $id && ! empty( $GLOBALS['dpwap_denied_ids'][ $cap . ':' . $id ] ) ) {
		return false;
	}
	return ! empty( $GLOBALS['dpwap_caps'][ $cap ] );
}
function wp_die( $msg = '', $title = '', $args = array() ) {
	$e           = new DpwapDie( (string) $msg );
	$e->response = isset( $args['response'] ) ? $args['response'] : 0;
	throw $e;
}
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }

require __DIR__ . '/stubs.php';

// Module classes (PSR-4, same mapping the Download Plugin Composer autoloader used for app/).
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
require getenv( 'DPWAP_TEST_PLUGIN_FILE' ) ? getenv( 'DPWAP_TEST_PLUGIN_FILE' ) : dirname( __DIR__, 2 ) . '/buddybot.php';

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
