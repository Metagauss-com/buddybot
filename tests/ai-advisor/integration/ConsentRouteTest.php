<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * @covers-req NFR-001
 * @covers-req NFR-002
 * @covers-req NFR-003
 * @covers-req NFR-004
 * @covers-req NFR-005
 * @covers-req NFR-022
 * @covers-req TST-051
 */
class ConsentRouteTest extends RealTablesTestCase {

	private $admin;

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		$GLOBALS['wp_rest_server'] = null;
		do_action( 'rest_api_init', rest_get_server() );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no outbound call' );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		parent::tear_down();
	}

	private function post( $body, $nonce = true ) {
		$r = new \WP_REST_Request( 'POST', '/dpwap-ai/v1/consent' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $r );
	}

	private function grant() {
		return array( 'version' => ConsentGate::VERSION, 'granted' => true, 'payload_level' => 'excerpts', 'providers' => array( 'anthropic' ) );
	}

	public function test_permission_matrix() {
		wp_set_current_user( 0 );
		$res = $this->post( $this->grant(), false );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		$this->assertSame( 'rest_forbidden', $res->as_error()->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $this->post( $this->grant() );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'rest_forbidden', $res->as_error()->get_error_code() );

		wp_set_current_user( $this->admin );
		$res = $this->post( $this->grant(), false );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'dpwap_ai_cookie_required', $res->as_error()->get_error_code() );
		$this->assertFalse( Migrator::is_installed() );
	}

	public function test_grant_installs_and_saves_then_revoke() {
		wp_set_current_user( $this->admin );
		$this->assertFalse( Migrator::is_installed() );
		$res = $this->post( $this->grant() );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( array( 'titles', 'urls', 'excerpts' ), $data['scopes'] );
		$this->assertSame( array( 'anthropic' ), $data['providers'] );
		$this->assertFalse( $data['reprompt'] );
		$this->assertArrayNotHasKey( 'granted_by', $data );
		$this->assertTrue( Migrator::is_installed() );
		$this->assertSame( $this->admin, ConsentGate::record()['granted_by'] );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( Options::CONSENT, wp_load_alloptions() );

		$res = $this->post( array( 'version' => 1, 'granted' => true, 'payload_level' => 'full_content', 'providers' => array( 'anthropic', 'openai' ) ) );
		$this->assertTrue( $res->get_data()['reprompt'] );

		$fired = did_action( 'dpwap_ai_consent_revoked' );
		$res   = $this->post( array( 'version' => 1, 'granted' => false ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'granted' => false ), $res->get_data() );
		$this->assertNull( ConsentGate::record() );
		$this->assertSame( $fired + 1, did_action( 'dpwap_ai_consent_revoked' ) );
	}

	public function test_invalid_params() {
		wp_set_current_user( $this->admin );
		foreach ( array(
			$this->grant() + array( 'extra' => 1 ),
			array( 'version' => 2 ) + $this->grant(),
			array( 'version' => '1' ) + $this->grant(),
			array( 'granted' => 'yes' ) + $this->grant(),
			array( 'payload_level' => 'everything' ) + $this->grant(),
			array( 'providers' => array( 'evil' ) ) + $this->grant(),
			array( 'scopes' => 'titles' ) + $this->grant(),
			array( 'version' => 1, 'granted' => true ),
		) as $body ) {
			$res = $this->post( $body );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $body ) );
			$this->assertSame( 'dpwap_ai_invalid_param', $res->as_error()->get_error_code() );
		}
		$this->assertNull( ConsentGate::record() );
	}

	public function test_rate_limit() {
		wp_set_current_user( $this->admin );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( 200, $this->post( array( 'version' => 1, 'granted' => false ) )->get_status() );
		}
		$res = $this->post( array( 'version' => 1, 'granted' => false ) );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'dpwap_ai_rate_limited', $res->get_data()['code'] );
		$headers = $res->get_headers();
		$this->assertArrayHasKey( 'Retry-After', $headers );
		$this->assertGreaterThan( 0, (int) $headers['Retry-After'] );
	}

	public function test_application_password_rejected_unless_allowed() {
		wp_set_current_user( $this->admin );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$res = $this->post( $this->grant() );
		$this->assertSame( 'dpwap_ai_cookie_required', $res->as_error()->get_error_code() );
		add_filter( 'dpwap_ai_allow_external_clients', '__return_true' );
		$res = $this->post( $this->grant(), false );
		remove_filter( 'dpwap_ai_allow_external_clients', '__return_true' );
		$this->assertSame( 200, $res->get_status() );
	}
}
