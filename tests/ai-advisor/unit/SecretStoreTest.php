<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Encryption;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Fake keys only (sk-ant-TEST...), never real ones.
 *
 * @covers-req TST-026
 * @covers-req TST-028
 * @covers-req AIP-074
 * @covers-req AIP-075
 * @covers-req AIP-076
 * @covers-req AIP-077
 * @covers-req AIP-078
 * @covers-req AIP-079
 * @covers-req NFR-012
 * @covers-req NFR-015
 */
class SecretStoreTest extends TestCase {

	const KEY = 'sk-ant-TEST-abcdefghijklmnopqrstuvwxyz-WXYZ';

	private $store;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']       = array();
		$GLOBALS['dpwap_test_option_writes'] = array();
		$GLOBALS['dpwap_test_salts']         = array();
		Encryption::override_available_for_tests( null );
		Redactor::reset_secrets();
		$this->store = new Secret_Store( new Redactor() );
	}

	protected function tear_down() {
		Encryption::override_available_for_tests( null );
		Redactor::reset_secrets();
		$GLOBALS['dpwap_test_options'] = array();
		$GLOBALS['dpwap_test_salts']   = array();
		parent::tear_down();
	}

	public function test_set_trims_rejects_and_writes_autoload_no_envelopes() {
		$this->assertSame( 'empty', $this->store->set( 'provider:anthropic', "  \n" )->status );
		$this->assertSame( 'too_long', $this->store->set( 'provider:anthropic', str_repeat( 'a', 513 ) )->status );
		$this->assertSame( 'unknown_id', $this->store->set( 'provider:nope', 'x' )->status );
		$this->assertSame( array(), $GLOBALS['dpwap_test_option_writes'] );

		$r = $this->store->set( 'provider:anthropic', '  ' . self::KEY . "\n" );
		$this->assertTrue( $r->ok );
		$this->assertSame( 'stored', $r->status );
		$this->assertStringNotContainsString( self::KEY, $r->message );
		$this->assertTrue( $this->store->set( 'provider:openai', 'sk-TEST-openai-0123456789abcdef' )->ok );
		$this->assertTrue( $this->store->set( 'google:sa', '{"type":"service_account","private_key":"x"}' )->ok );
		$this->assertTrue( $this->store->set( 'google:relay', '{"token":"relay-TEST-123456"}' )->ok );

		foreach ( $GLOBALS['dpwap_test_option_writes'] as $w ) {
			$this->assertFalse( $w[2], 'autoload must be false for ' . $w[0] );
			$this->assertContains( $w[0], Options::SECRET_OPTIONS );
		}
		$stored = $GLOBALS['dpwap_test_options'];
		$this->assertStringNotContainsString( self::KEY, serialize( $stored ) );
		$this->assertStringNotContainsString( 'service_account', serialize( $stored ) );
		$this->assertTrue( Encryption::is_envelope( $stored[ Options::PROVIDER_KEYS ]['anthropic'] ) );
		$this->assertSame( array( 'anthropic', 'openai' ), array_keys( $stored[ Options::PROVIDER_KEYS ] ) );
		$this->assertTrue( Encryption::is_envelope( $stored[ Options::GOOGLE_SA ] ) );
		$this->assertTrue( Encryption::is_envelope( $stored[ Options::GOOGLE_RELAY ] ) );
		$this->assertSame( 16384, Secret_Store::MAX_JSON_LENGTH );
		$this->assertSame( 'too_long', $this->store->set( 'google:sa', str_repeat( 'a', 16385 ) )->status );
	}

	public function test_get_returns_plaintext_and_registers_with_redactor() {
		$this->store->set( 'provider:anthropic', self::KEY );
		$this->assertSame( self::KEY, $this->store->get( 'provider:anthropic' ) );
		$this->assertSame( 'x [redacted:secret] y', ( new Redactor() )->redact_string( 'x ' . self::KEY . ' y' ) );
		$this->assertNull( $this->store->get( 'provider:gemini' ) );
		$this->assertNull( $this->store->get( 'nope' ) );
	}

	public function test_status_missing_stored_unreadable_cannot_encrypt() {
		$this->assertSame( 'missing', $this->store->status( 'provider:anthropic' ) );
		$this->store->set( 'provider:anthropic', self::KEY );
		$this->assertSame( 'stored', $this->store->status( 'provider:anthropic' ) );
		$envelope = $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ]['anthropic'];
		$GLOBALS['dpwap_test_salts']['auth'] = 'rotated';
		$this->assertSame( 'unreadable', $this->store->status( 'provider:anthropic' ) );
		$this->assertNull( $this->store->get( 'provider:anthropic' ) );
		$this->assertSame( $envelope, $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ]['anthropic'], 'unreadable keeps the envelope' );
		Encryption::override_available_for_tests( array() );
		$this->assertSame( 'cannot_encrypt', $this->store->status( 'provider:openai' ) );
		$r = $this->store->set( 'provider:openai', 'sk-TEST-openai-0123456789abcdef' );
		$this->assertFalse( $r->ok );
		$this->assertSame( 'cannot_encrypt', $r->status );
	}

	public function test_masked_never_more_than_four_trailing_chars() {
		$this->assertSame( '', $this->store->masked( 'provider:anthropic' ) );
		$this->store->set( 'provider:anthropic', self::KEY );
		$this->assertSame( 'sk-...WXYZ', $this->store->masked( 'provider:anthropic' ) );
		$this->store->set( 'provider:compat', 'local-compat-secret-9876' );
		$this->assertSame( '...9876', $this->store->masked( 'provider:compat' ) );
		$this->store->set( 'provider:gemini', 'short-1234' );
		$this->assertSame( '...', $this->store->masked( 'provider:gemini' ) );
		$this->store->set( 'google:sa', '{"private_key":"abc"}' );
		$this->assertSame( '***', $this->store->masked( 'google:sa' ) );
		foreach ( array( 'provider:anthropic', 'provider:compat' ) as $id ) {
			$m = $this->store->masked( $id );
			$this->assertLessThanOrEqual( 4, strlen( substr( $m, strpos( $m, '...' ) + 3 ) ) );
		}
	}

	public function test_format_warning() {
		$this->assertSame( '', $this->store->format_warning( 'provider:anthropic', self::KEY ) );
		$this->assertNotSame( '', $this->store->format_warning( 'provider:anthropic', 'sk-TEST-openai' ) );
		$this->assertSame( '', $this->store->format_warning( 'provider:openai', 'sk-TEST' ) );
		$this->assertNotSame( '', $this->store->format_warning( 'provider:gemini', 'sk-TEST' ) );
		$this->assertSame( '', $this->store->format_warning( 'provider:gemini', 'AIzaTEST' ) );
		$this->assertSame( '', $this->store->format_warning( 'provider:compat', 'anything' ) );
		$this->assertStringNotContainsString( 'sk-TEST-openai', $this->store->format_warning( 'provider:anthropic', 'sk-TEST-openai' ) );
	}

	public function test_delete() {
		$this->store->set( 'provider:anthropic', self::KEY );
		$this->store->set( 'provider:openai', 'sk-TEST-openai-0123456789abcdef' );
		$this->store->set( 'google:sa', '{"a":1}' );
		$this->store->delete( 'provider:anthropic' );
		$this->assertSame( array( 'openai' ), array_keys( $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ] ) );
		$this->store->delete( 'provider:openai' );
		$this->assertArrayNotHasKey( Options::PROVIDER_KEYS, $GLOBALS['dpwap_test_options'] );
		$this->store->delete( 'google:sa' );
		$this->assertArrayNotHasKey( Options::GOOGLE_SA, $GLOBALS['dpwap_test_options'] );
		$this->assertSame( 'missing', $this->store->status( 'google:sa' ) );
	}

	public function test_rotate_reencrypts_openssl_to_sodium() {
		$GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ] = array( 'anthropic' => Encryption::encrypt( self::KEY, 'provider:anthropic', Encryption::METHOD_OPENSSL ) );
		$GLOBALS['dpwap_test_options'][ Options::GOOGLE_SA ]     = 'dpwap1:sodium:AAAA';
		$result = $this->store->rotate();
		$this->assertSame( 'rotated', $result['provider:anthropic'] );
		$this->assertSame( 'unreadable', $result['google:sa'] );
		$this->assertSame( 'missing', $result['provider:openai'] );
		$this->assertSame( 'missing', $result['google:relay'] );
		$env = $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ]['anthropic'];
		$this->assertSame( Encryption::METHOD_SODIUM, Encryption::method_of( $env ) );
		$this->assertSame( self::KEY, $this->store->get( 'provider:anthropic' ) );
		$this->assertSame( 'dpwap1:sodium:AAAA', $GLOBALS['dpwap_test_options'][ Options::GOOGLE_SA ], 'unreadable kept' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_override_aip_spelling() {
		define( 'DPWAP_AI_ANTHROPIC_KEY', 'sk-ant-TEST-from-constant-0001' );
		define( 'DPWAP_AI_KEY_ANTHROPIC', 'sk-ant-TEST-second-spelling-0002' );
		$store = new Secret_Store();
		$this->assertSame( 'constant', $store->status( 'provider:anthropic' ) );
		$this->assertSame( 'sk-ant-TEST-from-constant-0001', $store->get( 'provider:anthropic' ) );
		$r = $store->set( 'provider:anthropic', 'sk-ant-TEST-other-value-0003' );
		$this->assertFalse( $r->ok );
		$this->assertSame( 'constant', $r->status );
		$this->assertSame( 'constant', $store->rotate()['provider:anthropic'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_override_nfr_spelling_and_google_constants() {
		define( 'DPWAP_AI_KEY_OPENAI', 'sk-TEST-nfr-spelling-0000001' );
		$file = sys_get_temp_dir() . '/dpwap-sa-test-' . getmypid() . '.json';
		file_put_contents( $file, '{"type":"service_account"}' );
		define( 'DPWAP_AI_GOOGLE_SERVICE_ACCOUNT_FILE', $file );
		$store = new Secret_Store();
		$this->assertSame( 'constant', $store->status( 'provider:openai' ) );
		$this->assertSame( 'sk-TEST-nfr-spelling-0000001', $store->get( 'provider:openai' ) );
		$this->assertSame( 'constant', $store->status( 'google:sa' ) );
		$this->assertSame( '{"type":"service_account"}', $store->get( 'google:sa' ) );
		unlink( $file );
		$this->assertNull( $store->get( 'google:sa' ), 'unreadable file => null' );
		$this->assertSame( 'missing', $store->status( 'google:relay' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_google_sa_json_constant_wins() {
		define( 'DPWAP_AI_GOOGLE_SA_JSON', '{"from":"json-constant"}' );
		define( 'DPWAP_AI_GOOGLE_SA_FILE', '/nonexistent/file.json' );
		$this->assertSame( '{"from":"json-constant"}', ( new Secret_Store() )->get( 'google:sa' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @covers-req A-04-3
	 */
	public function test_lazy_rotation_on_previous_pepper_read() {
		$store = new Secret_Store();
		$store->set( 'provider:anthropic', self::KEY );
		$before = $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ]['anthropic'];
		define( 'DPWAP_AI_SECRET_KEY', 'new-pepper-value' );
		define( 'DPWAP_AI_SECRET_KEY_PREVIOUS', Encryption::DEFAULT_PEPPER );
		$this->assertSame( self::KEY, $store->get( 'provider:anthropic' ) );
		$after = $GLOBALS['dpwap_test_options'][ Options::PROVIDER_KEYS ]['anthropic'];
		$this->assertNotSame( $before, $after );
		$this->assertFalse( Encryption::decrypt_with_info( $after, 'provider:anthropic' )['previous'] );
	}
}
