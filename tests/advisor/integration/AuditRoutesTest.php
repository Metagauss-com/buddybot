<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Storage\Options;

/**
 * WP-21d groups F-10, F-11 and F-12: discard is an edit-level decision, the list never counts rows the
 * user cannot read, and the setup routes honour safe mode and the kill switch.
 *
 * @covers-req JOB-300
 */
class AuditRoutesTest extends RestTestCase {

	private function widen_review() {
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'edit_posts' : $cap;
			},
			10,
			2
		);
	}

	public function test_f10_discard_routes_refuse_a_reviewer_who_cannot_edit_the_post() {
		list( , $id ) = $this->simple();
		$this->widen_review();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		foreach ( array( '/discard', '/undo-discard', '/task-done' ) as $suffix ) {
			$res = $this->req( 'POST', '/suggestions/' . $id . $suffix, array( 'mode' => 'idea' ) );
			$this->assertSame( 403, $res->get_status(), $suffix );
			$this->assertSame( 'bbai_forbidden_post', $res->as_error()->get_error_code(), $suffix );
		}
		$res = $this->req( 'POST', '/suggestions/bulk-discard', array( 'ids' => array( $id ), 'mode' => 'idea' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'bbai_forbidden_post', $res->get_data()['failed'][0]['code'] );
		$this->assertSame( array(), $res->get_data()['done'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_f10_editor_and_admin_may_still_discard() {
		list( , $id ) = $this->simple();
		$res = $this->req( 'POST', '/suggestions/bulk-discard', array( 'ids' => array( $id ), 'mode' => 'idea' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array(), $res->get_data()['failed'] );
		$this->assertCount( 1, $res->get_data()['done'] );
	}

	public function test_f12_list_total_excludes_rows_the_user_cannot_read() {
		list( , $pub ) = $this->simple();
		$private       = \BuddyBot\Advisor\Tests\Doubles\ApplyKit::post( 'block', array( 'post_status' => 'private', 'post_author' => $this->admin ) );
		\BuddyBot\Advisor\Tests\Doubles\ApplyKit::insert(
			$private,
			array( \BuddyBot\Advisor\Tests\Doubles\ApplyKit::op( 'replace_block', \BuddyBot\Advisor\Tests\Doubles\ApplyKit::leaf( $private, '1' ), '<p>Secret plan text that is long enough.</p>' ) )
		);
		$res = $this->req( 'GET', '/suggestions' );
		$this->assertSame( 2, (int) $res->get_headers()['X-WP-Total'], 'admin sees both' );
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'read' : $cap;
			},
			10,
			2
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$res = $this->req( 'GET', '/suggestions' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1, (int) $res->get_headers()['X-WP-Total'] );
		$this->assertCount( 1, $res->get_data() );
		$this->assertSame( $pub, (int) $res->get_data()[0]['id'] );
	}

	public function test_f11_setup_routes_honour_safe_mode_and_the_kill_switch() {
		$calls = array(
			array( 'POST', '/consent', array( 'version' => 1, 'granted' => false ) ),
			array( 'PUT', '/voice', array() ),
			array( 'POST', '/voice/redetect', array( 'lang' => 'default' ) ),
			array( 'POST', '/runs/1/step', array() ),
		);
		update_option( Options::LAST_ERROR, array( 'code' => 'migration_failed' ) );
		foreach ( $calls as list( $m, $p, $b ) ) {
			$res = $this->req( $m, $p, $b );
			$this->assertSame( 409, $res->get_status(), "$m $p safe mode" );
		}
		delete_option( Options::LAST_ERROR );
		add_filter( 'bbai_enabled', '__return_false' );
		foreach ( $calls as list( $m, $p, $b ) ) {
			$res = $this->req( $m, $p, $b );
			$this->assertSame( 503, $res->get_status(), "$m $p kill switch" );
		}
		wp_set_current_user( 0 );
		foreach ( $calls as list( $m, $p, $b ) ) {
			$this->assertSame( 503, $this->req( $m, $p, $b )->get_status(), "$m $p kill switch, logged out" );
		}
	}
}
