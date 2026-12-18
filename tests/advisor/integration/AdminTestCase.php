<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RealTablesTestCase.php';

use BuddyBot\Advisor\Admin\Menu;
use BuddyBot\Advisor\Loader;

/**
 * Shared set-up for the WP-18a admin shell tests: users per role, clean menu and asset globals.
 */
abstract class AdminTestCase extends RealTablesTestCase {

	protected $admin;
	protected $reviewer;
	protected $subscriber;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( \BuddyBot\Advisor\Storage\Migrator::ensure() );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->reviewer   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		// Editors review (SRS 09 role filter): review cap resolves to edit_others_posts.
		add_filter( 'bbai_capability', array( $this, 'review_cap' ), 10, 2 );
		$this->reset_admin_globals();
	}

	public function tear_down() {
		remove_filter( 'bbai_capability', array( $this, 'review_cap' ), 10 );
		remove_all_filters( 'bbai_enabled' );
		delete_option( Loader::OPTION_ENABLED );
		$this->reset_admin_globals();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function review_cap( $cap, $context ) {
		return 'review' === $context ? 'edit_others_posts' : $cap;
	}

	protected function reset_admin_globals() {
		global $menu, $submenu, $_wp_submenu_nopriv, $_registered_pages, $_parent_pages, $admin_page_hooks;
		$menu               = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_wp_submenu_nopriv = array();
		$_registered_pages  = array();
		$_parent_pages      = array();
		$admin_page_hooks   = array();
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		remove_all_actions( 'load-toplevel_page_bbai' );
		Menu::reset_for_tests();
		$_GET = array();
	}

	protected function as_user( $id ) {
		wp_set_current_user( $id );
		$this->reset_admin_globals();
		Menu::add();
		return Menu::hooks();
	}
}
