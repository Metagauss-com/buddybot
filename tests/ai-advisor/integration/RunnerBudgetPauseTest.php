<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Http\ConsentGate;

/**
 * Error mapping: budget pauses and their resume rules, circuit, consent, rate limits, throttle (JOB-141, JOB-150..153).
 *
 * @covers-req JOB-153
 * @covers-req JOB-151
 * @covers-req JOB-141
 * @covers-req AIP-111
 */
class RunnerBudgetPauseTest extends RunnerTestCase {

	private function erroring( $code, $data = array(), $stage = 'digest' ) {
		$kit                                   = $this->kit( array( $stage => $this->items( 'p', 2 ) ) );
		$kit->handlers->get( $stage )->script = array( 'p1' => array( array( 'error', $code, $data ) ) );
		return $kit;
	}

	public function test_budget_day_pause_resumes_after_day_change_budget_run_never() {
		$kit    = $this->erroring( 'dpwap_ai_budget_exceeded', array( 'raw_code' => 'budget_day' ) );
		$scopes = array();
		add_action(
			'dpwap_ai_budget_paused',
			function ( $id, $scope ) use ( &$scopes ) {
				$scopes[] = $scope;
			},
			10,
			2
		);
		$run = $kit->runs->create( array( 'trigger_type' => 'schedule', 'idempotency_key' => 'sched:x', 'mode' => 'analysis' ) );
		$kit->runner->tick( 'cron' );
		$row = $kit->runs->find( $run['id'] );
		$this->assertSame( array( 'paused', 'budget_day' ), array( $row['status'], $row['pause_reason'] ) );
		$this->assertSame( array( 'day' ), $scopes );
		$this->assertSame( 'pending', $kit->job_rows( $run['id'] )[0]['status'], 'job not consumed' );
		$this->assertFalse( $kit->runner->maybe_resume( $kit->runs->find( $run['id'] ) ), 'same day' );
		$kit->clock->advance( 86400 );
		$this->assertTrue( $kit->runner->maybe_resume( $kit->runs->find( $run['id'] ) ) );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
		remove_all_actions( 'dpwap_ai_budget_paused' );

		$kit2 = $this->erroring( 'dpwap_ai_budget_exceeded', array( 'raw_code' => 'budget_run' ) );
		$r2   = $kit2->runs->create( array( 'trigger_type' => 'schedule', 'idempotency_key' => 'sched:y', 'mode' => 'analysis' ) );
		$kit2->runner->tick( 'cron' );
		$kit2->clock->advance( 40 * 86400 );
		$this->assertFalse( $kit2->runner->maybe_resume( $kit2->runs->find( $r2['id'] ) ) );
		$this->assertSame( 'budget_run', $kit2->runs->find( $r2['id'] )['pause_reason'] );
	}

	public function test_auth_opens_circuit_pauses_and_resumes_only_after_close() {
		$kit = $this->erroring( 'dpwap_ai_auth', array( 'provider' => 'anthropic' ) );
		$run = $kit->run( 'analysis' );
		global $wpdb;
		$kit->runner->tick( 'cron' );
		$row = $kit->runs->find( $run['id'] );
		$this->assertSame( array( 'paused', 'circuit_open' ), array( $row['status'], $row['pause_reason'] ) );
		$this->assertTrue( $kit->circuit->is_open( 'anthropic' ) );
		$kit->clock->advance( 86400 * 3 );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'paused', $kit->runs->find( $run['id'] )['status'], 'auth-open never auto-closes' );
		$kit->circuit->close( 'anthropic' );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed_with_errors', $kit->runs->find( $run['id'] )['status'] );
		unset( $wpdb );
	}

	public function test_rate_limit_retries_with_retry_after_and_long_one_pauses() {
		$kit = $this->erroring( 'dpwap_ai_rate_limit', array( 'retry_after' => 120 ) );
		$run = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$job = $kit->job_rows( $run['id'] )[0];
		$this->assertSame( 'retry_wait', $job['status'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $kit->clock->now() + 120 ), $job['next_attempt_gmt'] );
		$this->assertSame( 120, end( $kit->queue->ticks )[2], 'continuation waits for the retry' );

		$kit2 = $this->erroring( 'dpwap_ai_rate_limit', array( 'retry_after' => 30000 ) );
		$r2   = $kit2->run( 'analysis' );
		$kit2->runner->tick( 'cron' );
		$this->assertSame( 'rate_limited', $kit2->runs->find( $r2['id'] )['pause_reason'] );
		$kit2->clock->advance( 30001 );
		$this->assertTrue( $kit2->runner->maybe_resume( $kit2->runs->find( $r2['id'] ) ) );
	}

	public function test_timeout_lowers_exec_mode() {
		$kit = $this->erroring( 'dpwap_ai_timeout', array(), 'execute' );
		$run = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$job = $kit->job_rows( $run['id'] )[0];
		$this->assertSame( array( 'retry_wait', 'split' ), array( $job['status'], $job['exec_mode'] ) );
	}

	public function test_consent_revoked_pauses() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 1 ) ) );
		$run = $kit->run( 'analysis' );
		ConsentGate::revoke( 1 );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'consent_revoked', $kit->runs->find( $run['id'] )['pause_reason'] );
	}

	public function test_throttle_pauses_only_before_generation() {
		$kit = $this->erroring( 'dpwap_ai_throttled', array( 'deferred_until' => '2027-03-01 00:00:00' ), 'execute' );
		$run = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'throttled', $kit->runs->find( $run['id'] )['pause_reason'] );

		$kit2                                      = $this->kit( array( 'execute' => $this->items( 'p', 2 ) ) );
		$kit2->handlers->get( 'execute' )->script = array( 'p2' => array( array( 'error', 'dpwap_ai_throttled', array() ) ) );
		$r2                                        = $kit2->run( 'analysis' );
		$kit2->runner->tick( 'cron' );
		$row = $kit2->runs->find( $r2['id'] );
		$this->assertSame( 'completed', $row['status'], 'never paused mid-way' );
		$this->assertSame( 'skipped', $kit2->job_rows( $r2['id'] )[1]['status'] );
	}

	public function test_half_open_probe_closes_circuit() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 2 ) ) );
		$run = $kit->run( 'analysis', 'running' );
		$kit->advancer->advance( $run );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$kit->jobs->table()} SET provider = %s WHERE run_id = %d", 'anthropic', $run['id'] ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$kit->circuit->failure( 'anthropic' );
		}
		$kit->runner->tick( 'cron' );
		$this->assertSame( array(), $kit->handlers->get( 'digest' )->calls, 'open circuit: provider skipped at claim' );
		$kit->clock->advance( 901 );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'closed', $kit->circuit->state( 'anthropic' )['state'] );
		$this->assertCount( 1, $kit->handlers->get( 'digest' )->calls, 'exactly one probe in that slice' );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}
}
