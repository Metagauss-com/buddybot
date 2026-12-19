<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Google\Search_Logger;
use BuddyBot\Advisor\Jobs\Cron;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Notifications\Email\Scheduler;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Triggers\PostHooks;
use BuddyBot\Advisor\Suggestions\Stale_Watcher;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * WP-21d (audit F-04): the `bbai_enabled` filter is re-checked at run time by every entry point that is
 * hooked at load, so a filter added after load (a theme, a plugin sorted after BuddyBot) stops them.
 * Each test runs the control first (enabled: the thing happens) and then the same call with the filter.
 *
 * @covers-req ARC-140
 */
class KillSwitchRuntimeTest extends EmailTestCase {

	public function tear_down() {
		remove_all_filters( 'bbai_enabled' );
		remove_all_filters( 'bbai_daily_tasks' );
		PostHooks::unregister();
		PostHooks::set_services( null, null );
		Stale_Watcher::set_repository( null );
		Search_Logger::reset_for_tests();
		delete_option( Options::LOG_SEARCHES );
		_set_cron_array( array() );
		parent::tear_down();
	}

	private function off() {
		add_filter( 'bbai_enabled', '__return_false' );
	}

	private function on() {
		remove_all_filters( 'bbai_enabled' );
	}

	public function test_post_hooks_write_nothing_once_the_filter_is_added() {
		_set_cron_array( array() );
		$repo = new DigestRepository();
		PostHooks::set_services( $repo, new CronQueue() );
		PostHooks::register();
		global $wpdb;
		$count = function () use ( $repo, $wpdb ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$repo->table()}" ); // phpcs:ignore WordPress.DB
		};
		$first = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( 1, $count(), 'control: a publish queues a row' );

		$this->off();
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_update_post( array( 'ID' => $id, 'post_content' => 'changed' ) );
		wp_update_post( array( 'ID' => $id, 'post_name' => 'renamed-by-test' ) );
		$this->assertSame( 1, $count(), 'filter on: no new row from a publish or an update' );
		$this->assertCount( 1, CronQueue::events( CronQueue::DIRTY ), 'no event added' );
		wp_delete_post( $first, true );
		$this->assertSame( 1, $count(), 'filter on: the delete hook leaves the row alone' );

		$this->on();
		wp_update_post( array( 'ID' => $id, 'post_content' => 'changed again' ) );
		$this->assertSame( 2, $count(), 'control: updates queue again' );
	}

	public function test_stale_watcher_flags_nothing_once_the_filter_is_added() {
		$pid  = ApplyKit::post( 'classic' );
		$repo = new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository();
		Stale_Watcher::set_repository( $repo );
		$id = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '0' ), '<p>x</p>' ) ) );
		$this->off();
		$before = get_post( $pid );
		$after  = clone $before;
		$after->post_content .= ' more';
		Stale_Watcher::on_updated( $pid, $after, $before );
		$this->assertSame( 0, $repo->find( $id )['needs_recheck'], 'filter on: not flagged' );
		$this->on();
		Stale_Watcher::on_updated( $pid, $after, $before );
		$this->assertSame( 1, $repo->find( $id )['needs_recheck'], 'control: flagged' );
	}

	public function test_daily_cron_callback_runs_no_task_once_the_filter_is_added() {
		$ran = 0;
		add_filter(
			'bbai_daily_tasks',
			static function ( $tasks ) use ( &$ran ) {
				$tasks['kill_switch_probe'] = static function () use ( &$ran ) {
					++$ran;
					return 'ok';
				};
				return $tasks;
			}
		);
		$this->off();
		Cron::on_daily();
		Cron::on_tick( 0, 1 );
		Cron::on_dirty();
		Cron::admin_upkeep();
		$this->assertSame( 0, $ran, 'filter on: nothing runs' );
		$this->assertSame( array(), CronQueue::events( CronQueue::DAILY ), 'and nothing is scheduled' );
		$this->on();
		Cron::on_daily();
		$this->assertSame( 1, $ran, 'control: the daily task runs' );
	}

	public function test_emails_are_not_sent_or_queued_once_the_filter_is_added() {
		// Critical email through the real listener (registered at load).
		$this->assertNotFalse( has_action( 'bbai_notice_critical', array( Scheduler::class, 'on_critical' ) ) );
		$this->off();
		$this->svc->raise( 'connection_problem', 'conn:google:auth' );
		$this->assertSame( array(), $this->mails, 'critical email: nothing sent' );
		$this->assertFalse( \BuddyBot\Advisor\Notifications\Mailer::enabled() );
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ), 'any BuddyBot mail is refused' );
		// Digest tick callback and its scheduling.
		$this->recipients->save_prefs( $this->admin, array( 'digest' => 'daily' ) );
		$this->suggestion( 'Item', 1, self::T0 - HOUR_IN_SECONDS );
		Scheduler::on_tick();
		$this->assertFalse( Scheduler::ensure() );
		$this->assertSame( array(), $this->mails, 'digest: nothing sent' );
		$this->assertFalse( wp_next_scheduled( Options::CRON_DIGEST ), 'digest event not scheduled' );
		$this->on();
		$this->assertTrue( Scheduler::ensure(), 'control: scheduling works again' );
		$this->assertTrue( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ) );
	}

	public function test_search_and_404_logger_writes_nothing_once_the_filter_is_added() {
		Search_Logger::save_settings( true, true );
		wp_cache_delete( 'alloptions', 'options' );
		global $wpdb;
		$repo  = new SnapshotRepository();
		$table = Schema::table( 'snapshots' );
		$rows  = function () use ( $wpdb, $table ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'wp'" ); // phpcs:ignore WordPress.DB
		};
		$this->off();
		$this->assertFalse( Search_Logger::record( '404', '/probe-a/', $repo ) );
		$this->go_to( home_url( '/?s=zebra' ) );
		Search_Logger::on_template_redirect();
		$this->assertSame( 0, $rows(), 'filter on: no write' );
		$this->on();
		Search_Logger::reset_for_tests();
		$this->assertTrue( Search_Logger::record( '404', '/probe-a/', $repo ), 'control: writes' );
		$this->assertSame( 1, $rows() );
	}

	/**
	 * BBAI_DISABLE still stops every entry point, whatever the filter says.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_stops_every_entry_point() {
		$ran = 0;
		add_filter(
			'bbai_daily_tasks',
			static function ( $tasks ) use ( &$ran ) {
				$tasks['kill_switch_probe'] = static function () use ( &$ran ) {
					++$ran;
					return 'ok';
				};
				return $tasks;
			}
		);
		define( 'BBAI_DISABLE', true );
		Cron::on_daily();
		$this->assertSame( 0, $ran );
		$this->assertFalse( Search_Logger::record( '404', '/probe-const/' ) );
		$this->assertFalse( \BuddyBot\Advisor\Notifications\Mailer::enabled() );
		$this->assertFalse( Scheduler::ensure() );
		$this->svc->raise( 'connection_problem', 'conn:google:auth' );
		$this->assertSame( array(), $this->mails );
		$repo = new DigestRepository();
		PostHooks::set_services( $repo, new CronQueue() );
		PostHooks::register();
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( array(), $repo->list_dirty( 10 ), 'no row' );
	}
}
