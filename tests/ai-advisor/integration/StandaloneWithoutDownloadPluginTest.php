<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/LoggerIntegrationTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Support\CoreBridge;

/**
 * BuddyBot boots and reports correctly with Download Plugin absent (D-076; ARC-111, ARC-112).
 */
class StandaloneWithoutDownloadPluginTest extends LoggerIntegrationTestCase {

	public function test_module_boots_without_download_plugin() {
		$this->assertFalse( defined( 'DPWAP_VERSION' ), 'Download Plugin must not be loaded by this suite' );
		$this->assertFalse( function_exists( 'dpwap_is_pro_active' ) );
		$this->assertTrue( defined( 'DPWAP_AI_PLUGIN_FILE' ) );
		$this->assertSame( 'buddybot.php', basename( DPWAP_AI_PLUGIN_FILE ) );
		$this->assertTrue( defined( 'DPWAP_AI_LOADED' ) || defined( 'DPWAP_AI_VERSION' ) );
		$this->assertSame( '', Loader::gate_reason() );

		$this->assertFalse( CoreBridge::core_present() );
		$this->assertSame( '', CoreBridge::core_version() );
		$this->assertFalse( CoreBridge::is_pro_active() );
		update_option( 'dpwap_free_download_count', 9 );
		$this->assertSame( 0, CoreBridge::free_download_count() );
		delete_option( 'dpwap_free_download_count' );

		$bundle = Bootstrap::container()->get( 'bundle' )->build();
		$this->assertSame( array( 'present' => false, 'version' => '' ), $bundle['meta']['download_plugin'] );
		$this->assertArrayNotHasKey( 'plugin_version', $bundle['meta'] );
		$this->assertStringContainsString( 'Download Plugin: absent', Bootstrap::container()->get( 'bundle' )->summary( $bundle ) );
	}

	public function test_dpwap_after_download_without_listener_is_harmless() {
		do_action( 'dpwap_after_download', 'plugin', 'hello-dolly', array( 'user_id' => 0 ) );
		$this->assertSame( 1, did_action( 'dpwap_after_download' ) );
	}
}
