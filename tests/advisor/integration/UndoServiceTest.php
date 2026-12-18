<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

/**
 * Undo (SUG-054, SUG-081).
 *
 * @covers-req SUG-054
 * @covers-req SUG-081
 */
class UndoServiceTest extends ApplyTestCase {

	public function test_restore_from_revision_byte_for_byte_and_second_undo_refused() {
		list( $pid, $id ) = $this->simple( array( 'post_excerpt' => 'Old excerpt.' ) );
		$before           = get_post( $pid );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
		$this->assertTrue( $this->undo_service()->can_undo( $id )['ok'] );
		$fired = array();
		add_action(
			'bbai_suggestion_undone',
			static function ( $sid, $post_id ) use ( &$fired ) {
				$fired[] = array( $sid, $post_id );
			},
			10,
			2
		);
		$res = $this->undo_service()->undo( $id, $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'revision', $res['restored_from'] );
		$after = get_post( $pid );
		$this->assertSame( $before->post_content, $after->post_content );
		$this->assertSame( $before->post_excerpt, $after->post_excerpt );
		$this->assertSame( $before->post_status, $after->post_status );
		$row = $this->repo->find( $id );
		$this->assertSame( 'applied', $row['status'] );
		$this->assertNotEmpty( $row['undone_gmt'] );
		$this->assertSame( array( array( $id, $pid ) ), $fired );
		$again = $this->undo_service()->undo( $id, $this->admin );
		$this->assertWPError( $again );
		$this->assertSame( 'AI-APL-002', $again->get_error_data()['catalogue'] );
	}

	public function test_post_edited_after_apply_refused_with_compare_url() {
		list( $pid, $id ) = $this->simple();
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$edited = get_post( $pid )->post_content . "\n\n<!-- wp:paragraph -->\n<p>Human addition.</p>\n<!-- /wp:paragraph -->";
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => $edited,
			)
		);
		$res = $this->undo_service()->undo( $id, $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 'AI-APL-013', $res->get_error_data()['catalogue'] );
		$this->assertStringContainsString( 'revision.php', $res->get_error_data()['compare_url'] );
		$this->assertSame( $edited, get_post( $pid )->post_content );
		$this->assertFalse( $this->undo_service()->can_undo( $id )['ok'] );
	}

	public function test_undo_window_day_31() {
		list( $pid, $id ) = $this->simple();
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->clock->advance( 31 * DAY_IN_SECONDS );
		$res = $this->undo_service()->undo( $id, $this->admin );
		$this->assertSame( 'AI-APL-022', $res->get_error_data()['catalogue'] );
		$this->assertStringContainsString( 'soft dry cloth', get_post( $pid )->post_content );
	}

	public function test_excerpt_edited_after_apply_refused() {
		list( $pid, $id ) = $this->simple();
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_excerpt' => 'Human excerpt.',
			)
		);
		$this->assertSame( 'AI-APL-013', $this->undo_service()->undo( $id, $this->admin )->get_error_data()['catalogue'] );
		$this->assertSame( 'Human excerpt.', get_post( $pid )->post_excerpt );
	}
}
