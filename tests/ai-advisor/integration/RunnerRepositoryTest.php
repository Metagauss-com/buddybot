<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * WP-12 repository additions (JOB-101..106, JOB-122, JOB-124).
 *
 * @covers-req JOB-105
 * @covers-req JOB-106
 * @covers-req JOB-122
 * @covers-req JOB-124
 */
class RunnerRepositoryTest extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
	}

	public function test_claim_excludes_providers_and_batch_cycle() {
		$j = new JobRepository();
		$j->enqueue_many( 5, 'digest', array( array( 'item_key' => 'a' ), array( 'item_key' => 'b' ) ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$j->table()} SET provider = %s WHERE item_key = %s", 'anthropic', 'a' ) );
		$c = $j->claim( 5, 60, array( 'anthropic' ) );
		$this->assertSame( 'b', $c['item_key'] );
		$this->assertTrue( $j->extend_lease( $c['id'], $c['lease_token'], Clock::now_gmt( 600 ) ) );
		$this->assertTrue( $j->set_awaiting_batch( $c['id'], $c['lease_token'], 'msgbatch_1' ) );
		$this->assertSame( 1, $j->open_in_stage( 5, 'digest' ) - 1 );
		$this->assertCount( 1, $j->by_batch( 5, 'msgbatch_1' ) );
		$this->assertSame( array( 'msgbatch_1' ), $j->awaiting_batches( 5 ) );
		$this->assertSame( 0, $j->release_expired(), 'awaiting jobs are never reaped' );
		$tok = $j->lease_awaiting( $c['id'], 'msgbatch_1', 60 );
		$this->assertNotNull( $tok );
		$this->assertSame( 1, $j->find( $c['id'] )['attempts'], 'no attempt used' );
		$this->assertTrue( $j->complete( $c['id'], $tok, array() ) );
		$this->assertSame( 1, $j->open_in_stage( 5, 'digest' ) );
	}

	public function test_unbatch_host_limit_reset_failed_and_skip() {
		$j = new JobRepository();
		$j->enqueue_many( 6, 'execute', array( array( 'item_key' => 'a' ), array( 'item_key' => 'b' ), array( 'item_key' => 'c' ) ) );
		$a = $j->claim( 6, 60 );
		$j->set_awaiting_batch( $a['id'], $a['lease_token'], 'x' );
		$this->assertTrue( $j->unbatch( $a['id'], 'x', 'split' ) );
		$this->assertSame( 'split', $j->find( $a['id'] )['exec_mode'] );
		$b = $j->claim( 6, 60 );
		$this->assertTrue( $j->mark_host_time_limit( $b['lease_token'] ) );
		$row = $j->find( $b['id'] );
		$this->assertSame( array( 'pending', 'split', 'host_time_limit' ), array( $row['status'], $row['exec_mode'], $row['error_code'] ) );
		$c = $j->claim( 6, 60 );
		$this->assertTrue( $j->fail( $c['id'], $c['lease_token'], 'x', 'y' ) );
		$this->assertSame( 1, $j->reset_failed( 6 ) );
		$this->assertSame( 0, $j->find( $c['id'] )['attempts'] );
		$d = $j->claim( 6, 60 );
		$this->assertTrue( $j->skip( $d['id'], $d['lease_token'], 'no_handler' ) );
		$e = $j->claim( 6, 60 );
		$this->assertTrue( $j->unclaim( $e['id'], $e['lease_token'] ) );
		$this->assertSame( 'pending', $j->find( $e['id'] )['status'] );
		$this->assertTrue( $j->set_exec_mode( $e['id'], 'batch' ) );
		$this->assertGreaterThanOrEqual( 1, $j->set_max_attempts( 6, 'execute', 3 ) );
	}

	public function test_run_additions() {
		$r   = new RunRepository();
		$run = $r->create( array( 'trigger_type' => 'manual', 'mode' => 'refresh', 'status' => 'running' ) );
		$this->assertTrue( $r->advance_stage( $run['id'], '', 'collect', array( 'stage' => 'collect' ) ) );
		$this->assertFalse( $r->advance_stage( $run['id'], '', 'digest', array() ), 'CAS on stage' );
		$this->assertTrue( $r->set_cursor( $run['id'], array( 'slice_no' => 3 ) ) );
		$this->assertTrue( $r->merge_stats( $run['id'], array( 'a' => 1 ) ) );
		$this->assertTrue( $r->merge_stats( $run['id'], array( 'b' => 2 ) ) );
		$row = $r->find( $run['id'] );
		$this->assertSame( array( 'a' => 1, 'b' => 2 ), $row['stats_json'] );
		$this->assertSame( array( 'slice_no' => 3 ), $row['cursor_json'] );
		$this->assertSame( $run['id'], $r->latest_by_mode( 'refresh' )['id'] );
		$this->assertSame( $run['id'], $r->find_by_key( $run['idempotency_key'] )['id'] );
		$this->assertCount( 1, $r->stale_active( Clock::now_gmt( 10 ) ) );
		$r->heartbeat( $run['id'] );
		$this->assertCount( 0, $r->stale_active( Clock::now_gmt( -10 ) ) );
		$this->assertTrue( $r->set_progress( $run['id'], 5, 2, 1 ) );
	}
}
