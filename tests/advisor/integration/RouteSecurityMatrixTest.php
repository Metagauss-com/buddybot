<?php
namespace BuddyBot\Advisor\Tests\Integration;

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
		$routes                    = $server->get_routes( 'bbai/v1' );
		$this->assertArrayHasKey( '/bbai/v1/consent', $routes );
		$this->assertArrayHasKey( '/bbai/v1/consent/preview', $routes ); // Added by WP-17b (PHP-only sample); protected like every route below.
		wp_set_current_user( 0 );
		foreach ( $routes as $route => $handlers ) {
			if ( '/bbai/v1' === $route ) {
				continue;
			}
			foreach ( $handlers as $h ) {
				$this->assertArrayHasKey( 'permission_callback', $h, $route );
				$this->assertNotSame( '__return_true', $h['permission_callback'], $route );
				foreach ( array_keys( $h['methods'] ) as $method ) {
					// Regex routes (WP-07 /connections/ai/{provider}): request a concrete path.
					$path = preg_replace( '/\(\?P<[a-z_]+>\\\\d\+\)/', '1', $route ); // WP-12 /runs/{id}/step.
					$path = preg_replace( '/\(\?P<[a-z_]+>([a-z0-9_]+)[^)]*\)/', '$1', $path );
					$res  = rest_do_request( new \WP_REST_Request( $method, $path ) );
					$this->assertContains( $res->get_status(), array( 401, 403 ), "$method $route" );
				}
			}
		}
	}
}
