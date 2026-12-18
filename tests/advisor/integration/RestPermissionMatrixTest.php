<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Rest\SuggestionsController;

/**
 * Permission matrix over EVERY bbai/v1 route (iterates the live route table, so routes added by
 * later parts are covered automatically).
 *
 * @covers-req TST-051
 * @covers-req JOB-300
 * @covers-req JOB-403
 * @covers-req JOB-410
 * @covers-req JOB-415
 */
class RestPermissionMatrixTest extends RestTestCase {

	/**
	 * @return array<int,array{0:string,1:string,2:array}> [method, route, handler]
	 */
	private function handlers() {
		$out = array();
		foreach ( rest_get_server()->get_routes( 'bbai/v1' ) as $route => $handlers ) {
			if ( '/bbai/v1' === $route ) {
				continue;
			}
			foreach ( $handlers as $h ) {
				foreach ( array_keys( $h['methods'] ) as $method ) {
					$out[] = array( $method, $route, $h );
				}
			}
		}
		$this->assertGreaterThan( 20, count( $out ) );
		return $out;
	}

	private function send( $method, $route, $nonce = true ) {
		$r = new \WP_REST_Request( $method, self::concrete( $route ) );
		if ( 'GET' !== $method ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( '{}' );
		}
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $r );
	}

	public function test_every_route_has_a_real_permission_callback_and_refuses_anonymous_and_subscriber() {
		$handlers = $this->handlers();
		foreach ( $handlers as list( $method, $route, $h ) ) {
			$this->assertArrayHasKey( 'permission_callback', $h, $route );
			$this->assertNotSame( '__return_true', $h['permission_callback'], $route );
			$this->assertIsCallable( $h['permission_callback'], $route );
		}
		wp_set_current_user( 0 );
		foreach ( $handlers as list( $method, $route ) ) {
			$this->assertSame( 401, $this->send( $method, $route, false )->get_status(), "anonymous $method $route" );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $handlers as list( $method, $route ) ) {
			$this->assertSame( 403, $this->send( $method, $route )->get_status(), "subscriber $method $route" );
		}
	}

	public function test_reviewer_without_edit_post_gets_forbidden_post_on_post_bound_routes() {
		list( , $id ) = $this->simple(); // Post authored by the admin.
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'edit_posts' : $cap;
			},
			10,
			2
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$bound = 0;
		foreach ( SuggestionsController::ROUTES as $key => $r ) {
			if ( ! $r[3] ) {
				continue;
			}
			++$bound;
			$res = $this->send( $r[0], self::concrete( '/bbai/v1' . $r[1], $id ) );
			$this->assertSame( 403, $res->get_status(), $key );
			$this->assertSame( 'bbai_forbidden_post', $res->as_error()->get_error_code(), $key );
		}
		$this->assertSame( 5, $bound );
		// Not post-bound: the same reviewer may list (and sees no row it cannot read).
		$this->assertSame( 200, $this->send( 'GET', '/bbai/v1/suggestions' )->get_status() );
		$this->assertSame( $id, (int) $this->repo->find( $id )['id'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_mutating_routes_refuse_application_password_unless_filter() {
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$checked = 0;
		foreach ( $this->handlers() as list( $method, $route ) ) {
			if ( 'GET' === $method ) {
				continue;
			}
			++$checked;
			$res = $this->send( $method, $route );
			$this->assertSame( 403, $res->get_status(), "$method $route" );
			$this->assertSame( 'bbai_cookie_required', $res->as_error()->get_error_code(), "$method $route" );
		}
		$this->assertGreaterThan( 15, $checked );
		add_filter( 'bbai_allow_external_clients', '__return_true' );
		foreach ( $this->handlers() as list( $method, $route ) ) {
			if ( 'GET' === $method || false !== strpos( $route, '/runs/' ) ) {
				continue; // The step route never honoured the filter (behaviour kept from WP-12).
			}
			$res  = $this->send( $method, $route );
			$code = $res->is_error() ? $res->as_error()->get_error_code() : '';
			$this->assertNotSame( 'bbai_cookie_required', $code, "$method $route" );
			$this->assertNotContains( $res->get_status(), array( 401 ), "$method $route" );
		}
	}
}
