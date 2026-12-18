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
}
