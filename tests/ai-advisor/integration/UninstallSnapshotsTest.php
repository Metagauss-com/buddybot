<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Uninstaller;

/**
 * WP-10 names on uninstall: flag 0 keeps snapshots and settings but removes the fetch state, the
 * prune cursor, the fetch lock and the snapshot warning; flag 1 drops tables and every WP-10 name.
 * Old `buddybot*` data is never touched.
 *
 * @covers-req TST-046
 * @covers-req DAT-141
 */
class UninstallSnapshotsTest extends RealTablesTestCase {

	private function seed( $flag ) {
		$this->assertTrue( Migrator::ensure() );
		update_option( Uninstaller::DELETE_DATA, $flag );
		( new SnapshotRepository() )->upsert_many(
			array(
				array(
					'source'       => 'gsc',
					'period_type'  => 'week',
					'period_start' => '2026-12-07',
					'period_end'   => '2026-12-13',
					'page_id'      => 1,
					'post_id'      => 1,
					'row_kind'     => 'page',
					'impressions'  => 10,
				),
			)
		);
		update_option( Options::FETCH_STATE, array( 'weeks' => array( 'gsc_page:2026-12-07' => 'done' ) ), false );
		update_option( Options::PRUNE_CURSOR, array( 'phase' => 'cap' ), false );
		update_option( Options::SETTINGS, array( 'dpwap_ai_snapshot_top_n' => 30 ) );
		$this->assertNotNull( ( new Lock( new LockRepository() ) )->try_acquire( 'fetch', 60 ) );
		set_transient( Options::TRANSIENT_SNAPSHOT_WARNED, 1, DAY_IN_SECONDS );
		update_option( 'buddybot_wp10_keep', 'x' );
	}

	public function tear_down() {
		delete_option( 'buddybot_wp10_keep' );
		parent::tear_down();
	}

	public function test_flag_off_keeps_snapshots_and_clears_job_state() {
		$this->seed( '0' );
		Uninstaller::purge_site();
		wp_cache_flush();
		$this->assertSame( 1, ( new SnapshotRepository() )->count_rows() );
		$this->assertNotFalse( get_option( Options::SETTINGS ) );
		$this->assertFalse( get_option( Options::FETCH_STATE ) );
		$this->assertFalse( get_option( Options::PRUNE_CURSOR ) );
		$this->assertFalse( get_option( Lock::option( 'fetch' ) ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SNAPSHOT_WARNED ) );
		$this->assertSame( 'x', get_option( 'buddybot_wp10_keep' ) );
	}

	public function test_flag_on_drops_tables_and_every_name() {
		$this->seed( '1' );
		Uninstaller::purge_site();
		wp_cache_flush();
		$this->assertContains( 'snapshots', Schema::missing_tables() );
		foreach ( array( Options::SETTINGS, Options::FETCH_STATE, Options::PRUNE_CURSOR, Lock::option( 'fetch' ) ) as $name ) {
			$this->assertFalse( get_option( $name ), $name );
		}
		$this->assertSame( 'x', get_option( 'buddybot_wp10_keep' ) );
	}
}
