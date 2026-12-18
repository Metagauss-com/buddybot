<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Google\Csv_Importer;
use BuddyBot\Advisor\Google\Search_Logger;
use BuddyBot\Advisor\Google\Service_Account_Source;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Uninstaller;

/**
 * REST routes, zero network, front boot, uninstall.
 *
 * @covers-req GOO-004
 * @covers-req GOO-020
 * @covers-req GOO-070
 * @covers-req NFR-013
 * @covers-req NFR-016
 * @covers-req TST-052
 * @covers-req DAT-141
 */
class GoogleConnectionsRouteTest extends GoogleTestCase {

	private $admin;

	private $context;

	private $http = 0;

	public function count_http( $pre ) {
		++$this->http;
		return $pre;
	}

	public function set_up() {
		parent::set_up();
		$this->context             = Bootstrap::context();
		$GLOBALS['wp_rest_server'] = null;
		do_action( 'rest_api_init', rest_get_server() );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		Bootstrap::container()->set( 'google.csv', fn() => new Csv_Importer( 'is_readable' ) );
		Bootstrap::container()->set( 'google.sources', fn() => new Source_Manager() );
		add_filter( 'pre_http_request', array( $this, 'count_http' ) );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'count_http' ) );
		$this->assertSame( 0, $this->http, 'zero HTTP requests' );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		Bootstrap::reset_for_tests();
		Bootstrap::run( '' === $this->context ? 'front' : $this->context );
		parent::tear_down();
	}

	private function req( $method, $path, $body = null, $nonce = true, $files = null, $query = array() ) {
		$r = new \WP_REST_Request( $method, '/dpwap-ai/v1/connections/google/' . $path );
		if ( null !== $files ) {
			$r->set_file_params( $files );
			$r->set_body_params( (array) $body );
		} elseif ( null !== $body ) {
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

	private function csv_file( $name ) {
		$p = dirname( __DIR__ ) . '/fixtures/google/csv/' . $name;
		return array(
			'file' => array(
				'name'     => $name,
				'tmp_name' => $p,
				'size'     => filesize( $p ),
				'error'    => 0,
			),
		);
	}

	public function test_permissions_nonce_and_app_password() {
		$this->assertContains( $this->req( 'POST', 'detect', array() )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( 'POST', 'detect' ), array( 'POST', 'service-account' ), array( 'POST', 'csv' ), array( 'POST', 'test' ), array( 'POST', 'property' ), array( 'DELETE', 'service_account' ) ) as $r ) {
			$this->assertSame( 403, $this->req( $r[0], $r[1], array() )->get_status(), $r[1] );
		}
		wp_set_current_user( $this->admin );
		$this->assertSame( 'dpwap_ai_cookie_required', $this->req( 'POST', 'detect', array(), false )->as_error()->get_error_code() );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$this->assertSame( 'dpwap_ai_cookie_required', $this->req( 'POST', 'service-account', array( 'json' => '{}' ) )->as_error()->get_error_code() );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		$this->assertSame( 404, $this->req( 'POST', 'relay/start', array() )->get_status(), 'relay/start not registered' );
	}

	public function test_detect_without_site_kit_and_without_consent() {
		wp_set_current_user( $this->admin );
		delete_option( Options::CONSENT );
		$res = $this->req( 'POST', 'detect', array() );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'installed' => false, 'active' => false, 'connected' => false, 'modules' => array() ), $res->get_data()['site_kit'] );
	}

	public function test_service_account_save_never_echoes_key_and_delete() {
		wp_set_current_user( $this->admin );
		$json = $this->sa_json();
		$res  = $this->req( 'POST', 'service-account', array( 'json' => $json ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assert_no_secret( $res->get_data(), 'response' );
		$this->assertSame( 'stored', $res->get_data()['source'] );
		$this->assertSame( 'buddybot-test-project', $res->get_data()['project_id'] );
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Secret_Store::option_for( 'google:sa' ) ) );
		$this->assertNotEmpty( $raw );
		$this->assertStringNotContainsString( 'BEGIN PRIVATE KEY', $raw );
		$bad = $this->req( 'POST', 'service-account', array( 'json' => $this->sa_json( 'sa_wrong_token_uri' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'token_uri', $bad->get_data()['data']['reason'] );
		$this->assert_no_secret( $bad->get_data() );
		$this->assertSame( 400, $this->req( 'POST', 'service-account', array(), true, null, array( 'json' => 'x' ) )->get_status() );
		set_transient( Options::TRANSIENT_SA_TOKEN, 'x', 600 );
		$del = $this->req( 'DELETE', 'service_account' );
		$this->assertSame( array( 'deleted' => true, 'revoked' => false ), $del->get_data() );
		$this->assertSame( 'missing', ( new Secret_Store() )->status( 'google:sa' ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SA_TOKEN ) );
	}

	public function test_csv_preview_commit_and_property() {
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', 'csv', array( 'mode' => 'preview' ), true, $this->csv_file( 'gsc_export_en.zip' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 6, $res->get_data()['rows'] );
		$this->assertStringNotContainsString( 'fixtures', wp_json_encode( $res->get_data() ), 'no file path' );
		$this->assertNotFalse( get_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . $this->admin ) );
		$c = $this->req( 'POST', 'csv', array( 'mode' => 'commit' ) );
		$this->assertSame( 6, $c->get_data()['rows'] );
		$this->assertFalse( get_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . $this->admin ) );
		$this->assertTrue( ( new SnapshotRepository() )->has_source( 'csv' ) );
		$this->assertSame( 400, $this->req( 'POST', 'csv', array( 'mode' => 'x' ) )->get_status() );
		$this->assertSame( 'missing_range', $this->req( 'POST', 'csv', array(), true, $this->csv_file( 'queries_only.csv' ) )->get_data()['data']['reason'] );
		// Property: format only while the source is not connected.
		$this->assertSame( 400, $this->req( 'POST', 'property', array( 'gsc_property' => 'ftp://x' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', 'property', array( 'ga4_property_id' => '12a' ) )->get_status() );
		$ok = $this->req( 'POST', 'property', array( 'gsc_property' => 'sc-domain:example.test', 'ga4_property_id' => '123456789' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( array( 'gsc_property' => 'sc-domain:example.test', 'ga4_property_id' => '123456789' ), Service_Account_Source::settings() );
		$this->assertSame( array( 'gsc' => 'service_account', 'ga4' => 'service_account' ), Source_Manager::active_map() );
	}

	public function test_csv_413() {
		wp_set_current_user( $this->admin );
		$big = wp_tempnam( 'dpwap-big' );
		file_put_contents( $big, str_repeat( 'x', Csv_Importer::MAX_BYTES + 10 ) );
		$res = $this->req(
			'POST',
			'csv',
			array(),
			true,
			array(
				'file' => array(
					'name'     => 'big.csv',
					'tmp_name' => $big,
					'size'     => filesize( $big ),
					'error'    => 0,
				),
			)
		);
		unlink( $big );
		$this->assertSame( 413, $res->get_status() );
	}

	public function test_rate_limit() {
		wp_set_current_user( $this->admin );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->req( 'POST', 'detect', array() );
		}
		$this->assertSame( 429, $this->req( 'POST', 'detect', array() )->get_status() );
	}

	public function test_front_boot_constructs_no_source_and_no_logger_hook() {
		Bootstrap::reset_for_tests();
		remove_all_actions( 'template_redirect' );
		Bootstrap::run( 'front' );
		$c     = Bootstrap::container();
		$built = array();
		foreach ( array( 'google.sources', 'google.transport', 'google.csv' ) as $id ) {
			$this->assertTrue( $c->has( $id ) );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		$this->assertSame( array(), $built );
		$this->assertFalse( has_action( 'template_redirect', array( Search_Logger::class, 'on_template_redirect' ) ) );
	}

	public function test_uninstall_flags() {
		$this->assertTrue( ( new Secret_Store() )->set( 'google:sa', (string) Service_Account_Source::validate_json( $this->sa_json() ) )->ok );
		set_transient( Options::TRANSIENT_SA_TOKEN, 'x', 600 );
		set_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE, array(), 600 );
		set_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . '1', array(), 600 );
		update_option( Options::GOOGLE_FALLBACK, 'csv', false );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'csv' ), false );
		update_option( 'buddybot_settings_probe', 'keep', false );
		Uninstaller::purge_site( false );
		$this->assertSame( 'missing', ( new Secret_Store() )->status( 'google:sa' ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SA_TOKEN ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . '1' ) );
		$this->assertSame( 'csv', get_option( Options::GOOGLE_FALLBACK ), 'flag 0 keeps settings' );
		Uninstaller::purge_site( true );
		$this->assertFalse( get_option( Options::GOOGLE_FALLBACK ) );
		$this->assertFalse( get_option( Options::GOOGLE_SOURCES ) );
		$this->assertSame( 'keep', get_option( 'buddybot_settings_probe' ), 'old buddybot data untouched' );
		delete_option( 'buddybot_settings_probe' );
	}
}
