<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Licensing\FreemiusSdk;
use BuddyBot\Advisor\Licensing\FreemiusClient;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Tests\Doubles\FakeFreemiusSdk;
use BuddyBot\Advisor\Tests\NetworkGuard;

require_once dirname( __DIR__ ) . '/Doubles/FakeFreemiusSdk.php';

/**
 * SDK bootstrap (WP-20a): init only after the gate with the module on, accessor, container wiring,
 * notices only on BuddyBot screens, upgrade URL, and zero HTTP before opt-in (AC-11-F).
 *
 * @covers-req LIC-033
 * @covers-req LIC-034
 * @covers-req LIC-040
 * @covers-req LIC-041
 * @covers-req LIC-042
 * @covers-req AC-11-F
 */
class FreemiusBootstrapTest extends RealTablesTestCase {

	/** @var int */
	private $made = 0;

	/** @var array|null */
	private $cfg = null;

	/** @var FakeFreemiusSdk */
	private $sdk;

	public function set_up() {
		parent::set_up();
		$this->sdk  = new FakeFreemiusSdk( 'anonymous' );
		$this->made = 0;
		FreemiusSdk::reset_for_tests();
		FreemiusSdk::set_factory_for_tests(
			function ( $cfg ) {
				++$this->made;
				$this->cfg = $cfg;
				return $this->sdk;
			}
		);
	}

	public function tear_down() {
		FreemiusSdk::set_factory_for_tests( null );
		FreemiusSdk::reset_for_tests();
		remove_all_filters( 'bbai_enabled' );
		Loader::reset_for_tests();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function boot( string $context ): void {
		Bootstrap::reset_for_tests();
		Bootstrap::run( $context );
	}

	public function test_init_wires_accessor_container_and_event() {
		$fired = did_action( 'bbai_fs_loaded' );
		$this->boot( 'admin' );
		$this->assertSame( 1, $this->made );
		$this->assertSame( $this->sdk, bbai_fs() );
		$this->assertSame( $fired + 1, did_action( 'bbai_fs_loaded' ) );
		$this->assertInstanceOf( FreemiusClient::class, Bootstrap::container()->get( 'license.client' ) );
		$this->assertSame( '48886', $this->cfg['id'] );
		$this->assertArrayHasKey( 'show_admin_notice', $this->sdk->filters );
		// Every request type initialises (no early return outside wp-admin).
		foreach ( array( 'front', 'rest', 'cron', 'cli', 'ajax' ) as $ctx ) {
			FreemiusSdk::reset_for_tests();
			$this->boot( $ctx );
			$this->assertInstanceOf( FreemiusClient::class, Bootstrap::container()->get( 'license.client' ), $ctx );
		}
		$this->assertSame( 6, $this->made );
	}

	public function test_kill_switch_and_gate_keep_the_sdk_out() {
		add_filter( 'bbai_enabled', '__return_false' );
		$this->boot( 'admin' );
		$this->assertSame( 0, $this->made, 'module off: SDK never required' );
		$this->assertNull( bbai_fs() );
		$this->assertNull( Bootstrap::container()->get( 'license.client' ) );
		remove_all_filters( 'bbai_enabled' );

		FreemiusSdk::reset_for_tests();
		Loader::reset_for_tests();
		$this->assertSame( 'php_version', Loader::gate_reason( array( 'php' => '5.6', 'wp' => '6.6', 'json' => true, 'crypto' => true, 'utf8mb4' => true, 'dup' => false ) ) );
		Bootstrap::reset_for_tests();
		Loader::boot();
		$this->assertNull( Bootstrap::container(), 'gate failed: module not booted' );
		$this->assertSame( 0, $this->made, 'gate failed: SDK never required' );
	}

	public function test_disable_constant_and_no_sdk_keep_free_path() {
		FreemiusSdk::set_factory_for_tests( null );
		$this->boot( 'admin' );
		$this->assertTrue( defined( 'BBAI_FREEMIUS_DISABLE' ) );
		$this->assertFalse( class_exists( 'Freemius', false ), 'real SDK never required in tests' );
		$this->assertNull( Bootstrap::container()->get( 'license.client' ) );
		$this->assertSame( '', apply_filters( 'bbai_upgrade_url', '' ) );
		$this->assertSame( 'free', Bootstrap::container()->get( 'entitlements' )->plan_key() );
	}

	public function test_sdk_notices_only_on_buddybot_screens() {
		$this->boot( 'admin' );
		$cb = $this->sdk->filters['show_admin_notice'][0];
		foreach ( array( 'dashboard' => false, 'plugins' => false, 'edit-post' => false, 'toplevel_page_bbai' => true, 'buddybot_page_bbai-settings' => true, 'buddybot_page_bbai-account' => true, 'toplevel_page_bbaix' => false ) as $screen => $want ) {
			set_current_screen( $screen );
			$this->assertSame( $want, call_user_func( $cb, true, array() ), $screen );
		}
		set_current_screen( 'toplevel_page_bbai' );
		$this->assertFalse( call_user_func( $cb, false, array() ), 'never turns a hidden notice on' );
	}

	public function test_upgrade_url_from_sdk_admin_only() {
		$this->sdk->upgrade_url = admin_url( 'admin.php?page=bbai-pricing&billing_cycle=annual' );
		$this->boot( 'admin' );
		$this->assertSame( $this->sdk->upgrade_url, apply_filters( 'bbai_upgrade_url', '' ) );
		$this->sdk->upgrade_url = 'https://example.org/pricing';
		$this->assertSame( '', apply_filters( 'bbai_upgrade_url', '' ), 'external URL refused' );
		$this->sdk->state = 'throws';
		$this->assertSame( '', apply_filters( 'bbai_upgrade_url', '' ) );
	}

	public function test_zero_http_before_opt_in() {
		NetworkGuard::reset();
		$hits = 0;
		$cb   = function ( $pre ) use ( &$hits ) {
			++$hits;
			return $pre;
		};
		add_filter( 'pre_http_request', $cb, 0 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$plugin = plugin_basename( dirname( __DIR__, 3 ) . '/buddybot.php' );
		do_action( 'activate_' . $plugin, false );
		$this->boot( 'admin' );
		set_current_screen( 'plugins' );
		$this->boot( 'admin' );
		Bootstrap::container()->get( 'entitlements' )->plan_key();
		apply_filters( 'bbai_upgrade_url', '' );
		$this->assertSame( 0, $hits );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
		remove_filter( 'pre_http_request', $cb, 0 );
	}
}
