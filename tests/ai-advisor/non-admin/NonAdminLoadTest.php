<?php
namespace BuddyBot\Advisor\Tests\NonAdmin;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Runs with DPWAP_TEST_IS_ADMIN=0: the bootstrap loaded buddybot.php as a non-admin request.
 * Assertions read the state left by that load, so nothing is reset here.
 */
class NonAdminLoadTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		if ( is_admin() ) {
			$this->markTestSkipped( 'Run with DPWAP_TEST_IS_ADMIN=0.' );
		}
	}

	public function test_non_admin_registers_only_module_boot() {
		$this->assertSame(
			array( array( 'action', 'plugins_loaded', array( 'BuddyBot\Advisor\Loader', 'boot' ), 20 ) ),
			$GLOBALS['dpwap_test_hooks']
		);
	}

	public function test_non_admin_load_does_not_call_get_plugins() {
		$this->assertSame( 0, $GLOBALS['dpwap_test_get_plugins_calls'] );
	}

	public function test_standalone_constants() {
		$this->assertTrue( defined( 'DPWAP_AI_PLUGIN_FILE' ) );
		$this->assertFalse( defined( 'DPWAP_VERSION' ) );
		$this->assertFalse( class_exists( 'DPWAP\Main', false ) );
	}
}
