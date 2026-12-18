<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';

use BuddyBot\Advisor\Admin\Menu;

/**
 * Menu, submenus per cap, stored hook names and badge (SRS 09 UIX-010..014; WP-18a).
 *
 * @covers-req UIX-010
 * @covers-req UIX-011
 */
class AdminMenuTest extends AdminTestCase {

	public function test_pages_per_capability() {
		$this->assertSame( array(), $this->as_user( $this->subscriber ) );
		$this->assertSame( array( 'bbai', 'bbai-review' ), array_keys( $this->as_user( $this->reviewer ) ) );
		$hooks = $this->as_user( $this->admin );
		$this->assertSame( array( 'bbai', 'bbai-review', 'bbai-settings', 'bbai-logs' ), array_keys( $hooks ) );
		// Real suffixes as WordPress returned them (recorded in build-state).
		$this->assertSame( 'toplevel_page_bbai', $hooks['bbai'] );
		$this->assertSame( get_plugin_page_hookname( 'bbai-settings', 'bbai' ), $hooks['bbai-settings'] );
		$this->assertSame( 'buddybot_page_bbai-settings', $hooks['bbai-settings'] );
		$this->assertSame( 'buddybot_page_bbai-logs', $hooks['bbai-logs'] );
		$this->assertSame( 'buddybot_page_bbai-review', $hooks['bbai-review'] );
	}

	public function test_top_level_menu_entry() {
		global $menu;
		$this->as_user( $this->admin );
		$found = null;
		foreach ( $menu as $item ) {
			if ( 'bbai' === $item[2] ) {
				$found = $item;
			}
		}
		$this->assertNotNull( $found );
		$this->assertSame( 'bbai_review', $found[1] );
		$this->assertSame( 'dashicons-lightbulb', $found[6] );
		$this->assertStringStartsWith( 'BuddyBot', $found[0] );
	}

	public function test_badge_hidden_at_zero_and_shown_with_text() {
		$this->assertSame( '', Menu::badge( 0 ) );
		$b = Menu::badge( 3 );
		$this->assertStringContainsString( 'awaiting-mod count-3', $b );
		$this->assertStringContainsString( '<span class="screen-reader-text">3 suggestions waiting for review</span>', $b );
		$this->assertStringContainsString( '>3</span>', $b );
	}

	public function test_kill_switch_removes_menu() {
		add_filter( 'bbai_enabled', '__return_false' );
		$this->assertSame( array(), $this->as_user( $this->admin ) );
		remove_all_filters( 'bbai_enabled' );
		update_option( \BuddyBot\Advisor\Loader::OPTION_ENABLED, '0' );
		$this->assertSame( array(), $this->as_user( $this->admin ) );
	}
}
