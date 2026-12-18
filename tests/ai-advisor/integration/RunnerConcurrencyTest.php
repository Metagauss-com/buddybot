<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\Runner;

/**
 * One runner at a time (JOB-030): a held runner lock makes a second tick a no-op; an expired one is taken over.
 *
 * @covers-req JOB-030
 * @covers-req JOB-031
 */
class RunnerConcurrencyTest extends RunnerTestCase {

	public function test_second_tick_while_lock_held_does_nothing() {
		$kit  = $this->kit( array( 'digest' => $this->items( 'p', 3 ) ) );
		$run  = $kit->run( 'analysis' );
		$held = $kit->lock->try_acquire( Runner::LOCK, 120 );
		$this->assertNotNull( $held );
		$t = $kit->runner->tick( 'cron' );
		$this->assertTrue( $t->lock_held() );
		$this->assertSame( 0, $t->handled() );
		$this->assertSame( array(), $kit->handlers->get( 'digest' )->calls );
		$this->assertSame( 'queued', $kit->runs->find( $run['id'] )['status'] );
		$kit->lock->release( $held );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
		$this->assertNull( $kit->lock->holder( Runner::LOCK ), 'released after the tick' );
	}

	public function test_expired_lock_is_taken_over() {
		$kit = $this->kit( array( 'digest' => $this->items( 'p', 1 ) ) );
		$run = $kit->run( 'analysis' );
		$this->assertNotNull( $kit->lock->try_acquire( Runner::LOCK, 30 ) );
		$kit->clock->advance( 60 );
		$kit->runner->tick( 'cron' );
		$this->assertSame( 'completed', $kit->runs->find( $run['id'] )['status'] );
	}
}
