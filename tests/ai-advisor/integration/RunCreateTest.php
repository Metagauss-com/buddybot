<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

class RunCreateTest extends RealTablesTestCase {

	/** @var RunRepository */
	private $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new RunRepository();
	}

	/**
	 * @covers-req DAT-050
	 */
	public function test_same_key_returns_same_row() {
		$a = $this->repo->create( array( 'trigger_type' => 'schedule', 'idempotency_key' => 'sched:2026-W50', 'scope_json' => array( 'incremental' => true ) ) );
		$b = $this->repo->create( array( 'trigger_type' => 'schedule', 'idempotency_key' => 'sched:2026-W50', 'mode' => 'refresh' ) );
		$this->assertSame( $a['id'], $b['id'] );
		$this->assertSame( 'analysis', $b['mode'] );
		$this->assertSame( array( 'incremental' => true ), $b['scope_json'] );
		$this->assertSame( 'queued', $b['status'] );
		$this->assertSame( 1, $this->repo->count_rows() );
	}

	public function test_manual_runs_get_distinct_keys() {
		$a = $this->repo->create( array( 'trigger_type' => 'manual' ) );
		$b = $this->repo->create( array( 'trigger_type' => 'manual', 'idempotency_key' => '' ) );
		$this->assertNotSame( $a['id'], $b['id'] );
		$this->assertMatchesRegularExpression( '/^manual:[0-9a-f-]{36}$/', $a['idempotency_key'] );
		$this->assertNotSame( $a['idempotency_key'], $b['idempotency_key'] );
	}

	public function test_empty_key_for_daily_throws() {
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->create( array( 'trigger_type' => 'daily' ) );
	}

	public function test_transition_is_compare_and_set() {
		$run = $this->repo->create( array( 'trigger_type' => 'manual' ) );
		$this->assertTrue( $this->repo->transition( $run['id'], 'queued', 'running', array( 'started_gmt' => Clock::now_gmt() ) ) );
		$this->assertFalse( $this->repo->transition( $run['id'], 'queued', 'running' ) );
		$this->assertSame( 'running', $this->repo->active()['status'] );
		$this->assertTrue( $this->repo->transition( $run['id'], 'running', 'paused', array( 'pause_reason' => 'admin' ) ) );
		$this->assertTrue( $this->repo->heartbeat( $run['id'] ) );
		$this->assertTrue( $this->repo->heartbeat( $run['id'] ) );
		$this->assertFalse( $this->repo->heartbeat( 999999 ) );
		$this->assertTrue( $this->repo->add_usage( $run['id'], 10, 5, 300 ) );
		$this->assertTrue( $this->repo->add_usage( $run['id'], 1, 1, 1 ) );
		$row = $this->repo->find( $run['id'] );
		$this->assertSame( 301, $row['spent_micros'] );
		$this->assertSame( 11, $row['tokens_in'] );
		$this->assertTrue( $this->repo->transition( $run['id'], 'paused', 'completed', array( 'finished_gmt' => '2020-01-01 00:00:00' ) ) );
		$this->assertNull( $this->repo->active() );
		$this->assertSame( array( $run['id'] ), $this->repo->prune_ids( '2021-01-01 00:00:00' ) );
	}

	public function test_invalid_status_and_pause_reason_throw() {
		$run = $this->repo->create( array( 'trigger_type' => 'manual' ) );
		try {
			$this->repo->transition( $run['id'], 'queued', 'bogus' );
			$this->fail( 'no exception' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertTrue( true );
		}
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->transition( $run['id'], 'queued', 'paused', array( 'pause_reason' => 'nope' ) );
	}

	public function test_privacy_helpers() {
		$a = $this->repo->create( array( 'trigger_type' => 'manual', 'created_by' => 7 ) );
		$this->repo->create( array( 'trigger_type' => 'manual', 'created_by' => 8 ) );
		$refs = $this->repo->user_refs( 7, 10, 0 );
		$this->assertCount( 1, $refs );
		$this->assertSame( array( 'table', 'id', 'column', 'gmt' ), array_keys( $refs[0] ) );
		$this->assertSame( $a['id'], $refs[0]['id'] );
		$this->assertSame( 1, $this->repo->anonymise_user( 7 ) );
		$this->assertSame( array(), $this->repo->user_refs( 7, 10, 0 ) );
		$this->assertSame( 2, $this->repo->count_rows() );
	}
}
