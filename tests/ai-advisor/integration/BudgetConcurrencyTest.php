<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Providers\Budget_Gate;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Budget admission under concurrency (AIP-112 acceptance; JOB-131 lock; A-06-14).
 *
 * @covers-req AIP-112
 * @covers-req JOB-131
 * @covers-req JOB-153
 */
class BudgetConcurrencyTest extends RealTablesTestCase {

	/** @var LedgerRepository */
	private $repo;

	/** @var int */
	private $run = 0;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LedgerRepository();
		Catalogue::reset_cache();
		update_option( 'timezone_string', 'UTC' );
	}

	public function tear_down() {
		global $wpdb;
		if ( $this->run > 0 ) {
			$wpdb->delete( $this->repo->table(), array( 'run_id' => $this->run ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s)", Options::BUDGET, Options::BUDGET_WARNED, Budget_Lock::name( $this->run ) ) );
			$wpdb->query( 'COMMIT' );
			$this->run = 0;
		}
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	private function gate( $sleeper = null ) {
		$cat = new Catalogue();
		return new Budget_Gate( new Budget_Guard( $this->repo, $cat ), new Ledger_Writer( $this->repo, $cat ), new Budget_Lock( $sleeper ) );
	}

	private function estimate( $cost ) {
		return function () use ( $cost ) {
			$e                  = new Cost_Estimate();
			$e->model           = 'claude-haiku-5-5';
			$e->expected_micros = $cost;
			$e->max_micros      = $cost;
			$e->low_micros      = $cost;
			$e->tokens_in       = 100;
			$e->tokens_out      = 10;
			return $e;
		};
	}

	private function req( $job ) {
		return Request::from_array( array( 'run_id' => $this->run, 'job_id' => $job, 'stage' => 'digest', 'tier' => 'triage' ) );
	}

	public function test_sequential_second_admission_stops_and_lock_is_released() {
		$this->run = 900000 + random_int( 1, 99999 );
		update_option( Options::BUDGET, array( 'run_cap_micros' => 5000 ) );
		$g     = $this->gate();
		$model = ( new Catalogue() )->model( 'anthropic', 'claude-haiku-5-5' );
		$a     = $g->admit( $this->req( 1 ), $model, 'anthropic', $this->estimate( 3000 ) );
		$this->assertNull( $a['error'] );
		$this->assertGreaterThan( 0, $a['reservation'] );
		$b = $g->admit( $this->req( 2 ), $model, 'anthropic', $this->estimate( 3000 ) );
		$this->assertSame( 'dpwap_ai_budget_exceeded', $b['error']->get_error_code() );
		$this->assertSame( 'budget_run', $b['error']->get_error_data()['raw_code'] );
		$this->assertSame( 0, $b['reservation'] );
		$this->assertFalse( get_option( Budget_Lock::name( $this->run ) ), 'lock released' );
		$this->assertSame( 3000, $this->repo->sum_for_run( $this->run, 'usd_micros' ) );
	}

	public function test_held_lock_returns_retryable_rate_limit_without_reservation() {
		$this->run = 900000 + random_int( 1, 99999 );
		$slept     = 0;
		$other     = new Budget_Lock();
		$this->assertNotNull( $other->acquire( $this->run ) );
		$g     = $this->gate(
			function ( $us ) use ( &$slept ) {
				$slept += $us;
			}
		);
		$model = ( new Catalogue() )->model( 'anthropic', 'claude-haiku-5-5' );
		$out   = $g->admit( $this->req( 1 ), $model, 'anthropic', $this->estimate( 10 ) );
		$this->assertSame( 'dpwap_ai_rate_limit', $out['error']->get_error_code() );
		$this->assertSame( 'budget_locked', $out['error']->get_error_data()['raw_code'] );
		$this->assertSame( Budget_Lock::WAIT_MS * 1000, $slept, 'waits through the injected sleeper only' );
		$this->assertSame( 0, $this->repo->sum_for_run( $this->run, 'usd_micros' ) );
	}

	public function test_lock_owner_check_and_expired_takeover() {
		$this->run = 900000 + random_int( 1, 99999 );
		$now       = 1000000;
		$a         = new Budget_Lock(
			null,
			function () use ( &$now ) {
				return $now;
			}
		);
		$owner     = $a->try_acquire( $this->run );
		$this->assertNotNull( $owner );
		$this->assertNull( $a->try_acquire( $this->run ) );
		$a->release( $this->run, 'not-the-owner' );
		$this->assertNull( $a->try_acquire( $this->run ), 'foreign release ignored' );
		$now += Budget_Lock::TTL + Budget_Lock::GRACE + 1;
		$this->assertNotNull( $a->try_acquire( $this->run ), 'expired lock taken over' );
	}

	/**
	 * Post-reserve confirmation: two runs sharing the day cap, no common lock (different run ids).
	 */
	public function test_confirm_voids_the_later_reservation_over_a_shared_cap() {
		$this->run = 900000 + random_int( 1, 99999 );
		update_option( Options::BUDGET, array( 'day_cap_micros' => 5000 ) );
		$cat   = new Catalogue();
		$guard = new Budget_Guard( $this->repo, $cat );
		$w     = new Ledger_Writer( $this->repo, $cat );
		$model = $cat->model( 'anthropic', 'claude-haiku-5-5' );
		$est   = call_user_func( $this->estimate( 3000 ) );
		$first = $w->reserve( $this->req( 1 ), $model, 'anthropic', $est );
		$later = $w->reserve( $this->req( 2 ), $model, 'anthropic', $est );
		$this->assertSame( '', $guard->confirm( $first, $this->run, 'usd_micros' ) );
		$this->assertSame( 'budget_day', $guard->confirm( $later, $this->run + 1, 'usd_micros' ) );
	}

	/**
	 * Two OS processes, each booting WordPress with its own MySQL connection, admit a call that
	 * fits alone but not together. Exactly one reservation; the other stops at budget_run.
	 */
	public function test_two_process_admission_reserves_once() {
		global $wpdb;
		$this->run = 900000 + random_int( 1, 99999 );
		update_option( Options::BUDGET, array( 'run_cap_micros' => 5000 ) );
		$wpdb->query( 'COMMIT' ); // Tables and caps visible to the workers.
		$env    = array(
			'WP_PHPUNIT__TESTS_CONFIG' => (string) getenv( 'WP_PHPUNIT__TESTS_CONFIG' ),
			'DPWAP_RUN'                => (string) $this->run,
			'DPWAP_COST'               => '3000',
			'DPWAP_START'              => (string) ( microtime( true ) + 1.5 ),
			'PATH'                     => (string) getenv( 'PATH' ),
		);
		$script = dirname( __DIR__ ) . '/scripts/budget-worker.php';
		$procs  = array();
		$pipes  = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$procs[ $i ] = proc_open( array( PHP_BINARY, $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ], null, $env + array( 'DPWAP_JOB' => (string) ( $i + 1 ) ) );
		}
		$res = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$out = stream_get_contents( $pipes[ $i ][1] );
			$err = stream_get_contents( $pipes[ $i ][2] );
			proc_close( $procs[ $i ] );
			$this->assertSame( '', $err );
			$res[ $i ] = json_decode( trim( $out ), true );
			$this->assertIsArray( $res[ $i ], $out );
		}
		$ok   = array_values(
			array_filter(
				$res,
				function ( $r ) {
					return '' === $r['error'];
				}
			)
		);
		$stop = array_values(
			array_filter(
				$res,
				function ( $r ) {
					return '' !== $r['error'];
				}
			)
		);
		$this->assertCount( 1, $ok, wp_json_encode( $res ) );
		$this->assertCount( 1, $stop, wp_json_encode( $res ) );
		$this->assertGreaterThan( 0, $ok[0]['reservation'] );
		$this->assertSame( array( 'dpwap_ai_budget_exceeded', 'budget_run' ), array( $stop[0]['error'], $stop[0]['raw'] ) );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->repo->table()} WHERE run_id = %d AND status = 'reserved'", $this->run ) );
		$this->assertSame( array( (string) $ok[0]['reservation'] ), $ids );
	}
}
