<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Uninstaller;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * BuddyBot 2.0 uninstall never touches data left by BuddyBot 1.x (D-076(6)).
 */
class OldBuddyBotDataSurvivesTest extends RealTablesTestCase {

	private function probe_table() {
		global $wpdb;
		return $wpdb->prefix . 'buddybot_probe';
	}

	public function tear_down() {
		global $wpdb;
		delete_option( 'buddybot_test_option' );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $this->probe_table() ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	/**
	 * @covers-req ARC-172
	 * @covers-req TST-046
	 */
	public function test_uninstall_with_delete_flag_keeps_old_buddybot_data() {
		global $wpdb;
		$table = $this->probe_table();
		$wpdb->query( "CREATE TABLE {$table} ( id INT NOT NULL PRIMARY KEY )" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$table} ( id ) VALUES ( 1 )" ); // phpcs:ignore WordPress.DB
		update_option( 'buddybot_test_option', 'keep', false );
		update_option( Options::DELETE_DATA, '1', false );
		$wpdb->query( 'COMMIT' );
		NetworkGuard::reset();

		Uninstaller::run();
		wp_cache_flush();

		$this->assertSame( 'keep', get_option( 'buddybot_test_option' ) );
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
