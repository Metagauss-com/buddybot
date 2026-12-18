<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Support\Clock;

class JobClaimTest extends RealTablesTestCase {

	/** @var JobRepository */
	private $repo;

	/** @var int Run id of the two-process test, 0 when not used. */
	private $claim_run = 0;

	public function tear_down() {
		if ( $this->claim_run > 0 ) {
			global $wpdb;
			$wpdb->delete( $this->repo->table(), array( 'run_id' => $this->claim_run ) );
			$wpdb->query( 'COMMIT' );
			$this->claim_run = 0;
		}
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new JobRepository();
	}

	private function items( $n, $prio = null ) {
		$out = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = array( 'item_key' => 'k' . $i, 'item_type' => 'post', 'item_id' => $i, 'priority' => null === $prio ? $i % 3 : $prio, 'input_json' => array( 'i' => $i ) );
		}
		return $out;
	}

	/**
	 * @covers-req DAT-125
	 */
	public function test_claim_order_lease_and_cas() {
		$this->assertSame( 5, $this->repo->enqueue_many( 1, 'digest', $this->items( 5 ) ) );
		$this->assertSame( 0, $this->repo->enqueue_many( 1, 'digest', $this->items( 5 ) ) );
		$a = $this->repo->claim( 1, 60 );
		$this->assertSame( 2, $a['priority'] );
		$this->assertSame( 'k2', $a['item_key'] );
		$this->assertSame( 32, strlen( $a['lease_token'] ) );
		$this->assertSame( 1, $a['attempts'] );
		$this->assertSame( 'leased', $a['status'] );
		$this->assertSame( array( 'i' => 2 ), $a['input_json'] );
		$b = $this->repo->claim( 1, 60 );
		$this->assertNotSame( $a['id'], $b['id'] );
		$this->assertSame( 'k1', $b['item_key'] ); // priority 1, lower id than k4.
		$this->assertFalse( $this->repo->complete( $a['id'], str_repeat( '0', 32 ), array() ) );
		$this->assertTrue( $this->repo->complete( $a['id'], $a['lease_token'], array( 'output_json' => array( 'ok' => 1 ), 'tokens_in' => 3 ) ) );
		$this->assertFalse( $this->repo->complete( $a['id'], $a['lease_token'], array() ) );
		$this->assertSame( 'succeeded', $this->repo->find( $a['id'] )['status'] );
		$this->assertTrue( $this->repo->fail( $b['id'], $b['lease_token'], 'x', 'y' ) );
		$counts = $this->repo->counts_by_status( 1 );
		ksort( $counts );
		$this->assertSame( array( 'failed' => 1, 'pending' => 3, 'succeeded' => 1 ), $counts );
		$this->assertNull( $this->repo->claim( 2, 60 ) );
	}

	public function test_retry_wait_due_and_exhaustion() {
		$this->repo->enqueue_many( 1, 'plan', $this->items( 1 ) );
		$j = $this->repo->claim( 1, 60 );
		$this->assertTrue( $this->repo->retry_later( $j['id'], $j['lease_token'], Clock::now_gmt( 3600 ), 'rate', 'later' ) );
		$this->assertSame( 'retry_wait', $this->repo->find( $j['id'] )['status'] );
		$this->assertNull( $this->repo->claim( 1, 60 ) );
		Clock::freeze( time() + 7200 );
		$this->assertSame( 1, $this->repo->promote_due_retries( 1 ) );
		$j = $this->repo->claim( 1, 60 );
		$this->assertSame( 2, $j['attempts'] );
		$this->repo->retry_later( $j['id'], $j['lease_token'], Clock::now_gmt( -1 ), 'rate', 'later' );
		$j = $this->repo->claim( 1, 60 ); // past retry_wait claimable directly.
		$this->assertSame( 3, $j['attempts'] );
		$this->repo->retry_later( $j['id'], $j['lease_token'], Clock::now_gmt( -1 ), 'rate', 'later' );
		$j = $this->repo->claim( 1, 60 );
		$this->assertSame( 4, $j['attempts'] );
		$this->assertTrue( $this->repo->retry_later( $j['id'], $j['lease_token'], Clock::now_gmt( -1 ), 'rate', 'later' ) );
		$this->assertSame( 'failed', $this->repo->find( $j['id'] )['status'] );
	}

	public function test_release_expired_keeps_attempts() {
		$this->repo->enqueue_many( 1, 'plan', $this->items( 1 ) );
		$j = $this->repo->claim( 1, 10 );
		$this->assertSame( 0, $this->repo->release_expired() );
		Clock::freeze( time() + 60 );
		$this->assertSame( 1, $this->repo->release_expired() );
		$row = $this->repo->find( $j['id'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 1, $row['attempts'] );
		$this->assertFalse( $this->repo->complete( $j['id'], $j['lease_token'], array() ) );
	}

	public function test_null_old_payloads_and_prune() {
		$this->repo->enqueue_many( 1, 'plan', $this->items( 2 ) );
		$this->repo->enqueue_many( 2, 'plan', $this->items( 1 ) );
		foreach ( array( 1, 1, 2 ) as $run ) {
			$j = $this->repo->claim( $run, 60 );
			$this->repo->complete( $j['id'], $j['lease_token'], array( 'finished_gmt' => '2020-01-01 00:00:00' ) );
		}
		$this->assertSame( 2, $this->repo->null_old_payloads( '2021-01-01 00:00:00', array( 2 ) ) );
		$this->assertCount( 3, $this->repo->prune_ids( '2021-01-01 00:00:00' ) );
		$this->assertSame( 3, $this->repo->delete_by_ids( $this->repo->prune_ids( '2021-01-01 00:00:00' ) ) );
	}

	/**
	 * Two OS processes, each with its own MySQL connection, claim 50 jobs concurrently.
	 *
	 * @covers-req DAT-125
	 */
	public function test_two_process_claim_never_duplicates() {
		global $wpdb;
		// A run id no other test uses; rows committed by another connection must not be counted (D-070(2)).
		$this->claim_run = 900000 + random_int( 1, 99999 );
		$run             = $this->claim_run;
		$wpdb->delete( $this->repo->table(), array( 'run_id' => $run ) );
		$wpdb->query( 'COMMIT' );
		$this->repo->enqueue_many( $run, 'execute', $this->items( 50, 5 ) );
		$wpdb->query( 'COMMIT' ); // Make rows visible to other connections.
		$enqueued = array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->repo->table()} WHERE run_id = %d", $run ) ) );
		$this->assertCount( 50, $enqueued );
		$env = array(
			'DPWAP_DB_HOST' => DB_HOST,
			'DPWAP_DB_USER' => DB_USER,
			'DPWAP_DB_PASS' => DB_PASSWORD,
			'DPWAP_DB_NAME' => DB_NAME,
			'DPWAP_TABLE'   => $this->repo->table(),
			'DPWAP_RUN'     => (string) $run,
			'PATH'          => getenv( 'PATH' ),
		);
		$script = dirname( __DIR__ ) . '/scripts/claim-worker.php';
		$procs  = array();
		$pipes  = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$procs[ $i ] = proc_open( array( PHP_BINARY, $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ], null, $env );
		}
		$ids = array();
		$per = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$out = stream_get_contents( $pipes[ $i ][1] );
			$err = stream_get_contents( $pipes[ $i ][2] );
			proc_close( $procs[ $i ] );
			$this->assertSame( '', $err );
			$got       = array_filter( explode( "\n", $out ) );
			$per[ $i ] = count( $got );
			$ids       = array_merge( $ids, $got );
		}
		$this->assertCount( 50, $ids );
		$this->assertCount( 50, array_unique( $ids ), 'a job was claimed twice' );
		$ids = array_map( 'strval', $ids );
		sort( $ids );
		sort( $enqueued );
		$this->assertSame( $enqueued, $ids );
		fwrite( STDERR, sprintf( "\n[JobClaimTest] two processes claimed %d + %d jobs, duplicates=0\n", $per[0], $per[1] ) );
	}
}
