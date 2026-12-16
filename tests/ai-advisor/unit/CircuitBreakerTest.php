<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Providers\Circuit_Breaker;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req AIP-061
 * @covers-req TST-189
 */
class CircuitBreakerTest extends TestCase {

	/** @var int */
	private $now = 1800000000;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_transients'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_transients'] = array();
		parent::tear_down();
	}

	private function cb() {
		return new Circuit_Breaker(
			function () {
				return $this->now;
			}
		);
	}

	public function test_five_failures_in_window_open_for_30_minutes() {
		$cb = $this->cb();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertFalse( $cb->failure( 'anthropic' ) );
			$this->now += 60;
		}
		$this->assertFalse( $cb->is_open( 'anthropic' ) );
		$this->assertTrue( $cb->failure( 'anthropic' ) );
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->assertSame( 1800, $cb->retry_in( 'anthropic' ) );
		$this->assertArrayHasKey( 'dpwap_ai_circuit_anthropic', $GLOBALS['dpwap_test_transients'] );
		$this->now += 1801;
		$this->assertFalse( $cb->is_open( 'anthropic' ) );
	}

	public function test_four_then_success_resets() {
		$cb = $this->cb();
		for ( $i = 0; $i < 4; $i++ ) {
			$cb->failure( 'openai' );
		}
		$cb->success( 'openai' );
		$this->assertFalse( $cb->failure( 'openai' ) );
		$this->assertSame( 1, $cb->state( 'openai' )['failures'] );
	}

	public function test_failures_outside_window_do_not_add_up() {
		$cb = $this->cb();
		for ( $i = 0; $i < 4; $i++ ) {
			$cb->failure( 'gemini' );
		}
		$this->now += 601;
		$this->assertFalse( $cb->failure( 'gemini' ) );
		$this->assertSame( 1, $cb->state( 'gemini' )['failures'] );
	}

	public function test_second_consecutive_pause_notifies() {
		$cb = $this->cb();
		for ( $i = 0; $i < 5; $i++ ) {
			$cb->failure( 'anthropic' );
		}
		$this->assertFalse( $cb->should_notify( 'anthropic' ) );
		$this->now += 1801;
		for ( $i = 0; $i < 5; $i++ ) {
			$cb->failure( 'anthropic' );
		}
		$this->assertTrue( $cb->should_notify( 'anthropic' ) );
		$this->now += 1801;
		$cb->success( 'anthropic' );
		$this->assertFalse( $cb->should_notify( 'anthropic' ) );
	}

	public function test_providers_isolated() {
		$cb = $this->cb();
		for ( $i = 0; $i < 5; $i++ ) {
			$cb->failure( 'anthropic' );
		}
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->assertFalse( $cb->is_open( 'openai' ) );
		$this->assertSame( 0, $cb->state( 'openai' )['failures'] );
	}

	public function test_failure_while_open_is_ignored() {
		$cb = $this->cb();
		for ( $i = 0; $i < 5; $i++ ) {
			$cb->failure( 'anthropic' );
		}
		$this->assertFalse( $cb->failure( 'anthropic' ) );
		$this->assertSame( 1, $cb->state( 'anthropic' )['pauses'] );
	}
}
