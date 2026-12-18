<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Encryption;
use BuddyBot\Advisor\Support\Encryption_Unavailable;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-026
 * @covers-req AIP-070
 * @covers-req AIP-071
 * @covers-req AIP-072
 * @covers-req AIP-073
 * @covers-req NFR-013
 */
class EncryptionTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_salts'] = array();
		Encryption::override_available_for_tests( null );
		set_error_handler(
			function ( $no, $str ) {
				throw new \RuntimeException( 'PHP warning/notice escaped: ' . $str );
			}
		);
	}

	protected function tear_down() {
		restore_error_handler();
		Encryption::override_available_for_tests( null );
		$GLOBALS['dpwap_test_salts'] = array();
		parent::tear_down();
	}

	public function methods() {
		return array(
			'sodium'     => array( Encryption::METHOD_SODIUM ),
			'openssl'    => array( Encryption::METHOD_OPENSSL ),
			'opensslcbc' => array( Encryption::METHOD_OPENSSL_CBC ),
		);
	}

	/**
	 * @dataProvider methods
	 */
	public function test_round_trip_and_envelope_shape( $method ) {
		$plain = 'sk-ant-TEST-' . str_repeat( 'x', 40 );
		$env   = Encryption::encrypt( $plain, 'provider:anthropic', $method );
		$this->assertStringStartsWith( 'dpwap1:' . $method . ':', $env );
		$this->assertTrue( Encryption::is_envelope( $env ) );
		$this->assertSame( $method, Encryption::method_of( $env ) );
		$this->assertStringNotContainsString( $plain, $env );
		$this->assertSame( $plain, Encryption::decrypt( $env, 'provider:anthropic' ) );
		$this->assertNotSame( $env, Encryption::encrypt( $plain, 'provider:anthropic', $method ), 'random nonce' );
		$this->assertSame( '', Encryption::decrypt( Encryption::encrypt( '', 'x', $method ), 'x' ) );
	}

	/**
	 * @dataProvider methods
	 */
	public function test_tamper_wrong_context_and_salt_rotation_return_null( $method ) {
		$env = Encryption::encrypt( 'sk-TEST-secret-value-123456789', 'provider:openai', $method );
		list( $p, $m, $b64 ) = explode( ':', $env, 3 );
		$bin                 = base64_decode( $b64 );
		foreach ( array( 0, (int) ( strlen( $bin ) / 2 ), strlen( $bin ) - 1 ) as $pos ) {
			$t        = $bin;
			$t[ $pos ] = chr( ord( $t[ $pos ] ) ^ 1 );
			$this->assertNull( Encryption::decrypt( $p . ':' . $m . ':' . base64_encode( $t ), 'provider:openai' ), "flip at $pos" );
		}
		$this->assertNull( Encryption::decrypt( $p . ':' . $m . ':' . base64_encode( substr( $bin, 0, 10 ) ), 'provider:openai' ), 'short payload' );
		$this->assertNull( Encryption::decrypt( $env, 'provider:gemini' ), 'wrong context' );
		$GLOBALS['dpwap_test_salts']['auth'] = 'rotated-salt';
		$this->assertNull( Encryption::decrypt( $env, 'provider:openai' ), 'salt rotation' );
	}

	public function test_garbage_never_throws_or_warns() {
		foreach ( array( '', 'plain', 'dpwap1:', 'dpwap1:sodium:', 'dpwap1:rot13:AAAA', 'dpwap1:sodium:!!!', 'v1:abc', 'dpwap1:openssl:' . base64_encode( str_repeat( 'a', 40 ) ), 'dpwap1:opensslcbc:' . base64_encode( str_repeat( 'a', 80 ) ) ) as $bad ) {
			$this->assertNull( Encryption::decrypt( $bad, 'provider:anthropic' ), $bad );
		}
	}

	public function test_available_method_order_and_unavailable() {
		$this->assertSame( Encryption::METHOD_SODIUM, Encryption::available_method() );
		Encryption::override_available_for_tests( array( 'openssl' => true, 'opensslcbc' => true ) );
		$this->assertSame( Encryption::METHOD_OPENSSL, Encryption::available_method() );
		Encryption::override_available_for_tests( array( 'opensslcbc' => true ) );
		$this->assertSame( Encryption::METHOD_OPENSSL_CBC, Encryption::available_method() );
		Encryption::override_available_for_tests( array() );
		$this->assertSame( '', Encryption::available_method() );
		$this->expectException( Encryption_Unavailable::class );
		Encryption::encrypt( 'x', 'provider:anthropic' );
	}

	public function test_forced_unknown_method_throws() {
		$this->expectException( Encryption_Unavailable::class );
		Encryption::encrypt( 'x', 'provider:anthropic', 'rot13' );
	}

	public function test_openssl_envelope_decrypts_on_sodium_host() {
		$env = Encryption::encrypt( 'value-12345678', 'google:sa', Encryption::METHOD_OPENSSL );
		$this->assertSame( Encryption::METHOD_SODIUM, Encryption::available_method() );
		$this->assertSame( 'value-12345678', Encryption::decrypt( $env, 'google:sa' ) );
	}

	public function test_fingerprint_is_8_hex_and_changes_with_salt() {
		$a = Encryption::key_fingerprint();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', $a );
		$GLOBALS['dpwap_test_salts']['secure_auth'] = 'other';
		$this->assertNotSame( $a, Encryption::key_fingerprint() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pepper_change_breaks_decrypt_without_previous() {
		$env = Encryption::encrypt( 'value-12345678', 'provider:anthropic' );
		define( 'DPWAP_AI_SECRET_KEY', 'new-pepper' );
		$this->assertNull( Encryption::decrypt( $env, 'provider:anthropic' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @covers-req A-04-3
	 */
	public function test_previous_pepper_fallback() {
		// Encrypted under the default pepper, then the admin sets a new key and keeps the old one as previous.
		$env = Encryption::encrypt( 'value-12345678', 'provider:anthropic', Encryption::METHOD_OPENSSL );
		define( 'DPWAP_AI_SECRET_KEY', 'new-pepper' );
		define( 'DPWAP_AI_SECRET_KEY_PREVIOUS', Encryption::DEFAULT_PEPPER );
		$info = Encryption::decrypt_with_info( $env, 'provider:anthropic' );
		$this->assertSame( 'value-12345678', $info['plain'] );
		$this->assertTrue( $info['previous'] );
		$fresh = Encryption::encrypt( 'value-12345678', 'provider:anthropic' );
		$this->assertFalse( Encryption::decrypt_with_info( $fresh, 'provider:anthropic' )['previous'] );
	}
}
