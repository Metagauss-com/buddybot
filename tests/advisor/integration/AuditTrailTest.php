<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * State machine on real rows: CAS, audit lines (ids and codes only), decided_* columns, reasoning gate.
 *
 * @covers-req SUG-175
 * @covers-req TST-159
 * @covers-req SUG-082
 * @covers-req SUG-005
 */
class AuditTrailTest extends SuggestionsTestCase {

	private function edit_row() {
		$pid = ApplyKit::post( 'block' );
		return ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets weekly.</p>' ) ) );
	}

	public function test_every_transition_writes_one_audit_line_and_fires_action() {
		$id    = $this->edit_row();
		$fired = array();
		add_action(
			'bbai_suggestion_status_changed',
			function ( $sid, $new, $old ) use ( &$fired ) {
				$fired[] = array( $sid, $new, $old );
			},
			10,
			3
		);
		$row = $this->machine->transition( $id, 'accept', array( 'user_id' => 7 ) );
		$this->assertSame( 'accepted', $row['status'] );
		$this->assertSame( 7, $row['decided_by'] );
		$this->assertSame( '2027-01-15 08:00:00', $row['decided_gmt'] );
		$this->assertSame( 'applied', $this->machine->transition( $id, 'apply_done', array( 'user_id' => 7 ) )['status'] );
		$this->assertSame( 'applied', $this->machine->transition( $id, 'undo', array( 'user_id' => 7 ) )['status'] );
		$this->assertSame( array( array( $id, 'accepted', 'proposed' ), array( $id, 'applied', 'accepted' ), array( $id, 'applied', 'applied' ) ), $fired );
		$a = $this->audits();
		$this->assertCount( 3, $a );
		$this->assertSame( array( 'AI-SUG-102', 'AI-SUG-103', 'AI-SUG-112' ), array_column( $a, 'code' ) );
		foreach ( $a as $ctx ) {
			$this->assertSame( array( 'channel', 'code', 'suggestion_id', 'action', 'from', 'to', 'user_id' ), array_keys( $ctx ) );
		}
		$this->assertStringNotContainsString( 'Clean widgets', wp_json_encode( $this->log->lines ) );
	}

	public function test_illegal_and_lost_race_give_invalid_transition_with_warning() {
		$id  = $this->edit_row();
		$res = $this->machine->transition( $id, 'apply_done', array() );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_invalid_transition', $res->get_error_code() );
		$this->assertSame( 'proposed', $res->get_error_data()['status'] );
		$this->assertSame( 'AI-APL-002', $res->get_error_data()['catalogue'] );
		$this->assertCount( 1, $this->warnings() );
		$this->assertWPError( $this->machine->transition( $id, 'accept', array( 'to' => 'applied' ) ) );
		$this->assertWPError( $this->machine->transition( 999999, 'accept', array() ) );
		$this->assertWPError( $this->machine->transition( $id, 'task_done', array() ) );
		$task = ApplyKit::plain( 'manual_task' );
		$this->assertSame( 'applied', $this->machine->transition( $task, 'task_done', array( 'user_id' => 1 ) )['status'] );
	}

	public function test_gate_failing_row_never_reaches_accepted() {
		$pid = ApplyKit::post( 'block' );
		$id  = ApplyKit::insert( $pid, array( ApplyKit::op( 'delete_block', ApplyKit::leaf( $pid, '2' ) ) ), array( 'over' => array( 'reasoning' => wp_json_encode( array( 'why_this_post' => '', 'what_changes' => 'x' ) ) ) ) );
		$res = $this->machine->transition( $id, 'accept', array( 'user_id' => 1 ) );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_reasoning_invalid', $res->get_error_code() );
		$this->assertSame( 'AI-SUG-001', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_set_fields_refuses_status_and_children_list() {
		$id = $this->edit_row();
		$this->assertFalse( $this->repo->set_fields( $id, array( 'status' => 'applied' ) ) );
		$this->assertTrue( $this->repo->set_fields( $id, array( 'last_error' => 'x' ) ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$child = ApplyKit::plain( 'new_post', array( 'parent_id' => $id, 'version' => 2 ) );
		$this->assertSame( array( $child ), array_column( $this->repo->children( $id ), 'id' ) );
	}

	/**
	 * WP-15b: apply and undo add audit rows with ids only; no post text, inputs or prompt text in any log line.
	 */
	public function test_apply_and_undo_audit_rows_carry_ids_only() {
		if ( false === has_filter( 'map_meta_cap', array( \BuddyBot\Advisor\Support\Capabilities::class, 'map' ) ) ) {
			\BuddyBot\Advisor\Support\Capabilities::register();
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$lock  = new \BuddyBot\Advisor\Jobs\Lock( new \BuddyBot\Advisor\Storage\Repository\LockRepository() );
		$apply = new \BuddyBot\Advisor\Apply\ApplyService( $this->repo, $this->machine, new \BuddyBot\Advisor\Ops\OpExecutor(), $lock, $this->log );
		$undo  = new \BuddyBot\Advisor\Apply\UndoService( $this->repo, $this->machine, $lock, $this->log );
		$id    = $this->edit_row();
		$this->assertIsArray( $apply->apply( $id, array( 'op1' ), array(), $admin ) );
		$this->assertIsArray( $undo->undo( $id, $admin ) );
		$codes = array_map(
			static function ( $l ) {
				return $l[2]['code'] ?? '';
			},
			$this->log->lines
		);
		$this->assertContains( 'AI-SUG-119', $codes );
		$this->assertContains( 'AI-SUG-120', $codes );
		$this->assertContains( 'AI-SUG-102', $codes );
		$this->assertContains( 'AI-SUG-103', $codes );
		$this->assertContains( 'AI-SUG-112', $codes );
		$dump = (string) wp_json_encode( $this->log->lines );
		foreach ( array( 'Clean widgets weekly', 'soft cloth', 'Check the seals', 'widget care' ) as $text ) {
			$this->assertStringNotContainsString( $text, $dump );
		}
		wp_set_current_user( 0 );
	}
}
