<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Uninstaller;

/**
 * Uninstall removes runner state, lock and circuit options, the old circuit transient and all four
 * cron hooks; old buddybot data stays.
 *
 * @covers-req ARC-172
 * @covers-req JOB-130
 */
class UninstallRunnerTest extends RealTablesTestCase {

	public function test_runner_data_purged_old_data_untouched() {
		update_option( Options::RUNNER_STATE, array( 'ticks' => 3 ), false );
		update_option( Options::LOCK_PREFIX . 'runner', '{"owner":"x","expires":1}', false );
		update_option( Options::CIRCUIT_PREFIX . 'anthropic', array( 'state' => 'open' ), false );
		set_transient( Options::CIRCUIT_PREFIX . 'openai', array( 'failures' => 2 ), 600 );
		update_option( 'buddybot_settings', array( 'keep' => 1 ) );
		foreach ( Options::CRON_HOOKS as $hook ) {
			wp_schedule_single_event( time() + 600, $hook );
		}
		update_option( Options::DELETE_DATA, '1' );
		Uninstaller::run();
		wp_cache_flush();
		$this->assertFalse( get_option( Options::RUNNER_STATE ) );
		$this->assertFalse( get_option( Options::LOCK_PREFIX . 'runner' ) );
		$this->assertFalse( get_option( Options::CIRCUIT_PREFIX . 'anthropic' ) );
		$this->assertFalse( get_transient( Options::CIRCUIT_PREFIX . 'openai' ) );
		foreach ( Options::CRON_HOOKS as $hook ) {
			$this->assertSame( array(), CronQueue::events( $hook ), $hook );
		}
		$this->assertSame( array( 'keep' => 1 ), get_option( 'buddybot_settings' ) );
		delete_option( 'buddybot_settings' );
	}
}
