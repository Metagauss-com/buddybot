<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

/**
 * Resume after a kill at every stage (TST-015, JOB-100..106).
 *
 * @covers-req TST-015
 * @covers-req JOB-101
 * @covers-req JOB-102
 * @covers-req JOB-104
 * @covers-req JOB-106
 */
class RunnerResumeTest extends RunnerTestCase {

	public function test_full_run_completes_through_all_stages_and_fires_completed() {
		$stages = array();
		foreach ( array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' ) as $s ) {
			$stages[ $s ] = $this->items( $s . '-', 2 );
		}
		$kit       = $this->kit( $stages );
		$run       = $kit->run( 'analysis' );
		$completed = 0;
		add_action(
			'dpwap_ai_run_completed',
			function () use ( &$completed ) {
				++$completed;
			}
		);
		for ( $i = 0; $i < 20 && 'completed' !== $kit->runs->find( $run['id'] )['status']; $i++ ) {
			$kit->runner->tick( 'cron' );
		}
		$row = $kit->runs->find( $run['id'] );
		$this->assertSame( 'completed', $row['status'] );
		$this->assertSame( 1, $completed );
		$this->assertCount( 16, $kit->job_rows( $run['id'] ) );
		$this->assertSame( 16, $row['jobs_done'] );
		$this->assertSame( 16 * 7, $row['spent_micros'] );
		$this->assertNotEmpty( $kit->queue->ticks, 'continuation scheduled' );
		remove_all_actions( 'dpwap_ai_run_completed' );
	}

	public function test_kill_mid_job_at_every_stage_resumes_without_duplicates() {
		foreach ( array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' ) as $kill_stage ) {
			$stages = array();
			foreach ( array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' ) as $s ) {
				$stages[ $s ] = $this->items( $s . '-', 2 );
			}
			$kit = $this->kit( $stages );
			$run = $kit->run( 'analysis' );
			add_filter(
				'dpwap_ai_slice_max_items',
				function () {
					return 1;
				}
			);
			// Run one job per tick until the kill stage is reached.
			for ( $i = 0; $i < 40 && $kill_stage !== $kit->runs->find( $run['id'] )['stage']; $i++ ) {
				$kit->runner->tick( 'cron' );
			}
			remove_all_filters( 'dpwap_ai_slice_max_items' );
			$this->assertSame( $kill_stage, $kit->runs->find( $run['id'] )['stage'] );
			// Simulated kill: a job is leased and its process dies (no complete, lock left behind).
			$job  = $kit->jobs->claim( (int) $run['id'], 30 );
			$this->assertNotNull( $job );
			$kit->lock->try_acquire( 'runner', 30 );
			$kit->clock->advance( 30 + 10 + 2 );
			for ( $i = 0; $i < 20 && 'completed' !== $kit->runs->find( $run['id'] )['status']; $i++ ) {
				$kit->runner->tick( 'cron' );
			}
			$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'], $kill_stage );
			$rows = $kit->job_rows( $run['id'] );
			$this->assertCount( 16, $rows, 'no duplicate jobs' );
			$keys = array_map(
				function ( $r ) {
					return $r['stage'] . ':' . $r['item_key'];
				},
				$rows
			);
			$this->assertSame( count( $keys ), count( array_unique( $keys ) ) );
			$effects = 0;
			foreach ( $kit->handlers->stages() as $s ) {
				$effects += count( $kit->handlers->get( $s )->effects );
			}
			$this->assertSame( 16, $effects, 'side effects by natural key, once each' );
		}
	}

	public function test_refresh_run_ends_after_collect_without_later_handlers() {
		$kit = $this->kit( array( 'collect' => $this->items( 'fetch:', 1 ) ) );
		$run = $kit->run( 'refresh' );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}

	public function test_failed_job_does_not_block_siblings_and_completes_with_errors() {
		$kit                                     = $this->kit( array( 'digest' => $this->items( 'p', 3 ) ) );
		$kit->handlers->get( 'digest' )->script = array( 'p2' => array( array( 'fail', 'bad' ) ) );
		$run                                     = $kit->run( 'analysis' );
		$kit->runner->tick( 'cron' );
		$row = $kit->runs->find( $run['id'] );
		$this->assertSame( 'completed_with_errors', $row['status'] );
		$this->assertSame( 1, $row['jobs_failed'] );
	}

	public function test_stage_without_handler_job_is_skipped_not_failed() {
		$kit = $this->kit( array( 'collect' => array( array( 'item_key' => 'fetch:1' ) ) ) );
		$kit->handlers->get( 'collect' )->script = array( 'fetch:1' => array( array( 'spawn', 'digest', array( array( 'item_key' => 'orphan' ) ) ) ) );
		$run = $kit->run( 'refresh' );
		$kit->runner->tick( 'cron' );
		$kit->runner->tick( 'cron' );
		$rows = $kit->job_rows( $run['id'] );
		$this->assertSame( 'skipped', $rows[1]['status'] );
		$this->assertSame( 'no_handler', $rows[1]['error_code'] );
	}

	public function test_next_items_paged_by_100() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 250 ) ) );
		$run = $kit->run( 'analysis', 'running' );
		$this->assertSame( 'digest', $kit->advancer->advance( $run ) );
		$this->assertCount( 100, $kit->job_rows( $run['id'] ), 'lazy fan-out' );
		$this->assertSame( '100', $kit->runs->find( $run['id'] )['cursor_json']['stage_cursor'] );
		$kit->advancer->advance( $run );
		$this->assertCount( 100, $kit->job_rows( $run['id'] ), 'next page only when fewer than 100 are open' );
		for ( $i = 0; $i < 30 && 'completed' !== $kit->runs->find( $run['id'] )['status']; $i++ ) {
			$kit->runner->tick( 'cron' );
		}
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
		$this->assertCount( 250, $kit->job_rows( $run['id'] ) );
	}
}
