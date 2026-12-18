<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * In-memory apply on block, nested and classic posts (F-D); untouched blocks byte-identical.
 *
 * @covers-req TST-029
 * @covers-req PIP-211
 * @covers-req PIP-212
 * @covers-req PIP-213
 */
class OpApplierPreviewTest extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Block_Index::reset();
	}

	private function leaf_at( array $ix, $path ) {
		foreach ( $ix as $leaf ) {
			if ( $path === $leaf['path'] ) {
				return $leaf;
			}
		}
		return null;
	}

	private function op( $kind, ?array $leaf = null, $html = '' ) {
		return array(
			'op'         => $kind,
			'path'       => null === $leaf ? '' : $leaf['path'],
			'hash'       => null === $leaf ? '' : $leaf['hash'],
			'new_html'   => $html,
			'meta_field' => 'none',
			'new_value'  => '',
		);
	}

	public function test_replace_insert_delete_and_meta_on_block_post() {
		$post = get_post( PipelineKit::post( PipelineKit::block_post() ) );
		$ix   = Block_Index::build( $post );
		$blocks = parse_blocks( $post->post_content );
		$heading = serialize_block( $blocks[0] );
		$list    = serialize_block( $blocks[4] );
		$res     = Op_Applier_Preview::apply(
			$ix,
			array(
				array( 'op' => 'update_meta', 'path' => '', 'hash' => '', 'new_html' => '', 'meta_field' => 'seo_title', 'new_value' => 'Widget care in five steps' ),
				$this->op( 'insert_after', $this->leaf_at( $ix, '0' ), '<p>A short answer first.</p>' ),
				$this->op( 'replace_block', $this->leaf_at( $ix, '1' ), '<p>Rewritten paragraph text.</p>' ),
			),
			$post
		);
		$this->assertIsArray( $res );
		$this->assertStringContainsString( $heading, $res['content'] );
		$this->assertStringContainsString( $list, $res['content'] );
		$this->assertStringContainsString( 'A short answer first.', $res['content'] );
		$this->assertStringContainsString( 'Rewritten paragraph text.', $res['content'] );
		$this->assertStringNotContainsString( PipelineKit::words( 40 ), $res['content'] );
		$this->assertSame( array( 'seo_title' => 'Widget care in five steps' ), $res['meta'] );
		$this->assertSame( array( '0', '1' ), $res['changed_paths'] );
		$this->assertSame( 'Rewritten paragraph text.', $res['before_after'][1]['after'] );
		foreach ( parse_blocks( $res['content'] ) as $b ) {
			$this->assertFalse( null === $b['blockName'] && '' !== trim( $b['innerHTML'] ) );
		}

		$del = Op_Applier_Preview::apply( $ix, array( $this->op( 'delete_block', $this->leaf_at( $ix, '2' ) ) ), $post );
		$this->assertStringNotContainsString( 'Check parts', $del['content'] );
		$this->assertStringContainsString( $heading, $del['content'] );
	}

	public function test_nested_leaves_and_container_never_replaced() {
		$post  = get_post( PipelineKit::post( PipelineKit::group_post() ) );
		$ix    = Block_Index::build( $post );
		$res   = Op_Applier_Preview::apply(
			$ix,
			array(
				$this->op( 'replace_block', $this->leaf_at( $ix, '0.0' ), '<p>New inner text.</p>' ),
				$this->op( 'replace_block', $this->leaf_at( $ix, '0.1.0.0' ), '<h3>Better column heading</h3>' ),
				$this->op( 'insert_after', $this->leaf_at( $ix, '0.0' ), '<p>Added inside the group.</p>' ),
			),
			$post
		);
		$this->assertIsArray( $res );
		$parsed = parse_blocks( $res['content'] );
		$this->assertSame( 'core/group', $parsed[0]['blockName'] );
		$this->assertSame( array( 'core/paragraph', 'core/paragraph', 'core/columns' ), array_column( $parsed[0]['innerBlocks'], 'blockName' ) );
		$this->assertStringContainsString( 'Better column heading', $res['content'] );
		$this->assertSame( 3, (int) $parsed[0]['innerBlocks'][2]['innerBlocks'][0]['innerBlocks'][0]['attrs']['level'] );
		$this->assertSame( $res['content'], serialize_blocks( $parsed ) );
		$this->assertInstanceOf(
			\WP_Error::class,
			Op_Applier_Preview::apply( $ix, array( array( 'op' => 'replace_block', 'path' => '0', 'hash' => 'abc', 'new_html' => '<p>x</p>' ) ), $post )
		);
	}

	public function test_classic_post_touches_only_one_pseudo_paragraph() {
		$content = PipelineKit::classic_post();
		$post    = get_post( PipelineKit::post( $content ) );
		$ix      = Block_Index::build( $post );
		$second  = $this->leaf_at( $ix, '2' );
		$this->assertSame( 'Second paragraph.', $second['text'] );
		$res = Op_Applier_Preview::apply( $ix, array( $this->op( 'replace_block', $second, '<p>Second paragraph, now clearer.</p>' ) ), $post );
		$this->assertSame( str_replace( 'Second paragraph.', '<p>Second paragraph, now clearer.</p>', $content ), $res['content'] );
		$this->assertFalse( has_blocks( $res['content'] ) );
		$this->assertStringContainsString( '<!--more-->', $res['content'] );
		$this->assertStringContainsString( '[caption]x[/caption]', $res['content'] );
	}

	public function test_keep_leaves_and_wrong_hash_are_refused() {
		$post = get_post( PipelineKit::post( PipelineKit::hostile_blocks_post() ) );
		$ix   = Block_Index::build( $post );
		$keep = $this->leaf_at( $ix, '1' );
		$this->assertFalse( $keep['editable'] );
		$this->assertInstanceOf( \WP_Error::class, Op_Applier_Preview::apply( $ix, array( $this->op( 'replace_block', $keep, '<p>x</p>' ) ), $post ) );
		$this->assertInstanceOf( \WP_Error::class, Op_Applier_Preview::apply( $ix, array( $this->op( 'delete_block', $keep ) ), $post ) );
		$first         = $this->leaf_at( $ix, '0' );
		$first['hash'] = 'ffffffffffff';
		$err           = Op_Applier_Preview::apply( $ix, array( $this->op( 'replace_block', $first, '<p>x</p>' ) ), $post );
		$this->assertSame( 'bbai_target_hash_unknown', $err->get_error_code() );
		$ok = Op_Applier_Preview::apply( $ix, array( $this->op( 'insert_after', $keep, '<p>After the gallery.</p>' ) ), $post );
		$this->assertIsArray( $ok );
		$this->assertStringContainsString( '[gallery ids="1,2"]', $ok['content'] );
		$this->assertStringContainsString( '<!-- wp:latest-posts /-->', $ok['content'] );
	}
}
