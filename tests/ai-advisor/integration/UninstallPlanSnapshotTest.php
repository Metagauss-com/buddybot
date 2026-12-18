<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Uninstaller;

/**
 * D-088(4) / A-11-11: the plan snapshot is a cache and goes on every uninstall; old BuddyBot data stays.
 *
 * @covers-req LIC-043
 * @covers-req DAT-140
 */
class UninstallPlanSnapshotTest extends RealTablesTestCase {

	public function test_flag_off_and_on_remove_snapshot_keep_old_data() {
		foreach ( array( false, true ) as $flag ) {
			update_option( 'dpwap_ai_plan_snapshot', array( 'plan' => 'pro', 'source' => 'freemius' ), false );
			update_option( 'dpwap_ai_settings', array( 'x' => 1 ) );
			update_option( 'buddybot_settings', array( 'old' => 1 ) );
			Uninstaller::purge_site( $flag );
			$this->assertFalse( get_option( 'dpwap_ai_plan_snapshot' ), 'flag ' . (int) $flag );
			$this->assertSame( array( 'old' => 1 ), get_option( 'buddybot_settings' ) );
			$this->assertSame( $flag ? false : array( 'x' => 1 ), get_option( 'dpwap_ai_settings' ) );
		}
		delete_option( 'buddybot_settings' );
	}
}
