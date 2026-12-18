<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

/**
 * Slice time budget, item cap, memory abort, one summary row (TST-055/056, JOB-110..115).
 *
 * @covers-req TST-055
 * @covers-req TST-056
 * @covers-req JOB-110
 * @covers-req JOB-111
 * @covers-req JOB-115
 */
class RunnerBudgetTest extends RunnerTestCase {

	public function test_no_slice_exceeds_budget_with_15s_latency() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 6 ) ) );
		$h   = $kit->handlers->get( 'digest' );
		$h->expected = 15;
		foreach ( range( 1, 6 ) as $i ) {
			$h->script[ 'p' . $i ] = array( array( 'latency', 15 ) );
		}
		$run = $kit->run( 'analysis' );
		$this->assertSame( 20.0, $kit->host->time_budget() );
		$slices = 0;
		while ( 'completed' !== $kit->runs->find( $run['id'] )['status'] && $slices < 20 ) {
			$t0 = $kit->clock->seconds();
			$r  = $kit->runner->tick( 'cron' );
			$this->assertLessThanOrEqual( 20.0, $kit->clock->seconds() - $t0, 'slice within budget' );
			$this->assertLessThanOrEqual( 1, $r->handled() );
			++$slices;
		}
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
		$this->assertGreaterThanOrEqual( 6, $slices );
	}

	public function test_25_item_cap_and_summary_row_per_slice() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 60 ) ) );
		$run = $kit->run( 'analysis' );
		$r   = $kit->runner->tick( 'cron' );
		$this->assertSame( 25, $r->handled() );
		$summaries = array_filter(
			$kit->logger->lines,
			function ( $l ) {
				return 'Runner slice finished.' === $l[1];
			}
		);
		$this->assertCount( 1, $summaries );
		add_filter(
			'dpwap_ai_slice_max_items',
			function () {
				return 5;
			}
		);
		$this->assertSame( 5, $kit->runner->tick( 'cron' )->handled() );
		$this->assertSame( 'running', $kit->runs->find( $run['id'] )['status'] );
	}

	public function test_memory_abort() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 3 ) ) );
		$run = $kit->run( 'analysis' );
		$kit->runner->set_memory_probe(
			function () {
				return 0.85;
			}
		);
		$r = $kit->runner->tick( 'cron' );
		$this->assertSame( 0, $r->handled() );
		$this->assertSame( 1, $kit->runs->find( $run['id'] )['stats_json']['blocked_by_memory'] );
	}

	public function test_admin_step_defers_long_job_to_cron_and_never_starts_it() {
		$kit                                       = $this->kit( array( 'execute' => $this->items( 'e', 1 ) ) );
		$kit->handlers->get( 'execute' )->expected = 40;
		$run                                       = $kit->run( 'analysis' );
		$r                                         = $kit->runner->tick( 'admin_step' );
		$this->assertSame( 0, $r->handled() );
		$this->assertSame( array(), $kit->handlers->get( 'execute' )->calls );
		$this->assertSame( 'pending', $kit->job_rows( $run['id'] )[0]['status'] );
		$this->assertSame( '0', $kit->job_rows( $run['id'] )[0]['attempts'], 'unclaim gives the attempt back' );
		add_filter(
			'dpwap_ai_time_budget',
			function () {
				return 60;
			}
		);
		$kit->runner->tick( 'cron' );
		$this->assertSame( array( 'e1' ), $kit->handlers->get( 'execute' )->calls );
	}

	public function test_lock_held_returns_locked_and_runner_state_recorded() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 1 ) ) );
		$kit->run( 'analysis' );
		$other = $kit->lock->try_acquire( 'runner', 60 );
		$r     = $kit->runner->tick( 'admin_step' );
		$this->assertTrue( $r->lock_held() );
		$this->assertSame( 'locked', $r->status() );
		$kit->lock->release( $other );
		$kit->runner->tick( 'cron' );
		$st = \BuddyBot\Advisor\Jobs\Runner_State::get();
		$this->assertSame( 'cron', $st['last_trigger'] );
		$this->assertSame( 1, $st['ticks'] );
	}
}
