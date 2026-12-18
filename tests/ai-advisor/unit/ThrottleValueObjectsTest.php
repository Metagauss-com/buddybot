<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\ThrottleDecision;
use BuddyBot\Advisor\Licensing\Usage;
use BuddyBot\Advisor\Licensing\Windows;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * ThrottleDecision, Usage and the LIC-062 windows.
 *
 * @covers-req LIC-062
 * @covers-req LIC-063
 * @covers-req LIC-066
 */
class ThrottleValueObjectsTest extends TestCase {

	protected function tear_down() {
		unset( $GLOBALS['dpwap_test_options']['timezone_string'], $GLOBALS['dpwap_test_options']['gmt_offset'], $GLOBALS['dpwap_test_options']['date_format'] );
		parent::tear_down();
	}

	public function test_decision_clamps_and_reports() {
		$d = ThrottleDecision::make( 5, 9, 'monthly', '2027-01-01 05:00:00', 'AI-LIC-001', 'suggestions', 'r1', array( 'new_posts' => 1 ) );
		$this->assertSame( 5, $d->granted() );
		$d = ThrottleDecision::make( 5, -3, 'bogus', null, '', 'suggestions', 'r2' );
		$this->assertSame( 0, $d->granted() );
		$this->assertSame( 'none', $d->limiting_factor() );
		$this->assertSame( '', $d->message() );
		$arr = $d->to_array();
		foreach ( array( 'requested', 'granted', 'limiting_factor', 'deferred_until_gmt', 'reason_code', 'meter', 'reservation_id', 'trimmed', 'message' ) as $k ) {
			$this->assertArrayHasKey( $k, $arr );
		}
	}

	public function test_message_fills_date_in_site_format_and_zone() {
		$GLOBALS['dpwap_test_options']['timezone_string'] = 'America/New_York';
		$GLOBALS['dpwap_test_options']['date_format']     = 'F j, Y';
		$d = ThrottleDecision::make( 3, 0, 'monthly', '2027-01-01 05:00:00', 'AI-LIC-001', 'suggestions', 'r' );
		$this->assertStringContainsString( 'January 1, 2027', $d->message() );
		$this->assertStringNotContainsString( '{date}', $d->message() );
	}

	public function test_usage_math() {
		$u = Usage::make( 'suggestions', 8, 10, 'a', 'b' );
		$this->assertSame( 2, $u->remaining() );
		$this->assertSame( 80, $u->percent() );
		$this->assertTrue( $u->crossed_80() );
		$u = Usage::make( 'suggestions', 7, 10, 'a', 'b' );
		$this->assertFalse( $u->crossed_80() );
		$u = Usage::make( 'suggestions', 12, 10, 'a', 'b' );
		$this->assertSame( 0, $u->remaining() );
		$this->assertSame( 100, $u->percent() );
		$u = Usage::make( 'suggestions', 500, -1, 'a', 'b' );
		$this->assertSame( -1, $u->remaining() );
		$this->assertSame( 0, $u->percent() );
		$this->assertFalse( $u->crossed_80() );
		$this->assertSame( 100, Usage::make( 'runs', 0, 0, 'a', 'b' )->percent() );
		$this->assertSame( array( 'meter', 'used', 'limit', 'window_start_gmt', 'window_end_gmt', 'remaining', 'percent', 'crossed_80' ), array_keys( $u->to_array() ) );
	}

	public function test_windows_in_site_timezone() {
		$GLOBALS['dpwap_test_options']['timezone_string'] = 'Asia/Kolkata'; // +05:30.
		$ts = strtotime( '2026-12-31 20:00:00 UTC' ); // Local: 2027-01-01 01:30 (a Friday).
		$this->assertSame( array( '2026-12-31 18:30:00', '2027-01-31 18:30:00' ), Windows::month( $ts ) );
		$this->assertSame( array( '2026-12-27 18:30:00', '2027-01-03 18:30:00' ), Windows::week( $ts ) ); // Mon 2026-12-28 local.
		$GLOBALS['dpwap_test_options']['timezone_string'] = '';
		$GLOBALS['dpwap_test_options']['gmt_offset']      = -5;
		$ts = strtotime( '2027-03-01 03:00:00 UTC' ); // Local: 2027-02-28 22:00 (Sunday).
		$this->assertSame( array( '2027-02-01 05:00:00', '2027-03-01 05:00:00' ), Windows::month( $ts ) );
		$this->assertSame( array( '2027-02-22 05:00:00', '2027-03-01 05:00:00' ), Windows::week( $ts ) );
	}
}
