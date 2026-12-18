<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/LoggerIntegrationTestCase.php';

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * @covers-req LOG-063
 * @covers-req TST-026
 */
class EventListenerTest extends LoggerIntegrationTestCase {

	public function external( $is, $host ) {
		return '192.0.2.10' === $host ? true : $is;
	}

	public function test_consent_block_logged_on_security_channel() {
		try {
			ConsentGate::assert( 'anthropic', array( 'titles' ), 'titles_urls_metrics' );
			$this->fail( 'no throw' );
		} catch ( ConsentRequired $e ) {
			$this->assertSame( 'missing', $e->reason );
		}
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 300, $rows[0]['level'] );
		$this->assertSame( 'security', $rows[0]['channel'] );
		$this->assertSame( 'AI-RUN-008', $rows[0]['code'] );
		$this->assertSame( 'missing', $rows[0]['context']['reason'] );
		$this->assertSame( 'consent_blocked', $rows[0]['context']['event'] );
	}

	public function test_invalid_capability_filter_logged() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$bad   = function () {
			return 'dpwap_ai_manage';
		};
		add_filter( 'dpwap_ai_capability', $bad );
		user_can( $admin, Capabilities::MANAGE );
		remove_filter( 'dpwap_ai_capability', $bad );
		$rows = $this->rows();
		$this->assertNotEmpty( $rows );
		$this->assertSame( 'AI-SYS-017', $rows[0]['code'] );
		$this->assertSame( 'capability_filter_invalid', $rows[0]['context']['event'] );
	}

	public function test_http_response_logged_only_in_debug_without_query_headers_or_body() {
		NetworkGuard::reset();
		add_filter( 'http_request_host_is_external', array( $this, 'external' ), 10, 2 );
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
		NetworkGuard::respond( '#^https://192\.0\.2\.10/#', array( 'response' => array( 'code' => 200 ), 'body' => '{"secret_body":"x"}', 'headers' => array( 'set-cookie' => 'abc' ) ) );
		$purpose = array( 'service' => 'anthropic', 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics', 'kind' => 'ai' );
		$url     = 'https://192.0.2.10/v1/messages?key=AIzaSyTEST0123456789abcdefghijklmnopq';
		( new Client() )->request( 'POST', $url, array( 'body' => '{}' ), $purpose );
		$this->assertSame( array(), $this->rows(), 'debug off: nothing logged' );

		DebugWindow::start( '15m', 1 );
		( new Client() )->request( 'POST', $url, array( 'body' => '{}' ), $purpose );
		remove_filter( 'http_request_host_is_external', array( $this, 'external' ), 10 );
		NetworkGuard::reset();
		$debug = array_values(
			array_filter(
				$this->rows(),
				function ( $r ) {
					return 100 === $r['level'];
				}
			)
		);
		$this->assertCount( 1, $debug );
		$this->assertSame( 'provider', $debug[0]['channel'] );
		$this->assertSame( 'https://192.0.2.10/v1/messages', $debug[0]['context']['url'] );
		$this->assertSame( array( 'service', 'http_status', 'duration_ms', 'url' ), array_keys( $debug[0]['context'] ) );
		$json = wp_json_encode( $debug );
		$this->assertStringNotContainsString( 'AIza', $json );
		$this->assertStringNotContainsString( 'secret_body', $json );
		$this->assertStringNotContainsString( 'set-cookie', $json );
	}
}
