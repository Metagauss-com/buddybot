<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * NoticeService (WP-17e): AC-10-A, B, D, F and the NTF-010/011/120 rules.
 *
 * @covers-req NTF-002
 * @covers-req NTF-011
 * @covers-req NTF-020
 * @covers-req NTF-022
 * @covers-req NTF-051
 * @covers-req NTF-120
 */
class NoticeServiceTest extends NoticesTestCase {

	public function test_ac10a_five_raises_one_row_and_flip_rules() {
		$key = Types::key( 'stale_suggestions', array( '2027-w01' ) );
		$id  = $this->svc->raise( 'stale_suggestions', $key, array( 'count' => 3 ) );
		$this->assertIsInt( $id );
		$this->assertSame( 1, $this->svc->mark_read( array( $id ), $this->admin ) );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );

		$this->assertSame( $id, $this->svc->raise( 'stale_suggestions', $key ) ); // 2: power of two -> unread.
		$this->assertSame( 1, $this->svc->unread_count( $this->admin ) );
		$this->svc->mark_read( array( $id ), $this->admin );
		$this->svc->raise( 'stale_suggestions', $key ); // 3: stays read.
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->svc->raise( 'stale_suggestions', $key ); // 4: unread again.
		$this->assertSame( 1, $this->svc->unread_count( $this->admin ) );
		$this->svc->mark_read( array( $id ), $this->admin );
		$this->svc->raise( 'stale_suggestions', $key ); // 5: stays read.
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '5', (string) $rows[0]['occurrences'] );
	}

	public function test_error_merge_always_flips_unread_on_addressed_row() {
		$key = Types::key( 'ai_key_invalid', array( 'openai', 'auth' ) );
		$id  = $this->svc->raise( 'ai_key_invalid', $key, array( 'user_id' => $this->admin ) );
		$this->svc->mark_read( array( $id ), $this->admin );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->svc->raise( 'ai_key_invalid', $key, array( 'user_id' => $this->admin ) ); // 2.
		$this->svc->mark_read( array( $id ), $this->admin );
		$this->svc->raise( 'ai_key_invalid', $key, array( 'user_id' => $this->admin ) ); // 3: error -> unread.
		$this->assertSame( 1, $this->svc->unread_count( $this->admin ) );
	}

	public function test_ac10b_two_admins_have_independent_read_state() {
		$other = $this->second_admin();
		$id    = $this->svc->raise( 'review_ready', Types::key( 'review_ready', array( 7 ) ), array( 'count' => 2 ) );
		$this->assertSame( 1, $this->svc->unread_count( $this->admin ) );
		$this->assertSame( 1, $this->svc->unread_count( $other ) );
		$this->svc->mark_read( array( $id ), $this->admin );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->assertSame( 1, $this->svc->unread_count( $other ) );
		$this->assertTrue( $this->svc->dismiss( $id, $this->admin ) );
		$this->assertSame( array(), $this->svc->list( array(), $this->admin )['items'] );
		$this->assertCount( 1, $this->svc->list( array(), $other )['items'] );
		$this->assertFalse( $this->svc->list( array(), $other )['items'][0]['read'] );
		$this->assertSame( 1, $this->svc->mark_all_read( $other ) );
		$this->assertSame( 0, $this->svc->unread_count( $other ) );
		$this->assertSame( 1, $this->svc->mark_unread( array( $id ), $other ) );
		$this->assertSame( 1, $this->svc->unread_count( $other ) );
	}

	public function test_addressed_row_is_invisible_to_other_users() {
		$other = $this->second_admin();
		$id    = $this->svc->raise( 'health_issue', 'health:cron', array( 'user_id' => $other ) );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->assertSame( 0, $this->svc->mark_read( array( $id ), $this->admin ) );
		$this->assertInstanceOf( \WP_Error::class, $this->svc->dismiss( $id, $this->admin ) );
		$this->assertNull( $this->svc->get( $id, $this->admin ) );
		$this->assertSame( 1, $this->svc->unread_count( $other ) );
	}

	public function test_ac10d_resolve_dismisses_with_resolved() {
		$key = Types::key( 'connection_problem', array( 'google', 'auth' ) );
		$id  = $this->svc->raise( 'connection_problem', $key );
		$this->assertSame( 1, $this->svc->resolve( $key ) );
		$row = $this->notices->find( $id );
		$this->assertNotNull( $row['dismissed_gmt'] );
		$this->assertStringEndsWith( 'Resolved.', $row['body'] );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->assertSame( 0, $this->svc->resolve( $key ) );
		$again = $this->svc->raise( 'connection_problem', $key );
		$this->assertNotSame( $id, $again, 'a new incident after resolve is a new row' );
	}

	public function test_ac10f_complete_applies_suggestion_and_marks_notice_done() {
		$sid = ApplyKit::plain( 'manual_task' );
		$id  = $this->svc->raise(
			'manual_task',
			Types::key( 'manual_task', array( $sid ) ),
			array(
				'suggestion_id' => $sid,
				'steps'         => array( 'Open the theme settings.', 'Replace the hero image.' ),
			)
		);
		$res = $this->svc->complete( $id, $this->admin );
		$this->assertIsArray( $res );
		$this->assertTrue( $res['done'] );
		$this->assertSame( 'applied', $this->repo->find( $sid )['status'] );
		$row = $this->notices->find( $id );
		$this->assertNotNull( $row['done_gmt'] );
		$this->assertSame( $this->admin, (int) $row['done_by'] );
		$again = $this->svc->complete( $id, $this->admin );
		$this->assertSame( 'invalid_transition', $again->get_error_code() );
	}

	public function test_complete_refuses_non_task() {
		$id = $this->svc->raise( 'run_completed', 'run_completed:3' );
		$this->assertSame( 'invalid_transition', $this->svc->complete( $id, $this->admin )->get_error_code() );
		$this->assertSame( 'not_found', $this->svc->complete( 999999, $this->admin )->get_error_code() );
	}

	public function test_unknown_type_offsite_link_and_trimming() {
		$this->assertSame( 'invalid_param', $this->svc->raise( 'promo_banner', 'x:1' )->get_error_code() );
		$bad = $this->svc->raise( 'health_issue', 'health:x', array( 'link' => 'https://evil.example.com/wp-admin/' ) );
		$this->assertSame( 'link', $bad->get_error_data()['field'] );
		$ok = $this->svc->raise( 'health_issue', 'health:y', array( 'link' => admin_url( 'admin.php?page=bbai' ) ) );
		$this->assertIsInt( $ok );
		$long = $this->svc->raise(
			'health_issue',
			'health:z',
			array(
				'title'   => '<b>' . str_repeat( 'T', 300 ) . '</b>',
				'body'    => '<script>x</script><p>' . str_repeat( 'b', 900 ) . '</p>',
				'actions' => array( 'open_health', 'delete_site', 'raise_cap' ),
			)
		);
		$row = $this->notices->find( $long );
		$this->assertSame( 120, strlen( $row['title'] ) );
		$this->assertSame( 500, strlen( $row['body'] ) );
		$this->assertStringNotContainsString( '<', $row['body'] );
		$this->assertSame( array( 'open_health' ), $row['actions'] );
	}

	public function test_one_new_error_notice_per_type_per_hour() {
		$a = $this->svc->raise( 'run_failed', 'run_failed:timeout:2027-01-15' );
		$b = $this->svc->raise( 'run_failed', 'run_failed:quota:2027-01-15' );
		$this->assertSame( $a, $b );
		$this->assertSame( 2, (int) $this->notices->find( $a )['occurrences'] );
		$this->clock->advance( 3700 );
		$c = $this->svc->raise( 'run_failed', 'run_failed:quota:2027-01-15' );
		$this->assertNotSame( $a, $c );
	}

	public function test_state_arrays_capped_at_500() {
		update_user_meta(
			$this->admin,
			Options::USER_META_NOTICE_STATE,
			array(
				'read'      => range( 100001, 100600 ),
				'dismissed' => array(),
			)
		);
		$id = $this->svc->raise( 'update_notes', 'whatsnew:2-0-0' );
		$this->svc->mark_read( array( $id ), $this->admin );
		$state = $this->svc->state( $this->admin );
		$this->assertCount( NoticeService::STATE_CAP, $state['read'] );
		$this->assertSame( $id, end( $state['read'] ), 'newest kept' );
		$this->assertNotContains( 100001, $state['read'], 'oldest dropped' );
	}

	public function test_created_and_critical_actions() {
		$created  = array();
		$critical = array();
		add_action(
			'bbai_notice_created',
			static function ( $n ) use ( &$created ) {
				$created[] = $n['type'];
			}
		);
		add_action(
			'bbai_notice_critical',
			static function ( $n, $is_new ) use ( &$critical ) {
				$critical[] = array( $n['type'], $is_new );
			},
			10,
			2
		);
		$this->svc->raise( 'review_ready', 'review_ready:1' );
		$this->svc->raise( 'budget_paused', 'budget_paused:2027-01' );
		$this->svc->raise( 'budget_paused', 'budget_paused:2027-01' );
		$this->assertSame( array( 'review_ready', 'budget_paused' ), $created );
		$this->assertSame( array( array( 'budget_paused', true ), array( 'budget_paused', false ) ), $critical );
		remove_all_actions( 'bbai_notice_created' );
		remove_all_actions( 'bbai_notice_critical' );
	}

	public function test_unread_count_cached_and_invalidated_by_raise() {
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
		$this->assertIsArray( get_transient( 'bbai_unread_' . $this->admin ) );
		$this->svc->raise( 'review_ready', 'review_ready:9' );
		$this->assertSame( 1, $this->svc->unread_count( $this->admin ) );
	}
}
