<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Google\Query_Filter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req GOO-090
 * @covers-req GOO-091
 * @covers-req DAT-025
 * @covers-req TST-017
 * @covers-req TST-022
 */
class QueryFilterTest extends TestCase {

	private function samples() {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/signals/pii_samples.json' ), true );
	}

	private function filter( &$calls = null ) {
		$s     = $this->samples();
		$calls = 0;
		return new Query_Filter(
			function () use ( $s, &$calls ) {
				++$calls;
				return $s['display_names'];
			}
		);
	}

	public function test_listed_samples_dropped_with_reason() {
		$f = $this->filter();
		foreach ( $this->samples()['drop'] as $d ) {
			$this->assertFalse( $f->is_safe( $d['q'] ), $d['reason'] );
			$this->assertSame( $d['reason'], $f->reason( $d['q'] ) );
		}
	}

	public function test_benign_samples_kept() {
		$f = $this->filter();
		foreach ( $this->samples()['keep'] as $q ) {
			$this->assertTrue( $f->is_safe( $q ), $q );
			$this->assertTrue( $f->is_safe( $q, 'prompt' ), $q );
		}
	}

	public function test_card_luhn() {
		$this->assertTrue( Query_Filter::luhn( '4111111111111111' ) );
		$this->assertFalse( Query_Filter::luhn( '4111111111111112' ) );
		$this->assertFalse( Query_Filter::luhn( '411111111111' ) );
	}

	public function test_prompt_cap_120_vs_store_255() {
		$f = $this->filter();
		$q = trim( str_repeat( 'widget ', 20 ) ); // 139 chars.
		$this->assertTrue( $f->is_safe( $q, 'store' ) );
		$this->assertSame( 'too_long_prompt', $f->reason( $q, 'prompt' ) );
		$this->assertSame( 'too_long', $f->reason( str_repeat( 'w', 256 ), 'store' ) );
	}

	public function test_names_list_built_once_and_never_in_output() {
		$f    = $this->filter( $calls );
		$rows = array(
			array( 'query' => 'widget review by Jane Example', 'impressions' => 9 ),
			array( 'query' => 'Rob Q Tester pricing', 'impressions' => 9 ),
			array( 'query' => 'widget pricing', 'impressions' => 9 ),
			array( 'query' => '', 'impressions' => 9 ),
		);
		$out  = $f->filter_rows( $rows, 'store' );
		$this->assertSame( 1, $calls );
		$this->assertCount( 2, $out['rows'] );
		$this->assertSame( array( 'display_name' => 2 ), $out['dropped'] );
		$this->assertStringNotContainsStringIgnoringCase( 'jane', wp_json_encode( $out ) );
		$this->assertStringNotContainsStringIgnoringCase( 'tester', wp_json_encode( $out ) );
	}
}
