<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';

use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Calculator;
use BuddyBot\Advisor\Providers\Estimator;
use BuddyBot\Advisor\Providers\Run_Plan;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;

/**
 * @covers-req AIP-130
 * @covers-req AIP-131
 * @covers-req AIP-132
 * @covers-req AIP-133
 * @covers-req AIP-134
 * @covers-req JOB-003
 */
class EstimatorTest extends ProviderTestCase {

	private function estimator( $runs = null ) {
		$cat = new Catalogue();
		return new Estimator( $cat, new Budget_Guard( $this->repo, $cat ), $runs );
	}

	private function plan( $extra = array() ) {
		$p = new Run_Plan();
		foreach ( $extra + array( 'provider' => 'anthropic', 'n_digest' => 10, 'candidates' => 4, 'edits' => 2, 'new_posts' => 1, 'sections' => 6 ) as $k => $v ) {
			$p->$k = $v;
		}
		return $p;
	}

	public function test_formulas_and_invariant() {
		$e = $this->estimator()->run( $this->plan() );
		$this->assertTrue( $e->price_known );
		$this->assertGreaterThanOrEqual( $e->expected_micros, $e->max_micros );
		$this->assertGreaterThanOrEqual( $e->low_micros, $e->expected_micros );
		$this->assertGreaterThan( 0, $e->low_micros );
		$s = $e->per_stage;
		$this->assertSame( 10 * Cost_Calculator::anthropic_heuristic( 1500 ), $s['digest']['tokens_in'] );
		// Anthropic rows are reasoning models since WP-07 (adaptive thinking): +50 % output.
		$this->assertSame( 4500, $s['digest']['tokens_out'] );
		$this->assertSame( 6000 + 450 * 4, $s['plan']['tokens_in'] );
		$this->assertSame( intdiv( 220 * 4 * 3 + 1, 2 ), $s['plan']['tokens_out'] );
		$this->assertSame( 2 * 4500, $s['generate']['tokens_in'] );
		$this->assertSame( 3000, $s['outline']['tokens_in'] );
		$this->assertSame( 6, $s['section']['calls'] );
		$this->assertSame( 3 * 6000, $s['verify']['tokens_in'] );
		$this->assertArrayNotHasKey( 'voice', $s );
		$this->assertSame( array_sum( array_column( $s, 'expected_micros' ) ), $e->expected_micros );
		$cat = new Catalogue();
		$this->assertSame( Cost_Calculator::estimate( $cat->model( 'anthropic', 'claude-haiku-5-5' ), $s['digest']['tokens_in'], 4500 ), $s['digest']['expected_micros'] );
	}

	public function test_economy_uses_batch_prices_for_digest_only() {
		$a = $this->estimator()->run( $this->plan() );
		$b = $this->estimator()->run( $this->plan( array( 'economy' => true ) ) );
		$this->assertTrue( $b->per_stage['digest']['batch'] );
		$this->assertLessThan( $a->per_stage['digest']['expected_micros'], $b->per_stage['digest']['expected_micros'] );
		$this->assertSame( $a->per_stage['plan']['expected_micros'], $b->per_stage['plan']['expected_micros'] );
		$this->assertFalse( $b->per_stage['plan']['batch'] );
	}

	public function test_reasoning_model_adds_half_output() {
		add_filter(
			'dpwap_ai_model_catalogue',
			function ( $c ) {
				foreach ( $c['models'] as &$m ) {
					if ( 'claude-haiku-5-5' === $m['id'] ) {
						$m['reasoning'] = true;
					}
				}
				return $c;
			}
		);
		Catalogue::reset_cache();
		$e = $this->estimator()->run( $this->plan() );
		$this->assertSame( 10 * 450, $e->per_stage['digest']['tokens_out'] );
		remove_all_filters( 'dpwap_ai_model_catalogue' );
	}

	public function test_calibration_median_and_clamp() {
		$runs = new RunRepository();
		foreach ( array( 1.2, 1.4, 1.6, 9.0, 1.4 ) as $i => $r ) {
			$runs->create( array( 'trigger_type' => 'manual', 'status' => 'completed', 'finished_gmt' => '2026-12-0' . ( $i + 1 ) . ' 00:00:00', 'stats_json' => array( 'estimate_ratio' => array( 'digest' => $r, 'plan' => 0.1 ) ) ) );
		}
		$e = $this->estimator( $runs )->run( $this->plan() );
		$this->assertEqualsWithDelta( 1.4, $e->per_stage['digest']['calibration'], 0.0001 );
		$this->assertSame( 0.5, $e->per_stage['plan']['calibration'] );
		$this->assertSame( 1.0, $e->per_stage['verify']['calibration'] );
		$this->assertSame( (int) ceil( 10 * Cost_Calculator::anthropic_heuristic( 1500 ) * 1.4 ), $e->per_stage['digest']['tokens_in'] );
		$this->assertSame( 1.0, $this->estimator()->run( $this->plan() )->calibration ); // No history.
	}

	public function test_unknown_price_is_tokens_only() {
		update_option( Options::TIER_MODELS, array( 'compat' => array( 'triage' => 'my-local', 'analysis' => 'my-local', 'draft' => 'my-local' ) ) );
		$e = $this->estimator()->run( $this->plan( array( 'provider' => 'compat' ) ) );
		$this->assertFalse( $e->price_known );
		$this->assertSame( array( 0, 0, 0 ), array( $e->low_micros, $e->expected_micros, $e->max_micros ) );
		$this->assertGreaterThan( 0, $e->tokens_in );
		$this->assertContains( 'cost_unknown', array_column( $e->assumptions, 'key' ) );
		$this->assertSame( '', $e->banner );
	}

	public function test_banner_iff_max_over_remaining() {
		$e = $this->estimator()->run( $this->plan() );
		$this->assertSame( '', $e->banner );
		update_option( Options::BUDGET, array( 'run_cap_micros' => intdiv( $e->max_micros, 2 ) ) );
		$e2 = $this->estimator()->run( $this->plan() );
		$this->assertNotSame( '', $e2->banner );
		$this->assertSame( intdiv( $e->max_micros, 2 ), $e2->caps['run']['remaining'] );
		$this->assertStringNotContainsString( 'costs', $e2->banner );
	}

	public function test_no_writes() {
		global $wpdb;
		$writes = array();
		$spy    = function ( $q ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->estimator( new RunRepository() )->run( $this->plan() );
		remove_filter( 'query', $spy );
		$this->assertSame( array(), $writes );
		unset( $wpdb );
	}
}
