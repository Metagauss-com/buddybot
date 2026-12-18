<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';

use BuddyBot\Advisor\Admin\AdminBar;

/**
 * Admin bar bell: count only, cap, kill switch (SRS 09 UIX-012; WP-18a).
 *
 * @covers-req UIX-012
 */
class AdminBarTest extends AdminTestCase {

	private function node() {
		$bar = new \WP_Admin_Bar();
		AdminBar::add( $bar );
		return $bar->get_node( AdminBar::NODE );
	}

	public function test_node_for_reviewers_only_with_count_and_link() {
		wp_set_current_user( $this->subscriber );
		$this->assertNull( $this->node() );
		wp_set_current_user( $this->reviewer );
		$node = $this->node();
		$this->assertNotNull( $node );
		$this->assertSame( admin_url( 'admin.php?page=bbai&tab=notifications' ), $node->href );
		$this->assertStringContainsString( '>BuddyBot</span>', $node->title );
	}

	public function test_title_shows_count_only() {
		wp_set_current_user( $this->admin );
		$svc = \BuddyBot\Advisor\Bootstrap::container()->get( 'notifications' );
		$this->assertSame( AdminBar::unread_count( $this->admin ), (int) $svc->unread_count( $this->admin ) );
		$this->assertMatchesRegularExpression( '/^<span class="ab-icon dashicons dashicons-bell" aria-hidden="true"><\/span><span class="ab-label">BuddyBot(: \d+ new)?<\/span>$/', $this->node()->title );
	}

	public function test_kill_switch_removes_node() {
		wp_set_current_user( $this->admin );
		add_filter( 'bbai_enabled', '__return_false' );
		$this->assertNull( $this->node() );
	}

	public function test_registered_without_scripts() {
		$GLOBALS['wp_scripts'] = null;
		wp_set_current_user( $this->admin );
		$this->node();
		$this->assertSame( array(), array_values( array_filter( wp_scripts()->queue, fn( $h ) => 0 === strpos( $h, 'bbai-' ) ) ) );
	}
}
