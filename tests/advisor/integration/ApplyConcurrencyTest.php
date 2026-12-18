<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Double accept, held lock, two suggestions on one post (SUG-063).
 *
 * @covers-req SUG-063
 */
class ApplyConcurrencyTest extends ApplyTestCase {

	public function test_double_accept_returns_already_applied() {
		list( $pid, $id ) = $this->simple();
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
		$revs = count( wp_get_post_revisions( $pid ) );
		$res  = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_already_applied', $res->get_error_code() );
		$this->assertSame( 409, $res->get_error_data()['status'] );
		$this->assertSame( 'AI-APL-002', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'applied', $res->get_error_data()['result']['status'] );
		$this->assertSame( $revs, count( wp_get_post_revisions( $pid ) ) );
	}

	public function test_held_lock_refused_and_back_to_proposed() {
		list( $pid, $id ) = $this->simple();
		$h                = $this->lock->try_acquire( 'apply_' . $pid, 60 );
		$this->assertNotNull( $h );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-005', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$this->lock->release( $h );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
	}

	public function test_two_suggestions_on_one_post_serialise() {
		$pid = ApplyKit::post( 'block' );
		$a   = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>First change.</p>' ) ) );
		$b   = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '2' ), '<p>Second change.</p>' ) ) );
		$this->assertIsArray( $this->apply->apply( $a, array( 'op1' ), array(), $this->admin ) );
		$this->assertIsArray( $this->apply->apply( $b, array( 'op1' ), array(), $this->admin ) );
		$c = get_post( $pid )->post_content;
		$this->assertStringContainsString( 'First change.', $c );
		$this->assertStringContainsString( 'Second change.', $c );
		$this->assertNull( $this->lock->holder( 'apply_' . $pid ) );
	}
}
