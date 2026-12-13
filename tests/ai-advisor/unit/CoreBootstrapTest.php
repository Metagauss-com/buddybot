<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class CoreBootstrapTest extends TestCase {

	public function test_core_plugin_loaded_in_admin_mode_registers_uninstall_hook() {
		$found = false;
		foreach ( $GLOBALS['dpwap_test_hooks'] as $h ) {
			if ( 'uninstall' === $h[0] && 'dpwap_func_uninstall' === $h[2] ) {
				$found = true;
			}
		}
		$this->assertTrue( $found, 'uninstall hook record for dpwap_func_uninstall not found' );
	}
}
