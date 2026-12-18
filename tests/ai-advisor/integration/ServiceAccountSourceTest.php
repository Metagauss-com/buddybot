<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Google\Errors;
use BuddyBot\Advisor\Google\Ga4_Query;
use BuddyBot\Advisor\Google\Jwt;
use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Service_Account_Source;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * @covers-req GOO-020
 * @covers-req GOO-021
 * @covers-req GOO-022
 * @covers-req GOO-023
 * @covers-req GOO-024
 * @covers-req GOO-025
 * @covers-req GOO-026
 * @covers-req GOO-083
 * @covers-req NFR-013
 */
class ServiceAccountSourceTest extends GoogleTestCase {

	private function w() {
		return new Window( '2026-11-01', '2026-11-28', 'W0' );
	}

	private function b64d( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
	}

	public function test_jwt_structure_and_signature() {
		$this->need_openssl();
		$claims = array(
			'iss' => 'buddybot-test@example-project.iam.gserviceaccount.com',
			'aud' => Service_Account_Source::TOKEN_URL,
			'iat' => self::NOW,
			'exp' => self::NOW + 3600,
		);
		$jwt    = Jwt::sign( $claims, self::key_pair()[0] );
		$parts  = explode( '.', $jwt );
		$this->assertCount( 3, $parts );
		foreach ( $parts as $p ) {
			$this->assertDoesNotMatchRegularExpression( '/[=+\/]/', $p );
		}
		$this->assertSame( array( 'alg' => 'RS256', 'typ' => 'JWT' ), json_decode( $this->b64d( $parts[0] ), true ) );
		$this->assertSame( $claims, json_decode( $this->b64d( $parts[1] ), true ) );
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], $this->b64d( $parts[2] ), self::public_key(), OPENSSL_ALGO_SHA256 ) );
		Jwt::override_openssl_check_for_tests(
			function () {
				return false;
			}
		);
		$this->assertSame( 'dpwap_ai_openssl_missing', Jwt::sign( $claims, 'x' )->get_error_code() );
	}

	public function test_validate_json_cases() {
		$ok = Service_Account_Source::validate_json( $this->sa_json() );
		$this->assertIsString( $ok );
		$this->assertSame( Service_Account_Source::KEEP, array_keys( json_decode( $ok, true ) ) );
		$extra = Service_Account_Source::validate_json( $this->sa_json( 'sa_extra_fields' ) );
		$this->assertStringNotContainsString( 'universe_domain', $extra );
		$this->assertStringNotContainsString( 'private_key_id', $extra );
		foreach ( array( 'sa_wrong_token_uri' => 'token_uri', 'sa_not_service_account' => 'type', 'sa_oversize' => 'too_long' ) as $f => $why ) {
			$e = Service_Account_Source::validate_json( $this->sa_json( $f ) );
			$this->assertSame( 'dpwap_ai_sa_invalid', $e->get_error_code(), $f );
			$this->assertSame( $why, $e->get_error_data()['raw_code'] );
			$this->assert_no_secret( $e->get_error_data(), $f );
		}
		$bad                 = json_decode( $this->sa_json(), true );
		$bad['client_email'] = 'x@gmail.com';
		$this->assertSame( 'client_email', Service_Account_Source::validate_json( wp_json_encode( $bad ) )->get_error_data()['raw_code'] );
		$this->assertSame( 'not_json', Service_Account_Source::validate_json( '[[[[[[[[1]]]]]]]]' )->get_error_data()['raw_code'] );
	}

	public function test_save_stores_encrypted_and_constant_refuses() {
		$src = $this->sa_source( array(), false );
		$this->assertTrue( $src->save( $this->sa_json() ) );
		$raw = get_option( Secret_Store::option_for( 'google:sa' ) );
		$this->assert_no_secret( $raw, 'stored envelope' );
		$this->assertTrue( $src->is_available() );
		$this->assertSame( 'bud***@example-project.iam.gserviceaccount.com', $src->public_info()['client_email_masked'] );
		$this->assertSame( 'buddybot-test-project', $src->public_info()['project_id'] );
	}

	public function test_token_cached_encrypted_and_reused_with_family_scopes() {
		$fx  = self::fx( 'sa_query_ok' );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'service_account' ), false );
		$src = $this->sa_source( array_merge( AdapterKit::items( $fx ), AdapterKit::items( array( 'http_sequence' => array_slice( $fx['http_sequence'], 1 ) ) ) ) );
		$r   = $src->fetch_search_analytics( $this->w(), array( 'page', 'query' ), 100 );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertSame( '', $this->kit->sequence_mismatch( $fx ) );
		parse_str( $this->kit->calls[0][1]['body'], $form );
		$this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type'] );
		$claims = json_decode( $this->b64d( explode( '.', $form['assertion'] )[1] ), true );
		$this->assertSame( 'https://www.googleapis.com/auth/webmasters.readonly', $claims['scope'] );
		$this->assertSame( $claims['iat'] + 3600, $claims['exp'] );
		$this->assertSame( 'https://oauth2.googleapis.com/token', $claims['aud'] );
		$env = get_transient( Options::TRANSIENT_SA_TOKEN );
		$this->assertIsString( $env );
		$this->assert_no_secret( $env, 'token transient' );
		$this->assertSame( 'Bearer ya29.TEST-access-token-000000000000', $this->kit->calls[1][1]['headers']['Authorization'] );
		// Second fetch reuses the cached token: no token call.
		$src->fetch_search_analytics( $this->w(), array( 'page', 'query' ), 100 );
		$this->assertCount( 3, $this->kit->calls );
		$this->assertStringEndsWith( '/searchAnalytics/query', $this->kit->calls[2][0] );
		$this->assertStringContainsString( '/sites/sc-domain%3Aexample.test/', $this->kit->calls[2][0] );
		// Rows: PII query dropped, 8.2 keys only.
		$this->assertCount( 2, $r );
		$this->assertSame( 1, $r->meta['pii_dropped'] );
		$this->assertSame( Row_Set::KEYS, array_keys( $r->rows[0] ) );
		$this->assert_no_secret( $this->log->lines, 'log' );
	}

	public function test_paging_and_empty() {
		$src = $this->sa_source( AdapterKit::items( self::fx( 'sa_query_paged' ) ) );
		$r   = $src->fetch_search_analytics( $this->w(), array( 'page', 'query' ), 2 );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertTrue( $r->truncated );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'sa_query_empty' ) ) );
		$this->assertSame( 'dpwap_ai_no_data', $src->fetch_search_analytics( $this->w(), array( 'page' ), 10 )->get_error_code() );
	}

	public function test_error_fixtures() {
		$map = array(
			'api_disabled_403'           => 'google_api_disabled',
			'forbidden_403'              => 'google_forbidden',
			'rate_limit_429_retry_after' => 'google_rate_limit',
			'server_503'                 => 'google_server',
			'token_invalid_grant'        => 'google_invalid_grant',
		);
		foreach ( $map as $f => $code ) {
			delete_transient( Options::TRANSIENT_SA_TOKEN );
			$src = $this->sa_source( AdapterKit::items( self::fx( $f ) ) );
			$e   = $src->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
			$this->assertSame( $code, Errors::code( $e ), $f );
			$this->assertSame( 'service_account', $e->get_error_data()['source'] );
			$this->assert_no_secret( $e->get_error_data(), $f );
		}
		$this->assertNotSame( 'clock_skew', $e->get_error_data()['raw_code'] );
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'token_invalid_grant_clock_skew' ) ) );
		$e   = $src->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'clock_skew', $e->get_error_data()['raw_code'] );
		$this->assertSame( 'check_server_time', $e->get_error_data()['fix'] );
	}

	public function test_ga4_report_and_id_validation() {
		$src = $this->sa_source( AdapterKit::items( self::fx( 'ga4_report_ok' ) ) );
		$r   = $src->fetch_ga4_report( $this->w(), new Ga4_Query() );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertCount( 2, $r );
		$this->assertSame( '/a/', $r->rows[0]['page_url'] );
		$this->assertEquals( 120, $r->rows[0]['extra']['screenPageViews'] );
		$this->assertTrue( $r->meta['subject_to_thresholding'] );
		$this->assertSame( 39989, $r->meta['property_quota']['tokensPerHour']['remaining'] );
		$this->assertTrue( $r->truncated );
		$body = $this->kit->body( 1 );
		$this->assertFalse( $body['keepEmptyRows'] );
		$this->assertTrue( $body['returnPropertyQuota'] );
		$this->assertStringEndsWith( '/properties/123456789:runReport', $this->kit->calls[1][0] );
		update_option( Options::GOOGLE, array( 'ga4_property_id' => '12/../34' ), false );
		$this->assertSame( 'no_property', $src->fetch_ga4_report( $this->w(), new Ga4_Query() )->get_error_data()['raw_code'] );
		$this->assertFalse( Service_Account_Source::valid_ga4_id( '123456789012345678901' ) );
	}

	public function test_connection_test_steps() {
		$fx    = self::fx( 'sites_list_ok' );
		$q     = self::fx( 'sa_query_ok' )['http_sequence'][1];
		$ga0   = self::fx( 'ga4_zero_rows' )['http_sequence'][1];
		$items = AdapterKit::items( array( 'http_sequence' => array( $fx['http_sequence'][0], $fx['http_sequence'][1], $q, $ga0 ) ) );
		$src   = $this->sa_source( $items );
		$c     = $src->test_connection( array( 'gsc', 'ga4' ) );
		$this->assertSame( array( 'token', 'gsc_sites', 'gsc_query', 'ga4_report' ), array_map( function ( $x ) { return $x->id; }, $c ) ); // phpcs:ignore
		$this->assertSame( array( 'pass', 'pass', 'pass', 'warn' ), array_map( function ( $x ) { return $x->status; }, $c ) ); // phpcs:ignore
		$this->assertSame( 1, $this->kit->body( 2 )['rowLimit'] );
		$cached = get_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . 'service_account' );
		$this->assertCount( 4, $cached['checks'] );
		$this->assert_no_secret( $cached );
		// Token failure: other steps skipped.
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'token_invalid_grant' ) ) );
		$c   = $src->test_connection( array( 'gsc' ) );
		$this->assertSame( 'fail', $c[0]->status );
		$this->assertSame( 'skip', $c[1]->status );
		$this->assertSame( 'needs_reauth', $src->status()->state );
		// Missing property.
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'sites_list_missing_property' ) ) );
		$c   = $src->test_connection( array( 'gsc' ) );
		$this->assertSame( 'fail', $c[1]->status );
	}

	public function test_list_properties_filter_and_ga4_manual() {
		$src = $this->sa_source( AdapterKit::items( self::fx( 'account_summaries_ok' ) ) );
		$p   = $src->list_properties();
		$this->assertIsArray( $p, is_wp_error( $p ) ? $p->get_error_code() . wp_json_encode( $p->get_error_data() ) . count( $this->kit->calls ) : '' );
		$ids = array_column( array_filter( $p, 'is_array' ), 'id' );
		$this->assertSame( 'sc-domain:example.test', $ids[0], 'domain property first' );
		$this->assertContains( 'https://example.test/', $ids );
		$this->assertNotContains( 'https://other.test/', $ids );
		$this->assertNotContains( 'sc-domain:example.test.evil', $ids );
		$this->assertNotContains( 'https://example.test/blog/', $ids, 'unverified user dropped' );
		$this->assertContains( '123456789', $ids );
		$this->assertNotContains( 'bad-id', $ids );
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'account_summaries_api_disabled' ) ) );
		$p   = $src->list_properties();
		$this->assertTrue( $p['ga4_manual'] );
	}

	public function test_disconnect_wipes_secret_and_transients() {
		$src = $this->sa_source( AdapterKit::items( self::fx( 'sa_query_ok' ) ) );
		$src->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		set_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . 'service_account', array( 'checks' => array() ), 600 );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'service_account', 'ga4' => 'sitekit' ), false );
		$src->disconnect();
		$this->assertSame( 'missing', ( new Secret_Store() )->status( 'google:sa' ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SA_TOKEN ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . 'service_account' ) );
		$this->assertSame( array( 'ga4' => 'sitekit' ), Source_Manager::active_map() );
	}

	public function test_no_consent_no_call() {
		delete_option( Options::CONSENT );
		$src = $this->sa_source( AdapterKit::items( self::fx( 'sa_query_ok' ) ) );
		$this->assertSame( 'dpwap_ai_not_consented', $src->fetch_search_analytics( $this->w(), array( 'page' ), 10 )->get_error_code() );
		$this->assertCount( 0, $this->kit->calls );
	}
}
