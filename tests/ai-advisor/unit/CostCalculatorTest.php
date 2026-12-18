<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Calculator;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Usage;

/**
 * Golden numbers (micros = ceil( sum( tokens x price per 1M ) / 1e6 )):
 * - sonnet 1000 in / 500 out: (1000*2,000,000 + 500*10,000,000)/1e6 = 7000.
 * - sonnet batch same usage: (1000*1,000,000 + 500*5,000,000)/1e6 = 3500.
 * - sonnet 1000 cached read: 1000*100,000/1e6 = 100.
 * - haiku 1 input token: 100,000/1e6 = 0.1 -> 1 (round up).
 * - haiku 100,000 in (not above the step): 100,000*100,000/1e6 = 10,000.
 * - haiku 150,000 in + 1000 out (step): (150,000*500,000 + 1000*2,500,000)/1e6 = 77,500.
 * - flash-lite batch (no batch price -> standard) 1000 in: 300.
 * - fable 2,000,000 in + 2,000,000 out: (2e6*8e6 + 2e6*4e7)/1e6 = 96,000,000 (overflow guard).
 *
 * @covers-req AIP-114
 * @covers-req AIP-121
 * @covers-req AIP-152
 */
class CostCalculatorTest extends TestCase {

	private function m( $provider, $id ) {
		$GLOBALS['dpwap_test_options'] = array();
		Catalogue::reset_cache();
		return ( new Catalogue() )->model( $provider, $id );
	}

	private function u( $a ) {
		return Usage::from_array( $a );
	}

	public function test_golden_numbers() {
		$sonnet = $this->m( 'anthropic', 'claude-sonnet-5-5' );
		$this->assertSame( 7000, Cost_Calculator::micros( $sonnet, $this->u( array( 'input' => 1000, 'output' => 500 ) ) ) );
		$this->assertSame( 3500, Cost_Calculator::micros( $sonnet, $this->u( array( 'input' => 1000, 'output' => 500 ) ), true ) );
		$this->assertSame( 100, Cost_Calculator::micros( $sonnet, $this->u( array( 'cached_read' => 1000 ) ) ) );
		$this->assertSame( 7000, Cost_Calculator::estimate( $sonnet, 1000, 500 ) );
		$haiku = $this->m( 'anthropic', 'claude-haiku-5-5' );
		$this->assertSame( 1, Cost_Calculator::micros( $haiku, $this->u( array( 'input' => 1 ) ) ) );
		$this->assertSame( 10000, Cost_Calculator::micros( $haiku, $this->u( array( 'input' => 100000 ) ) ) );
		$this->assertSame( 77500, Cost_Calculator::micros( $haiku, $this->u( array( 'input' => 150000, 'output' => 1000 ) ) ) );
		$lite = $this->m( 'gemini', 'gemini-3.5-flash-lite' );
		$this->assertTrue( Cost_Calculator::batch_fallback( $lite ) );
		$this->assertSame( 300, Cost_Calculator::micros( $lite, $this->u( array( 'input' => 1000 ) ), true ) );
		$this->assertSame( 0, Cost_Calculator::micros( $lite, $this->u( array() ) ) );
	}

	public function test_overflow_case() {
		$fable = $this->m( 'anthropic', 'claude-fable-5-2' );
		$this->assertSame( 96000000, Cost_Calculator::micros( $fable, $this->u( array( 'input' => 2000000, 'output' => 2000000 ) ) ) );
		$this->assertIsInt( Cost_Calculator::micros( $fable, $this->u( array( 'input' => 2000000, 'output' => 2000000 ) ) ) );
	}

	public function test_unknown_price_is_null() {
		$this->assertNull( Cost_Calculator::micros( Model_Info::synthetic( 'compat', 'x' ), $this->u( array( 'input' => 1 ) ) ) );
		// gpt-5.4-mini lists no cache-write price (WP-08 filled the GPT-6 rows).
		$openai = $this->m( 'openai', 'gpt-5.4-mini' );
		$this->assertNull( $openai->price_cache_write_micros );
		$this->assertNull( Cost_Calculator::micros( $openai, $this->u( array( 'cache_write' => 10 ) ) ) );
	}

	public function test_credits_unit_passes_through() {
		$m = Model_Info::from_array( array( 'id' => 'h', 'provider' => 'hosted', 'unit' => 'credit_micros', 'price_in' => 1000000, 'price_out' => 1000000 ) );
		$this->assertSame( 'credit_micros', $m->unit );
		$this->assertSame( 3, Cost_Calculator::micros( $m, $this->u( array( 'input' => 1, 'output' => 2 ) ) ) );
	}

	public function test_heuristics() {
		$this->assertSame( 0, Cost_Calculator::tokens_from_chars( 0 ) );
		$this->assertSame( 1, Cost_Calculator::tokens_from_chars( 1 ) );
		$this->assertSame( 2, Cost_Calculator::tokens_from_chars( 8 ) );
		$this->assertSame( 3, Cost_Calculator::tokens_from_chars( 9 ) );
		$this->assertSame( 13, Cost_Calculator::anthropic_heuristic( 10 ) );
		$this->assertSame( 2, Cost_Calculator::anthropic_heuristic( 1 ) );
	}
}
