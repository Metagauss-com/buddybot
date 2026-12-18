<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Resume after a worker dies mid-step at collect, digest and profile (lease expiry on the fake
 * clock): no duplicate digests, ledger rows or quarantine actions; input hashes replay identically.
 *
 * @covers-req PIP-003
 * @covers-req PIP-002
 * @covers-req TST-014
 */
class PipelineResumeTest extends PipelineTestCase {

	public function test_kill_mid_step_and_resume() {
		$fired = 0;
		add_action(
			'dpwap_ai_post_quarantined',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = PipelineKit::post(
				PipelineKit::voice_body( 10 + $i ),
				array(
					'post_date'     => '2026-06-01 10:00:00',
					'post_date_gmt' => '2026-06-01 10:00:00',
					'post_category' => array( self::factory()->category->create() ),
				)
			);
		}
		$queue = array( $this->ok( array( 'injection_suspected' => true ) ), $this->ok(), $this->ok(), $this->ok(), array( 'json' => PipelineKit::voice() ) );
		$st    = $this->stack( $queue );
		$run   = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$rid   = (int) $run['id'];
		$st->kit->runner->tick( 'cli' );
		$killed = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$run = $st->kit->runs->find( $rid );
			if ( ! in_array( $run['status'], array( 'queued', 'running', 'waiting', 'paused' ), true ) ) {
				break;
			}
			$job = $st->kit->jobs->claim( $rid, 60 );
			if ( null !== $job ) {
				if ( isset( $killed[ $job['stage'] ] ) ) {
					$st->kit->jobs->unclaim( (int) $job['id'], (string) $job['lease_token'] );
				} else {
					$killed[ $job['stage'] ] = true; // The worker holding this lease "dies".
				}
			}
			$st->kit->clock->advance( 120 );
			$st->kit->runner->tick( 'cli' );
		}
		$this->assertSame( 'completed', $run['status'] );
		$this->assertArrayHasKey( 'digest', $killed );
		$this->assertArrayHasKey( 'profile', $killed );
		$this->assertCount( 5, $st->provider->calls(), 'no step ran twice' );
		$this->assertCount( 5, $this->ledger( $rid ) );
		$this->assertSame( 1, $fired, 'quarantine action once' );
		$hashes = array();
		foreach ( $st->kit->job_rows( $rid ) as $row ) {
			if ( 'digest' === $row['stage'] ) {
				$hashes[ (int) $row['item_id'] ] = $row['input_hash'];
			}
		}
		$this->assertCount( 4, $hashes );
		$fresh = $this->stack( array(), null, false );
		foreach ( array_keys( $hashes ) as $pid ) {
			$fresh->digests->delete( $pid ); // Replay from the recorded start state (no digest yet).
		}
		foreach ( $hashes as $pid => $hash ) {
			$this->assertSame( $hash, $fresh->digest->input( get_post( $pid ) )['input_hash'] );
		}
	}
}
