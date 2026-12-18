<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Link allow-list: sources, caps, publish/self/filter re-checks, no URLs for the model.
 *
 * @covers-req PIP-190
 * @covers-req PIP-191
 * @covers-req PIP-192
 * @covers-req PIP-193
 * @covers-req PIP-194
 */
class LinkTargetBuilderTest extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		PipelineKit::wipe_posts();
	}

	public function tear_down() {
		remove_all_filters( 'bbai_link_target_ok' );
		PipelineKit::wipe_posts();
		parent::tear_down();
	}

	public function test_sources_caps_and_rechecks() {
		$cat   = self::factory()->category->create();
		$other = self::factory()->category->create();
		$self  = PipelineKit::post( 'Self body', array( 'post_category' => array( $cat ) ) );
		$rows  = array();
		for ( $i = 0; $i < 16; $i++ ) {
			$pid    = PipelineKit::post( 'Body ' . $i, array( 'post_title' => 'Neighbour ' . $i, 'post_category' => array( $i >= 8 && $i < 12 ? $cat : $other ) ) );
			$rows[] = array(
				'post_id'       => $pid,
				'clicks_w0'     => 3 * $i,
				'inbound_links' => 20 - $i,
			);
		}
		$draft  = PipelineKit::post( 'Draft', array( 'post_status' => 'draft' ) );
		$rows[] = array( 'post_id' => $draft );
		array_unshift( $rows, array( 'post_id' => $self ) );
		$b = new Link_Target_Builder();
		$t = $b->for( array( 'target_post_id' => $self ), $rows );
		$this->assertCount( 12, $t );
		$ids = array_column( $t, 'post_id' );
		$this->assertNotContains( $self, $ids );
		$this->assertNotContains( $draft, $ids );
		$this->assertSame( array_column( array_slice( $rows, 1, 8 ), 'post_id' ), array_slice( $ids, 0, 8 ) );
		$this->assertSame( array( $rows[12]['post_id'], $rows[11]['post_id'] ), array_slice( $ids, 8, 2 ), 'hubs: same category, most clicks' );
		$this->assertSame( array( $rows[16]['post_id'], $rows[15]['post_id'] ), array_slice( $ids, 10, 2 ), 'lowest inbound' );
		$this->assertSame( 'L1', $t[0]['id'] );
		$prompt = Link_Target_Builder::for_prompt( $t );
		$this->assertArrayNotHasKey( 'post_id', $prompt[0] );
		$this->assertStringNotContainsString( 'http', wp_json_encode( $prompt ) );

		$this->assertSame( get_permalink( $ids[0] ), $b->resolve( 'L1' ) );
		$this->assertNull( $b->resolve( 'L99' ) );
		wp_update_post( array( 'ID' => $ids[1], 'post_status' => 'draft' ) );
		$this->assertNull( $b->resolve( 'L2' ), 'unpublished target rejected' );
		add_filter(
			'bbai_link_target_ok',
			function ( $ok, $pid ) use ( $ids ) {
				return $pid === $ids[2] ? false : $ok;
			},
			10,
			2
		);
		$this->assertNull( $b->resolve( 'L3' ) );
		$html = $b->resolve_html( '<p>See <a data-link="L1">the care guide</a> and <a data-link="L3">this other one</a>.</p>' );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $ids[0] ) ) . '" data-link="L1"', $html['html'] );
		$this->assertStringContainsString( 'and this other one.', $html['html'] );
		$this->assertSame( array( 'L3' ), $html['unresolved'] );

		$restored = ( new Link_Target_Builder() )->load( $b->map() );
		$this->assertSame( $b->ids(), $restored->ids() );
	}
}
