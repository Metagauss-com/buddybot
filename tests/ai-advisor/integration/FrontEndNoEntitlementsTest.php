<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;

/**
 * TST-041 guard for WP-11: a front-end boot constructs none of the licensing services.
 *
 * @covers-req TST-041
 * @covers-req LIC-051
 */
class FrontEndNoEntitlementsTest extends \WP_UnitTestCase {

	public function test_front_boot_builds_no_licensing_service() {
		$ids   = array( 'plans', 'plan.snapshot', 'usage', 'capabilities.registry', 'license.client', 'entitlements' );
		$built = array();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		$c = Bootstrap::container();
		foreach ( $ids as $id ) {
			$this->assertTrue( $c->has( $id ), $id );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		$this->assertSame( array(), $built );
		$this->assertFalse( has_action( 'dpwap_ai_register_capabilities' ) );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}
}
