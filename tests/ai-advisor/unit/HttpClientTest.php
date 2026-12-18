<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Http\Http_Error;
use BuddyBot\Advisor\Tests\NetworkBlockedException;
use BuddyBot\Advisor\Tests\NetworkGuard;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-020
 * @covers-req TST-024
 * @covers-req NFR-011
 * @covers-req NFR-026
 */
class HttpClientTest extends TestCase {

	private $calls = array();

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_actions']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		NetworkGuard::reset();
		$this->calls = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_options'] = array();
		NetworkGuard::reset();
		parent::tear_down();
	}

	private function purpose( $extra = array() ) {
		return $extra + array( 'service' => 'anthropic', 'scopes' => array( 'titles' ), 'payload_level' => 'titles_urls_metrics', 'kind' => 'ai', 'allow_local' => false );
	}

	private function spy_client() {
		$self = $this;
		return new Client(
			null,
			function ( $url, $args ) use ( $self ) {
				$self->calls[] = array( $url, $args );
				return array( 'response' => array( 'code' => 201 ), 'headers' => array( 'x' => 'y' ), 'body' => '{"ok":1}' );
			}
		);
	}

	private function consent() {
		ConsentGate::save( 1, array( 'anthropic', 'compat' ), array( 'titles' ), 'titles_urls_metrics' );
	}

	public function test_no_consent_no_network() {
		try {
			( new Client() )->request( 'POST', 'https://api.example.test/', array(), $this->purpose() );
			$this->fail( 'no throw' );
		} catch ( ConsentRequired $e ) {
			$this->assertSame( 'missing', $e->reason );
		}
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_with_consent_reaches_the_single_path() {
		$this->consent();
		try {
			( new Client() )->request( 'GET', 'https://api.example.test/v1?key=x', array(), $this->purpose() );
			$this->fail( 'stub did not throw' );
		} catch ( NetworkBlockedException $e ) {
			$this->assertSame( array( 'https://api.example.test/v1?key=x' ), NetworkGuard::blocked_calls() );
		}
	}

	public function test_forced_args_and_response() {
		$this->consent();
		$out = $this->spy_client()->request( 'POST', 'https://api.example.test/v1?key=secret', array( 'redirection' => 5, 'reject_unsafe_urls' => false, 'timeout' => 999, 'sslverify' => false, 'body' => '{"messages":[]}', 'headers' => array( 'x-api-key' => 'k' ) ), $this->purpose() );
		$this->assertSame( array( 'status' => 201, 'headers' => array( 'x' => 'y' ), 'body' => '{"ok":1}' ), $out );
		$args = $this->calls[0][1];
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 4194304, $args['limit_response_size'] );
		$this->assertStringStartsWith( 'DownloadPlugin-AI/', $args['user-agent'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 120, $args['timeout'] );
		$this->assertSame( 'POST', $args['method'] );
		$ev = end( $GLOBALS['dpwap_test_actions'] );
		$this->assertSame( 'dpwap_ai_http_response', $ev[0] );
		$this->assertSame( 'https://api.example.test/v1', $ev[1]['url'] );
		$this->assertArrayNotHasKey( 'headers', $ev[1] );
	}

	private function http_error( $method, $url, $args, $purpose ) {
		try {
			$this->spy_client()->request( $method, $url, $args, $purpose );
		} catch ( Http_Error $e ) {
			return $e->error_code;
		}
		return '';
	}

	public function test_url_and_method_rules() {
		$this->consent();
		$this->assertSame( 'insecure_url', $this->http_error( 'GET', 'http://api.example.test/', array(), $this->purpose() ) );
		$this->assertSame( 'insecure_url', $this->http_error( 'GET', 'http://localhost:11434/api', array(), $this->purpose( array( 'service' => 'compat' ) ) ) );
		$this->assertSame( '', $this->http_error( 'GET', 'http://localhost:11434/api', array(), $this->purpose( array( 'service' => 'compat', 'allow_local' => true ) ) ) );
		$this->assertFalse( end( $this->calls )[1]['reject_unsafe_urls'] );
		$this->assertSame( 'insecure_url', $this->http_error( 'GET', 'http://evil.test/', array(), $this->purpose( array( 'allow_local' => true ) ) ) );
		$this->assertSame( 'bad_method', $this->http_error( 'GETX', 'https://api.example.test/', array(), $this->purpose() ) );
		$this->assertSame( 'bad_url', $this->http_error( 'GET', 'not a url', array(), $this->purpose() ) );
	}

	public function test_tools_guard_top_level_only() {
		$this->consent();
		foreach ( array( array( 'tools' => array() ), array( 'tool_choice' => 'auto' ), array( 'web_search_options' => array() ), array( 'browse_web' => true ), array( 'url_fetch' => 1 ) ) as $body ) {
			$this->assertSame( 'forbidden_tools', $this->http_error( 'POST', 'https://api.example.test/', array( 'body' => $body ), $this->purpose() ) );
			$this->assertSame( 'forbidden_tools', $this->http_error( 'POST', 'https://api.example.test/', array( 'body' => wp_json_encode( $body ) ), $this->purpose() ) );
		}
		$this->assertSame( array(), $this->calls );
		// Only top-level keys are checked (documented); nested 'tools' passes.
		$this->assertSame( '', $this->http_error( 'POST', 'https://api.example.test/', array( 'body' => array( 'messages' => array( 'tools' => 1 ) ) ), $this->purpose() ) );
		// kind=google bodies are not inspected.
		ConsentGate::save( 1, array( 'google_gsc' ), array( 'gsc' ), 'titles_urls_metrics' );
		$this->assertSame( '', $this->http_error( 'POST', 'https://api.example.test/', array( 'body' => array( 'tools' => 1 ) ), array( 'service' => 'google_gsc', 'scopes' => array( 'gsc' ), 'payload_level' => '', 'kind' => 'google' ) ) );
	}
}
