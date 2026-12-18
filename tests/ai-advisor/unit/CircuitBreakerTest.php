<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Providers\Circuit_Breaker;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Circuit breaker: consecutive failures, escalation, half-open probe, auth-open (WP-12 extension).
 *
 * @covers-req AIP-061
 * @covers-req TST-189
 * @covers-req JOB-150
 * @covers-req JOB-151
 * @covers-req JOB-152
 */
class CircuitBreakerTest extends TestCase {

	/** @var int */
	private $now = 1800000000;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_transients']    = array();
		$GLOBALS['dpwap_test_options']       = array();
		$GLOBALS['dpwap_test_actions']       = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_transients']    = array();
		$GLOBALS['dpwap_test_options']       = array();
		$GLOBALS['dpwap_test_actions']       = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function cb() {
		return new Circuit_Breaker(
			function () {
				return $this->now;
			}
		);
	}

	private function open( $cb, $id ) {
		$opened = false;
		for ( $i = 0; $i < 5; $i++ ) {
			$opened = $cb->failure( $id );
		}
		return $opened;
	}

	private function actions( $hook ) {
		return array_values(
			array_filter(
				$GLOBALS['dpwap_test_actions'],
				function ( $a ) use ( $hook ) {
					return $a[0] === $hook;
				}
			)
		);
	}

	public function test_five_consecutive_failures_open_for_900_seconds_stored_as_option() {
		$cb = $this->cb();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertFalse( $cb->failure( 'anthropic' ) );
			$this->now += 3600; // No window: consecutive failures add up however far apart.
		}
		$this->assertFalse( $cb->is_open( 'anthropic' ) );
		$this->assertTrue( $cb->failure( 'anthropic' ) );
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->assertSame( 900, $cb->retry_in( 'anthropic' ) );
		$this->assertArrayHasKey( 'dpwap_ai_circuit_anthropic', $GLOBALS['dpwap_test_options'] );
		$this->assertArrayNotHasKey( 'dpwap_ai_circuit_anthropic', $GLOBALS['dpwap_test_transients'] );
		$this->assertCount( 1, $this->actions( 'dpwap_ai_circuit_opened' ) );
		$this->now += 901;
		$this->assertFalse( $cb->is_open( 'anthropic' ) );
	}

	public function test_success_resets_failures() {
		$cb = $this->cb();
		for ( $i = 0; $i < 4; $i++ ) {
			$cb->failure( 'openai' );
		}
		$cb->success( 'openai' );
		$this->assertFalse( $cb->failure( 'openai' ) );
		$this->assertSame( 1, $cb->state( 'openai' )['failures'] );
	}

	public function test_escalation_and_half_open_single_probe() {
		$cb = $this->cb();
		$this->assertTrue( $this->open( $cb, 'gemini' ) );
		$this->assertFalse( $cb->allow_probe( 'gemini' ), 'still open' );
		$this->now += 901;
		$this->assertTrue( $cb->allow_probe( 'gemini' ) );
		$this->assertFalse( $cb->allow_probe( 'gemini' ), 'exactly one probe' );
		$this->assertSame( 'half_open', $cb->state( 'gemini' )['state'] );
		$cb->probe_result( 'gemini', false );
		$this->assertSame( 3600, $cb->retry_in( 'gemini' ) );
		$this->now += 3601;
		$this->assertTrue( $cb->allow_probe( 'gemini' ) );
		$this->assertTrue( $cb->failure( 'gemini' ), 'probe failure through failure() re-opens' );
		$this->assertSame( 21600, $cb->retry_in( 'gemini' ) );
		$this->now += 21601;
		$this->assertTrue( $cb->allow_probe( 'gemini' ) );
		$cb->probe_result( 'gemini', false );
		$this->assertSame( 21600, $cb->retry_in( 'gemini' ), 'last step repeats' );
		$this->now += 21601;
		$this->assertTrue( $cb->allow_probe( 'gemini' ) );
		$cb->probe_result( 'gemini', true );
		$this->assertSame( 'closed', $cb->state( 'gemini' )['state'] );
		$this->assertSame( 0, $cb->state( 'gemini' )['step'] );
		$this->assertCount( 1, $this->actions( 'dpwap_ai_circuit_closed' ) );
		$this->assertCount( 4, $this->actions( 'dpwap_ai_circuit_opened' ) );
	}

	public function test_auth_open_never_auto_closes() {
		$cb = $this->cb();
		$cb->open_auth( 'anthropic', 'auth' );
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->now += 10 * 86400;
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->assertFalse( $cb->allow_probe( 'anthropic' ) );
		$cb->success( 'anthropic' );
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$cb->open_auth( 'anthropic', 'auth' );
		$this->assertCount( 1, $this->actions( 'dpwap_ai_circuit_opened' ), 'fires once' );
		$cb->close( 'anthropic' );
		$this->assertFalse( $cb->is_open( 'anthropic' ) );
		$this->assertCount( 1, $this->actions( 'dpwap_ai_circuit_closed' ) );
	}

	public function test_google_id_and_thresholds_filter() {
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_circuit_thresholds'] = array(
			'failures' => 2,
			'steps'    => array( 60 ),
		);
		$cb = $this->cb();
		$cb->failure( 'google' );
		$this->assertTrue( $cb->failure( 'google' ) );
		$this->assertSame( 60, $cb->retry_in( 'google' ) );
		$this->assertSame( 'dpwap_ai_circuit_google', Circuit_Breaker::key( 'google' ) );
	}

	public function test_old_transient_migrated_once() {
		$GLOBALS['dpwap_test_transients']['dpwap_ai_circuit_openai'] = array(
			'failures'   => 0,
			'first_gmt'  => $this->now - 100,
			'open_until' => $this->now + 500,
			'pauses'     => 1,
		);
		$cb = $this->cb();
		$this->assertTrue( $cb->is_open( 'openai' ) );
		$this->assertSame( 500, $cb->retry_in( 'openai' ) );
		$this->assertArrayNotHasKey( 'dpwap_ai_circuit_openai', $GLOBALS['dpwap_test_transients'] );
		$this->assertArrayHasKey( 'dpwap_ai_circuit_openai', $GLOBALS['dpwap_test_options'] );
	}

	public function test_second_consecutive_pause_notifies() {
		$cb = $this->cb();
		$this->open( $cb, 'anthropic' );
		$this->assertFalse( $cb->should_notify( 'anthropic' ) );
		$this->now += 901;
		$cb->allow_probe( 'anthropic' );
		$cb->probe_result( 'anthropic', false );
		$this->assertTrue( $cb->should_notify( 'anthropic' ) );
		$this->now += 3601;
		$cb->success( 'anthropic' );
		$this->assertFalse( $cb->should_notify( 'anthropic' ) );
	}

	public function test_failure_while_open_does_not_count() {
		$cb = $this->cb();
		$this->open( $cb, 'compat' );
		$this->assertFalse( $cb->failure( 'compat' ) );
		$this->assertSame( 900, $cb->retry_in( 'compat' ) );
	}

	public function test_providers_isolated() {
		$cb = $this->cb();
		$this->open( $cb, 'anthropic' );
		$this->assertTrue( $cb->is_open( 'anthropic' ) );
		$this->assertFalse( $cb->is_open( 'openai' ) );
		$this->assertSame( 0, $cb->state( 'openai' )['failures'] );
	}
}
