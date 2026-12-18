<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * In-memory execution on real content (TST-029): parity with the preview, byte-identical untouched
 * and KEEP leaves, relocation, all-or-nothing conflicts, input tokens.
 *
 * @covers-req TST-029
 * @covers-req SUG-052
 * @covers-req SUG-011
 * @covers-req SUG-026
 */
class OpExecutorTest extends SuggestionsTestCase {

	/** @var OpExecutor */
	private $x;

	public function set_up() {
		parent::set_up();
		$this->x = new OpExecutor();
	}

	private function stored_ops( $id ) {
		return Suggestion::from_row( $this->repo->find( $id ) )->ops();
	}

	public function test_captured_wp14_row_executes_and_equals_preview() {
		$pid    = ApplyKit::post( 'block' );
		$before = get_post( $pid )->post_content;
		$blocks = parse_blocks( $before );
		$ops    = array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets every week with a soft dry cloth.</p>' ),
			ApplyKit::op( 'insert_after', ApplyKit::leaf( $pid, '0' ), '<p>The short answer: clean weekly.</p>' ),
			ApplyKit::op( 'delete_block', ApplyKit::leaf( $pid, '2' ) ),
			ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'excerpt', 'new_value' => 'How to care for widgets.' ) ),
		);
		$id     = ApplyKit::insert( $pid, $ops );
		$row    = $this->repo->find( $id );
		$this->assertSame( 4, $row['ops_total'] );
		$this->assertSame( array(), OpSchema::validate( $row['payload'], $row['type'] ) );
		$stored = $this->stored_ops( $id );
		$post   = get_post( $pid );
		$res    = $this->x->execute( $post, $stored, array() );
		$this->assertIsArray( $res );
		$prev = Op_Applier_Preview::apply( Block_Index::build( $post ), $stored, $post );
		$this->assertSame( $prev['content'], $res['content'] );
		$this->assertSame( 'How to care for widgets.', $res['excerpt'] );
		$this->assertSame( array(), $res['relocated'] );
		$this->assertStringContainsString( serialize_block( $blocks[6] ), $res['content'] ); // KEEP html leaf.
		$this->assertStringContainsString( serialize_block( $blocks[8] ), $res['content'] ); // List.
		$this->assertStringContainsString( serialize_block( $blocks[10] ), $res['content'] ); // Untouched paragraph.
		$this->assertStringNotContainsString( 'Check the seals', $res['content'] );
		$this->assertStringContainsString( 'The short answer', $res['content'] );
		$this->assertSame( $before, get_post( $pid )->post_content );
		$this->assertCount( 0, wp_get_post_revisions( $pid ) );
	}

	public function test_nested_leaf_and_classic() {
		$pid    = ApplyKit::post( 'nested' );
		$blocks = parse_blocks( get_post( $pid )->post_content );
		$res    = $this->x->execute( get_post( $pid ), array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '0.1.0.1' ), '<p>Seals need a check each month.</p>' ) ), array() );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'Seals need a check', $res['content'] );
		$this->assertStringContainsString( serialize_block( $blocks[2] ), $res['content'] );
		$this->assertStringContainsString( serialize_block( $blocks[0]['innerBlocks'][0] ), $res['content'] );
		$this->assertStringContainsString( '<div class="wp-block-group">', $res['content'] );

		$cid  = ApplyKit::post( 'classic' );
		$orig = get_post( $cid )->post_content;
		$res  = $this->x->execute( get_post( $cid ), array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $cid, '5' ), '<p>Final words.</p>' ), ApplyKit::op( 'insert_after', ApplyKit::leaf( $cid, '0' ), '<p>Added line.</p>' ) ), array() );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'Third paragraph [caption]x[/caption] here.', $res['content'] );
		$this->assertStringContainsString( "<h2>Classic heading</h2>\n\nSecond classic paragraph.<!--more-->", $res['content'] );
		$this->assertStringNotContainsString( 'Last classic paragraph.', $res['content'] );
		$this->assertSame( 0, strpos( $res['content'], 'First classic paragraph' ) );
		$this->assertSame( $orig, get_post( $cid )->post_content );
	}

	public function test_relocation_and_all_or_nothing_conflict() {
		$pid = ApplyKit::post( 'block' );
		$op1 = ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Moved target rewritten.</p>' );
		$op2 = ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '5' ), '<p>Last paragraph rewritten.</p>' );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => "<!-- wp:paragraph -->\n<p>A new first paragraph.</p>\n<!-- /wp:paragraph -->\n\n" . get_post( $pid )->post_content,
			)
		);
		Block_Index::reset();
		$res = $this->x->execute( get_post( $pid ), array( $op1, $op2 ), array() );
		$this->assertIsArray( $res );
		$this->assertSame( array( 'op1', 'op2' ), $res['relocated'] );
		$this->assertStringContainsString( 'A new first paragraph.', $res['content'] );
		$this->assertStringContainsString( 'Moved target rewritten.', $res['content'] );

		$content = get_post( $pid )->post_content;
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => str_replace( 'Read more on', 'Read lots more on', $content ),
			)
		);
		Block_Index::reset();
		$res = $this->x->execute( get_post( $pid ), array( $op1, $op2 ), array() );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_conflict', $res->get_error_code() );
		$this->assertSame( array( 'op2' ), $res->get_error_data()['op_ids'] );
		$this->assertSame( 'AI-APL-009', $res->get_error_data()['catalogue'] );

		$did = ApplyKit::post( 'duplicate' );
		$dup = ApplyKit::leaf( $did, '0' );
		$res = $this->x->execute( get_post( $did ), array( ApplyKit::op( 'replace_block', $dup, '<p>x</p>', array( 'path' => '7' ) ) ), array() );
		$this->assertSame( 'bbai_conflict', $res->get_error_code() );
	}

	public function test_input_tokens_unsupported_and_builder() {
		$pid  = ApplyKit::post( 'block' );
		$op   = ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>We saw [[INPUT:example]] at [[INPUT:site]].</p>' );
		$miss = $this->x->execute( get_post( $pid ), array( $op ), array( 'example' => 'x' ) );
		$this->assertSame( 'bbai_missing_input', $miss->get_error_code() );
		$this->assertSame( 'AI-APL-006', $miss->get_error_data()['catalogue'] );
		$res = $this->x->execute(
			get_post( $pid ),
			array( $op ),
			array(
				'example' => array( 'value' => 'a <b>bold</b> & quick test', 'kind' => 'text' ),
				'site'    => array( 'value' => 'https://example.test/lab/', 'kind' => 'url' ),
			)
		);
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'a &lt;b&gt;bold&lt;/b&gt; &amp; quick test', $res['content'] );
		$this->assertStringContainsString( 'https://example.test/lab/', $res['content'] );
		$this->assertStringNotContainsString( '[[INPUT:', $res['content'] );

		$seo = ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'seo_title', 'new_value' => 'T' ) );
		$this->assertSame( 'bbai_unsupported_op', $this->x->execute( get_post( $pid ), array( $op, $seo ), array() )->get_error_code() );

		$bid = ApplyKit::post( 'builder' );
		$res = $this->x->execute( get_post( $bid ), array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $bid, '0' ), '<p>No.</p>' ) ), array() );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_conflict', $res->get_error_code() );
		$this->assertSame( 'bbai_target_hash_unknown', $res->get_error_data()['reason'] );
	}
}
