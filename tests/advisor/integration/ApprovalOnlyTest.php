<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Suggestions\Upkeep_Tasks;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Owner brief: nothing is written to a post without an explicit admin approval.
 *
 * @covers-req SUG-050
 * @covers-req SUG-051
 * @covers-req NFR-007
 */
class ApprovalOnlyTest extends ApplyTestCase {

	private function counts( $pid ) {
		global $wpdb;
		return array(
			get_post( $pid )->post_content,
			count( wp_get_post_revisions( $pid ) ),
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
		);
	}

	public function test_refused_without_user_cap_edit_post_or_in_cron() {
		list( $pid, $id ) = $this->simple();
		$before           = $this->counts( $pid );

		wp_set_current_user( 0 );
		$this->assertSame( 'AI-APL-001', $this->apply->apply( $id, array( 'op1' ), array(), $this->admin )->get_error_data()['catalogue'] );
		$this->assertSame( 'AI-APL-001', $this->apply->apply( $id, array( 'op1' ), array(), 0 )->get_error_data()['catalogue'] );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertSame( 'AI-APL-001', $this->apply->apply( $id, array( 'op1' ), array(), $author )->get_error_data()['catalogue'] );

		$cap = static function ( $v, $ctx ) {
			return 'review' === $ctx ? 'edit_posts' : $v;
		};
		add_filter( 'bbai_capability', $cap, 10, 2 );
		$oid   = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>X.</p>' ) ) );
		$this->assertTrue( current_user_can( 'bbai_review' ) );
		$this->assertFalse( current_user_can( 'edit_post', $pid ) );
		$this->assertSame( 'AI-APL-001', $this->apply->apply( $oid, array( 'op1' ), array(), $author )->get_error_data()['catalogue'] );
		remove_filter( 'bbai_capability', $cap, 10 );

		wp_set_current_user( $this->admin );
		add_filter( 'wp_doing_cron', '__return_true' );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$und = $this->undo_service()->undo( $id, $this->admin );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 'AI-APL-001', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'AI-APL-001', $und->get_error_data()['catalogue'] );
		$this->assertSame( $before, $this->counts( $pid ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_runner_tick_and_daily_tasks_write_nothing() {
		list( $pid, $id ) = $this->simple();
		$before           = $this->counts( $pid );
		$tasks            = new Upkeep_Tasks( $this->repo, $this->machine, $this->log );
		$tasks->expire();
		$tasks->unstick();
		$tasks->reasoning();
		$c = Bootstrap::container();
		try {
			$c->get( 'daily' )->run();
		} catch ( \Throwable $e ) {
			unset( $e ); // No network in tests; the point is that nothing reaches a post.
		}
		try {
			$c->get( 'runner' )->tick( 'cron', 2.0 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$this->assertSame( $before, $this->counts( $pid ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_new_post_without_creator_not_available() {
		global $wpdb;
		$id    = ApplyKit::plain( 'new_post' );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$res   = $this->apply->apply( $id, array(), array(), $this->admin );
		$this->assertSame( 'bbai_not_available', $res->get_error_code() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$this->assertSame( $count, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
		$this->assertSame( array( 'draft' ), ApplyService::ALLOWED_NEW_STATUSES );
		$this->assertTrue( Bootstrap::container()->has( 'apply.newpost' ) );
	}

	public function test_runner_and_daily_create_no_post_and_cron_newpost_refused() {
		global $wpdb;
		$id    = ApplyKit::plain( 'new_post' );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$c     = Bootstrap::container();
		try {
			$c->get( 'daily' )->run();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		try {
			$c->get( 'runner' )->tick( 'cron', 2.0 );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$this->assertSame( $count, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
		add_filter( 'wp_doing_cron', '__return_true' );
		$res = $c->get( 'apply.newpost' )->create( $this->repo->find( $id ), array(), $this->admin );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 'AI-APL-001', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$this->assertSame( $count, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
	}

	public function test_invalid_reasoning_never_applied() {
		list( $pid, $id ) = $this->simple();
		$this->repo->set_fields( $id, array( 'reasoning' => '{"why_this_post":""}' ) );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-SUG-001', $res->get_error_data()['catalogue'] );
		$this->assertStringContainsString( 'Check the seals', get_post( $pid )->post_content );
	}
}
