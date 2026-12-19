<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Licensing\FreemiusSdk;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * The vendored SDK itself (WP-20a), in a separate process so its singletons never leak into other
 * tests: it initialises from Licensing\FreemiusSdk::config(), sends no HTTP request before opt-in on
 * activation, on wp-admin screens or on the admin bar, and shows no notice outside BuddyBot screens.
 *
 * @covers-req LIC-032
 * @covers-req LIC-040
 * @covers-req LIC-041
 * @covers-req AC-11-F
 */
class FreemiusRealSdkTest extends RealTablesTestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_real_sdk_makes_no_request_before_opt_in() {
		NetworkGuard::reset();
		$hits = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$hits ) {
				$hits[] = $url;
				return $pre;
			},
			0,
			3
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		FreemiusSdk::reset_for_tests();
		FreemiusSdk::set_factory_for_tests(
			static function ( $cfg ) {
				require_once FreemiusSdk::sdk_file();
				return fs_dynamic_init( $cfg );
			}
		);
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
		$fs = bbai_fs();
		$this->assertInstanceOf( 'Freemius', $fs );
		$this->assertSame( '48886', (string) $fs->get_id() );
		$this->assertSame( 'buddybot-ai-custom-ai-assistant-and-chat-agent', $fs->get_slug() );
		$this->assertFalse( $fs->is_registered() );
		$this->assertFalse( $fs->can_use_premium_code() );

		$plugin = plugin_basename( dirname( __DIR__, 3 ) . '/buddybot.php' );
		$this->assertSame( $plugin, $fs->get_plugin_basename(), 'SDK found the plugin main file' );
		do_action( 'activate_' . $plugin, false );
		foreach ( array( 'dashboard', 'plugins' ) as $screen ) {
			set_current_screen( $screen );
			ob_start();
			do_action( 'admin_notices' );
			do_action( 'all_admin_notices' );
			$html = (string) ob_get_clean();
			$this->assertStringNotContainsString( 'fs-notice', $html, $screen . ': no Freemius notice outside BuddyBot' );
		}
		$this->assertSame( 'free', Bootstrap::container()->get( 'entitlements' )->plan_key() );
		$client = Bootstrap::container()->get( 'license.client' );
		$this->assertTrue( $client->is_available() );
		$this->assertFalse( $client->is_registered() );
		$this->assertSame( '', $client->plan_name() );
		$this->assertSame( array(), $hits, 'zero HTTP before opt-in' );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
