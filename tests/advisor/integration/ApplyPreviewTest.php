<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Preview for review (SUG-150/151, SUG-071).
 *
 * @covers-req SUG-150
 * @covers-req SUG-151
 * @covers-req SUG-071
 */
class ApplyPreviewTest extends ApplyTestCase {

	public function test_before_after_statuses_and_no_write() {
		$pid    = ApplyKit::post( 'block' );
		$blocks = parse_blocks( get_post( $pid )->post_content );
		$ops    = array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean weekly.</p>' ),
			ApplyKit::op( 'update_seo_title', null, '', array( 'new_value' => 'Widget care' ) ),
		);
		$id     = ApplyKit::insert( $pid, $ops );
		$before = get_post( $pid )->post_content;
		$p      = $this->apply->preview( $id );
		$this->assertSame( 'ok', $p['ops'][0]['status'] );
		$this->assertSame( serialize_block( $blocks[2] ), $p['ops'][0]['before_markup'] );
		$this->assertSame( '<p>Clean weekly.</p>', $p['ops'][0]['after_markup'] );
		$this->assertSame( 'Clearer wording for readers.', $p['ops'][0]['rationale'] );
		$this->assertSame( 'unsupported', $p['ops'][1]['status'] );
		$this->assertStringContainsString( 'Clean weekly.', $p['after_content'] );
		$this->assertSame( array(), $p['accept_blockers'] );
		$this->assertSame( $before, get_post( $pid )->post_content );
	}

	public function test_blockers_and_all_conflict_becomes_stale() {
		$pid   = ApplyKit::post( 'block' );
		$needs = array(
			array(
				'id'     => 'n1',
				'kind'   => 'text',
				'prompt' => 'Your test result?',
			),
		);
		$id    = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>[[INPUT:n1]]</p>' ) ), array( 'needs' => $needs ) );
		$this->assertContains( 'required_inputs', $this->apply->preview( $id )['accept_blockers'] );

		$empty = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>x</p>' ) ) );
		$row   = $this->repo->find( $empty );
		$row['payload']['ops'] = array();
		$this->repo->set_fields( $empty, array( 'payload' => $row['payload'] ) );
		$this->assertContains( 'no_ops', $this->apply->preview( $empty )['accept_blockers'] );

		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_post_meta( $pid, '_edit_lock', time() . ':' . $other );
		$two = ApplyKit::insert(
			$pid,
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>a</p>' ),
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '2' ), '<p>b</p>' ),
			)
		);
		$this->repo->set_fields( $two, array( 'needs_recheck' => 1 ) );
		$post = get_post( $pid );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => str_replace( 'every week', 'each week', $post->post_content ),
			)
		);
		$p = $this->apply->preview( $two );
		$this->assertSame( array( 'conflict', 'ok' ), array_column( $p['ops'], 'status' ) );
		$this->assertContains( 'conflict', $p['accept_blockers'] );
		$this->assertContains( 'post_locked', $p['accept_blockers'] );
		$this->assertSame( 'proposed', $this->repo->find( $two )['status'] );
		$this->assertSame( 0, (int) $this->repo->find( $two )['needs_recheck'] );

		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => str_replace( 'Check the seals', 'Look at the seals', get_post( $pid )->post_content ),
			)
		);
		$p = $this->apply->preview( $two );
		$this->assertSame( 'stale', $p['status'] );
		$this->assertSame( 'stale', $this->repo->find( $two )['status'] );
	}

	public function test_cli_preview_prints_statuses_without_post_text() {
		$pid   = ApplyKit::post( 'block' );
		$id    = ApplyKit::insert(
			$pid,
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean weekly.</p>' ),
				ApplyKit::op( 'update_seo_title', null, '', array( 'new_value' => 'Widget care' ) ),
			)
		);
		$lines = \BuddyBot\Advisor\Cli\Suggestion_Commands::preview_data( $id );
		$this->assertCount( 3, $lines );
		$this->assertMatchesRegularExpression( '/^op1\s+replace_block\s+ok$/', $lines[1] );
		$this->assertMatchesRegularExpression( '/^op2\s+update_seo_title\s+unsupported$/', $lines[2] );
		$this->assertStringNotContainsString( 'Clean weekly', implode( "\n", $lines ) );
		$this->assertSame( array( 'not_found' ), \BuddyBot\Advisor\Cli\Suggestion_Commands::preview_data( 999999 ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}
}
