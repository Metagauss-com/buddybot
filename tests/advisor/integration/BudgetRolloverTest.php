<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Day/month periods in the site timezone and auto-resume rules (AIP-110, AIP-111 rule 5, A-06-12).
 *
 * @covers-req AIP-110
 * @covers-req AIP-111
 * @covers-req TST-013
 */
class BudgetRolloverTest extends RealTablesTestCase {

	/** @var LedgerRepository */
	private $repo;

	/** @var int */
	private $now;

	/** @var int */
	private $job = 0;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LedgerRepository();
		Catalogue::reset_cache();
		update_option( 'timezone_string', 'America/New_York' ); // UTC-5 in December.
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	private function clock() {
		return function () {
			return $this->now;
		};
	}

	private function guard() {
		return new Budget_Guard( $this->repo, new Catalogue(), $this->clock() );
	}

	private function est( $max ) {
		$e                  = new Cost_Estimate();
		$e->model           = 'claude-haiku-5-5';
		$e->max_micros      = $max;
		$e->expected_micros = $max;
		$e->tokens_in       = 10;
		$e->tokens_out      = 10;
		return $e;
	}

	private function spend( $micros, $run = 1 ) {
		$cat = new Catalogue();
		$w   = new Ledger_Writer( $this->repo, $cat, $this->clock() );
		$id  = $w->reserve( Request::from_array( array( 'run_id' => $run, 'job_id' => ++$this->job, 'stage' => 'digest', 'tier' => 'triage' ) ), $cat->model( 'anthropic', 'claude-haiku-5-5' ), 'anthropic', $this->est( $micros ) );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function check( $max ) {
		return $this->guard()->check( Request::from_array( array( 'run_id' => 2, 'tier' => 'triage', 'stage' => 'digest' ) ), $this->est( $max ), array( 'provider' => 'anthropic' ) );
	}

	public function test_day_cap_rolls_over_at_site_midnight() {
		update_option( Options::BUDGET, array( 'day_cap_micros' => 1000 ) );
		$this->now = strtotime( '2026-12-15 04:59:00 UTC' ); // 23:59 on 2026-12-14 in New York.
		$this->spend( 900 );
		$this->assertSame( '2026-12-14', $this->usage_date_of_last() );
		$d = $this->check( 200 );
		$this->assertSame( array( 'stop', 'budget_day' ), array( $d->action, $d->reason ) );
		$this->now = strtotime( '2026-12-15 05:01:00 UTC' ); // 00:01 on 2026-12-15 in New York.
		$d = $this->check( 200 );
		$this->assertSame( 'allow', $d->action );
		$this->assertSame( 1000, $d->remaining['day'] );
	}

	public function test_month_cap_rolls_over_at_site_month_start() {
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000 ) );
		$this->now = strtotime( '2027-01-01 04:59:00 UTC' ); // 23:59 on 2026-12-31 in New York.
		$this->spend( 900 );
		$this->assertSame( 'stop', $this->check( 200 )->action );
		$this->assertSame( 'budget_month', $this->check( 200 )->reason );
		$this->now = strtotime( '2027-01-01 05:01:00 UTC' );
		$this->assertSame( 'allow', $this->check( 200 )->action );
	}

	public function test_periods_follow_site_timezone() {
		$p = $this->guard()->periods( strtotime( '2026-12-01 03:00:00 UTC' ) );
		$this->assertSame( array( '2026-11-30', '2026-11-30' ), $p['day'] );
		$this->assertSame( array( '2026-11-01', '2026-11-30' ), $p['month'] );
	}

	/**
	 * @dataProvider resume_matrix
	 */
	public function test_can_resume_matrix( $reason, $trigger, $settings, $paused, $now, $expect ) {
		update_option( Options::BUDGET, $settings );
		$this->assertSame( $expect, Budget_Guard::can_resume( $reason, $trigger, null === $now ? null : strtotime( $now ), null === $paused ? null : strtotime( $paused ) ) );
	}

	public function resume_matrix() {
		$d1 = '2026-12-15 03:00:00 UTC'; // 2026-12-14 in New York.
		$d2 = '2026-12-15 06:00:00 UTC'; // 2026-12-15 in New York.
		return array(
			'day scheduled next day'   => array( 'budget_day', 'daily', array(), $d1, $d2, true ),
			'day scheduled same day'   => array( 'budget_day', 'daily', array(), $d1, '2026-12-15 04:00:00 UTC', false ),
			'day manual default off'   => array( 'budget_day', 'manual', array(), $d1, $d2, false ),
			'day manual opted in'      => array( 'budget_day', 'manual', array( 'auto_resume_manual' => true ), $d1, $d2, true ),
			'scheduled opted out'      => array( 'budget_day', 'daily', array( 'auto_resume_scheduled' => false ), $d1, $d2, false ),
			'month same month'         => array( 'budget_month', 'daily', array(), $d1, $d2, false ),
			'month next month'         => array( 'budget_month', 'daily', array(), $d1, '2027-01-01 06:00:00 UTC', true ),
			'run never'                => array( 'budget_run', 'daily', array( 'auto_resume_manual' => true ), $d1, '2027-02-01 06:00:00 UTC', false ),
			'other reason never'       => array( 'circuit_open', 'daily', array(), $d1, $d2, false ),
			'unknown pause time'       => array( 'budget_day', 'daily', array(), null, null, true ),
		);
	}

	private function usage_date_of_last() {
		global $wpdb;
		return $wpdb->get_var( "SELECT usage_date FROM {$this->repo->table()} ORDER BY id DESC LIMIT 1" );
	}
}
