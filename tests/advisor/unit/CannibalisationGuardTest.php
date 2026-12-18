<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Pipeline\Guards\Cannibalisation_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Scaled_Content_Guard;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req PIP-218
 * @covers-req PIP-219
 * @covers-req TST-175
 */
class CannibalisationGuardTest extends TestCase {

	private function item( $q, $title, $prio, $action = 'new_post', $angle = 'Our own test data' ) {
		return array( 'action' => $action, 'target_post_id' => 0, 'primary_query' => $q, 'working_title' => $title, 'priority' => $prio, 'unique_angle' => $angle );
	}

	public function test_existing_ranking_post_converts_new_post_to_edit() {
		$g = new Cannibalisation_Guard(
			function () {
				return array(
					array( 'query' => 'Blue widget sizes', 'post_id' => 4, 'impressions' => 15, 'position' => 12 ),
					array( 'query' => 'blue widget sizes', 'post_id' => 4, 'impressions' => 10, 'position' => 12 ),
					array( 'query' => 'blue widget sizes', 'post_id' => 9, 'impressions' => 30, 'position' => 45 ),
					array( 'query' => 'red widget', 'post_id' => 5, 'impressions' => 19, 'position' => 3 ),
				);
			}
		);
		$out = $g->apply( array( $this->item( 'blue widget size', 'A', 1 ), $this->item( 'red widget', 'B', 2 ) ), array( 'lang' => 'en' ) );
		$this->assertSame( 'edit', $out['items'][0]['action'] );
		$this->assertSame( 4, $out['items'][0]['target_post_id'] );
		$this->assertSame( 'new_post', $out['items'][1]['action'], '19 impressions is below 20' );
	}

	public function test_title_jaccard_and_duplicate_query() {
		$g   = new Cannibalisation_Guard(
			null,
			function () {
				return array( 3 => 'How to choose blue widget sizes' );
			}
		);
		$out = $g->apply(
			array(
				$this->item( 'q one', 'Choose blue widget sizes', 1 ),
				$this->item( 'coffee grinder', 'Best burr grinders', 3 ),
				$this->item( 'Coffee grinders', 'Grinder buying guide', 2 ),
			),
			array()
		);
		$this->assertSame( 'ignore', $out['items'][0]['action'] );
		$this->assertSame( 'title too close to an existing post', $out['items'][0]['skip_reason'] );
		$this->assertSame( 'ignore', $out['items'][1]['action'], 'lower priority duplicate' );
		$this->assertSame( 'duplicate query in this run', $out['items'][1]['skip_reason'] );
		$this->assertSame( 'new_post', $out['items'][2]['action'] );
	}

	public function test_unique_angle_and_weekly_room_arithmetic() {
		$g   = new Scaled_Content_Guard();
		$out = $g->apply( array( $this->item( 'a', 'A', 1 ), $this->item( 'b', 'B', 2, 'new_post', '' ), $this->item( 'c', 'C', 3 ), $this->item( 'd', 'D', 4, 'edit' ) ), array( 'room' => 1 ) );
		$this->assertSame( array( 'new_post', 'manual_task', 'ignore', 'edit' ), array_column( $out['items'], 'action' ) );
		$this->assertSame( 'write this yourself', $out['items'][1]['skip_reason'] );
		$this->assertSame( 'weekly new post limit', $out['items'][2]['skip_reason'] );
	}

	public function test_ceiling_filter_lower_only() {
		$this->assertSame( 8, Scaled_Content_Guard::ceiling() );
		$GLOBALS['bbai_test_filter_returns']['bbai_new_post_weekly_ceiling'] = 20;
		$this->assertSame( 8, Scaled_Content_Guard::ceiling() );
		$GLOBALS['bbai_test_filter_returns']['bbai_new_post_weekly_ceiling'] = 3;
		$this->assertSame( 3, Scaled_Content_Guard::ceiling() );
		unset( $GLOBALS['bbai_test_filter_returns']['bbai_new_post_weekly_ceiling'] );
	}
}
