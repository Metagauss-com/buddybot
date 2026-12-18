<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\CoreBridge;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Soft detection of Download Plugin with a fake core surface (D-076; ARC-112).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WithDownloadPluginTest extends TestCase {

	public function test_absent_by_default() {
		$this->assertFalse( CoreBridge::core_present() );
		$this->assertSame( '', CoreBridge::core_version() );
		$this->assertFalse( CoreBridge::is_pro_active() );
		$this->assertSame( 0, CoreBridge::free_download_count() );
	}

	public function test_fake_core_is_detected() {
		define( 'DPWAP_VERSION', '3.0.0' );
		eval( 'function dpwap_is_pro_active() { return true; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only fake of the core function.
		update_option( 'dpwap_free_download_count', 4 );
		$this->assertTrue( CoreBridge::core_present() );
		$this->assertSame( '3.0.0', CoreBridge::core_version() );
		$this->assertTrue( CoreBridge::is_pro_active() ); // Stub is_admin() is true by default.
		$this->assertSame( 4, CoreBridge::free_download_count() );
		do_action( 'dpwap_after_download', 'plugin', 'hello-dolly', array( 'user_id' => 1 ) );
	}
}
