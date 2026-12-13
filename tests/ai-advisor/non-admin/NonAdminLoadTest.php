<?php
namespace DPWAP\AIAdvisor\Tests\NonAdmin;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Runs with DPWAP_TEST_IS_ADMIN=0: the bootstrap loaded download-plugin.php as a non-admin request.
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
			array( array( 'action', 'plugins_loaded', array( 'DPWAP\AIAdvisor\Loader', 'boot' ), 20 ) ),
			$GLOBALS['dpwap_test_hooks']
		);
	}

	public function test_non_admin_does_not_instantiate_main_or_call_get_plugins() {
		$this->assertFalse( class_exists( 'DPWAP\Main', false ) );
		// Conditionally declared core functions below the gate do not exist. (Unconditional top-level
		// functions such as dpwap_plugin_loaded() are hoisted by PHP and exist, but are not hooked.)
		$this->assertFalse( function_exists( 'dpwap_func_uninstall' ) );
		$this->assertSame( 0, $GLOBALS['dpwap_test_get_plugins_calls'] );
	}

	public function test_constants_defined_before_gate() {
		$this->assertTrue( defined( 'DPWAP_VERSION' ) );
		$this->assertTrue( defined( 'DPWAP_DIR' ) );
		$this->assertTrue( defined( 'DPWAP_PLUGINS_TEMP' ) );
	}
}
