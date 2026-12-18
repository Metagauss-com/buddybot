<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';
require_once __DIR__ . '/GoogleStubSources.php';

use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Google\Errors;
use BuddyBot\Advisor\Google\Ga4_Query;
use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Google\Source_Status;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\ErrorCatalogue;

/**
 * Contract, manager and transport.
 *
 * @covers-req GOO-001
 * @covers-req GOO-002
 * @covers-req GOO-003
 * @covers-req GOO-004
 * @covers-req GOO-005
 * @covers-req GOO-006
 * @covers-req GOO-016
 * @covers-req GOO-063
 * @covers-req GOO-084
 * @covers-req NFR-020
 * @covers-req TST-052
 */
class GoogleSourcesTest extends GoogleTestCase {

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_google_sources_registry' );
		parent::tear_down();
	}

	private function w() {
		return new Window( '2026-11-01', '2026-11-28', 'W0' );
	}

	public function test_window_validation() {
		$this->assertSame( 28, $this->w()->days() );
		foreach ( array( array( '2026-02-30', '2026-03-01' ), array( '2026-03-02', '2026-03-01' ), array( 'x', '2026-03-01' ) ) as $bad ) {
			$this->assertNull( Window::try_make( $bad[0], $bad[1] ) );
		}
		$this->expectException( \InvalidArgumentException::class );
		new Window( '2026-01-01', '2026-01-02', 'nope' );
	}

	public function test_every_registered_source_implements_contract_and_never_throws() {
		$m = new Source_Manager();
		$this->assertSame( array( 'internal', 'csv', 'sitekit', 'service_account' ), $m->ids() );
		foreach ( $m->ids() as $id ) {
			$s = $m->get( $id );
			$this->assertInstanceOf( GoogleSource::class, $s );
			$this->assertSame( $id, $s->id() );
			$this->assertInstanceOf( Source_Status::class, $s->status() );
			$r = $s->fetch_ga4_report( $this->w(), new Ga4_Query() );
			$this->assertTrue( $r instanceof Row_Set || $r instanceof \WP_Error, $id );
			$r = $s->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
			$this->assertTrue( $r instanceof Row_Set || $r instanceof \WP_Error, $id );
		}
		$this->assertSame( 'dpwap_ai_google_not_supported', $m->get( 'internal' )->fetch_search_analytics( $this->w(), array(), 1 )->get_error_code() );
	}

	public function test_forced_exception_becomes_internal_error() {
		$m = new Source_Manager(
			function () {
				return new ThrowingSource();
			}
		);
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'internal' ), false );
		$r = $m->fetch_search_analytics( $this->w(), array( 'page' ), 1 );
		$this->assertSame( 'dpwap_ai_google_internal', $r->get_error_code() );
		$this->assertSame( 'AI-GOO-006', ErrorCatalogue::for_code( 'dpwap_ai_google_internal' ) );
		$this->assertSame( 'AI-SYS-099', ErrorCatalogue::for_code( 'google_not_supported' ) );
	}

	public function test_active_and_set_active() {
		$m = new Source_Manager();
		$this->assertNull( $m->active( 'gsc' ) );
		$this->assertTrue( $m->set_active( 'gsc', 'sitekit' ) );
		$this->assertSame( 'sitekit', $m->active( 'gsc' )->id() );
		$this->assertInstanceOf( \WP_Error::class, $m->set_active( 'gsc', 'nope' ) );
		$this->assertInstanceOf( \WP_Error::class, $m->set_active( 'gsc', 'internal' ) );
		$this->assertInstanceOf( \WP_Error::class, $m->set_active( 'wp', 'csv' ) );
		Source_Manager::forget( 'sitekit' );
		$this->assertSame( array(), Source_Manager::active_map() );
	}

	public function test_chain_order_and_relay_never_registered() {
		add_filter(
			'dpwap_ai_google_sources_registry',
			function ( $r ) {
				$r['oauth_relay'] = \BuddyBot\Advisor\Google\Internal_Source::class;
				$r['Bad Id']      = \BuddyBot\Advisor\Google\Internal_Source::class;
				$r['notasource']  = \stdClass::class;
				return $r;
			}
		);
		$m = new Source_Manager();
		$this->assertSame( 'disabled', Source_Manager::RELAY_STATUS );
		$this->assertNotContains( 'oauth_relay', $m->ids() );
		$this->assertNotContains( 'notasource', $m->ids() );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'service_account' ), false );
		$ids = array_map(
			function ( $s ) {
				return $s->id();
			},
			$m->chain( 'gsc' )
		);
		$this->assertSame( array( 'service_account', 'internal' ), $ids, 'no CSV import -> fallback internal' );
		update_option( Options::GOOGLE_FALLBACK, 'csv', false );
		$m2  = new Source_Manager();
		$ids = array_map(
			function ( $s ) {
				return $s->id();
			},
			$m2->chain( 'gsc' )
		);
		$this->assertSame( array( 'service_account', 'csv', 'internal' ), $ids );
	}

	public function test_transient_error_returned_non_transient_moves_on() {
		$calls = array();
		$make  = function ( $code ) use ( &$calls ) {
			return new StubSource( $code, $calls );
		};
		$m     = new Source_Manager(
			function ( $class, $id ) use ( $make ) {
				return 'service_account' === $id ? $make( 'google_rate_limit' ) : ( 'csv' === $id ? $make( 'rows' ) : new \BuddyBot\Advisor\Google\Internal_Source() );
			}
		);
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'service_account' ), false );
		update_option( Options::GOOGLE_FALLBACK, 'csv', false );
		$r = $m->fetch_search_analytics( $this->w(), array( 'page' ), 1 );
		$this->assertSame( 'dpwap_ai_google_rate_limit', $r->get_error_code(), 'transient goes back to the caller' );
		$this->assertSame( array( 'google_rate_limit' ), $calls );

		$calls = array();
		$m     = new Source_Manager(
			function ( $class, $id ) use ( &$calls ) {
				return 'service_account' === $id ? new StubSource( 'sitekit_incompatible', $calls ) : ( 'csv' === $id ? new StubSource( 'rows', $calls ) : new \BuddyBot\Advisor\Google\Internal_Source() );
			}
		);
		$r = $m->fetch_search_analytics( $this->w(), array( 'page' ), 1 );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertSame( 'csv', $r->source, 'caller learns which source answered' );
	}

	public function test_rung_b_only_works_with_zero_network() {
		$m = new Source_Manager();
		$r = $m->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'internal', $r->get_error_data()['source'] );
		$this->assertTrue( $m->get( 'internal' )->is_available() );
		$this->assertSame( 'connected', $m->get( 'internal' )->status()->state );
	}

	public function test_transport_error_matrix() {
		$t = $this->transport( array() );
		$cases = array(
			array( 401, array( 'error' => array( 'status' => 'UNAUTHENTICATED' ) ), 'google_auth' ),
			array( 400, array( 'error' => 'invalid_grant' ), 'google_invalid_grant' ),
			array( 403, array( 'error' => array( 'errors' => array( array( 'reason' => 'accessNotConfigured' ) ) ) ), 'google_api_disabled' ),
			array( 403, array( 'error' => array( 'status' => 'PERMISSION_DENIED', 'details' => array( array( 'reason' => 'SERVICE_DISABLED' ) ) ) ), 'google_api_disabled' ),
			array( 403, array( 'error' => array( 'status' => 'PERMISSION_DENIED' ) ), 'google_forbidden' ),
			array( 403, array( 'error' => array( 'errors' => array( array( 'reason' => 'rateLimitExceeded' ) ) ) ), 'google_rate_limit' ),
			array( 429, array(), 'google_rate_limit' ),
			array( 503, array(), 'google_server' ),
			array( 500, array( 'error' => array( 'errors' => array( array( 'reason' => 'backendError' ) ) ) ), 'google_server' ),
		);
		foreach ( $cases as $c ) {
			$e = $t->classify( $c[0], $c[1], array() );
			$this->assertSame( $c[2], Errors::code( $e ), wp_json_encode( $c ) );
			$this->assertSame( in_array( $c[2], Errors::TRANSIENT, true ), $e->get_error_data()['retryable'] );
		}
		$this->assertNull( $t->classify( 200, array(), array() ) );
		$e = $t->classify( 429, array(), array( 'Retry-After' => '30' ) );
		$this->assertSame( 30, $e->get_error_data()['retry_after'] );
	}

	public function test_transport_at_most_one_inline_retry_and_no_sleep() {
		$r503 = array(
			'http' => array(
				'status'  => 503,
				'headers' => array( 'retry-after' => '1' ),
				'body'    => '{}',
			),
		);
		$t    = $this->transport( array( $r503, $r503, $r503 ) );
		$res  = $t->send( 'GET', 'https://www.googleapis.com/webmasters/v3/sites', array(), 'google_gsc', array( 'gsc' ) );
		$this->assertSame( 'dpwap_ai_google_server', $res->get_error_code() );
		$this->assertCount( 2, $this->kit->calls );
		$t   = $this->transport( array( array( 'http' => array( 'status' => 429, 'headers' => array( 'retry-after' => '30' ), 'body' => '{}' ) ) ) );
		$res = $t->send( 'GET', 'https://www.googleapis.com/webmasters/v3/sites', array(), 'google_gsc', array( 'gsc' ) );
		$this->assertCount( 1, $this->kit->calls, 'long Retry-After -> no inline retry' );
		$this->assertSame( 30, $res->get_error_data()['retry_after'] );
		$src = file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Google/Google_Transport.php' );
		$this->assertDoesNotMatchRegularExpression( '/\b(u?sleep)\s*\(/', $src );
	}

	public function test_transport_network_and_consent() {
		foreach ( array( 'timeout', 'network' ) as $n ) {
			$t   = $this->transport( \BuddyBot\Advisor\Tests\Doubles\AdapterKit::items( self::fx( $n ) ) );
			$res = $t->send( 'GET', 'https://www.googleapis.com/webmasters/v3/sites', array(), 'google_gsc', array( 'gsc' ) );
			$this->assertSame( 'dpwap_ai_google_server', $res->get_error_code() );
			$this->assertSame( 'network', $res->get_error_data()['raw_code'] );
		}
		delete_option( Options::CONSENT );
		$t   = $this->transport( array( array( 'http' => array( 'status' => 200, 'body' => '{}' ) ) ) );
		$res = $t->send( 'GET', 'https://www.googleapis.com/webmasters/v3/sites', array(), 'google_gsc', array( 'gsc' ) );
		$this->assertSame( 'dpwap_ai_not_consented', $res->get_error_code() );
		$this->assertCount( 0, $this->kit->calls, 'no transport call without consent' );
	}

	public function test_transport_log_line_has_no_query_header_or_body() {
		$t = $this->transport( array( array( 'http' => array( 'status' => 200, 'body' => '{"rows":[]}' ) ) ) );
		$t->send( 'POST', 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aexample.test/searchAnalytics/query?x=secretq', array( 'headers' => array( 'Authorization' => 'Bearer ya29.TEST-access-token-0000' ), 'body' => array( 'a' => 1 ) ), 'google_gsc', array( 'gsc' ) );
		$this->assertCount( 1, $this->log->lines );
		list( $level, $msg, $ctx ) = $this->log->lines[0];
		$this->assertSame( 'info', $level );
		$this->assertSame( 'google', $ctx['channel'] );
		$this->assertSame( '/webmasters/v3/sites/{site}/searchAnalytics/query', $ctx['path'] );
		$flat = wp_json_encode( $this->log->lines );
		$this->assertStringNotContainsString( 'secretq', $flat );
		$this->assertStringNotContainsString( 'example.test', $flat );
		$this->assert_no_secret( $flat );
		$this->assertSame( 'application/json', $this->kit->calls[0][1]['headers']['Content-Type'] );
	}
}

