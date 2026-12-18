<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Outcomes\OutcomeSummary;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

/**
 * SUG-171 / SUG-176 / PIP-201: aggregate lines, OUTCOMES plan block, calibration ratio.
 *
 * @covers-req SUG-171
 * @covers-req SUG-176
 * @covers-req PIP-201
 */
class OutcomeSummaryTest extends PlanTestCase {

	private $n = 0;

	private function outcome( $kind, $verdict, $before = 100, $after = 100, $estimate = null, array $over = array() ) {
		++$this->n;
		return ( new SuggestionRepository() )->insert(
			$over + array(
				'run_id'          => 999,
				'plan_item_key'   => 'o' . $this->n,
				'type'            => 'edit_existing',
				'status'          => 'applied',
				'post_id'         => 1,
				'outcome_json'    => array(
					'change_kind' => $kind,
					'verdict'     => $verdict,
					'before'      => array( 'clicks' => $before ),
					'after'       => array( 'clicks' => $after ),
				),
				'impact_estimate' => null === $estimate ? null : array(
					'low'  => $estimate,
					'high' => $estimate,
				),
			)
		);
	}

	private function summary() {
		return new OutcomeSummary( new SuggestionRepository() );
	}

	public function test_fewer_than_three_outcomes_give_no_lines() {
		$this->outcome( 'add_faq', 'improved' );
		$this->outcome( 'add_faq', 'flat' );
		$this->outcome( 'add_faq', 'insufficient_data' );
		$this->outcome( 'add_faq', 'improved', 1, 1, null, array( 'undone_gmt' => '2027-01-01 00:00:00' ) );
		$this->assertSame( array(), $this->summary()->lines() );
	}

	public function test_lines_per_kind_sorted_and_capped_at_ten() {
		$this->outcome( 'add_faq', 'improved' );
		$this->outcome( 'add_faq', 'improved' );
		$this->outcome( 'add_faq', 'declined' );
		$this->outcome( 'meta_only', 'flat' );
		$lines = $this->summary()->lines();
		$this->assertSame( array( 'add_faq: 3 measured, 2 improved', 'meta_only: 1 measured, 0 improved' ), $lines );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->outcome( 'kind_' . $i, 'flat' );
		}
		$lines = $this->summary()->lines();
		$this->assertCount( 10, $lines );
		$this->assertSame( 'add_faq: 3 measured, 2 improved', $lines[0] );
	}

	public function test_calibration_ratio_needs_ten_and_is_clamped() {
		for ( $i = 0; $i < 9; $i++ ) {
			$this->outcome( 'add_faq', 'improved', 100, 110, 10 );
		}
		$this->assertNull( $this->summary()->calibration_ratio() );
		$this->outcome( 'add_faq', 'improved', 100, 108, 10 );
		$this->assertEqualsWithDelta( 1.0, $this->summary()->calibration_ratio(), 0.0001 );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->outcome( 'add_faq', 'improved', 100, 200, 10 );
		}
		$this->assertSame( 1.5, $this->summary()->calibration_ratio() );
	}

	public function test_calibration_ratio_lower_clamp() {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->outcome( 'add_faq', 'declined', 100, 90, 10 );
		}
		$this->assertSame( 0.3, $this->summary()->calibration_ratio() );
	}

	public function test_plan_request_carries_outcomes_block_when_three_exist() {
		$this->outcome( 'add_faq', 'improved' );
		$this->outcome( 'add_faq', 'improved' );
		$this->outcome( 'meta_only', 'declined' );
		$this->seed_posts( 3 );
		$st   = $this->part2( array() );
		$run  = $this->new_run( $st );
		$pred = $this->predict( $st, $run );
		$st->provider->queue( $this->plan_json( $pred['candidates'] ) );
		$st->drain( (int) $run['id'] );
		$r = $st->provider->calls()[0];
		$this->assertSame( array( 'CANDIDATES', 'CANDIDATES', 'CANDIDATES', 'OUTCOMES', 'INSTRUCTION' ), $this->labels( $r ) );
		$block = $r->user_blocks[3];
		$this->assertSame( "add_faq: 2 measured, 2 improved\nmeta_only: 1 measured, 0 improved", $block['text'] );
		$this->assertFalse( $block['untrusted'] );
	}
}
