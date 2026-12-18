<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\Runner_State;
use BuddyBot\Advisor\Jobs\Throttle_Gate;

/**
 * Throttle wiring: runs meter at creation, suggestions grant per run, D-096 run_started_gmt.
 *
 * @covers-req JOB-150
 * @covers-req LIC-030
 */
class ThrottleGateTest extends RunnerTestCase {

	public function test_every_reserve_passes_run_started_gmt() {
		$kit = $this->kit( array() );
		$run = $kit->factory->create( 'manual', 'analysis' );
		$this->assertIsArray( $run );
		$started = $kit->runs->find( $run['id'] )['started_gmt'];
		$kit->throttle->grant( (int) $run['id'], 5, array( 'new_posts' => 5 ) );
		$this->assertCount( 2, $kit->entitlement->reserves );
		foreach ( $kit->entitlement->reserves as $r ) {
			$this->assertArrayHasKey( 'run_started_gmt', $r[2], 'D-096: ' . $r[0] );
			$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $r[2]['run_started_gmt'] );
		}
		$this->assertSame( 'runs', $kit->entitlement->reserves[0][0] );
		if ( '' !== (string) $started ) {
			$this->assertSame( $started, $kit->entitlement->reserves[1][2]['run_started_gmt'] );
		}
	}

	public function test_admit_run_uses_given_start_time() {
		$kit = $this->kit( array() );
		$kit->throttle->admit_run( 'analysis', 'manual', '2026-12-01 10:00:00' );
		$this->assertSame( '2026-12-01 10:00:00', $kit->entitlement->reserves[0][2]['run_started_gmt'] );
	}

	public function test_non_generating_modes_never_reserve() {
		$kit = $this->kit( array() );
		$this->assertNull( $kit->throttle->admit_run( 'refresh', 'manual' ) );
		$this->assertFalse( Throttle_Gate::generating( 'refresh' ) );
		$this->assertSame( array(), $kit->entitlement->reserves );
	}

	public function test_manual_throttled_answers_error_scheduled_is_deferred() {
		$kit                       = $this->kit( array() );
		$kit->entitlement->grant['runs'] = 0;
		$err = $kit->factory->create( 'manual', 'analysis' );
		$this->assertWPError( $err );
		$this->assertSame( 'dpwap_ai_throttled', $err->get_error_code() );
		$this->assertSame( '', (string) ( Runner_State::get()['deferred_reason'] ?? '' ) );

		$err2 = $kit->factory->create( 'schedule', 'analysis' );
		$this->assertWPError( $err2 );
		$state = Runner_State::get();
		$this->assertSame( array( 'throttled', '2027-02-01 00:00:00' ), array( $state['deferred_reason'], $state['deferred_until_gmt'] ) );
		$this->assertNull( $kit->runs->active(), 'no run created' );
	}

	public function test_grant_is_idempotent_and_release_once() {
		$kit                                    = $this->kit( array() );
		$kit->entitlement->grant['suggestions'] = 3;
		$run                                    = $kit->run( 'analysis', 'running' );
		$d1                                     = $kit->throttle->grant( (int) $run['id'], 10 );
		$d2                                     = $kit->throttle->grant( (int) $run['id'], 10 );
		$this->assertSame( 3, $d1->granted() );
		$this->assertSame( $d1->reservation_id(), $d2->reservation_id() );
		$this->assertCount( 1, $kit->entitlement->reserves );
		$kit->throttle->consume( (int) $run['id'], 77 );
		$this->assertSame( array( array( 'suggestions', 1, 77 ) ), $kit->entitlement->consumed );
		$kit->throttle->release( (int) $run['id'] );
		$kit->throttle->release( (int) $run['id'] );
		$this->assertSame( array( 'res-1' ), $kit->entitlement->released );
	}
}
