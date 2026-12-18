<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

class LedgerSumTest extends RealTablesTestCase {

	public function test_sums_count_reserved_settled_failed_and_never_mix_units() {
		$this->assertTrue( Migrator::ensure() );
		$r    = new LedgerRepository();
		$base = array( 'provider' => 'anthropic', 'model' => 'm', 'run_id' => 3, 'usage_date' => '2026-12-01' );
		$a    = $r->reserve( $base + array( 'job_id' => 1, 'cost_micros' => 100 ) );
		$b    = $r->reserve( $base + array( 'job_id' => 2, 'cost_micros' => 200 ) );
		$c    = $r->reserve( $base + array( 'job_id' => 3, 'cost_micros' => 400 ) );
		$d    = $r->reserve( $base + array( 'job_id' => 4, 'cost_micros' => 800 ) );
		$r->reserve( $base + array( 'job_id' => null, 'cost_micros' => 5, 'purpose' => 'test' ) );
		$r->reserve( $base + array( 'job_id' => null, 'cost_micros' => 5, 'purpose' => 'test' ) ); // NULL job ids do not collide.
		$e = $r->reserve( $base + array( 'job_id' => 5, 'cost_micros' => 7, 'unit' => 'credit_micros' ) ); // Fits varchar(16) since schema 2 (D-068).
		$this->assertSame( 'credit_micros', $r->find( $e )['unit'] );
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$this->assertSame( 0, $r->reserve( $base + array( 'job_id' => 1, 'cost_micros' => 1 ) ) ); // Duplicate job/attempt.
		$wpdb->suppress_errors( $prev );
		$this->assertNull( $r->find( $a + 4 )['job_id'] );
		$this->assertTrue( $r->settle( $a, array( 'cost_micros' => 150, 'tokens_in' => 10 ) ) );
		$this->assertFalse( $r->settle( $a, array( 'cost_micros' => 1 ) ) );
		$this->assertTrue( $r->settle( $b, array( 'status' => 'failed' ) ) );
		$this->assertTrue( $r->void( $d ) );
		$this->assertFalse( $r->void( $d ) );
		// 150 settled + 200 failed + 400 reserved + 10 test reservations; void 800 not counted.
		$this->assertSame( 760, $r->sum_cost( 'usd_micros', '2026-12-01', '2026-12-31' ) );
		$this->assertSame( 7, $r->sum_cost( 'credit_micros', '2026-12-01', '2026-12-31' ) );
		$this->assertSame( 760, $r->sum_for_run( 3, 'usd_micros' ) );
		$this->assertTrue( $r->settle( $c, array( 'cost_micros' => 1 ) ) ); // Bumps cache.
		$this->assertSame( 361, $r->sum_for_run( 3, 'usd_micros' ) );
		$this->assertSame( 361, $r->sum_cost( 'usd_micros', '2026-12-01', '2026-12-31', true ) );
		$this->expectException( \InvalidArgumentException::class );
		$r->sum_cost( 'eur', '2026-12-01', '2026-12-31' );
	}
}
