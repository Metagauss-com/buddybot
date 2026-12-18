<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Core kses for users without unfiltered_html, never escalated (NFR-008).
 *
 * @covers-req NFR-008
 * @covers-req SUG-052
 */
class ApplyKsesTest extends ApplyTestCase {

	public function test_editor_without_unfiltered_html_gets_kses_warning() {
		$cap = static function ( $v, $ctx ) {
			return 'review' === $ctx ? 'edit_others_posts' : $v;
		};
		add_filter( 'bbai_capability', $cap, 10, 2 );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$pid    = PipelineKit::post( "<!-- wp:paragraph -->\n<p>Old words here.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n<iframe src=\"https://example.test/embed\"></iframe>\n<!-- /wp:html -->", array( 'post_author' => $editor ) );
		Block_Index::reset();
		$ops    = array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '0' ), '<p>Plain words.</p>' ) );
		$id     = ApplyKit::insert( $pid, $ops );
		$no_html = static function ( $caps ) {
			$caps['unfiltered_html'] = false;
			return $caps;
		};
		add_filter( 'user_has_cap', $no_html );
		wp_set_current_user( $editor );
		kses_init_filters();
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $editor );
		$still = current_user_can( 'unfiltered_html' );
		kses_remove_filters();
		remove_filter( 'bbai_capability', $cap, 10 );
		remove_filter( 'user_has_cap', $no_html );
		$this->assertIsArray( $res );
		$this->assertContains( 'kses_changed', $res['warnings'] );
		$this->assertContains( 'AI-APL-011', $this->errors( 'warning' ) );
		$this->assertStringNotContainsString( '<iframe', get_post( $pid )->post_content );
		$this->assertStringContainsString( 'Plain words.', get_post( $pid )->post_content );
		$this->assertFalse( $still, 'never escalated' );
	}
}
