<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once __DIR__ . '/ConnectionTesterTest.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeWpAiClientBuilder.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Connection_Tester;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * @covers-req AIP-050
 * @covers-req AIP-074
 * @covers-req AIP-077
 * @covers-req AIP-078
 * @covers-req AIP-079
 * @covers-req NFR-013
 * @covers-req NFR-016
 * @covers-req D-035
 */
class AiConnectionsRouteTest extends ProviderTestCase {

	private $admin;

	/** @var AdapterKit|null */
	private $kit;

	private $context;

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		$this->context             = Bootstrap::context();
		$GLOBALS['wp_rest_server'] = null;
		do_action( 'rest_api_init', rest_get_server() );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		( new Secret_Store() )->delete( 'provider:anthropic' );
		( new Secret_Store() )->delete( 'provider:openai' );
		$this->replay( 'anthropic', array() );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no outbound call' );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		Bootstrap::reset_for_tests();
		Bootstrap::run( '' === $this->context ? 'front' : $this->context );
		parent::tear_down();
	}

	/**
	 * Container providers/tester over a replay transport (the kit stores a key only when asked).
	 */
	private function replay( $id, array $items, $configured = false ) {
		$this->kit = new AdapterKit( $id, $items, array( 'configured' => $configured ) );
		$kit       = $this->kit;
		$c         = Bootstrap::container();
		$c->set(
			'providers',
			function () use ( $kit, $id ) {
				return new Provider_Registry(
					new Catalogue(),
					function ( $class_name, $pid ) use ( $kit, $id ) {
						return $pid === $id ? $kit->provider : ( new AdapterKit( $pid, array(), array( 'configured' => false ) ) )->provider;
					}
				);
			}
		);
		$c->set(
			'conn.tester',
			function ( $c ) use ( $kit ) {
				return new Connection_Tester( $c->get( 'providers' ), new Secret_Store(), $kit->transport, new Catalogue() );
			}
		);
	}

	private function req( $method, $path, $body = null, $nonce = true, $query = array() ) {
		$r = new \WP_REST_Request( $method, '/dpwap-ai/v1/connections/ai/' . $path );
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( wp_json_encode( $body ) );
		}
		if ( $query ) {
			$r->set_query_params( $query );
		}
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $r );
	}

	public function test_permission_matrix() {
		$res = $this->req( 'POST', 'anthropic', array( 'api_key' => AdapterKit::KEYS['anthropic'] ) );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'POST', 'anthropic', array() )->get_status() );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', 'anthropic', array(), false );
		$this->assertSame( 'dpwap_ai_cookie_required', $res->as_error()->get_error_code() );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$res = $this->req( 'POST', 'anthropic/test', array() );
		$this->assertSame( 'dpwap_ai_cookie_required', $res->as_error()->get_error_code() );
		$this->assertSame( 403, $this->req( 'DELETE', 'anthropic' )->get_status() );
		$this->assertFalse( ( new Secret_Store() )->status( 'provider:anthropic' ) === 'stored' );
		$this->assertSame( 404, $this->req( 'POST', 'hosted', array() )->get_status(), 'hosted is never routable (WP-08)' );
	}

	public function test_save_key_returns_last4_only_and_stores_encrypted() {
		wp_set_current_user( $this->admin );
		$key  = AdapterKit::KEYS['anthropic'];
		$seen = array();
		add_action(
			'dpwap_ai_security_event',
			function ( $event, $ctx ) use ( &$seen ) {
				$seen[] = array( $event, $ctx );
			},
			10,
			2
		);
		$res = $this->req( 'POST', 'anthropic', array( 'api_key' => $key ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertTrue( $data['configured'] );
		$this->assertSame( 'stored', $data['source'] );
		$this->assertSame( 'sk-...' . substr( $key, -4 ), $data['last4'] );
		$this->assertFalse( $data['active'] );
		$this->assertStringNotContainsString( $key, wp_json_encode( $data ) );
		$raw = get_option( Options::PROVIDER_KEYS );
		$this->assertStringNotContainsString( $key, wp_json_encode( $raw ) );
		$this->assertStringNotContainsString( substr( $key, 8 ), serialize( $raw ) );
		$this->assertContains( array( 'ai_key_saved', array( 'provider' => 'anthropic' ) ), $seen );
		$this->assertStringNotContainsString( $key, wp_json_encode( $seen ) );
	}

	public function test_format_warning_is_non_blocking() {
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', 'anthropic', array( 'api_key' => 'not-a-claude-key-TEST-0000000' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'warning', $res->get_data() );
		$this->assertTrue( $res->get_data()['configured'] );
	}

	public function test_key_in_query_string_rejected() {
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', 'anthropic', array(), true, array( 'api_key' => AdapterKit::KEYS['anthropic'] ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'dpwap_ai_invalid_param', $res->as_error()->get_error_code() );
		$this->assertSame( 'missing', ( new Secret_Store() )->status( 'provider:anthropic' ) );
	}

	public function test_bad_params() {
		wp_set_current_user( $this->admin );
		foreach ( array(
			array( 'models' => array( 'triage' => 'bad id!' ) ),
			array( 'models' => array( 'nope' => 'claude-haiku-5-5' ) ),
			array( 'unknown' => 1 ),
			array( 'make_active' => 'yes' ),
			array( 'api_key' => str_repeat( 'a', 513 ) ),
		) as $body ) {
			$res = $this->req( 'POST', 'anthropic', $body );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $body ) );
			$this->assertSame( 'dpwap_ai_invalid_param', $res->as_error()->get_error_code() );
		}
	}

	public function test_models_saved_and_make_active_needs_key() {
		wp_set_current_user( $this->admin );
		$res = $this->req(
			'POST',
			'anthropic',
			array(
				'models'      => array( 'draft' => 'claude-opus-5-5' ),
				'make_active' => true,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()['active'], 'no key, not active' );
		$this->assertSame( array( 'draft' => 'claude-opus-5-5' ), get_option( Options::TIER_MODELS )['anthropic'] );

		$this->replay( 'anthropic', array(), true );
		$res = $this->req( 'POST', 'anthropic', array( 'make_active' => true ) );
		$this->assertTrue( $res->get_data()['active'] );
		$this->assertSame( 'anthropic', get_option( Options::PROVIDER_SETTINGS )['active'] );
	}

	public function test_test_route_ok_and_provider_auth() {
		wp_set_current_user( $this->admin );
		$this->replay( 'anthropic', array( ConnectionTesterTest::models( array( 'claude-haiku-5-5', 'claude-sonnet-5-5' ) ) ), true );
		$res = $this->req( 'POST', 'anthropic/test', array() );
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertTrue( $d['ok'] );
		$this->assertSame( '', $d['code'] );
		$this->assertCount( 6, $d['checks'] );
		$this->assertTrue( $d['test_cost']['price_known'] );
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], wp_json_encode( $d ) );

		$fx = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/401.json' ), true );
		$this->replay( 'anthropic', array( AdapterKit::item( $fx ) ), true );
		$res = $this->req( 'POST', 'anthropic/test', array( 'generate' => false ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()['ok'] );
		$this->assertSame( 'dpwap_ai_provider_auth', $res->get_data()['code'] );
		$this->assertSame( 'AI-AIP-002', $res->get_data()['message'] );
	}

	public function test_rate_limit() {
		wp_set_current_user( $this->admin );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 200, $this->req( 'POST', 'anthropic/test', array() )->get_status() );
		}
		$res = $this->req( 'POST', 'anthropic/test', array() );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'dpwap_ai_rate_limited', $res->get_data()['code'] );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( 200, $this->req( 'POST', 'openai', array() )->get_status() );
		}
		$this->assertSame( 429, $this->req( 'DELETE', 'openai' )->get_status() );
	}

	public function test_delete_clears_key_models_transient_and_active() {
		wp_set_current_user( $this->admin );
		$this->replay( 'anthropic', array(), true );
		update_option( Options::TIER_MODELS, array( 'anthropic' => array( 'draft' => 'x' ), 'openai' => array( 'draft' => 'y' ) ) );
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'anthropic' ) );
		set_transient( Options::CONN_TEST_PREFIX . 'anthropic', array( 'checked_gmt' => 'x', 'checks' => array() ), 600 );
		$res = $this->req( 'DELETE', 'anthropic' );
		$this->assertSame( array( 'deleted' => true ), $res->get_data() );
		$this->assertSame( 'missing', ( new Secret_Store() )->status( 'provider:anthropic' ) );
		$this->assertSame( array( 'openai' => array( 'draft' => 'y' ) ), get_option( Options::TIER_MODELS ) );
		$this->assertFalse( get_transient( Options::CONN_TEST_PREFIX . 'anthropic' ) );
		$this->assertArrayNotHasKey( 'active', get_option( Options::PROVIDER_SETTINGS ) );
	}

	/**
	 * CLI data helpers (the commands themselves are owner-run on a real site).
	 */
	public function test_cli_provider_status_and_test_data() {
		$this->replay( 'anthropic', array( ConnectionTesterTest::models( array( 'claude-haiku-5-5', 'claude-sonnet-5-5' ) ) ), true );
		$this->assertNull( \BuddyBot\Advisor\Cli\Commands::provider_test_data( 'nope', false ) );
		$rows = \BuddyBot\Advisor\Cli\Commands::provider_test_data( 'anthropic', false );
		$this->assertSame( array( 'key_present', 'auth', 'models_available', 'generate', 'schema_mode', 'region_hint' ), array_column( $rows, 'check' ) );
		$this->assertSame( 'pass', $rows[1]['status'] );
		$status = \BuddyBot\Advisor\Cli\Commands::provider_status_data();
		$by     = array_column( $status, null, 'provider' );
		$this->assertSame( 'yes', $by['anthropic']['configured'] );
		$this->assertStringStartsWith( 'ok @ ', $by['anthropic']['last_test'] );
		$this->assertSame( 'no', $by['openai']['configured'] );
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], wp_json_encode( array( $rows, $status ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_in_force_refuses_save() {
		define( 'DPWAP_AI_KEY_OPENAI', 'sk-TEST-from-wp-config-000000000000' );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', 'openai', array( 'api_key' => AdapterKit::KEYS['openai'] ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'constant', $res->as_error()->get_error_data()['source'] );
		$res = $this->req( 'POST', 'openai', array() );
		$this->assertSame( 'constant', $res->get_data()['source'] );
		$this->assertStringNotContainsString( 'from-wp-config', wp_json_encode( $res->get_data() ) );
	}

	/**
	 * @covers-req AIP-011
	 */
	public function test_gemini_and_compat_key_save_delete_never_echo_the_key() {
		wp_set_current_user( $this->admin );
		$this->replay( 'gemini', array() );
		$seen = array();
		add_action(
			'dpwap_ai_security_event',
			function ( $code, $ctx ) use ( &$seen ) {
				$seen[] = array( $code, $ctx );
			},
			10,
			2
		);
		$res = $this->req( 'POST', 'gemini', array( 'api_key' => AdapterKit::KEYS['gemini'] ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['configured'] );
		$this->assertNotEmpty( $res->get_data()['warning'], 'static free-tier note' );
		$this->assertStringNotContainsString( AdapterKit::KEYS['gemini'], wp_json_encode( $res->get_data() ) );
		$this->assertSame( 200, $this->req( 'DELETE', 'gemini' )->get_status() );
		$this->assertContains( array( 'ai_key_saved', array( 'provider' => 'gemini' ) ), $seen );
		$this->assertContains( array( 'ai_key_deleted', array( 'provider' => 'gemini' ) ), $seen );

		$this->replay( 'compat', array() );
		$res = $this->req(
			'POST',
			'compat',
			array(
				'api_key'       => AdapterKit::KEYS['compat'],
				'base_url'      => 'https://8.8.8.8/v1',
				'label'         => 'My Router',
				'extra_headers' => array( 'X-Title' => 'secret-looking-value-is-not-echoed' ),
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertSame( array( 'X-Title' ), $d['settings']['extra_headers'], 'header names only' );
		$this->assertStringNotContainsString( AdapterKit::KEYS['compat'], wp_json_encode( $d ) );
		$this->assertStringNotContainsString( 'secret-looking-value', wp_json_encode( $d ) );
	}

	public function test_compat_validation_and_keyless_local_server() {
		wp_set_current_user( $this->admin );
		$this->replay( 'compat', array() );
		foreach (
			array(
				array( 'base_url' => 'http://8.8.8.8/v1' ),
				array( 'base_url' => 'http://169.254.169.254/v1', 'local_server' => true ),
				array( 'base_url' => 'https://8.8.8.8/v1?x=1' ),
				array( 'extra_headers' => array( 'Authorization' => 'Bearer x' ) ),
				array( 'schema_mode' => 'tools' ),
				array( 'terms_url' => 'http://example.org/terms' ),
				array( 'prices' => array( 'in' => -1, 'out' => 2 ) ),
			) as $body
		) {
			$res = $this->req( 'POST', 'compat', $body );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $body ) );
			$this->assertSame( 'dpwap_ai_invalid_param', $res->as_error()->get_error_code() );
		}
		( new Secret_Store() )->delete( 'provider:compat' );
		$res = $this->req(
			'POST',
			'compat',
			array(
				'base_url'     => 'http://127.0.0.1:11434/v1',
				'local_server' => true,
				'make_active'  => true,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['configured'] );
		$this->assertTrue( $res->get_data()['active'] );
	}

	public function test_wp_client_body_rules_and_hosted_not_routable() {
		wp_set_current_user( $this->admin );
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			$this->markTestSkipped( 'WordPress AI Client not present on this test site.' );
		}
		Bootstrap::container()->set(
			'providers',
			function () {
				return new Provider_Registry(
					new Catalogue(),
					function () {
						return \BuddyBot\Advisor\Tests\Doubles\FakeWpAiClientBuilder::provider( array( 'supported' => true ) )[0];
					}
				);
			}
		);
		$res = $this->req( 'POST', 'wp_client', array( 'api_key' => 'sk-TEST-x' ) );
		$this->assertSame( 400, $res->get_status() );
		$res = $this->req( 'POST', 'wp_client', array( 'enabled' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['enabled'] );
		$this->assertArrayNotHasKey( 'last4', $res->get_data() );
		$this->assertSame( 200, $this->req( 'DELETE', 'wp_client' )->get_status() );
		$this->assertFalse( get_option( Options::PROVIDER_SETTINGS )['wp_client']['enabled'] );
		$this->assertSame( 404, $this->req( 'POST', 'hosted', array() )->get_status() );
	}
}
