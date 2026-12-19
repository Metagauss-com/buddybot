<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';

use BuddyBot\Advisor\Admin\Assets;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Support\Legacy_1x;

/**
 * Upgrade from BuddyBot 1.x (WP-21d; audit F-02, F-03): the old cron hook is unscheduled, no old
 * table or option is touched, and a one-time notice names the leftovers (per user dismiss).
 */
class LegacyUpgradeTest extends AdminTestCase {

	private function probe_table() {
		global $wpdb;
		return $wpdb->prefix . 'buddybot_probe';
	}

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	public function tear_down() {
		global $wpdb;
		delete_option( Legacy_1x::MARKER_OPTION );
		delete_option( 'buddybot_vectorstore_data' );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $this->probe_table() ); // phpcs:ignore WordPress.DB
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * @covers-req ARC-172
	 */
	public function test_old_cron_hook_is_unscheduled_once_and_bbai_events_stay() {
		wp_schedule_event( time() + 60, 'daily', 'buddybot_delete_expired_chats' );
		wp_schedule_single_event( time() + 120, 'buddybot_delete_expired_chats' );
		wp_schedule_event( time() + 60, 'daily', 'bbai_daily' );
		$this->assertNotFalse( wp_next_scheduled( 'buddybot_delete_expired_chats' ) );

		Legacy_1x::unschedule();
		$this->assertFalse( wp_next_scheduled( 'buddybot_delete_expired_chats' ) );
		$this->assertNotFalse( wp_next_scheduled( 'bbai_daily' ), 'a bbai event is not touched' );

		$cron = _get_cron_array();
		Legacy_1x::unschedule(); // Idempotent: nothing to do, nothing written.
		$this->assertSame( $cron, _get_cron_array() );
	}

	public function test_cleanup_touches_no_old_table_or_option() {
		global $wpdb;
		$table = $this->probe_table();
		$wpdb->query( "CREATE TABLE {$table} ( id INT NOT NULL PRIMARY KEY )" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$table} ( id ) VALUES ( 1 )" ); // phpcs:ignore WordPress.DB
		update_option( Legacy_1x::MARKER_OPTION, '1.0', true );
		update_option( 'buddybot_vectorstore_data', array( 'x' => 1 ), false );
		wp_schedule_event( time() + 60, 'daily', 'buddybot_delete_expired_chats' );

		Legacy_1x::unschedule();
		Legacy_1x::notice( $this->admin );
		wp_cache_flush();

		$this->assertSame( '1.0', get_option( Legacy_1x::MARKER_OPTION ) );
		$this->assertSame( array( 'x' => 1 ), get_option( 'buddybot_vectorstore_data' ) );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_no_notice_without_old_data() {
		$this->assertNull( Legacy_1x::notice( $this->admin ) );
		wp_set_current_user( $this->admin );
		$this->assertArrayNotHasKey( 'legacy', Assets::boot( 'overview' ) );
	}

	public function test_notice_names_tables_with_the_site_prefix_and_option_prefixes() {
		global $wpdb;
		update_option( Legacy_1x::MARKER_OPTION, '1.0' );
		$n = Legacy_1x::notice( $this->admin );
		$this->assertSame(
			array(
				$wpdb->prefix . 'buddybot_threads',
				$wpdb->prefix . 'buddybot_chatbot',
				$wpdb->prefix . 'buddybot_settings',
				$wpdb->prefix . 'buddybot_logs',
			),
			$n['tables']
		);
		$this->assertSame( array( 'buddybot_', 'buddybot-' ), $n['options'] );
		wp_set_current_user( $this->admin );
		$this->assertSame( $n, Assets::boot( 'overview' )['legacy'] );
	}

	public function test_only_users_who_manage_see_it() {
		update_option( Legacy_1x::MARKER_OPTION, '1.0' );
		$this->assertNull( Legacy_1x::notice( $this->subscriber ) );
		$this->assertNull( Legacy_1x::notice( 0 ) );
		// An editor holds the review capability here but not bbai_manage.
		$this->assertNull( Legacy_1x::notice( $this->reviewer ) );
		wp_set_current_user( $this->reviewer );
		$this->assertArrayNotHasKey( 'legacy', Assets::boot( 'review' ) );
	}

	public function test_dismiss_is_stored_per_user_through_ui_state() {
		update_option( Legacy_1x::MARKER_OPTION, '1.0' );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$req = new \WP_REST_Request( 'PUT', '/bbai/v1/ui-state' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( array( 'legacy_notice' => true ) ) );
		$res = StatusController::ui_put( $req );
		$this->assertIsArray( $res );
		$this->assertTrue( $res['legacy_notice'] );
		$this->assertNull( Legacy_1x::notice( $this->admin ), 'dismissed for this user' );
		$this->assertNotNull( Legacy_1x::notice( $other ), 'still due for another user' );
	}
}
