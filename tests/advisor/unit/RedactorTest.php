<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Redactor;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * LOG-062 vectors in sentences, nested arrays, JSON strings and exception messages.
 *
 * @covers-req TST-026
 * @covers-req LOG-061
 * @covers-req LOG-062
 * @covers-req LOG-064
 * @covers-req LOG-065
 * @covers-req NFR-035
 * @covers-req NFR-036
 */
class RedactorTest extends TestCase {

	private $r;

	protected function set_up() {
		parent::set_up();
		Redactor::reset_secrets();
		$this->r = new Redactor();
	}

	protected function tear_down() {
		Redactor::reset_secrets();
		parent::tear_down();
	}

	/**
	 * Secret => expected replacement token.
	 */
	public function vectors() {
		$pk = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\nabc123\n-----END PRIVATE KEY-----";
		return array(
			'private key'  => array( $pk, '[redacted:private-key]' ),
			'rsa key'      => array( "-----BEGIN RSA PRIVATE KEY-----\nAAAA\n-----END RSA PRIVATE KEY-----", '[redacted:private-key]' ),
			'jwt'          => array( 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV', '[redacted:jwt]' ),
			'anthropic'    => array( 'sk-ant-api03-TESTabcdefghijklmnopqrstuvwxyz0123', '[redacted:key]' ),
			'openai proj'  => array( 'sk-proj-TESTabcdefghijklmnopqrstuvwxyz0123', '[redacted:key]' ),
			'openai'       => array( 'sk-TESTabcdefghijklmnopqrstuvwxyz0123', '[redacted:key]' ),
			'gemini'       => array( 'AIzaSyTEST0123456789abcdefghijklmnopq', '[redacted:key]' ),
			'google token' => array( 'ya29.a0TESTabcdefghijklmnopqrstuvwxyz', '[redacted:token]' ),
			'refresh'      => array( '1//0gTESTabcdefghijklmnopqrstuvwxyz', '[redacted:token]' ),
			'bearer'       => array( 'Bearer abc.def-ghi_jkl~mno+pqr/stu==', 'Bearer [redacted]' ),
		);
	}

	/**
	 * @dataProvider vectors
	 */
	public function test_vector_in_sentences( $secret, $token ) {
		$sentences = array(
			"Request failed with credential {$secret} at step 2.",
			"{$secret}",
			"Header was: {$secret}; retrying later",
		);
		foreach ( $sentences as $s ) {
			$out = $this->r->redact_string( $s );
			$this->assertStringContainsString( $token, $out );
			$this->assertStringNotContainsString( $secret, $out );
			$this->assertSame( $out, $this->r->redact_string( $out ), 'idempotent' );
		}
	}

	/**
	 * @dataProvider vectors
	 */
	public function test_vector_in_nested_array_json_and_exception( $secret, $token ) {
		$nested = array( 'a' => array( 'b' => array( 'msg' => "x {$secret} y" ) ) );
		$out    = $this->r->redact( $nested );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $out ) );
		$this->assertStringContainsString( $token, $out['a']['b']['msg'] );

		$json = wp_json_encode( array( 'detail' => "x {$secret} y", 'n' => 1 ) );
		$out  = $this->r->redact( $json );
		$this->assertIsString( $out );
		$this->assertStringNotContainsString( $secret, $out );
		$this->assertSame( 1, json_decode( $out, true )['n'] );
		$this->assertSame( $out, $this->r->redact( $out ) );

		$e   = new \RuntimeException( "Provider said: {$secret}" );
		$msg = $this->r->redact_throwable( $e );
		$this->assertStringStartsWith( 'RuntimeException: ', $msg );
		$this->assertStringNotContainsString( $secret, $msg );
	}

	public function test_private_key_json_field() {
		$s   = 'cfg {"type":"service_account","private_key":"abc\ndef","client_email":"x@y.iam.gserviceaccount.com"} end';
		$out = $this->r->redact_string( $s );
		$this->assertStringContainsString( '"private_key":"[redacted]"', $out );
		$this->assertStringNotContainsString( 'abc\ndef', $out );
		// As real JSON the key-based rule applies.
		$out = $this->r->redact( '{"private_key":"-----BEGIN PRIVATE KEY-----\nX\n-----END PRIVATE KEY-----","project_id":"p"}' );
		$this->assertSame( '[redacted]', json_decode( $out, true )['private_key'] );
		$this->assertSame( 'p', json_decode( $out, true )['project_id'] );
	}

	public function test_key_based_redaction_at_depth_and_allow_list() {
		$in  = array(
			'level1' => array(
				'level2' => array(
					'api_key'       => 'whatever',
					'Authorization' => 'Basic xyz',
					'x-api-key'     => 'k',
					'client_secret' => 's',
					'tokens_in'     => 120,
					'tokens_out'    => 30,
					'max_tokens'    => 4096,
					'token_count'   => 7,
					'model'         => 'm',
				),
			),
			'password' => array( 'nested' => 'gone' ),
		);
		$out = $this->r->redact( $in );
		$l2  = $out['level1']['level2'];
		$this->assertSame( '[redacted]', $l2['api_key'] );
		$this->assertSame( '[redacted]', $l2['Authorization'] );
		$this->assertSame( '[redacted]', $l2['x-api-key'] );
		$this->assertSame( '[redacted]', $l2['client_secret'] );
		$this->assertSame( 120, $l2['tokens_in'] );
		$this->assertSame( 30, $l2['tokens_out'] );
		$this->assertSame( 4096, $l2['max_tokens'] );
		$this->assertSame( 7, $l2['token_count'] );
		$this->assertSame( 'm', $l2['model'] );
		$this->assertSame( '[redacted]', $out['password'] );
		$this->assertSame( $out, $this->r->redact( $out ), 'idempotent' );
	}

	public function test_objects_become_arrays() {
		$o         = new \stdClass();
		$o->token  = 'abc';
		$o->detail = 'sk-TESTabcdefghijklmnopqrstuvwxyz0123';
		$out       = $this->r->redact( array( 'o' => $o ) );
		$this->assertSame( array( 'token' => '[redacted]', 'detail' => '[redacted:key]' ), $out['o'] );
	}

	public function test_add_secret_exact_and_min_length() {
		Redactor::add_secret( 'custom-compat-key-value' );
		Redactor::add_secret( 'short' );
		$out = $this->r->redact_string( 'k=custom-compat-key-value and short' );
		$this->assertSame( 'k=[redacted:secret] and short', $out );
		$this->assertSame( $out, $this->r->redact_string( $out ) );
	}

	public function test_email_levels_and_contexts() {
		$s = 'Contact alice.smith@example.com now';
		$this->assertSame( 'Contact a***@example.com now', $this->r->redact_string( $s ) );
		$this->assertSame( 'Contact a***@example.com now', $this->r->redact_string( $s, 'debug' ) );
		$this->assertSame( 'Contact [redacted:email] now', $this->r->redact_string( $s, 'debug', 'gsc_query' ) );
		$this->assertSame( 'Contact a***@example.com now', $this->r->redact_string( $s, 'info', 'gsc_query' ) );
		$once = $this->r->redact_string( $s );
		$this->assertSame( $once, $this->r->redact_string( $once ) );
	}

	public function test_phone_only_in_gsc_query_context() {
		$s = 'call +1 (555) 123-4567 today';
		$this->assertSame( $s, $this->r->redact_string( $s ) );
		$this->assertSame( 'call [redacted:number] today', $this->r->redact_string( $s, 'info', 'gsc_query' ) );
	}

	public function test_paths_replaced() {
		$s = 'File ' . ABSPATH . 'wp-includes/x.php failed';
		$this->assertSame( 'File {ABSPATH}/wp-includes/x.php failed', $this->r->redact_string( $s ) );
	}

	public function test_exception_urls_lose_query_strings() {
		$e   = new \RuntimeException( 'GET https://generativelanguage.googleapis.com/v1/models?key=AIzaTEST&alt=json failed; see https://example.org/a#frag' );
		$msg = $this->r->redact_throwable( $e );
		$this->assertStringContainsString( 'https://generativelanguage.googleapis.com/v1/models failed', $msg );
		$this->assertStringNotContainsString( 'key=', $msg );
		$this->assertStringContainsString( 'https://example.org/a', $msg );
		$this->assertStringNotContainsString( '#frag', $msg );
		$this->assertSame( 'https://x.test/p', Redactor::strip_query( 'https://x.test/p?a=1#b' ) );
	}
}
