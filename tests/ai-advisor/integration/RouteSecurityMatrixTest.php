<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

/**
 * Seed of the full matrix (WP-17 extends it to every route).
 *
 * @covers-req TST-051
 * @covers-req NFR-001
 */
class RouteSecurityMatrixTest extends \WP_UnitTestCase {

	public function test_every_module_route_is_protected() {
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();
		$routes                    = $server->get_routes( 'dpwap-ai/v1' );
		$this->assertArrayHasKey( '/dpwap-ai/v1/consent', $routes );
		$this->assertArrayNotHasKey( '/dpwap-ai/v1/consent/preview', $routes );
		wp_set_current_user( 0 );
		foreach ( $routes as $route => $handlers ) {
			if ( '/dpwap-ai/v1' === $route ) {
				continue;
			}
			foreach ( $handlers as $h ) {
				$this->assertArrayHasKey( 'permission_callback', $h, $route );
				$this->assertNotSame( '__return_true', $h['permission_callback'], $route );
				foreach ( array_keys( $h['methods'] ) as $method ) {
					$res = rest_do_request( new \WP_REST_Request( $method, $route ) );
					$this->assertContains( $res->get_status(), array( 401, 403 ), "$method $route" );
				}
			}
		}
	}
}
