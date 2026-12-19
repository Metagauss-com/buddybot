<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Uninstaller;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * WP-20d: what uninstall does with the Freemius SDK options (decision recorded in build-state and README-MODULE).
 * Delete-data off: SDK state stays. On: removed only when BuddyBot is the only Freemius product. No HTTP, old buddybot* data kept.
 */
class UninstallFreemiusTest extends RealTablesTestCase {

	const SLUG = 'buddybot-ai-custom-ai-assistant-and-chat-agent';

	public function tear_down() {
		foreach ( array( 'fs_accounts', 'fs_active_plugins', 'fs_api_cache', 'fs_debug_mode', 'buddybot_test_option', 'bbai_plan_toast' ) as $name ) {
			delete_option( $name );
		}
		parent::tear_down();
	}

	private function seed( $flag, $other_product ) {
		global $wpdb;
		$accounts = array(
			'plugins'               => array( self::SLUG => (object) array( 'id' => '48886' ) ),
			'plugin_data'           => array( self::SLUG => array( 'sdk_version' => '2.13.5' ) ),
			'id_slug_type_path_map' => array( '48886' => array( 'slug' => self::SLUG ) ),
		);
		$active   = (object) array( 'plugins' => array( 'sdk/a' => (object) array( 'plugin_path' => self::SLUG . '/buddybot.php' ) ) );
		if ( $other_product ) {
			$accounts['plugins']['other-plugin'] = (object) array( 'id' => '1234' );
		}
		update_option( 'fs_accounts', $accounts, true );
		update_option( 'fs_active_plugins', $active, true );
		update_option( 'fs_api_cache', array( 'x' => 1 ), false );
		update_option( 'fs_debug_mode', false, true );
		update_option( 'bbai_plan_toast', array( 'from' => 'free' ), false );
		update_option( 'buddybot_test_option', 'keep', false );
		update_option( Options::DELETE_DATA, $flag, false );
		$wpdb->query( 'COMMIT' );
		NetworkGuard::reset();
	}

	private function fs_options() {
		$left = array();
		foreach ( array( 'fs_accounts', 'fs_active_plugins', 'fs_api_cache', 'fs_debug_mode' ) as $name ) {
			if ( false !== get_option( $name, false ) ) {
				$left[] = $name;
			}
		}
		return $left;
	}

	public function test_flag_off_keeps_sdk_state() {
		$this->seed( '0', false );
		Uninstaller::run();
		wp_cache_flush();
		$this->assertSame( array( 'fs_accounts', 'fs_active_plugins', 'fs_api_cache' ), array_values( array_diff( $this->fs_options(), array( 'fs_debug_mode' ) ) ) );
		$this->assertSame( 'keep', get_option( 'buddybot_test_option' ) );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_flag_on_removes_sdk_state_when_buddybot_is_the_only_product() {
		$this->seed( '1', false );
		Uninstaller::run();
		wp_cache_flush();
		$this->assertSame( array(), $this->fs_options() );
		$this->assertFalse( get_option( 'bbai_plan_toast' ) );
		$this->assertSame( 'keep', get_option( 'buddybot_test_option' ) );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_flag_on_keeps_sdk_state_shared_with_another_freemius_product() {
		$this->seed( '1', true );
		Uninstaller::run();
		wp_cache_flush();
		$this->assertContains( 'fs_accounts', $this->fs_options() );
		$this->assertContains( 'fs_active_plugins', $this->fs_options() );
		$this->assertFalse( get_option( 'bbai_plan_toast' ) );
		$this->assertSame( 'keep', get_option( 'buddybot_test_option' ) );
	}

	public function test_icon_file_is_shipped_so_the_sdk_never_writes_it() {
		$this->assertFileExists( dirname( __DIR__, 3 ) . '/app/Advisor/Licensing/freemius/assets/img/' . self::SLUG . '.png' );
	}
}
