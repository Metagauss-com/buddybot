<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';

use BuddyBot\Advisor\Admin\Redirects;

/**
 * Alias redirects (WP-18a, A-18a-2): the email opt-out URL opens Settings > Notifications.
 */
class AdminRedirectsTest extends AdminTestCase {

	public function test_opt_out_url_goes_to_settings_notifications() {
		wp_set_current_user( $this->admin );
		$url = Redirects::target(
			array(
				'page'    => 'bbai',
				'tab'     => 'settings',
				'section' => 'notifications',
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=bbai-settings&section=notifications' ), $url );
		$this->assertSame( admin_url( 'admin.php?page=bbai-settings' ), Redirects::target( array( 'page' => 'bbai', 'tab' => 'settings' ) ) );
	}

	public function test_logs_aliases() {
		foreach ( array( 'logs', 'runs', 'ledger', 'health' ) as $tab ) {
			$this->assertSame( admin_url( 'admin.php?page=bbai-logs&tab=' . $tab ), Redirects::target( array( 'page' => 'bbai', 'tab' => $tab ) ), $tab );
		}
	}

	/**
	 * D-128: users without bbai_manage land on the reviewer "Your emails" block.
	 */
	public function test_opt_out_url_per_capability_level() {
		$opt_out = array(
			'page'    => 'bbai',
			'tab'     => 'settings',
			'section' => 'notifications',
		);
		$manage  = admin_url( 'admin.php?page=bbai-settings&section=notifications' );
		$emails  = admin_url( 'admin.php?page=bbai&tab=notifications' );

		wp_set_current_user( $this->admin );
		$this->assertTrue( current_user_can( 'bbai_manage' ) );
		$this->assertSame( $manage, Redirects::target( $opt_out ), 'manager' );

		wp_set_current_user( $this->reviewer );
		$this->assertFalse( current_user_can( 'bbai_manage' ) );
		$this->assertTrue( current_user_can( 'bbai_review' ) );
		$this->assertSame( $emails, Redirects::target( $opt_out ), 'reviewer' );

		wp_set_current_user( $this->subscriber );
		$this->assertSame( $emails, Redirects::target( $opt_out ), 'subscriber' );

		wp_set_current_user( 0 );
		$this->assertSame( $emails, Redirects::target( $opt_out ), 'logged out' );

		// The target is not an alias itself (no loop); other sections are unchanged.
		$this->assertNull( Redirects::target( array( 'page' => 'bbai', 'tab' => 'notifications' ) ) );
		wp_set_current_user( $this->reviewer );
		$this->assertSame( admin_url( 'admin.php?page=bbai-settings&section=voice' ), Redirects::target( array( 'page' => 'bbai', 'tab' => 'settings', 'section' => 'voice' ) ) );
	}

	public function test_foreign_args_dropped_and_other_urls_left_alone() {
		wp_set_current_user( $this->admin );
		$url = Redirects::target(
			array(
				'page'        => 'bbai',
				'tab'         => 'settings',
				'section'     => 'notifications"><script>',
				'redirect_to' => 'https://evil.example',
				'_wpnonce'    => 'x',
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=bbai-settings&section=notificationsscript' ), $url );
		$this->assertNull( Redirects::target( array( 'page' => 'bbai' ) ) );
		$this->assertNull( Redirects::target( array( 'page' => 'bbai', 'tab' => 'notifications' ) ) );
		$this->assertNull( Redirects::target( array( 'page' => 'other', 'tab' => 'settings' ) ) );
		$this->assertNull( Redirects::target( array( 'page' => array( 'bbai' ), 'tab' => 'settings' ) ) );
	}

	public function test_redirect_hooked_on_top_level_load() {
		$hooks = $this->as_user( $this->admin );
		$this->assertNotFalse( has_action( 'load-' . $hooks['bbai'], array( Redirects::class, 'maybe_redirect' ) ) );
	}
}
