<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Logging\LogPruner;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LogRepository;

/**
 * @covers-req AC-10-N
 * @covers-req LOG-040
 */
class LogPrunerIntegrationTest extends RealTablesTestCase {

	/** @var LogRepository */
	private $repo;

	private $now = 1800000000;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LogRepository();
	}

	private function row( $level, $days_old, $code = 'AI-RUN-002' ) {
		return array(
			'created_gmt' => gmdate( 'Y-m-d H:i:s', $this->now - (int) ( $days_old * 86400 ) ),
			'level'       => $level,
			'channel'     => 'runner',
			'code'        => $code,
			'message'     => 'm',
		);
	}

	public function test_twelve_thousand_rows_retention_and_cap() {
		$rows = array();
		// Old rows past retention: 500 debug (2 d), 500 info (20 d), 500 warning (40 d), 500 error (40 d).
		foreach ( array( array( 100, 2 ), array( 200, 20 ), array( 300, 40 ), array( 400, 40 ) ) as $spec ) {
			for ( $i = 0; $i < 500; $i++ ) {
				$rows[] = $this->row( $spec[0], $spec[1] );
			}
		}
		// Fresh rows: 6000 info (1 d), 3000 warning (2 d), 1000 error (2 d) = 10,000 kept by retention.
		foreach ( array( array( 200, 1, 6000 ), array( 300, 2, 3000 ), array( 400, 2, 1000 ) ) as $spec ) {
			for ( $i = 0; $i < $spec[2]; $i++ ) {
				$rows[] = $this->row( $spec[0], $spec[1] );
			}
		}
		// 2000 more fresh info rows push the table over the cap.
		for ( $i = 0; $i < 2000; $i++ ) {
			$rows[] = $this->row( 200, 0.5 );
		}
		$this->assertSame( 14000, $this->repo->insert_many( $rows ) );
		$before = $this->repo->count_rows();

		$now    = $this->now;
		$pruner = new LogPruner( $this->repo, function () use ( $now ) { return $now; } );
		$max    = 0.0;
		$calls  = 0;
		do {
			$t0  = microtime( true );
			$res = $pruner->prune();
			$max = max( $max, microtime( true ) - $t0 );
			++$calls;
		} while ( ! $res['done'] && $calls < 50 );
		$this->assertTrue( $res['done'] );
		$this->assertLessThan( 10, $max );
		$this->assertSame( 10000, $this->repo->count_rows() );
		$cut = $pruner->cutoffs();
		$this->assertSame( array(), $this->repo->prune_ids( array( 100 => $cut['debug'], 200 => $cut['info'], 300 => $cut['warning'], 400 => $cut['error'] ) ) );
		// Errors are untouched by the cap: the 1000 fresh ones survive, info rows were culled first.
		$this->assertCount( 200, $this->repo->query( array( 'level' => 400 ), 200, 800 ) );
		$this->assertCount( 0, $this->repo->query( array( 'level' => 400 ), 200, 1000 ) );
		fwrite( STDERR, sprintf( "\n[LogPrunerIntegrationTest] rows %d -> %d in %d call(s), max %.2f s\n", $before, $this->repo->count_rows(), $calls, $max ) );
	}

	public function test_clear_all_leaves_the_clear_event() {
		$this->repo->insert_many( array( $this->row( 400, 0 ), $this->row( 300, 0 ), $this->row( 200, 0 ) ) );
		$pruner = new LogPruner( $this->repo );
		$this->assertSame( 3, $pruner->clear_all( 5 ) );
		$this->assertSame( 1, $this->repo->count_rows() );
		$row = $this->repo->query( array(), 1, 0 )[0];
		$this->assertSame( 'Logs cleared', $row['message'] );
		$this->assertSame( 5, $row['context']['user_id'] );
	}

	public function test_repository_helpers() {
		$this->repo->insert_many(
			array(
				$this->row( 300, 1 ),
				$this->row( 100, 1 ),
				$this->row( 200, 1, 'AI-SYS-007' ),
				$this->row( 400, 40, 'AI-SYS-003' ),
				$this->row( 400, 1, 'AI-SYS-003' ),
				$this->row( 200, 1, '' ),
			)
		);
		$ids = $this->repo->oldest_ids( 300, 10 );
		$this->assertCount( 4, $ids );
		$this->assertSame( 100, $this->repo->find( $ids[0] )['level'] );
		$this->assertSame( 300, $this->repo->find( $ids[3] )['level'] );
		$counts = $this->repo->count_by_code_since( gmdate( 'Y-m-d H:i:s', $this->now - 30 * 86400 ) );
		ksort( $counts );
		$this->assertSame( array( 'AI-RUN-002' => 2, 'AI-SYS-003' => 1, 'AI-SYS-007' => 1 ), $counts );
		$keep = $ids[0];
		$this->assertSame( 5, $this->repo->delete_all_except( $keep ) );
		$this->assertSame( 1, $this->repo->count_rows() );
	}
}
