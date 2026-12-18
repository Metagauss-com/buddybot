<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\PiiFilter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-022
 * @covers-req NFR-041
 * @covers-req DAT-025
 */
class PiiFilterTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	public function dropped() {
		return array(
			array( 'john.doe@gmail.com download', 'email' ),
			array( 'support mail me@site.co', 'email' ),
			array( 'call +1 555 123 4567', 'phone' ),
			array( 'phone 555-123-4567 plugin', 'phone' ),
			array( '(020) 7946 0958', 'phone' ),
			array( 'order 12345678', 'long_digits' ),
			array( 'invoice 0012345', 'long_digits' ),
			array( '@johnsmith plugin', 'handle' ),
			array( 'download by @jane_doe', 'handle' ),
			array( 'token a1b2c3d4e5f6g7h8i9j0k1l2m3n4', 'long_token' ),
			array( str_repeat( 'a ', 128 ), 'too_long' ),
		);
	}

	/**
	 * @dataProvider dropped
	 */
	public function test_reason( $query, $reason ) {
		$this->assertSame( $reason, PiiFilter::reason( $query ) );
	}

	public function test_ordinary_queries_kept() {
		foreach ( array( 'best wordpress download plugin 2026', 'how to export posts csv', 'wp 6.6 download manager', 'plugin version 3.0.0', str_repeat( 'b', 255 ), 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ) as $q ) {
			$this->assertSame( '', PiiFilter::reason( $q ), $q );
		}
	}

	public function test_filter_rows_threshold_and_counts() {
		$rows = array(
			array( 'query' => 'best download plugin', 'impressions' => 10 ),
			array( 'query' => 'rare query', 'impressions' => 4 ),
			array( 'query' => 'a@b.com', 'impressions' => 50 ),
			array( 'query' => 'c@d.org', 'impressions' => 50 ),
			array( 'query' => 'order 99999999', 'impressions' => 50 ),
		);
		$out = PiiFilter::filter_rows( $rows );
		$this->assertSame( array( $rows[0] ), $out['rows'] );
		$this->assertSame( array( 'below_threshold' => 1, 'email' => 2, 'long_digits' => 1 ), $out['dropped'] );
		$this->assertStringNotContainsString( '@', wp_json_encode( $out['dropped'] ) );
		$this->assertStringNotContainsString( '9999', wp_json_encode( $out ) );

		$out = PiiFilter::filter_rows( $rows, 3 );
		$this->assertCount( 2, $out['rows'] );

		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_min_impressions'] = 20;
		$out = PiiFilter::filter_rows( $rows );
		$this->assertSame( array(), $out['rows'] );
		$this->assertSame( 2, $out['dropped']['below_threshold'] );
		$this->assertSame( 5, PiiFilter::MIN_IMPRESSIONS );
	}
}
