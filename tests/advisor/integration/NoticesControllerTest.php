<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Notice routes (WP-17e, SRS 08 5.2 Notices block).
 *
 * @covers-req NTF-051
 * @covers-req NTF-050
 * @covers-req NTF-011
 */
class NoticesControllerTest extends NoticesTestCase {

	public function test_list_shape_header_and_groups() {
		$a = $this->svc->raise( 'review_ready', 'review_ready:1', array( 'count' => 2 ) );
		$b = $this->svc->raise( 'ai_key_invalid', 'aikey:openai:auth' );
		$res = $this->req( 'GET', '/notices', null, false );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '2', $res->get_headers()['X-BBAI-Unread'] );
		$this->assertSame( '2', $res->get_headers()['X-WP-Total'] );
		$items = $res->get_data();
		$this->assertSame( array( $b, $a ), array_column( $items, 'id' ) );
		foreach ( array( 'id', 'type', 'level', 'category', 'group', 'title', 'body', 'link', 'actions', 'occurrences', 'count', 'steps', 'why', 'suggestion_id', 'run_id', 'read', 'done', 'done_gmt', 'created_gmt', 'updated_gmt' ) as $k ) {
			$this->assertArrayHasKey( $k, $items[0], $k );
		}
		$this->assertSame( array( $b ), array_column( $this->req( 'GET', '/notices', null, false, array( 'group' => 'needs_you' ) )->get_data(), 'id' ) );
		$this->assertSame( array( $a ), array_column( $this->req( 'GET', '/notices', null, false, array( 'group' => 'fyi' ) )->get_data(), 'id' ) );
		$this->assertSame( 400, $this->req( 'GET', '/notices', null, false, array( 'group' => 'promo' ) )->get_status() );
		$this->assertSame( array( 'count' => 2 ), $this->req( 'GET', '/notices/unread-count', null, false )->get_data() );
		$this->assertNotContains( 'X-DPWAP-Unread', array_keys( $res->get_headers() ) );
	}

	public function test_cursor_paging() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->svc->raise( 'review_ready', 'review_ready:' . $i );
		}
		$p1 = $this->req( 'GET', '/notices', null, false, array( 'per_page' => 2 ) );
		$this->assertCount( 2, $p1->get_data() );
		$cursor = $p1->get_headers()['X-BBAI-Next-Cursor'];
		$p2     = $this->req( 'GET', '/notices', null, false, array( 'per_page' => 2, 'before' => (int) $cursor ) );
		$this->assertCount( 1, $p2->get_data() );
	}

	public function test_read_unread_read_all_and_dismiss_are_per_user() {
		$other = $this->second_admin();
		$id    = $this->svc->raise( 'review_ready', 'review_ready:5' );
		$this->assertSame( 403, $this->req( 'POST', '/notices/' . $id . '/read', null, false )->get_status(), 'nonce required' );
		$read = $this->req( 'POST', '/notices/' . $id . '/read' );
		$this->assertSame( 200, $read->get_status() );
		$this->assertTrue( $read->get_data()['read'] );
		$this->assertSame( array( 'count' => 0 ), $this->req( 'GET', '/notices/unread-count', null, false )->get_data() );
		$this->assertFalse( $this->req( 'POST', '/notices/' . $id . '/unread' )->get_data()['read'] );
		$this->assertSame( array( 'updated' => 1 ), $this->req( 'POST', '/notices/read-all' )->get_data() );
		$this->assertSame( array( 'dismissed' => true ), $this->req( 'DELETE', '/notices/' . $id )->get_data() );
		$this->assertSame( array(), $this->req( 'GET', '/notices', null, false )->get_data() );
		$this->assertSame( 404, $this->req( 'POST', '/notices/' . $id . '/read' )->get_status() );
		$this->assertSame( 404, $this->req( 'DELETE', '/notices/999999' )->get_status() );

		wp_set_current_user( $other );
		$this->assertSame( array( 'count' => 1 ), $this->req( 'GET', '/notices/unread-count', null, false )->get_data() );
		$this->assertCount( 1, $this->req( 'GET', '/notices', null, false )->get_data() );
		$this->assertSame( 400, $this->req( 'POST', '/notices/read-all', array( 'x' => 1 ) )->get_status(), 'unknown body key' );
	}

	public function test_complete_task_and_409_on_non_task() {
		$sid  = ApplyKit::plain( 'manual_task' );
		$task = $this->svc->raise( 'manual_task', 'manual_task:' . $sid, array( 'suggestion_id' => $sid ) );
		$info = $this->svc->raise( 'run_completed', 'run_completed:2' );
		$bad  = $this->req( 'POST', '/notices/' . $info . '/complete' );
		$this->assertSame( 409, $bad->get_status() );
		$this->assertSame( 'bbai_invalid_transition', $this->code( $bad ) );
		$ok = $this->req( 'POST', '/notices/' . $task . '/complete' );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertTrue( $ok->get_data()['done'] );
		$this->assertSame( 'applied', $this->repo->find( $sid )['status'] );
		$this->assertSame( 409, $this->req( 'POST', '/notices/' . $task . '/complete' )->get_status() );
	}

	public function test_anonymous_and_subscriber_refused() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/notices', null, false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/notices/unread-count', null, false )->get_status() );
	}

	public function test_category_comes_from_level_per_role() {
		$this->svc->raise( 'ai_key_invalid', 'aikey:openai:auth' );
		$this->svc->raise( 'review_ready', 'review_ready:2' );
		$items = $this->req( 'GET', '/notices', null, false )->get_data();
		foreach ( $items as $i ) {
			$this->assertSame( $i['level'], $i['category'] );
			$this->assertContains( $i['category'], array( 'error', 'warning', 'info', 'success' ) );
		}
		$this->assertContains( 'error', array_column( $items, 'category' ) );
		$this->assertSame( 'info', NoticeService::category( 'unheard-of' ) );
		$this->assertSame( 'success', NoticeService::category( 'success' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/notices', null, false )->get_status(), 'default review cap is the manage cap' );
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'edit_others_posts' : $cap;
			},
			10,
			2
		);
		$editor = $this->req( 'GET', '/notices', null, false );
		$this->assertSame( 200, $editor->get_status() );
		foreach ( $editor->get_data() as $i ) {
			$this->assertArrayHasKey( 'category', $i );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/notices', null, false )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/notices', null, false )->get_status() );
	}

	public function test_status_route_unread_count_uses_seam() {
		$this->svc->raise( 'review_ready', 'review_ready:8' );
		$this->assertSame( 1, $this->req( 'GET', '/status', null, false )->get_data()['unread_count'] );
	}

	/**
	 * D-122: step text of a post-bound manual task only for users who can edit_post the target.
	 */
	public function test_manual_task_steps_need_edit_post_on_target() {
		$pid  = self::factory()->post->create();
		$sid  = ApplyKit::plain( 'manual_task', array( 'post_id' => $pid ) );
		$site = ApplyKit::plain( 'manual_task' );
		$task = $this->svc->raise( 'manual_task', 'manual_task:' . $sid, array( 'suggestion_id' => $sid, 'steps' => array( 'Open the block editor.' ), 'why' => 'Needs a person.' ) );
		$open = $this->svc->raise( 'manual_task', 'manual_task:' . $site, array( 'suggestion_id' => $site, 'steps' => array( 'Check the menu.' ), 'why' => 'Site wide.' ) );
		$gone = $this->svc->raise( 'manual_task', 'manual_task:999999', array( 'suggestion_id' => 999999, 'steps' => array( 'Orphan.' ), 'why' => 'Gone.' ) );

		$mine = array_column( $this->req( 'GET', '/notices', null, false )->get_data(), null, 'id' )[ $task ];
		$this->assertSame( array( 'Open the block editor.' ), $mine['steps'] );
		$this->assertSame( 'Needs a person.', $mine['why'] );

		$other = $this->second_admin();
		$deny  = static function ( $caps, $cap, $uid, $args ) use ( $other, $pid ) {
			return ( 'edit_post' === $cap && $uid === $other && (int) ( $args[0] ?? 0 ) === $pid ) ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		wp_set_current_user( $other );
		$res   = $this->req( 'GET', '/notices', null, false );
		$this->assertSame( 200, $res->get_status() );
		$by_id = array_column( $res->get_data(), null, 'id' );
		$this->assertArrayHasKey( $task, $by_id, 'notice itself stays visible' );
		$read = $this->req( 'POST', '/notices/' . $task . '/read' )->get_data();
		$this->assertSame( array(), $read['steps'] ?? array() );
		$this->assertSame( array(), $by_id[ $task ]['steps'] );
		$this->assertSame( '', $by_id[ $task ]['why'] );
		$this->assertSame( array( 'Check the menu.' ), $by_id[ $open ]['steps'], 'site-level task keeps steps' );
		$this->assertSame( array(), $by_id[ $gone ]['steps'], 'missing suggestion fails closed' );
		remove_filter( 'map_meta_cap', $deny, 10 );
	}
}
