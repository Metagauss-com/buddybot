<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Rest\BaseController;
use BuddyBot\Advisor\Rest\Permissions;
use BuddyBot\Advisor\Support\ErrorCatalogue;

/**
 * Shared REST base (WP-17a): error map, guard order, body cap, confirm, module gate.
 *
 * @covers-req JOB-301
 * @covers-req JOB-304
 * @covers-req JOB-305
 * @covers-req JOB-412
 */
class RestBaseTest extends RestTestCase {

	public function test_error_map_uses_catalogue_messages_and_safe_data() {
		foreach ( BaseController::ERROR_MAP as $internal => $pair ) {
			$e = BaseController::error( 'bbai_' . $internal, array( 'id' => 5, 'secret' => 'sk-should-not-pass', 'holder' => 'Jane' ) );
			$this->assertSame( 'bbai_' . $pair[0], $e->get_error_code(), $internal );
			$this->assertSame( $pair[1], $e->get_error_data()['status'], $internal );
			$this->assertTrue( ErrorCatalogue::is_mapped( $pair[0] ), $pair[0] );
			$this->assertSame( ErrorCatalogue::get( ErrorCatalogue::for_code( $pair[0] ) )['admin_message'], $e->get_error_message() );
			$this->assertArrayNotHasKey( 'secret', $e->get_error_data() );
			$this->assertSame( 'Jane', $e->get_error_data()['user'] );
		}
		$this->assertSame( 'bbai_internal', BaseController::error( 'something_new' )->get_error_code() );
		$this->assertSame( 500, BaseController::error( 'apply_failed' )->get_error_data()['status'] );
		$this->assertArrayHasKey( 'log_id', BaseController::error( 'apply_failed' )->get_error_data() );
	}

	public function test_guard_order_and_helpers() {
		$r = new \WP_REST_Request( 'POST', '/bbai/v1/x' );
		wp_set_current_user( 0 );
		$this->assertSame( 'rest_not_logged_in', BaseController::guard( $r, 'bbai_review', true )->get_error_code() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 'rest_forbidden', BaseController::guard( $r, 'bbai_review', true )->get_error_code() );
		wp_set_current_user( $this->admin );
		$this->assertSame( 'bbai_cookie_required', BaseController::guard( $r, 'bbai_review', true )->get_error_code() );
		$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$this->assertTrue( BaseController::guard( $r, 'bbai_review', true ) );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$this->assertTrue( Permissions::app_password_used() );
		$this->assertSame( 'bbai_cookie_required', BaseController::guard( $r, 'bbai_review', true )->get_error_code() );
		add_filter( 'bbai_allow_external_clients', '__return_true' );
		$this->assertTrue( BaseController::guard( $r, 'bbai_review', true ) );
		$this->assertNull( Permissions::cookie( $r, true ) );
		$this->assertNotNull( Permissions::cookie( $r, false ) );
		add_filter( 'bbai_enabled', '__return_false' );
		$this->assertSame( 'bbai_module_disabled', BaseController::guard( $r, 'bbai_review', true )->get_error_code() );
		$this->assertSame( 503, BaseController::guard( $r, 'bbai_review', true )->get_error_data()['status'] );
		remove_filter( 'bbai_enabled', '__return_false' );

		$r->set_body( str_repeat( 'x', BaseController::BODY_DECISION + 1 ) );
		$this->assertSame( 413, BaseController::body_cap( $r, BaseController::BODY_DECISION )->get_error_data()['status'] );
		$this->assertNull( BaseController::body_cap( $r, BaseController::BODY_DEFAULT ) );
		$this->assertSame( 428, BaseController::confirm( array( 'confirm' => 'true' ) )->get_error_data()['status'] );
		$this->assertNull( BaseController::confirm( array( 'confirm' => true ) ) );
		$res = BaseController::paged( array( 1, 2 ), 5, 2 );
		$this->assertSame( '5', $res->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $res->get_headers()['X-WP-TotalPages'] );
	}

	public function test_limit_filter() {
		add_filter(
			'bbai_rest_rate_limit',
			static function ( $limit, $route ) {
				return 'unit' === $route ? array( 1, 30 ) : $limit;
			},
			10,
			2
		);
		$this->assertNull( BaseController::limit( 'unit', 7, 100, 60 ) );
		$res = BaseController::limit( 'unit', 7, 100, 60 );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( '30', $res->get_headers()['Retry-After'] );
		$this->assertNull( BaseController::limit( 'other', 7, 1, 60 ) );
	}
}
