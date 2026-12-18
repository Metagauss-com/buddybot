<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Uses a TEST-NET-1 IP literal (192.0.2.10) so wp_http_validate_url() needs no DNS lookup; WP 7.2 rejects
 * TEST-NET as non-external, so the test marks only that host external via http_request_host_is_external.
 *
 * @covers-req TST-020
 * @covers-req NFR-011
 */
class HttpClientIntegrationTest extends RealTablesTestCase {

	private $seen = array();

	public function spy( $pre, $args, $url ) {
		$this->seen[] = array( $url, $args );
		return $pre;
	}

	public function external( $is, $host ) {
		return '192.0.2.10' === $host ? true : $is;
	}

	public function test_consented_request_goes_through_wp_http_with_forced_args() {
		NetworkGuard::reset();
		add_filter( 'http_request_host_is_external', array( $this, 'external' ), 10, 2 );
		$url     = 'https://192.0.2.10/v1/messages';
		$purpose = array( 'service' => 'anthropic', 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics', 'kind' => 'ai' );
		try {
			( new Client() )->request( 'POST', $url, array( 'body' => '{}' ), $purpose );
			$this->fail( 'no throw' );
		} catch ( ConsentRequired $e ) {
			$this->assertSame( 'missing', $e->reason );
		}
		$this->assertSame( array(), NetworkGuard::blocked_calls() );

		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
		NetworkGuard::respond( '#^https://192\.0\.2\.10/#', array( 'response' => array( 'code' => 200 ), 'body' => '{}', 'headers' => array() ) );
		add_filter( 'pre_http_request', array( $this, 'spy' ), 0, 3 );
		$out = ( new Client() )->request( 'POST', $url, array( 'body' => '{}' ), $purpose );
		remove_filter( 'pre_http_request', array( $this, 'spy' ), 0 );
		$this->assertSame( 200, $out['status'] );
		$this->assertSame( '{}', $out['body'] );
		$this->assertCount( 1, $this->seen );
		$this->assertSame( 0, $this->seen[0][1]['redirection'] );
		$this->assertTrue( $this->seen[0][1]['reject_unsafe_urls'] );
		$this->assertSame( Client::MAX_RESPONSE_BYTES, $this->seen[0][1]['limit_response_size'] );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
		remove_filter( 'http_request_host_is_external', array( $this, 'external' ), 10 );
		NetworkGuard::reset();
	}
}
