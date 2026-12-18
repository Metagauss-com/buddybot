<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

/**
 * 401/403 before 400 on bbai/v1 (core validates args before permission_callback; WP-17a
 * rest_request_before_callbacks filter re-runs the permission check).
 *
 * @covers-req JOB-300
 * @covers-req JOB-410
 */
class RestOrderTest extends RestTestCase {

	public function test_apply_route_order() {
		list( , $id ) = $this->simple();
		$bad          = array( 'accept_ops' => 'x' ); // base_hash missing, accept_ops not an array.
		wp_set_current_user( 0 );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', $bad, false );
		$this->assertSame( 401, $res->get_status() );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', $bad, false );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'bbai_cookie_required', $this->code( $res ) );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', $bad );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_existing_voice_route_order() {
		$bad = array( 'locked_fields' => 'nope' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'PUT', '/voice', $bad, false, array( 'lang' => 'NOT A LANG' ) )->get_status() );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'PUT', '/voice', $bad, false, array( 'lang' => 'NOT A LANG' ) );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'bbai_cookie_required', $this->code( $res ) );
		$this->assertSame( 400, $this->req( 'PUT', '/voice', $bad, true, array( 'lang' => 'NOT A LANG' ) )->get_status() );
	}

	public function test_list_args_validated_for_capable_user_only() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/suggestions', null, false, array( 'per_page' => 500 ) )->get_status() );
		wp_set_current_user( $this->admin );
		$this->assertSame( 400, $this->req( 'GET', '/suggestions', null, false, array( 'per_page' => 500 ) )->get_status() );
	}
}
