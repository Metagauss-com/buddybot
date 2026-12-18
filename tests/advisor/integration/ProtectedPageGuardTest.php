<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Guards\Protected_Page_Guard;
use BuddyBot\Advisor\Pipeline\Guards\Scaled_Content_Guard;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * @covers-req PIP-222
 * @covers-req PIP-218
 * @covers-req TST-178
 * @covers-req TST-175
 */
class ProtectedPageGuardTest extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( strtotime( '2026-06-20 00:00:00 UTC' ) );
	}

	public function tear_down() {
		Clock::freeze( null );
		parent::tear_down();
	}

	private function post_modified( $days_ago ) {
		global $wpdb;
		$id  = self::factory()->post->create();
		$gmt = gmdate( 'Y-m-d H:i:s', Clock::now() - $days_ago * DAY_IN_SECONDS );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $gmt, 'post_modified' => $gmt ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		return $id;
	}

	public function test_recent_edit_and_top_pages_get_meta_only() {
		$recent = $this->post_modified( 3 );
		$old    = $this->post_modified( 60 );
		$clicks = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$clicks[ 1000 + $i ] = $i;
		}
		$clicks[ $old ] = 999;
		$g              = new Protected_Page_Guard(
			function () use ( $clicks ) {
				return $clicks;
			}
		);
		$this->assertSame( 'recent_edit', $g->is_protected( $recent ) );
		$this->assertSame( 'top_pages', $g->is_protected( $old ) );
		$out = $g->apply(
			array(
				array( 'action' => 'edit', 'target_post_id' => $recent ),
				array( 'action' => 'merge', 'target_post_id' => $old ),
				array( 'action' => 'new_post', 'target_post_id' => 0 ),
			),
			array()
		);
		$this->assertSame( array( 'meta_only', 'meta_only', 'new_post' ), array_column( $out['items'], 'action' ) );
		$this->assertSame( array( 'protected_recent_edit' ), $out['items'][0]['guard_flags'] );
		$this->assertSame( 'top_pages', $out['items'][1]['protected'] );

		update_post_meta( $recent, Options::POST_META_ALLOW_BODY, '1' );
		$this->assertSame( 'edit', $g->apply( array( array( 'action' => 'edit', 'target_post_id' => $recent ) ), array() )['items'][0]['action'] );
	}

	public function test_automator_apply_is_not_human_and_few_clicked_posts_no_top() {
		$id = $this->post_modified( 2 );
		update_post_meta( $id, Options::POST_META_ASSISTED, array( array( 'date' => gmdate( 'Y-m-d H:i:s', Clock::now() - DAY_IN_SECONDS ) ) ) );
		$g = new Protected_Page_Guard(
			function () use ( $id ) {
				return array( $id => 500, 77 => 3 );
			}
		);
		$this->assertSame( '', $g->is_protected( $id ) );
		$this->assertSame( array(), $g->top_pages() );
	}

	public function test_ninth_new_post_in_seven_days_refused_across_runs() {
		$sugs = new SuggestionRepository();
		$runs = new RunRepository();
		for ( $i = 0; $i < 5; $i++ ) {
			$sugs->insert( array( 'type' => 'new_post', 'run_id' => 50, 'plan_item_key' => 'k' . $i, 'status' => 'proposed', 'title' => 'T' . $i, 'created_gmt' => gmdate( 'Y-m-d H:i:s', Clock::now() - 2 * DAY_IN_SECONDS ) ) );
		}
		$sugs->insert( array( 'type' => 'new_post', 'status' => 'proposed', 'run_id' => 50, 'plan_item_key' => 'old', 'title' => 'old', 'created_gmt' => gmdate( 'Y-m-d H:i:s', Clock::now() - 9 * DAY_IN_SECONDS ) ) );
		$r = $runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'idempotency_key' => 'k1' ) );
		$runs->merge_stats( (int) $r['id'], array( 'plan' => array( 'items' => array( array( 'action' => 'new_post' ), array( 'action' => 'new_post' ), array( 'action' => 'edit' ) ) ) ) );
		global $wpdb;
		$wpdb->update( $runs->table(), array( 'status' => 'completed', 'finished_gmt' => gmdate( 'Y-m-d H:i:s', Clock::now() - DAY_IN_SECONDS ) ), array( 'id' => (int) $r['id'] ) );
		$g = new Scaled_Content_Guard( $sugs, $runs );
		$this->assertSame( 1, $g->weekly_room( Clock::now_gmt(), 999 ) );
		$this->assertSame( 3, $g->weekly_room( Clock::now_gmt(), (int) $r['id'] ) );
		$items = array(
			array( 'action' => 'new_post', 'priority' => 1, 'unique_angle' => 'x' ),
			array( 'action' => 'new_post', 'priority' => 2, 'unique_angle' => 'y' ),
		);
		$out   = $g->apply( $items, array( 'now_gmt' => Clock::now_gmt(), 'run_id' => 999 ) );
		$this->assertSame( array( 'new_post', 'ignore' ), array_column( $out['items'], 'action' ) );
	}

	public function test_ai_share_note() {
		$a = self::factory()->post->create_many( 3 );
		$b = self::factory()->post->create();
		foreach ( $a as $id ) {
			update_post_meta( $id, Options::POST_META_ASSISTED, array( 'date' => '2026-06-01' ) );
		}
		Clock::freeze( null );
		$s = ( new Scaled_Content_Guard() )->ai_share( 90 );
		$this->assertGreaterThanOrEqual( 4, $s['published'] );
		$this->assertSame( 3, $s['ai_assisted'] );
		$this->assertSame( $s['share'] > 0.3, $s['note'] );
		unset( $b );
	}
}
