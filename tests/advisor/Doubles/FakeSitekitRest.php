<?php
namespace BuddyBot\Advisor\Tests\Doubles;

/**
 * Fake REST dispatcher for Sitekit_Source (WP-09). Answers from fixture `rest` entries by method + route;
 * records each request and the user it ran as. Never calls rest_do_request().
 */
final class FakeSitekitRest {

	/** @var array[] */
	public $entries = array();

	/** @var array[] array( method, route, params, user_id ) */
	public $calls = array();

	/** @var bool Throw from the dispatcher (owner-restore test). */
	public $throw = false;

	public function __construct( array ...$fixtures ) {
		foreach ( $fixtures as $fx ) {
			foreach ( (array) ( $fx['rest'] ?? array() ) as $e ) {
				$this->entries[] = $e;
			}
		}
	}

	public static function load( ...$names ) {
		$fx = array();
		foreach ( $names as $n ) {
			$fx[] = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/google/sitekit/' . $n . '.json' ), true );
		}
		return new self( ...$fx );
	}

	public function __invoke( \WP_REST_Request $r ) {
		$this->calls[] = array( $r->get_method(), $r->get_route(), $r->get_query_params(), get_current_user_id() );
		if ( $this->throw ) {
			throw new \RuntimeException( 'dispatcher failure' );
		}
		foreach ( $this->entries as $e ) {
			if ( $e['method'] === $r->get_method() && $e['route'] === $r->get_route() ) {
				if ( isset( $e['error'] ) ) {
					return new \WP_Error( $e['error']['code'], 'dummy', array( 'status' => (int) $e['status'] ) );
				}
				return new \WP_REST_Response( $e['data'], (int) $e['status'] );
			}
		}
		return new \WP_Error( 'rest_no_route', 'No route', array( 'status' => 404 ) );
	}
}
