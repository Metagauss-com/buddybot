<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Storage\Options;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-020
 * @covers-req NFR-020
 * @covers-req NFR-021
 * @covers-req NFR-022
 * @covers-req NFR-023
 */
class ConsentGateTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_actions']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		$GLOBALS['dpwap_test_option_writes']  = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function reason( $service, $scopes = array(), $level = '' ) {
		try {
			ConsentGate::assert( $service, $scopes, $level );
			return '';
		} catch ( ConsentRequired $e ) {
			$this->assertSame( 412, $e->getCode() );
			return $e->reason;
		}
	}

	public function test_assert_reasons() {
		$this->assertSame( 'missing', $this->reason( 'anthropic' ) );
		$this->assertFalse( ConsentGate::is_valid() );
		$rec = ConsentGate::save( 3, array( 'anthropic' ), array( 'titles', 'urls' ), 'excerpts' );
		$this->assertSame( array( Options::CONSENT, $rec, false ), end( $GLOBALS['dpwap_test_option_writes'] ) );
		$this->assertTrue( ConsentGate::is_valid() );
		$this->assertSame( '', $this->reason( 'anthropic', array( 'titles' ), 'excerpts' ) );
		$this->assertSame( 'provider_not_consented', $this->reason( 'openai' ) );
		$this->assertSame( 'scope_not_consented', $this->reason( 'anthropic', array( 'bodies' ) ) );
		$this->assertSame( 'payload_level_exceeded', $this->reason( 'anthropic', array(), 'full_content' ) );
		$GLOBALS['dpwap_test_options'][ Options::CONSENT ]['version'] = 0;
		$this->assertSame( 'stale_version', $this->reason( 'anthropic' ) );
		$GLOBALS['dpwap_test_options'][ Options::CONSENT ]['version'] = 1;
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_enabled']    = false;
		$this->assertSame( 'module_disabled', $this->reason( 'anthropic' ) );
		$events = array_values( array_filter( $GLOBALS['dpwap_test_actions'], function ( $a ) {
			return 'dpwap_ai_security_event' === $a[0];
		} ) );
		$this->assertCount( 6, $events );
		$this->assertSame( array( 'service' => 'anthropic', 'reason' => 'module_disabled' ), end( $events )[2] );
	}

	public function test_malformed_record_is_null() {
		$GLOBALS['dpwap_test_options'][ Options::CONSENT ] = array( 'version' => 1, 'granted_by' => 1 );
		$this->assertNull( ConsentGate::record() );
		$this->assertSame( 'missing', $this->reason( 'anthropic' ) );
	}

	public function test_save_validates_and_revoke() {
		foreach ( array( array( 0, array(), array(), 'excerpts' ), array( 1, array( 'x' ), array(), 'excerpts' ), array( 1, array(), array( 'x' ), 'excerpts' ), array( 1, array(), array(), 'all' ) ) as $bad ) {
			try {
				ConsentGate::save( ...$bad );
				$this->fail( 'accepted invalid input' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		ConsentGate::save( 1, array(), array(), 'excerpts' );
		ConsentGate::revoke( 1 );
		$this->assertNull( ConsentGate::record() );
		$this->assertSame( array( 'dpwap_ai_consent_revoked', 1 ), end( $GLOBALS['dpwap_test_actions'] ) );
	}

	public function test_needs_reprompt_truth_table() {
		$base = array( 'version' => 1, 'providers' => array( 'anthropic' ), 'scopes' => array( 'titles', 'urls' ), 'payload_level' => 'excerpts' );
		$this->assertFalse( ConsentGate::needs_reprompt( $base, $base ) );
		$this->assertTrue( ConsentGate::needs_reprompt( $base, array( 'providers' => array( 'anthropic', 'openai' ) ) + $base ) );
		$this->assertTrue( ConsentGate::needs_reprompt( $base, array( 'scopes' => array( 'titles', 'urls', 'bodies' ) ) + $base ) );
		$this->assertTrue( ConsentGate::needs_reprompt( $base, array( 'payload_level' => 'full_content' ) + $base ) );
		$this->assertTrue( ConsentGate::needs_reprompt( $base, array( 'version' => 2 ) + $base ) );
		$this->assertFalse( ConsentGate::needs_reprompt( $base, array( 'payload_level' => 'titles_urls_metrics', 'scopes' => array( 'titles' ), 'providers' => array() ) + $base ) );
	}
}
