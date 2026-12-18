<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Pipeline\Candidate;
use BuddyBot\Advisor\Pipeline\Evidence;
use BuddyBot\Advisor\Signals\Signal;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req PIP-066
 * @covers-req PIP-072
 */
class EvidenceTest extends TestCase {

	private function sd() {
		return new Signal( 'striking_distance', 12, 'blue widget sizes', array( 'impressions' => 1240, 'clicks' => 11, 'ctr' => 0.00887, 'position' => 11.44 ), array( 'gsc:W90:12:abc' ) );
	}

	public function test_text_uses_snapshot_numbers_and_keys_are_numbered() {
		$e = Evidence::from_signal( $this->sd(), 1 );
		$this->assertSame( 'E1', $e['key'] );
		$this->assertSame( 'striking_distance', $e['type'] );
		$this->assertSame( 'Query "blue widget sizes": position 11.4, 1,240 impressions, 0.9% CTR in the last 90 days.', $e['text'] );
		$this->assertSame( array( 11.4, 1240.0, 0.9 ), array_column( $e['numbers'], 'value' ) );
		$this->assertSame( 'E3', Evidence::from_signal( $this->sd(), 3 )['key'] );
	}

	public function test_pii_query_hidden() {
		$s = new Signal( 'zero_click', 3, 'mail jane@example.test', array( 'impressions' => 40, 'position' => 5 ), array() );
		$this->assertStringNotContainsString( 'jane', Evidence::text_for( $s ) );
	}

	public function test_unknown_numbers_and_whitelist() {
		$e       = Evidence::from_signal( $this->sd(), 1 );
		$c       = Candidate::make( array( 'candidate_id' => 'c1-1', 'kind' => 'edit', 'post_id' => 12 ) );
		$allowed = Evidence::allowed_numbers( $c, array( 'evidence' => array( $e ), 'word_count' => 830 ) );
		$seps    = array( ',', '.' );
		$this->assertSame( array(), Evidence::unknown_numbers( 'At position 11.4 with 1,240 impressions and 0.9% CTR [E1], 830 words, 3 tips.', $allowed, $seps ) );
		$this->assertSame( array( '5,000', '12.5' ), Evidence::unknown_numbers( 'Could reach 5,000 clicks, 12.5% CTR [E12].', $allowed, $seps ) );
		$this->assertSame( array(), Evidence::unknown_numbers( 'Position 11,4 mit 1.240 Impressionen [E1].', $allowed, array( '.', ',' ) ) );
		$this->assertSame( 1240.5, Evidence::parse_number( '1.240,5', array( '.', ',' ) ) );
		$this->assertSame( 1240.0, Evidence::parse_number( '1,240', array( ',', '.' ) ) );
		$this->assertSame( array( '11' ), Evidence::unknown_numbers( 'eleven 11', array_map( 'floatval', range( 0, 10 ) ), $seps ) );
	}

	public function test_precheck_line() {
		$this->assertSame( 'An existing post already covers this intent.', Evidence::precheck( 2 )['text'] );
	}
}
