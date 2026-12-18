<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Tests\Fixtures\FixtureGenerator;

class FixtureGeneratorTest extends TestCase {

	public function test_same_seed_same_output() {
		$a = md5( json_encode( FixtureGenerator::site( 42, 10 ) ) );
		$b = md5( json_encode( FixtureGenerator::site( 42, 10 ) ) );
		$this->assertSame( $a, $b );
	}

	public function test_different_seed_different_output() {
		$this->assertNotSame(
			md5( json_encode( FixtureGenerator::site( 1, 10 ) ) ),
			md5( json_encode( FixtureGenerator::site( 2, 10 ) ) )
		);
	}

	public function test_contains_no_non_example_urls() {
		$json = json_encode( FixtureGenerator::site( 7, 20 ), JSON_UNESCAPED_SLASHES );
		$n    = preg_match_all( '#https?://[^\s"/]+#', $json, $m );
		$this->assertGreaterThan( 0, $n );
		foreach ( $m[0] as $origin ) {
			$this->assertSame( 'https://example.test', $origin );
		}
	}
}
