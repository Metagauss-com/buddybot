<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Privacy;

/**
 * `_bbai_assisted` record (WP-16a).
 *
 * @covers-req SUG-130
 * @covers-req SUG-132
 * @covers-req SUG-175
 */
class DisclosureMetaTest extends ApplyTestCase {

	public function test_entry_shape_cap_and_no_text() {
		$pid = self::factory()->post->create( array( 'post_content' => 'Secret body words' ) );
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->assertTrue(
				DisclosureMeta::record(
					$pid,
					array(
						'type'          => 'new_post',
						'suggestion_id' => $i,
						'model'         => 'm',
						'post_content'  => 'Secret body words',
						'inputs'        => array( 'phone' => '555' ),
					)
				)
			);
		}
		$data = DisclosureMeta::read( $pid );
		$this->assertCount( 20, $data['history'] );
		$this->assertSame( 6, $data['history'][0]['suggestion_id'] );
		$this->assertSame( array( 'type', 'suggestion_id', 'run_id', 'provider', 'model', 'prompt_version', 'approved_by', 'approved_gmt', 'scope', 'ops_applied' ), array_keys( $data['history'][0] ) );
		$raw = (string) get_post_meta( $pid, Options::POST_META_ASSISTED, true );
		$this->assertStringNotContainsString( 'Secret', $raw );
		$this->assertStringNotContainsString( '555', $raw );
		$this->assertSame( 1, json_decode( $raw, true )['v'] );
	}

	public function test_edit_apply_appends_and_undo_restores() {
		list( $pid, $id ) = $this->simple();
		DisclosureMeta::record( $pid, array( 'type' => 'new_post' ) );
		$before = (string) get_post_meta( $pid, Options::POST_META_ASSISTED, true );
		$res    = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$hist = DisclosureMeta::read( $pid )['history'];
		$this->assertCount( 2, $hist );
		$this->assertSame( 'edit_existing', $hist[1]['type'] );
		$this->assertSame( $id, $hist[1]['suggestion_id'] );
		$this->assertSame( $this->admin, $hist[1]['approved_by'] );
		$this->assertSame( 1, $hist[1]['ops_applied'] );
		$this->assertIsArray( $this->undo_service()->undo( $id, $this->admin ) );
		$this->assertSame( $before, (string) get_post_meta( $pid, Options::POST_META_ASSISTED, true ) );
	}

	public function test_registered_hidden_from_rest_and_exported() {
		DisclosureMeta::register();
		$keys = get_registered_meta_keys( 'post' );
		$this->assertFalse( $keys[ Options::POST_META_ASSISTED ]['show_in_rest'] );
		$this->assertFalse( $keys[ Options::POST_META_IMAGE_BRIEFS ]['show_in_rest'] );
		$pid = self::factory()->post->create();
		DisclosureMeta::record( $pid, array( 'approved_by' => $this->admin ) );
		$items = Privacy::export( get_userdata( $this->admin )->user_email )['data'];
		$this->assertContains( 'postmeta-assisted-' . $pid, array_column( $items, 'item_id' ) );
		unregister_meta_key( 'post', Options::POST_META_ASSISTED );
		unregister_meta_key( 'post', Options::POST_META_IMAGE_BRIEFS );
	}

	public function test_ai_draft_post_state_admin_only() {
		$pid = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		DisclosureMeta::record( $pid, array( 'type' => 'new_post' ) );
		$this->assertSame( array(), DisclosureMeta::post_states( array(), get_post( $pid ) ) );
		set_current_screen( 'edit-post' );
		$this->assertSame( array( 'bbai_ai_draft' => 'AI draft' ), DisclosureMeta::post_states( array(), get_post( $pid ) ) );
		set_current_screen( 'front' );
	}
}
