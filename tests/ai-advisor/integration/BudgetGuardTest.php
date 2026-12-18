<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Providers\Budget_Decision;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Decision table (AIP-111) against real ledger sums. Runs in the integration suite because
 * LedgerRepository is final and reads MySQL (the prompt lists it as a unit test).
 *
 * @covers-req TST-013
 * @covers-req AIP-110
 * @covers-req AIP-111
 * @covers-req AIP-113
 * @covers-req AIP-114
 * @covers-req JOB-153
 */
class BudgetGuardTest extends RealTablesTestCase {

	/** @var LedgerRepository */
	private $repo;

	/** @var int */
	private $now;

	private $job = 1000;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LedgerRepository();
		Catalogue::reset_cache();
		$this->now = strtotime( '2026-12-14 12:00:00 UTC' );
		update_option( 'timezone_string', 'UTC' );
		remove_all_filters( 'dpwap_ai_model_catalogue' );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		remove_all_filters( 'dpwap_ai_model_catalogue' );
		parent::tear_down();
	}

	private function guard() {
		return new Budget_Guard(
			$this->repo,
			new Catalogue(),
			function () {
				return $this->now;
			}
		);
	}

	private function spend( $run, $date, $micros ) {
		if ( $micros <= 0 ) {
			return;
		}
		$id = $this->repo->reserve( array( 'run_id' => $run, 'job_id' => ++$this->job, 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'usage_date' => $date, 'cost_micros' => $micros ) );
		$this->assertTrue( $this->repo->settle( $id, array( 'cost_micros' => $micros ) ) );
	}

	/** Seeds run 1 spent R, day D (>= R), month M (>= D). */
	private function seed( $r, $d, $m ) {
		$this->spend( 1, '2026-12-14', $r );
		$this->spend( 2, '2026-12-14', $d - $r );
		$this->spend( 2, '2026-12-02', $m - $d );
	}

	private function caps( $run, $day, $month, $extra = array() ) {
		update_option( Options::BUDGET, array_merge( array( 'run_cap_micros' => $run, 'day_cap_micros' => $day, 'month_cap_micros' => $month ), $extra ) );
	}

	private function est( $provider, $model, $max, $in = 1000, $out = 500 ) {
		$e                  = new Cost_Estimate();
		$e->model           = $model;
		$e->max_micros      = $max;
		$e->expected_micros = intdiv( $max * 2, 3 );
		$e->tokens_in       = $in;
		$e->tokens_out      = $out;
		return $e;
	}

	private function req( $tier = 'draft', $run = 1 ) {
		return Request::from_array( array( 'run_id' => $run, 'tier' => $tier, 'stage' => 'section' ) );
	}

	private function keys( Budget_Decision $d ) {
		return array_column( $d->notices, 'key' );
	}

	/**
	 * Table rows: [ caps, spent(run,day,month), provider, model, tier, est max, downgraded ] => [ action, reason, sticky, notices ].
	 */
	public function table() {
		$d = array( 5000000, 10000000, 30000000 );
		return array(
			'allow'                 => array( $d, array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'allow', '', false, array() ) ),
			'run cap stop'          => array( array( 10000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'day cap stop'          => array( array( 5000000, 10000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'stop', 'budget_day', false, array( 'budget_stop_day' ) ) ),
			'month cap stop'        => array( array( 5000000, 10000000, 10000 ), array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'stop', 'budget_month', false, array( 'budget_stop_month' ) ) ),
			'tie order run first'   => array( array( 10000, 10000, 10000 ), array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'tightest failing cap'  => array( array( 100000, 20000, 15000 ), array( 0, 0, 0 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 30000, false, array( 'stop', 'budget_month', false, array( 'budget_stop_month' ) ) ),
			'spent counts'          => array( array( 5000000, 10000000, 30000000 ), array( 4995000, 4995000, 4995000 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'rule 1 downgrade'      => array( array( 15000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-opus-5-5', 'draft', 21000, false, array( 'downgrade', '', true, array( 'budget_downgraded' ) ) ),
			'rule 1 no repeat'      => array( array( 15000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-opus-5-5', 'draft', 21000, true, array( 'downgrade', '', true, array() ) ),
			'sticky then stop'      => array( array( 9000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-opus-5-5', 'draft', 21000, true, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'cheaper still over'    => array( array( 9000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-opus-5-5', 'draft', 21000, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'rule 2 at downgrade %' => array( $d, array( 4600000, 4600000, 4600000 ), 'anthropic', 'claude-opus-5-5', 'analysis', 21000, false, array( 'downgrade', '', true, array( 'budget_downgraded', 'budget_warn_run_run-1' ) ) ),
			'rule 2 not for mid'    => array( $d, array( 4600000, 4600000, 4600000 ), 'anthropic', 'claude-sonnet-5-5', 'analysis', 10500, false, array( 'allow', '', false, array( 'budget_warn_run_run-1' ) ) ),
			'triage never down'     => array( array( 1000, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-haiku-5-5', 'triage', 2000, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'zero cap blocks'       => array( array( 0, 10000000, 30000000 ), array( 0, 0, 0 ), 'anthropic', 'claude-haiku-5-5', 'triage', 1, false, array( 'stop', 'budget_run', false, array( 'budget_stop_run' ) ) ),
			'warn day at 80%'       => array( $d, array( 0, 8500000, 8500000 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'allow', '', false, array( 'budget_warn_day_2026-12-14' ) ) ),
			'warn month at 80%'     => array( $d, array( 0, 0, 25000000 ), 'anthropic', 'claude-sonnet-5-5', 'draft', 10500, false, array( 'allow', '', false, array( 'budget_warn_month_2026-12' ) ) ),
		);
	}

	/**
	 * @dataProvider table
	 */
	public function test_decision_table( $caps, $spent, $provider, $model, $tier, $max, $downgraded, $expect ) {
		$this->caps( $caps[0], $caps[1], $caps[2] );
		$this->seed( $spent[0], $spent[1], $spent[2] );
		$d = $this->guard()->check( $this->req( $tier ), $this->est( $provider, $model, $max ), array( 'provider' => $provider, 'downgraded' => $downgraded ) );
		$this->assertSame( $expect[0], $d->action, 'action' );
		$this->assertSame( $expect[1], $d->reason, 'reason' );
		$this->assertSame( $expect[2], $d->sticky, 'sticky' );
		$this->assertSame( $expect[3], $this->keys( $d ), 'notices' );
		if ( 'downgrade' === $d->action ) {
			$this->assertSame( 'claude-sonnet-5-5', $d->model->id );
		}
		$this->assertSame( array( 'run', 'day', 'month' ), array_keys( $d->remaining ) );
	}

	public function test_warn_once_per_period() {
		$this->seed( 0, 8500000, 8500000 );
		$g = $this->guard();
		$this->assertSame( array( 'budget_warn_day_2026-12-14' ), $this->keys( $g->check( $this->req(), $this->est( 'anthropic', 'claude-sonnet-5-5', 100 ), array( 'provider' => 'anthropic' ) ) ) );
		$this->assertSame( array(), $this->keys( $g->check( $this->req(), $this->est( 'anthropic', 'claude-sonnet-5-5', 100 ), array( 'provider' => 'anthropic' ) ) ) );
		$this->now += DAY_IN_SECONDS;
		$this->spend( 3, '2026-12-15', 8500000 );
		$this->assertSame( array( 'budget_warn_day_2026-12-15' ), $this->keys( $g->check( $this->req(), $this->est( 'anthropic', 'claude-sonnet-5-5', 100 ), array( 'provider' => 'anthropic' ) ) ) );
		$this->assertSame( array( 'day_2026-12-15' ), array_keys( get_option( Options::BUDGET_WARNED ) ) ); // Pruned to the current period.
	}

	public function test_draft_never_below_mid_stops_instead() {
		add_filter(
			'dpwap_ai_model_catalogue',
			function ( $cat ) {
				$cat['tier_defaults']['balanced']['openai']['draft'] = 'gpt-6-luna';
				return $cat;
			}
		);
		$this->caps( 15000, 10000000, 30000000 );
		$d = $this->guard()->check( $this->req( 'draft' ), $this->est( 'openai', 'gpt-6.3-astra', 21000 ), array( 'provider' => 'openai' ) );
		$this->assertSame( 'stop', $d->action );
		$this->assertSame( 'budget_run', $d->reason );
	}

	public function test_unknown_price_tokens_and_block() {
		$e              = $this->est( 'compat', 'my-model', 0, 1000, 1000 );
		$e->price_known = false;
		$state          = array( 'model' => Model_Info::synthetic( 'compat', 'my-model' ) );
		update_option( Options::BUDGET, array( 'run_cap_tokens' => 2000 ) );
		$d = $this->guard()->check( $this->req(), $e, $state );
		$this->assertSame( array( 'stop', 'budget_run', 'tokens' ), array( $d->action, $d->reason, $d->mode ) );
		update_option( Options::BUDGET, array( 'run_cap_tokens' => 1000000, 'run_cap_micros' => 0 ) );
		$d = $this->guard()->check( $this->req(), $e, $state );
		$this->assertSame( 'allow', $d->action, 'USD caps (even 0) do not apply in tokens mode' );
		update_option( Options::BUDGET, array( 'unknown_price_mode' => 'block' ) );
		$d = $this->guard()->check( $this->req(), $e, $state );
		$this->assertSame( array( 'stop', 'price_unknown' ), array( $d->action, $d->reason ) );
	}

	public function test_deprecated_model_stops() {
		update_option( Options::CATALOGUE_OVERRIDE, array( array( 'provider' => 'anthropic', 'id' => 'claude-sonnet-5-5', 'deprecated_after' => '2026-12-01' ) ) );
		$d = $this->guard()->check( $this->req(), $this->est( 'anthropic', 'claude-sonnet-5-5', 1 ), array( 'provider' => 'anthropic' ) );
		$this->assertSame( array( 'stop', 'model_deprecated' ), array( $d->action, $d->reason ) );
	}

	public function test_fresh_reads_see_reservation_made_one_statement_earlier() {
		$g = $this->guard();
		$this->assertSame( 0, $g->spent( 1, 'usd_micros' )['day'] );
		$this->assertSame( 0, $this->repo->sum_cost( 'usd_micros', '2026-12-14', '2026-12-14' ) ); // Warms the 60 s cache.
		$this->repo->reserve( array( 'run_id' => 1, 'job_id' => 5, 'provider' => 'a', 'model' => 'm', 'usage_date' => '2026-12-14', 'cost_micros' => 77 ) );
		$this->assertSame( array( 'run' => 77, 'day' => 77, 'month' => 77 ), $g->spent( 1, 'usd_micros' ) );
	}

	public function test_settings_clamped() {
		update_option( Options::BUDGET, array( 'run_cap_micros' => -5, 'warn_pct' => 500, 'downgrade_pct' => 10, 'unknown_price_mode' => 'x', 'evil' => 1 ) );
		$s = Budget_Guard::settings();
		$this->assertSame( 0, $s['run_cap_micros'] );
		$this->assertSame( 100, $s['warn_pct'] );
		$this->assertSame( 100, $s['downgrade_pct'] );
		$this->assertSame( 'tokens', $s['unknown_price_mode'] );
		$this->assertArrayNotHasKey( 'evil', $s );
		delete_option( Options::BUDGET );
		$this->assertSame( Budget_Guard::DEFAULTS, Budget_Guard::settings() );
	}
}
