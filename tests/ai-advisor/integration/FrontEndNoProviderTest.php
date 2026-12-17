<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

use DPWAP\AIAdvisor\Bootstrap;

/**
 * TST-041 guard: a front-end request constructs none of the WP-06 services and runs no ledger query.
 *
 * @covers-req TST-041
 */
class FrontEndNoProviderTest extends \WP_UnitTestCase {

	private $queries = array();

	public function capture( $q ) {
		$this->queries[] = $q;
		return $q;
	}

	public function test_front_boot_constructs_no_provider_service() {
		$ids   = array( 'catalogue.models', 'cost', 'budget', 'ledger.writer', 'circuit', 'transport', 'providers', 'router', 'estimator', 'renderer', 'conn.tester' ); // WP-07 adds renderer and conn.tester.
		$built = array();
		Bootstrap::reset_for_tests();
		add_filter( 'query', array( $this, 'capture' ) );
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
		remove_filter( 'query', array( $this, 'capture' ) );
		$this->assertSame( array(), $built );
		foreach ( $this->queries as $q ) {
			$this->assertStringNotContainsString( 'dpwap_ai_ledger', $q );
		}
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}
}
