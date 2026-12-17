<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

/**
 * Host time limits (TST-160, JOB-122..126).
 *
 * @covers-req TST-160
 * @covers-req JOB-124
 * @covers-req JOB-126
 */
class HostLimitTest extends RunnerTestCase {

	public function test_simulated_fatal_marks_job_and_records_ceiling() {
		$kit = $this->kit( array( 'execute' => $this->items( 'e', 1 ) ) );
		$run = $kit->run( 'analysis', 'running' );
		$kit->advancer->advance( $run );
		$job = $kit->jobs->claim( (int) $run['id'], 60 );
		$kit->runner->set_current_job( $job['lease_token'], $kit->clock->seconds() );
		$kit->clock->advance( 30 );
		$this->assertFalse( $kit->runner->on_shutdown( array( 'type' => E_WARNING, 'message' => 'x' ) ) );
		$this->assertTrue( $kit->runner->on_shutdown( array( 'type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded' ) ) );
		$row = $kit->jobs->find( $job['id'] );
		$this->assertSame( array( 'pending', 'split', 'host_time_limit' ), array( $row['status'], $row['exec_mode'], $row['error_code'] ) );
		$this->assertEquals( 24.0, get_option( 'dpwap_ai_host_profile' )['observed_ceiling_s'] );
		$this->assertSame( 24, $kit->host->cron_budget_s() );
	}

	public function test_too_long_for_cron_without_batch_or_split_pauses_and_resumes_when_budget_raised() {
		$kit = $this->kit( array( 'execute' => $this->items( 'e', 1 ) ) );
		$kit->handlers->get( 'execute' )->expected = 90;
		add_filter(
			'dpwap_ai_host_profile',
			function ( $p ) {
				$p['cron_budget_s'] = 50;
				return $p;
			}
		);
		$run = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$row = $kit->runs->find( $run['id'] );
		$this->assertSame( array( 'paused', 'host_time_limit' ), array( $row['status'], $row['pause_reason'] ) );
		$this->assertNotEmpty(
			array_filter(
				$kit->logger->lines,
				function ( $l ) {
					return 'AI-RUN-006' === ( $l[2]['code'] ?? '' );
				}
			)
		);
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'paused', $kit->runs->find( $run['id'] )['status'], 'stays paused at the same budget' );
		remove_all_filters( 'dpwap_ai_host_profile' );
		add_filter(
			'dpwap_ai_host_profile',
			function ( $p ) {
				$p['cron_budget_s'] = 200;
				return $p;
			}
		);
		add_filter(
			'dpwap_ai_time_budget',
			function () {
				return 150;
			}
		);
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}

	public function test_split_handler_replaces_long_job() {
		$kit = $this->kit( array( 'execute' => $this->items( 'e', 1 ) ) );
		$h   = $kit->handlers->get( 'execute' );
		$h->expected = 200;
		$h->split    = array( array( 'item_key' => 'e1a', 'expected_seconds' => 5 ), array( 'item_key' => 'e1b', 'expected_seconds' => 5 ) );
		$run = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$keys = array_column( $kit->job_rows( $run['id'] ), 'item_key' );
		$this->assertSame( array( 'e1', 'e1a', 'e1b' ), $keys );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}
}
