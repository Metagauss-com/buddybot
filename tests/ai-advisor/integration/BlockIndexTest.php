<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Builder_Detector;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Leaf index: nested leaves, KEEP tokens, tables, classic split; builder detection.
 *
 * @covers-req PIP-032
 * @covers-req PIP-211
 * @covers-req PIP-212
 * @covers-req PIP-213
 * @covers-req PIP-200
 * @covers-req TST-171
 */
class BlockIndexTest extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Block_Index::reset();
	}

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_detect_builder' );
		parent::tear_down();
	}

	private function index( $content ) {
		return Block_Index::build( get_post( PipelineKit::post( $content ) ) );
	}

	public function test_group_wrapped_post_has_editable_nested_leaves() {
		$ix = $this->index( PipelineKit::group_post() );
		$this->assertSame( array( '0.0', '0.1.0.0' ), array_column( $ix, 'path' ) );
		$this->assertSame( array( true, true ), array_column( $ix, 'editable' ) );
		$this->assertSame( 'Column heading', $ix[1]['text'] );
		$this->assertSame( 12, strlen( $ix[0]['hash'] ) );
		$this->assertSame( array( array( 'level' => 3, 'text' => 'Column heading' ) ), Block_Index::headings( $ix ) );
	}

	public function test_keep_tokens_for_read_only_blocks() {
		$ix   = $this->index( PipelineKit::hostile_blocks_post() );
		$keep = array_values( array_filter( array_column( $ix, 'keep' ) ) );
		$this->assertSame( '[[KEEP:1 block=core/shortcode]]', $keep[0] );
		$names = array();
		foreach ( $ix as $leaf ) {
			if ( ! $leaf['editable'] ) {
				$names[] = $leaf['name'];
			}
		}
		$this->assertSame( array( 'core/shortcode', 'core/shortcode', 'core/embed', 'core/latest-posts', 'core/html', 'core/block', 'acme/widget' ), $names );
		$this->assertTrue( $ix[0]['editable'] );
	}

	public function test_table_rows_limit() {
		$this->assertTrue( $this->index( PipelineKit::table_post( 30 ) )[0]['editable'] );
		Block_Index::reset();
		$this->assertFalse( $this->index( PipelineKit::table_post( 31 ) )[0]['editable'] );
	}

	public function test_classic_split_stable_and_markers_kept() {
		$a = $this->index( PipelineKit::classic_post() );
		Block_Index::reset();
		$b = $this->index( PipelineKit::classic_post() );
		$this->assertSame( array_column( $a, 'hash' ), array_column( $b, 'hash' ), 'stable per content hash' );
		$this->assertSame( array( 'core/freeform', 'core/freeform', 'core/freeform', 'classic/more', 'core/freeform' ), array_column( $a, 'name' ) );
		$this->assertSame( 2, $a[1]['level'] );
		$this->assertFalse( $a[3]['editable'] );
		$this->assertStringContainsString( 'block=classic/more', $a[3]['keep'] );
		$this->assertFalse( $a[4]['editable'], 'shortcode in classic text is read-only' );
	}

	public function test_builder_signals_cache_and_filter() {
		$cases = array(
			'elementor' => array( '_elementor_edit_mode', 'builder', 'x' ),
			'divi'      => array( '_et_pb_use_builder', 'on', 'x' ),
			'beaver'    => array( '_fl_builder_enabled', '1', 'x' ),
			'bricks'    => array( '_bricks_page_content_2', 'a', 'x' ),
			'oxygen'    => array( 'ct_builder_shortcodes', 'a', 'x' ),
			'wpbakery'  => array( '', '', '[vc_row]x[/vc_row]' ),
		);
		foreach ( $cases as $builder => $c ) {
			$id = PipelineKit::post( $c[2] );
			if ( '' !== $c[0] ) {
				update_post_meta( $id, $c[0], $c[1] );
			}
			$this->assertSame( $builder, Builder_Detector::detect( get_post( $id ) ), $builder );
			$meta = get_post_meta( $id, Options::POST_META_BUILDER, true );
			$this->assertSame( $builder, $meta['builder'] );
		}
		$plain = PipelineKit::post( 'Plain [et_pb_section]' );
		$this->assertSame( 'divi', Builder_Detector::detect( get_post( $plain ) ) );
		$id = PipelineKit::post( PipelineKit::block_post() );
		$this->assertSame( '', Builder_Detector::detect( get_post( $id ) ) );
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		$this->assertSame( '', Builder_Detector::detect( get_post( $id ) ), 'cached while post_modified_gmt is unchanged' );
		add_filter(
			'dpwap_ai_detect_builder',
			function () {
				return 'acme';
			}
		);
		delete_post_meta( $id, Options::POST_META_BUILDER );
		$this->assertSame( 'acme', Builder_Detector::detect( get_post( $id ) ) );
		Block_Index::reset();
		foreach ( Block_Index::build( get_post( $id ) ) as $leaf ) {
			$this->assertFalse( $leaf['editable'], 'builder posts are read-only' );
		}
	}
}
