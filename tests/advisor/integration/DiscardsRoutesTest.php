<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Options;

/**
 * Discard list/restore and quarantine clear routes (WP-17c).
 *
 * @covers-req SUG-104
 * @covers-req SUG-105
 * @covers-req PIP-013
 */
class DiscardsRoutesTest extends RestTestCase {

	public function test_list_and_restore_with_confirm() {
		list( , $id ) = $this->simple();
		$res          = Bootstrap::container()->get( 'discards' )->discard( $id, 'idea', array( 'code' => 'not_relevant', 'note' => '' ), $this->admin );
		$this->assertIsArray( $res );
		$did = (int) $res['discard_id'];

		$list = $this->req( 'GET', '/discards', null, false );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( $did ), array_column( $list->get_data(), 'id' ) );
		$this->assertSame( 'idea', $list->get_data()[0]['scope'] );

		$this->assertSame( 428, $this->req( 'DELETE', '/discards/' . $did, array() )->get_status() );
		$this->assertSame( 403, $this->req( 'DELETE', '/discards/' . $did, array( 'confirm' => true ), false )->get_status(), 'nonce' );
		$ok = $this->req( 'DELETE', '/discards/' . $did, array( 'confirm' => true ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertTrue( $ok->get_data()['restored'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$this->assertSame( array(), $this->req( 'GET', '/discards', null, false )->get_data() );
		$this->assertSame( 404, $this->req( 'DELETE', '/discards/' . $did, array( 'confirm' => true ) )->get_status() );
	}

	public function test_quarantine_clear_needs_edit_post_and_confirm() {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->post->create( array( 'post_author' => $this->admin ) );
		$own    = self::factory()->post->create( array( 'post_author' => $author ) );
		update_post_meta( $other, Options::POST_META_QUARANTINE, array( 'stage' => 'verify' ) );
		update_post_meta( $own, Options::POST_META_QUARANTINE, array( 'stage' => 'verify' ) );
		add_filter(
			'bbai_capability',
			static function ( $v, $ctx ) {
				return 'review' === $ctx ? 'edit_posts' : $v;
			},
			10,
			2
		);
		wp_set_current_user( $author );
		$this->assertSame( 403, $this->req( 'POST', '/posts/' . $other . '/clear-quarantine', array( 'confirm' => true ) )->get_status(), 'no edit_post on that post' );
		$this->assertNotSame( '', get_post_meta( $other, Options::POST_META_QUARANTINE, true ) );
		$this->assertSame( 428, $this->req( 'POST', '/posts/' . $own . '/clear-quarantine', array() )->get_status() );
		$res = $this->req( 'POST', '/posts/' . $own . '/clear-quarantine', array( 'confirm' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['cleared'] );
		$this->assertSame( '', get_post_meta( $own, Options::POST_META_QUARANTINE, true ) );
		$this->assertFalse( $this->req( 'POST', '/posts/' . $own . '/clear-quarantine', array( 'confirm' => true ) )->get_data()['cleared'] );
		$this->assertSame( 404, $this->req( 'POST', '/posts/999999/clear-quarantine', array( 'confirm' => true ) )->get_status() );
	}
}
