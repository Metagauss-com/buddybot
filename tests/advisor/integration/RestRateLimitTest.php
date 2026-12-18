<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

/**
 * @covers-req JOB-303
 */
class RestRateLimitTest extends RestTestCase {

	public function test_write_route_limit_retry_after_and_refused_requests_not_counted() {
		list( , $id ) = $this->simple();
		$seen         = array();
		add_filter(
			'bbai_rest_rate_limit',
			static function ( $limit, $route ) use ( &$seen ) {
				$seen[] = $route;
				return 'sugg_refine' === $route ? array( 2, 60 ) : $limit;
			},
			10,
			2
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 403, $this->req( 'POST', '/suggestions/' . $id . '/refine', array(), false )->get_status() );
		}
		$this->assertSame( array(), $seen, 'refused requests never reach the limiter' );
		$this->assertSame( 501, $this->req( 'POST', '/suggestions/' . $id . '/refine', array() )->get_status() );
		$this->clock->advance( 15 );
		$this->assertSame( 501, $this->req( 'POST', '/suggestions/' . $id . '/refine', array() )->get_status() );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/refine', array() );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'bbai_rate_limited', $this->code( $res ) );
		$this->assertSame( '45', $res->get_headers()['Retry-After'] );
		$this->clock->advance( 46 );
		$this->assertSame( 501, $this->req( 'POST', '/suggestions/' . $id . '/refine', array() )->get_status() );
	}

	public function test_default_limits_match_srs_table() {
		$routes = \BuddyBot\Advisor\Rest\SuggestionsController::ROUTES;
		$this->assertSame( array( 30, 60 ), $routes['apply'][5] );
		$this->assertSame( array( 12, 3600 ), $routes['regenerate'][5] );
		$this->assertSame( array( 12, 60 ), $routes['bulk_discard'][5] );
		$this->assertSame( array( 300, 60 ), $routes['list'][5] );
	}
}
