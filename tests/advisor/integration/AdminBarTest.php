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
		$this->assertMatchesRegularExpression( '/^<span class="ab-icon dashicons dashicons-bell" aria-hidden="true"><\/span><span class="ab-label">BuddyBot<\/span>(<span class="bbai-bell__count"[^>]*aria-hidden="true">\d+\+?<\/span><span class="screen-reader-text">BuddyBot: \d+ new<\/span>)?$/', $this->node()->title );
	}

	private function raise( int $n ) {
		$svc = \BuddyBot\Advisor\Bootstrap::container()->get( 'notifications' );
		for ( $i = 0; $i < $n; $i++ ) {
			$svc->raise( 'review_ready', 'bar-badge-' . $i, array( 'count' => 1 ) );
		}
	}

	public function test_badge_shows_unread_count_and_none_at_zero() {
		wp_set_current_user( $this->admin );
		$this->assertStringNotContainsString( 'bbai-bell__count', $this->node()->title, 'no badge at zero' );
		$this->raise( 3 );
		$node = $this->node();
		$this->assertStringContainsString( '>3</span>', $node->title );
		$this->assertStringContainsString( 'class="bbai-bell__count"', $node->title );
		$this->assertStringContainsString( '<span class="screen-reader-text">BuddyBot: 3 new</span>', $node->title );
		$this->assertSame( 'BuddyBot: 3 new', $node->meta['title'] );
		$this->assertSame( AdminBar::unread_count( $this->admin ), 3, 'same number the notification centre uses' );
	}

	public function test_badge_caps_at_99_plus() {
		wp_set_current_user( $this->admin );
		$this->raise( 100 );
		$this->assertStringContainsString( '>99+</span>', $this->node()->title );
		$this->assertStringContainsString( 'BuddyBot: 100 new', $this->node()->title );
	}

	public function test_badge_per_role_and_logged_out() {
		$this->raise( 2 );
		// Administrator: node with the badge.
		wp_set_current_user( $this->admin );
		$this->assertStringContainsString( 'bbai-bell__count', $this->node()->title );
		// Editor: review cap is edit_others_posts in this fixture, so the node and badge show.
		wp_set_current_user( $this->reviewer );
		$this->assertStringContainsString( 'bbai-bell__count', $this->node()->title );
		// Editor with the stock cap (bbai_review resolves to the manage cap): nothing.
		remove_filter( 'bbai_capability', array( $this, 'review_cap' ), 10 );
		$this->assertNull( $this->node() );
		add_filter( 'bbai_capability', array( $this, 'review_cap' ), 10, 2 );
		// Subscriber and logged out: nothing, and no query at all.
		foreach ( array( $this->subscriber, 0 ) as $uid ) {
			wp_set_current_user( $uid );
			$sql = array();
			$cb  = static function ( $q ) use ( &$sql ) {
				$sql[] = $q;
				return $q;
			};
			add_filter( 'query', $cb );
			$this->assertNull( $this->node(), 'user ' . $uid );
			remove_filter( 'query', $cb );
			$this->assertSame( array(), $sql, 'no query for user ' . $uid );
		}
	}

	public function test_no_query_when_the_bar_is_not_shown() {
		wp_set_current_user( $this->admin );
		$this->raise( 1 );
		add_filter( 'show_admin_bar', '__return_false' );
		$GLOBALS['wp_admin_bar'] = null;
		$sql                     = array();
		$cb                      = static function ( $q ) use ( &$sql ) {
			$sql[] = $q;
			return $q;
		};
		add_filter( 'query', $cb );
		$this->assertFalse( _wp_admin_bar_init(), 'core builds no bar, so admin_bar_menu never runs' );
		remove_filter( 'query', $cb );
		remove_filter( 'show_admin_bar', '__return_false' );
		$this->assertSame( array(), array_filter( $sql, static fn( $q ) => false !== strpos( $q, 'bbai_notices' ) ) );
		$this->assertNull( $GLOBALS['wp_admin_bar'] );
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
