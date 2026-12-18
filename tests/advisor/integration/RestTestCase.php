<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * REST fixtures (WP-17a): real tables, admin user, fresh REST server, no network.
 */
abstract class RestTestCase extends ApplyTestCase {

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		unset( $GLOBALS['wp_rest_application_password_status'] );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no outbound call' );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		remove_all_filters( 'bbai_allow_external_clients' );
		remove_all_filters( 'bbai_rest_rate_limit' );
		remove_all_filters( 'bbai_capability' );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Dispatches a request (as core serves it, including _fields filtering).
	 */
	protected function req( $method, $path, $body = null, $nonce = true, array $query = array() ) {
		$r = new \WP_REST_Request( $method, '/bbai/v1' . $path );
		foreach ( $query as $k => $v ) {
			$r->set_query_params( array_merge( $r->get_query_params(), array( $k => $v ) ) );
		}
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
		}
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$res = rest_do_request( $r );
		return apply_filters( 'rest_post_dispatch', rest_ensure_response( $res ), rest_get_server(), $r );
	}

	protected function code( $res ) {
		$data = $res->get_data();
		return is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
	}

	protected function hash( $id ) {
		return (string) $this->repo->find( $id )['base_hash'];
	}

	/**
	 * Concrete path for a registered route pattern.
	 */
	protected static function concrete( $route, $id = 1 ) {
		$path = preg_replace( '/\(\?P<id>\\\\d\+\)/', (string) $id, $route );
		return preg_replace( '/\(\?P<[a-z_]+>([a-z0-9_]+)[^)]*\)/', '$1', $path );
	}
}
