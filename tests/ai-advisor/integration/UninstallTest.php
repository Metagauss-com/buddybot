<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Storage\Repository;
use BuddyBot\Advisor\Uninstaller;
use BuddyBot\Advisor\Tests\NetworkGuard;

class UninstallTest extends RealTablesTestCase {

	private $post_id;
	private $user_id;

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_enabled' );
		if ( $this->post_id ) {
			wp_delete_post( $this->post_id, true );
		}
		if ( $this->user_id ) {
			wp_delete_user( $this->user_id );
		}
		delete_option( 'dpwap_free_download_count' );
		$this->rm_folder();
		parent::tear_down();
	}

	private function folder() {
		return trailingslashit( wp_upload_dir()['basedir'] ) . 'dpwap-ai/';
	}

	private function rm_folder() {
		$dir = $this->folder();
		if ( is_dir( $dir ) ) {
			array_map( 'unlink', glob( $dir . '*' ) );
			rmdir( $dir );
		}
	}

	private function option_names() {
		$out = array();
		foreach ( ( new \ReflectionClass( Options::class ) )->getConstants() as $name => $value ) {
			if ( is_string( $value ) && 0 === strpos( $value, 'dpwap_ai_' ) && ! preg_match( '/_PREFIX$|^USER_META|^TRANSIENT|^SITE_/', $name ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	private function seed( $flag ) {
		$this->assertTrue( Migrator::ensure() );
		( new Repository\PageMapRepository() )->upsert( array( 'url_hash' => sha1( 'a' ), 'url' => 'a' ) );
		( new Repository\SnapshotRepository() )->upsert_many( array( array( 'source' => 'gsc', 'period_start' => '2026-01-05', 'period_end' => '2026-01-11' ) ) );
		( new Repository\DigestRepository() )->mark_dirty( 1, 'new' );
		( new Repository\SuggestionRepository() )->insert( array( 'type' => 'manual_task', 'plan_item_key' => 'x' ) );
		( new Repository\DiscardRepository() )->insert( array( 'scope' => 'permanent', 'fp_exact' => 'x' ) );
		( new Repository\RunRepository() )->create( array( 'trigger_type' => 'manual' ) );
		( new Repository\JobRepository() )->enqueue_many( 1, 'plan', array( array( 'item_key' => 'x' ) ) );
		( new Repository\LedgerRepository() )->reserve( array( 'provider' => 'p', 'model' => 'm' ) );
		( new Repository\NoticeRepository() )->insert_or_merge( array( 'dedupe_key' => 'x' ) );
		( new Repository\LogRepository() )->insert( array( 'message' => 'x' ) );
		foreach ( $this->option_names() as $name ) {
			if ( Options::DB_VERSION !== $name ) {
				update_option( $name, 'dpwap1:fake:' . $name, false );
			}
		}
		update_option( Options::VOICE_PREFIX . 'default', array( 'tone' => 'x' ), false );
		update_option( Options::LOCK_PREFIX . 'tick', 'x', false );
		update_option( Options::DELETE_DATA, $flag, false );
		update_option( 'dpwap_free_download_count', 7 );
		$this->user_id = self::factory()->user->create();
		update_user_meta( $this->user_id, Options::USER_META_UI_STATE, array( 'tour' => 1 ) );
		$this->post_id = self::factory()->post->create( array( 'post_content' => 'Original body' ) );
		wp_update_post( array( 'ID' => $this->post_id, 'post_content' => 'Edited body' ) );
		update_post_meta( $this->post_id, Options::POST_META_ASSISTED, array( 'model' => 'm' ) );
		set_transient( Options::TRANSIENT_SA_TOKEN, 'tok', 600 );
		set_transient( Options::TRANSIENT_LOG_FAILURES, 2, DAY_IN_SECONDS );
		set_transient( Options::TRANSIENT_HEALTH, array( 'x' => 1 ), 300 );
		set_transient( Options::CIRCUIT_PREFIX . 'anthropic', array( 'failures' => 2 ), 600 ); // WP-06.
		wp_schedule_event( time() + 60, 'daily', 'dpwap_ai_daily' );
		wp_schedule_single_event( time() + 60, 'dpwap_ai_custom_hook', array( 5 ) );
		wp_mkdir_p( $this->folder() );
		file_put_contents( $this->folder() . 'log.txt', 'x' );
		global $wpdb;
		$wpdb->query( 'COMMIT' );
	}

	private function assert_always_purged() {
		foreach ( Options::ALWAYS_PURGED_OPTIONS as $name ) {
			$this->assertFalse( get_option( $name ), $name );
		}
		$this->assertFalse( get_option( Options::LOCK_PREFIX . 'tick' ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_SA_TOKEN ) );
		$this->assertSame( '', get_user_meta( $this->user_id, Options::USER_META_UI_STATE, true ) );
		$this->assertSame( array(), $this->module_cron_hooks() );
		$this->assertDirectoryDoesNotExist( $this->folder() );
		$this->assertSame( 'Edited body', get_post( $this->post_id )->post_content );
		$this->assertCount( 1, wp_get_post_revisions( $this->post_id ) );
		$this->assertSame( '7', (string) get_option( 'dpwap_free_download_count' ) );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	/**
	 * @covers-req TST-046
	 * @covers-req ARC-172
	 */
	public function test_flag_off_keeps_tables_and_settings_purges_secrets() {
		$this->seed( '0' );
		NetworkGuard::reset();
		Uninstaller::run();
		wp_cache_flush();
		$this->assert_always_purged();
		$this->assertSame( array(), Schema::missing_tables() );
		$this->assertSame( 1, ( new Repository\RunRepository() )->count_rows() );
		$this->assertSame( (string) Schema::VERSION, get_option( Options::DB_VERSION ) );
		$this->assertNotFalse( get_option( Options::SETTINGS ) );
		$this->assertNotFalse( get_option( Options::VOICE_PREFIX . 'default' ) );
		$this->assertNotEmpty( get_post_meta( $this->post_id, Options::POST_META_ASSISTED, true ) );
		// WP-05 names with flag 0 (real behaviour, reported in build-state): options kept, transients purged.
		foreach ( array( Options::LOG_LEVEL, Options::DEBUG_UNTIL, Options::LOG_RETENTION, Options::LOG_DIR_KEY ) as $name ) {
			$this->assertNotFalse( get_option( $name ), $name );
		}
		$this->assertFalse( get_transient( Options::TRANSIENT_LOG_FAILURES ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_HEALTH ) );
		// WP-06 names with flag 0: the circuit transient is purged; the warn-dedupe option is a setting-like option and kept.
		$this->assertFalse( get_transient( Options::CIRCUIT_PREFIX . 'anthropic' ) );
		$this->assertNotFalse( get_option( Options::BUDGET_WARNED ) );
	}

	/**
	 * @covers-req TST-046
	 * @covers-req DAT-141
	 * @covers-req DAT-144
	 */
	public function test_flag_on_removes_everything_and_is_idempotent() {
		global $wpdb;
		$this->seed( '1' );
		NetworkGuard::reset();
		Uninstaller::run();
		wp_cache_flush();
		$this->assert_always_purged();
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array(), $this->module_options() );
		foreach ( array( Options::LOG_LEVEL, Options::DEBUG_UNTIL, Options::LOG_RETENTION, Options::LOG_DIR_KEY ) as $name ) {
			$this->assertFalse( get_option( $name ), $name );
		}
		$this->assertFalse( get_transient( Options::TRANSIENT_LOG_FAILURES ) );
		$this->assertFalse( get_transient( Options::TRANSIENT_HEALTH ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'dpwap\\_ai\\_%'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_dpwap\\_ai\\_%'" ) );
		$this->assertFalse( get_transient( Options::CIRCUIT_PREFIX . 'anthropic' ) );
		$this->assertFalse( get_option( Options::BUDGET_WARNED ) );
		$this->assertSame( 10, Uninstaller::last_report()['tables'] );

		// (c) Second run: nothing to do, no error.
		Uninstaller::run();
		$this->assertSame( 0, Uninstaller::last_report()['sites'] );
		$this->assertArrayNotHasKey( 'error', Uninstaller::last_report() );
	}

	/**
	 * @covers-req ARC-143
	 */
	public function test_kill_switch_does_not_stop_purge() {
		$this->seed( '1' );
		add_filter( 'dpwap_ai_enabled', '__return_false' );
		update_option( Options::MODULE_ENABLED, '0', true );
		Uninstaller::run();
		wp_cache_flush();
		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array(), $this->module_options() );
	}

	public function test_nothing_to_do_on_clean_site() {
		$before = Uninstaller::run_count();
		Uninstaller::run();
		$this->assertSame( $before + 1, Uninstaller::run_count() );
		$this->assertSame( 0, Uninstaller::last_report()['sites'] );
	}
}
