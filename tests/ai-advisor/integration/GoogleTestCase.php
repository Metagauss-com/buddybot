<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';
require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeSitekitRest.php';

use BuddyBot\Advisor\Google\Google_Transport;
use BuddyBot\Advisor\Google\Service_Account_Source;
use BuddyBot\Advisor\Google\Sitekit_Source;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Real tables, Google consent, replay transport and a run-time RSA key (A-09-16; never written to the repo).
 */
abstract class GoogleTestCase extends RealTablesTestCase {

	const NOW = 1797508800; // 2026-12-17 12:00:00 UTC.

	/** @var string|null */
	private static $pem = null;

	/** @var string|null */
	private static $pub = null;

	/** @var AdapterKit|null */
	protected $kit;

	/** @var NullLogger */
	protected $log;

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::NOW );
		$this->log = new NullLogger();
		update_option( 'home', 'https://example.test' );
		$this->consent();
		Sitekit_Source::override_detection_for_tests( null );
		wp_cache_delete( 'sitekit_probe', 'dpwap_ai' );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no outbound call' );
		Sitekit_Source::override_detection_for_tests( null );
		\BuddyBot\Advisor\Google\Jwt::override_openssl_check_for_tests( null );
		parent::tear_down();
	}

	protected function consent( $google = true ) {
		ConsentGate::save( 1, $google ? array( 'google_gsc', 'google_ga4' ) : array( 'anthropic' ), $google ? array( 'gsc', 'ga4' ) : array( 'titles' ), 'titles_urls_metrics' );
	}

	protected static function key_pair() {
		if ( null === self::$pem ) {
			if ( ! function_exists( 'openssl_pkey_new' ) ) {
				return null;
			}
			$k = openssl_pkey_new(
				array(
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				)
			);
			openssl_pkey_export( $k, $pem );
			self::$pem = $pem;
			self::$pub = openssl_pkey_get_details( $k )['key'];
		}
		return array( self::$pem, self::$pub );
	}

	protected function need_openssl() {
		if ( null === self::key_pair() ) {
			$this->markTestSkipped( 'openssl missing' );
		}
	}

	/**
	 * Fixture JSON (raw string, placeholders resolved).
	 */
	protected static function raw( $path ) {
		$s = file_get_contents( dirname( __DIR__ ) . '/fixtures/google/' . $path );
		return str_replace(
			array( '__NOW_PLUS_3600__', '__NOW__' ),
			array( gmdate( 'D, d M Y H:i:s \G\M\T', self::NOW + 3600 ), gmdate( 'D, d M Y H:i:s \G\M\T', self::NOW ) ),
			$s
		);
	}

	protected static function fx( $name ) {
		return json_decode( self::raw( 'service_account/' . $name . '.json' ), true );
	}

	/**
	 * Valid service-account JSON with the run-time key.
	 */
	protected function sa_json( $name = 'sa_valid' ) {
		$this->need_openssl();
		$d                = self::fx( $name );
		$d['private_key'] = self::key_pair()[0];
		return wp_json_encode( $d );
	}

	protected static function public_key() {
		return self::key_pair()[1];
	}

	/**
	 * Transport over a replay kit.
	 */
	protected function transport( array $items ) {
		$this->kit = AdapterKit::bare( $items );
		return new Google_Transport( new Client( null, array( $this->kit, 'replay' ) ), $this->log );
	}

	/**
	 * Configured service-account source over fixture items.
	 */
	protected function sa_source( array $items, $store = true ) {
		$secrets = new Secret_Store();
		if ( $store ) {
			$this->assertTrue( $secrets->set( 'google:sa', (string) Service_Account_Source::validate_json( $this->sa_json() ) )->ok );
		}
		update_option(
			Options::GOOGLE,
			array(
				'gsc_property'    => 'sc-domain:example.test',
				'ga4_property_id' => '123456789',
			),
			false
		);
		return new Service_Account_Source( $this->transport( $items ), $secrets );
	}

	/**
	 * Every string a test must never see a secret in.
	 */
	protected function assert_no_secret( $haystack, $what = '' ) {
		$s = is_string( $haystack ) ? $haystack : wp_json_encode( $haystack );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $s, $what );
		$this->assertStringNotContainsString( 'ya29.TEST-access-token', $s, $what );
		$this->assertDoesNotMatchRegularExpression( '/eyJ[A-Za-z0-9_-]{10,}\.eyJ/', $s, $what );
	}
}
