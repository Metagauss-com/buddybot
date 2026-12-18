<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Admin\Menu;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Menu badge reads the same count as /status pending_review (WP-18a).
 *
 * @covers-req UIX-011
 */
class AdminMenuBadgeTest extends ApplyTestCase {

	public function test_badge_count_matches_status_pending_review() {
		$before = StatusController::pending_review_count();
		ApplyKit::plain( 'manual_task', array( 'status' => 'proposed' ) );
		$this->simple( array(), array( 'over' => array( 'status' => 'proposed' ) ) );
		$n = Menu::pending_count();
		$this->assertSame( StatusController::pending_review_count(), $n );
		$this->assertGreaterThanOrEqual( $before + 1, $n );
		$this->assertStringContainsString( 'count-' . $n, Menu::badge( $n ) );
		// The badge sits on the top item without changing the submenu hook prefix.
		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Menu::reset_for_tests();
		Menu::add();
		$this->assertSame( 'buddybot_page_bbai-settings', Menu::hooks()['bbai-settings'] );
		$top = array_values( array_filter( $menu, fn( $i ) => 'bbai' === $i[2] ) )[0];
		$this->assertStringContainsString( 'awaiting-mod count-' . $n, $top[0] );
	}
}
