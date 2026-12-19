<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Single_Provider_Router;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;
use BuddyBot\Advisor\Tests\NetworkGuard;

require_once dirname( __DIR__ ) . '/Doubles/FakeProvider.php';
require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

/**
 * @covers-req JOB-300
 * @covers-req JOB-301
 * @covers-req JOB-302
 * @covers-req JOB-303
 * @covers-req JOB-304
 */
class VoiceRestTest extends RealTablesTestCase {

	private $admin;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		NetworkGuard::reset();
		$GLOBALS['wp_rest_server'] = null;
		do_action( 'rest_api_init', rest_get_server() );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
		Bootstrap::container()->set( 'router', fn( $c ) => Single_Provider_Router::resolve( $c->get( 'providers' ) ) );
		delete_option( 'bbai_voice_default' );
		parent::tear_down();
	}

	private function req( $method, $path, $body = null, $nonce = true, array $query = array() ) {
		$r = new \WP_REST_Request( $method, '/bbai/v1' . $path );
		foreach ( $query as $k => $v ) {
			$r->set_param( $k, $v );
		}
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
		}
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $r );
	}

	public function test_get_permissions_and_profile() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/voice' )->get_status() );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'GET', '/voice' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'exists' => false ), $res->get_data() );
		$this->assertSame( 400, $this->req( 'GET', '/voice', null, true, array( 'lang' => 'EN_us!' ) )->get_status() );
		$schema = $this->req( 'OPTIONS', '/voice' )->get_data();
		$this->assertSame( 'bbai_voice', $schema['schema']['title'] );
	}

	public function test_put_validates_keeps_locks_needs_nonce_and_size() {
		$body = array(
			'lang'          => 'default',
			'fields'        => array( 'summary' => 'Short plain sentences.' ),
			'locked_fields' => array( 'summary' ),
		);
		$res  = $this->req( 'PUT', '/voice', $body, false );
		$this->assertSame( 'bbai_cookie_required', $res->as_error()->get_error_code() );
		$res = $this->req( 'PUT', '/voice', $body );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( array( 'summary' ), $res->get_data()['locked_fields'] );
		$res = $this->req( 'PUT', '/voice', array( 'lang' => 'default', 'fields' => array( 'summary' => array( 'not', 'a', 'string' ) ) ) );
		$this->assertSame( 'bbai_invalid_param', $res->as_error()->get_error_code() );
		$big = '{"lang":"default","fields":{"summary":"' . str_repeat( 'a', 1048600 ) . '"}}';
		$this->assertSame( 413, $this->req( 'PUT', '/voice', $big )->get_status() );
	}

	public function test_rate_limits_return_429() {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->req( 'GET', '/voice' );
		}
		$res = $this->req( 'GET', '/voice' );
		$this->assertSame( 429, $res->get_status() );
		$this->assertArrayHasKey( 'Retry-After', $res->get_headers() );
	}

	public function test_redetect_creates_profile_run_then_409_and_errors() {
		$this->assertSame( 'bbai_no_provider', $this->req( 'POST', '/voice/redetect', array( 'lang' => 'default' ) )->as_error()->get_error_code() );
		$fake = new FakeProvider( array() );
		Bootstrap::container()->set(
			'router',
			fn() => new class( $fake ) {
				private $p;
				public function __construct( $p ) {
					$this->p = $p;
				}
				public function for_tier( $t ) {
					return $this->p;
				}
			}
		);
		$res = $this->req( 'POST', '/voice/redetect', array( 'lang' => 'default' ) );
		$this->assertSame( 'bbai_estimate_required', $res->as_error()->get_error_code() );
		$est = $this->req( 'POST', '/runs', array( 'mode' => 'dry_run' ) )->get_data()['estimate_id'];
		$res = $this->req( 'POST', '/voice/redetect', array( 'lang' => 'default', 'estimate_id' => $est ) );
		$this->assertSame( 'bbai_consent_required', $res->as_error()->get_error_code() );
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'excerpts' );
		$est = $this->req( 'POST', '/runs', array( 'mode' => 'dry_run' ) )->get_data()['estimate_id'];
		$res = $this->req( 'POST', '/voice/redetect', array( 'lang' => 'default', 'estimate_id' => $est ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$run = ( new RunRepository() )->find( (int) $res->get_data()['id'] );
		$this->assertSame( array( 'profile' ), $run['scope_json']['stages'] );
		$this->assertSame( 'analysis', $run['mode'] );
		$est = $this->req( 'POST', '/runs', array( 'mode' => 'dry_run' ) )->get_data()['estimate_id'];
		$res = $this->req( 'POST', '/voice/redetect', array( 'lang' => 'de', 'estimate_id' => $est ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertCount( 0, $fake->calls() );
	}
}
