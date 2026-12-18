<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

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
		foreach ( array( 'id', 'type', 'level', 'group', 'title', 'body', 'link', 'actions', 'occurrences', 'count', 'steps', 'why', 'suggestion_id', 'run_id', 'read', 'done', 'done_gmt', 'created_gmt', 'updated_gmt' ) as $k ) {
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

	public function test_status_route_unread_count_uses_seam() {
		$this->svc->raise( 'review_ready', 'review_ready:8' );
		$this->assertSame( 1, $this->req( 'GET', '/status', null, false )->get_data()['unread_count'] );
	}
}
