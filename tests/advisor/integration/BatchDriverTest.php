<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Batch_Status;

/**
 * Batch driver: submit, poll, settle through the submitting handler (D-093), fallback to split.
 *
 * @covers-req JOB-125
 * @covers-req AIP-140
 */
class BatchDriverTest extends RunnerTestCase {

	private function provider() {
		return new class() {
			public $submitted = array();
			public $state     = 'in_progress';
			public $results   = array();
			public function submit_batch( array $requests ) {
				$this->submitted[] = $requests;
				$h                 = new Batch_Handle();
				$h->provider       = 'anthropic';
				$h->id             = 'msgbatch_' . count( $this->submitted );
				$h->submitted_gmt  = '2026-12-17 00:00:00';
				foreach ( $requests as $r ) {
					$h->custom_ids[] = $r->custom_id;
				}
				return $h;
			}
			public function poll_batch( Batch_Handle $h ) {
				$s        = new Batch_Status();
				$s->state = $this->state;
				return $s;
			}
			public function fetch_batch_results( Batch_Handle $h ) {
				return $this->results;
			}
		};
	}

	private function setup_batch( $n = 2 ) {
		$kit                                      = $this->kit( array( 'digest' => $this->items( 'p', $n ) ) );
		$kit->handlers->get( 'digest' )->batch   = true;
		$kit->providers['anthropic']              = $this->provider();
		$run                                      = $kit->run( 'analysis', 'running' );
		$kit->advancer->advance( $run );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$kit->jobs->table()} SET provider = %s, exec_mode = %s WHERE run_id = %d", 'anthropic', 'batch', $run['id'] ) );
		$jobs = array();
		while ( null !== ( $j = $kit->jobs->claim( (int) $run['id'], 300 ) ) ) {
			$jobs[] = $j;
		}
		$ctx = new Step_Context( $kit->runs->find( $run['id'] ), 'cron', microtime( true ) + 60, 30, new NullLogger() );
		return array( $kit, $kit->runs->find( $run['id'] ), $jobs, $ctx );
	}

	public function test_submit_marks_awaiting_and_stores_handle_in_cursor() {
		list( $kit, $run, $jobs, $ctx ) = $this->setup_batch();
		$this->assertCount( 2, $jobs );
		$this->assertSame( 2, $kit->batch->collect_and_submit( $run, $jobs, $ctx ) );
		$this->assertSame( array( 'awaiting_batch', 'awaiting_batch' ), array_column( $kit->job_rows( $run['id'] ), 'status' ) );
		$this->assertArrayHasKey( 'msgbatch_1', $kit->batch->batches( (int) $run['id'] ) );
		$this->assertSame( array( 'j' . $jobs[0]['id'], 'j' . $jobs[1]['id'] ), array_map( function ( $r ) { return $r->custom_id; }, $kit->providers['anthropic']->submitted[0] ) ); // phpcs:ignore
	}

	public function test_in_progress_waits_then_ended_settles_through_handler() {
		list( $kit, $run, $jobs, $ctx ) = $this->setup_batch();
		$kit->batch->collect_and_submit( $run, $jobs, $ctx );
		$persisted = array();
		$persist   = function ( $job, $r ) use ( &$persisted, $kit ) {
			$persisted[] = $job['id'];
			$kit->jobs->complete( (int) $job['id'], (string) $job['lease_token'], array() );
		};
		$out = $kit->batch->poll( $run, $ctx, $persist );
		$this->assertSame( array( 1, 0 ), array( $out['polled'], $out['settled'] ) );

		$p          = $kit->providers['anthropic'];
		$p->state   = 'ended';
		$p->results = array( 'j' . $jobs[0]['id'] => array( 'ok' => true ) );
		$out        = $kit->batch->poll( $run, $ctx, $persist );
		$this->assertSame( 2, $out['settled'] );
		$this->assertCount( 2, $persisted );
		$h = $kit->handlers->get( 'digest' );
		$this->assertSame( array( 'ok' => true ), $h->results['p1'], 'result handed to the submitting handler' );
		$this->assertWPError( $h->results['p2'], 'missing result is an error for that item' );
		$this->assertSame( array(), $kit->batch->batches( (int) $run['id'] ), 'handle forgotten' );
	}

	public function test_expired_batch_falls_back_to_split() {
		list( $kit, $run, $jobs, $ctx ) = $this->setup_batch();
		$kit->batch->collect_and_submit( $run, $jobs, $ctx );
		$kit->providers['anthropic']->state = 'expired';
		$out                                = $kit->batch->poll(
			$run,
			$ctx,
			function () {
			}
		);
		$this->assertSame( 2, $out['fallback'] );
		$rows = $kit->job_rows( $run['id'] );
		$this->assertSame( array( 'pending', 'pending' ), array_column( $rows, 'status' ) );
		$this->assertSame( array( 'split', 'split' ), array_column( $rows, 'exec_mode' ) );
	}

	public function test_handler_without_batch_request_goes_split() {
		list( $kit, $run, $jobs, $ctx ) = $this->setup_batch( 1 );
		$kit->handlers->get( 'digest' )->batch = false;
		$this->assertSame( 0, $kit->batch->collect_and_submit( $run, $jobs, $ctx ) );
		$row = $kit->job_rows( $run['id'] )[0];
		$this->assertSame( array( 'pending', 'split' ), array( $row['status'], $row['exec_mode'] ) );
	}
}
