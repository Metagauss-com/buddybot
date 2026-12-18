<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Transport;
use BuddyBot\Advisor\Tests\NetworkGuard;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-059
 * @covers-req AIP-060
 * @covers-req AIP-063
 * @covers-req AIP-004
 * @covers-req NFR-026
 */
class TransportTest extends TestCase {

	/** @var array Queued responses: array|\WP_Error. */
	private $queue = array();

	/** @var array */
	private $calls = array();

	/** @var float[] */
	private $slept = array();

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options'] = array();
		NetworkGuard::reset();
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
		$this->queue = array();
		$this->calls = array();
		$this->slept = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_options'] = array();
		NetworkGuard::reset();
		parent::tear_down();
	}

	private function transport() {
		$client = new Client(
			null,
			function ( $url, $args ) {
				$this->calls[] = array( $url, $args );
				return array_shift( $this->queue );
			}
		);
		return new Transport(
			$client,
			function ( $s ) {
				$this->slept[] = $s;
			},
			function () {
				return 0.5;
			}
		);
	}

	private function http( $status, $headers = array(), $body = '{}' ) {
		return array( 'response' => array( 'code' => $status ), 'headers' => $headers, 'body' => $body );
	}

	private function send( $purpose = array() ) {
		return $this->transport()->send( 'anthropic', 'POST', 'https://api.example.test/v1', array( 'body' => '{"a":1}', 'timeout' => 500 ), $purpose + array( 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics' ) );
	}

	public function test_success_forces_kind_and_clamps_timeout() {
		$this->queue = array( $this->http( 200, array(), '{"ok":1}' ) );
		$r           = $this->send( array( 'kind' => 'google', 'service' => 'google_gsc' ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( Transport::MAX_TIMEOUT, $this->calls[0][1]['timeout'] );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_three_attempts_on_529_with_backoff() {
		$this->queue = array( $this->http( 529 ), $this->http( 529 ), $this->http( 529 ) );
		$e           = $this->send();
		$this->assertSame( Errors::OVERLOADED, $e->get_error_code() );
		$this->assertCount( 3, $this->calls );
		$this->assertSame( array( 2.5, 4.5 ), $this->slept );
	}

	public function test_429_then_success_honours_retry_after() {
		$this->queue = array( $this->http( 429, array( 'retry-after' => '7' ) ), $this->http( 200 ) );
		$r           = $this->send();
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( array( 7.0 ), $this->slept );
	}

	public function test_long_retry_after_is_returned_without_sleeping() {
		$this->queue = array( $this->http( 429, array( 'retry-after' => '45' ) ) );
		$e           = $this->send();
		$this->assertSame( Errors::RATE_LIMIT, $e->get_error_code() );
		$this->assertSame( 45, $e->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->slept );
		$this->assertCount( 1, $this->calls );
	}

	public function test_retry_after_capped_at_60() {
		$this->queue = array( $this->http( 503, array( 'retry-after' => '9999' ) ) );
		$e           = $this->send();
		$this->assertSame( Transport::RETRY_AFTER_CAP, $e->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->slept );
	}

	public function test_timeout_retried_once_only() {
		$this->queue = array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), $this->http( 200 ) );
		$e           = $this->send();
		$this->assertSame( Errors::TIMEOUT, $e->get_error_code() );
		$this->assertCount( 2, $this->calls );
		$this->assertCount( 1, $this->slept );
	}

	public function test_401_never_retried() {
		$this->queue = array( $this->http( 401 ), $this->http( 200 ) );
		$this->assertSame( Errors::AUTH, $this->send()->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_consent_required_passes_through_as_not_consented() {
		ConsentGate::revoke( 1 );
		$this->queue = array( $this->http( 200 ) );
		$e           = $this->send();
		$this->assertSame( Errors::NOT_CONSENTED, $e->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_forbidden_tools_refused_not_retried() {
		$this->queue = array( $this->http( 200 ) );
		$e           = $this->transport()->send( 'anthropic', 'POST', 'https://api.example.test/v1', array( 'body' => '{"tools":[]}' ), array( 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics' ) );
		$this->assertSame( Errors::INTERNAL, $e->get_error_code() );
		$this->assertSame( 'forbidden_tools', $e->get_error_data()['raw_code'] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_custom_classifier() {
		$this->queue = array( $this->http( 200, array(), '{"error":"overloaded"}' ), $this->http( 200 ) );
		$t           = $this->transport();
		$r           = $t->send(
			'anthropic',
			'POST',
			'https://api.example.test/v1',
			array(),
			array( 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics' ),
			function ( $resp, $provider ) {
				return false !== strpos( $resp['body'], 'overloaded' ) ? Errors::make( Errors::OVERLOADED, $provider ) : null;
			}
		);
		$this->assertSame( 200, $r['status'] );
		$this->assertCount( 2, $this->calls );
	}
}
