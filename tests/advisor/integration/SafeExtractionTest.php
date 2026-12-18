<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Safe extraction never renders shortcodes, embeds or dynamic blocks (TST-170).
 *
 * @covers-req PIP-210
 * @covers-req TST-170
 * @covers-req NFR-020
 */
class SafeExtractionTest extends \WP_UnitTestCase {

	public function test_no_render_no_http_no_shortcode_callback() {
		$spy  = 0;
		$http = 0;
		add_shortcode(
			'dpwap_private_spy',
			function () use ( &$spy ) {
				++$spy;
				return 'PRIVATE OUTPUT';
			}
		);
		$count = function ( $pre ) use ( &$http ) {
			++$http;
			return $pre;
		};
		add_filter( 'pre_http_request', $count );
		Block_Index::reset();
		$other = PipelineKit::post( PipelineKit::block_post(), array( 'post_title' => 'Other post title XYZ' ) );
		$p     = get_post( PipelineKit::post( PipelineKit::hostile_blocks_post() ) );
		$text  = Text_Extractor::post_text( $p );
		remove_filter( 'pre_http_request', $count );
		remove_shortcode( 'dpwap_private_spy' );
		$this->assertSame( 0, $spy, 'shortcode callback never runs' );
		$this->assertSame( 0, $http, 'no HTTP (oEmbed)' );
		$this->assertStringContainsString( 'Safe intro text.', $text );
		$this->assertStringNotContainsString( 'PRIVATE OUTPUT', $text );
		$this->assertStringNotContainsString( 'Other post title XYZ', $text, 'Latest Posts is not rendered' );
		$this->assertStringNotContainsString( '<iframe', $text );
		$this->assertStringContainsString( '[[block:core/latest-posts]]', $text );
		$this->assertStringNotContainsString( '[gallery', $text );
		$this->assertGreaterThan( 0, $other );
	}
}
