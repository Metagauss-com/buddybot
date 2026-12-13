<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

use DPWAP\AIAdvisor\Http\ConsentGate;
use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Support\Privacy;
use DPWAP\AIAdvisor\Tests\NetworkGuard;

/**
 * @covers-req TST-052
 * @covers-req AIP-081
 */
class NoNetworkOnActivationTest extends RealTablesTestCase {

	public function test_no_outbound_calls() {
		NetworkGuard::reset();
		set_current_screen( 'dashboard' ); // Admin request.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$plugin = plugin_basename( dirname( __DIR__, 3 ) . '/download-plugin.php' );
		do_action( 'activate_' . $plugin, false );
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
		foreach ( array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' ) as $core_cb ) {
			remove_action( 'upgrader_process_complete', $core_cb, 10 );
		}
		do_action( 'upgrader_process_complete', null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( $plugin ) ) );
		// admin_init: run every callback the plugin (module and core plugin) registered; WordPress core's own
		// admin_init callbacks (update checks, headers) are not ours and would fail or call out under PHPUnit.
		global $wp_filter;
		foreach ( $wp_filter['admin_init']->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn    = $cb['function'];
				$label = is_array( $fn ) ? ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) : ( is_string( $fn ) ? $fn : '' );
				if ( 0 === strpos( $label, 'DPWAP' ) || 0 === strpos( $label, 'dpwap' ) ) {
					call_user_func( $fn );
				}
			}
		}
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		global $wp_current_filter;
		$wp_current_filter[] = 'admin_init';
		Privacy::add_policy_text();
		array_pop( $wp_current_filter );
		$this->assertTrue( Migrator::ensure() );
		ConsentGate::save( get_current_user_id(), array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
