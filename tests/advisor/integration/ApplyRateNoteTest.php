<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyRateNote;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Apply-rate note (WP-16d, SUG-177): read only, never blocks.
 *
 * @covers-req SUG-177
 */
class ApplyRateNoteTest extends ApplyTestCase {

	private function applied( $type, $n, $hours_ago = 1 ) {
		$at = gmdate( 'Y-m-d H:i:s', strtotime( Clock::now_gmt() . ' UTC' ) - $hours_ago * HOUR_IN_SECONDS );
		for ( $i = 0; $i < $n; $i++ ) {
			ApplyKit::plain(
				$type,
				array(
					'status'      => 'applied',
					'applied_gmt' => $at,
				)
			);
		}
	}

	public function test_edits_over_cap_give_note() {
		$note = new ApplyRateNote( $this->repo );
		$this->applied( 'edit_existing', 25 );
		$this->applied( 'edit_existing', 10, 30 );
		$this->assertNull( $note->note( $this->admin ) );
		$this->applied( 'edit_existing', 1 );
		$this->assertSame( 'You have applied many AI changes today. Reviewing each one carefully protects your rankings.', $note->note( $this->admin ) );
		add_filter( 'bbai_apply_soft_cap', $cap = static fn() => 40 );
		$this->assertNull( $note->note( $this->admin ) );
		remove_filter( 'bbai_apply_soft_cap', $cap );
	}

	public function test_five_new_drafts_give_note() {
		$note = new ApplyRateNote( $this->repo );
		$this->applied( 'new_post', 4 );
		$this->assertNull( $note->note( $this->admin ) );
		$this->applied( 'new_post', 1 );
		$this->assertNotNull( $note->note( $this->admin ) );
	}

	public function test_note_never_blocks_apply() {
		$this->applied( 'edit_existing', 30 );
		list( $pid, $id ) = $this->simple();
		$prev             = $this->apply->preview( $id );
		$this->assertNotNull( $prev['rate_note'] );
		$this->assertNotContains( 'rate_note', $prev['accept_blockers'] );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'applied', $res['status'] );
		$this->assertStringContainsString( 'soft dry cloth', get_post( $pid )->post_content );
	}
}
