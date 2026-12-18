<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Apply\NewPostCreator;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\SeoKit;

/**
 * SEO fields of approved new drafts (WP-16b).
 *
 * @covers-req SUG-060
 * @covers-req SUG-113
 * @covers-req TST-034
 */
class NewPostSeoTest extends ApplyTestCase {

	public function set_up() {
		parent::set_up();
		$creator     = new NewPostCreator( $this->repo, $this->machine, $this->lock, $this->log );
		$this->apply = new ApplyService( $this->repo, $this->machine, new OpExecutor(), $this->lock, $this->log, fn() => $creator );
	}

	public function tear_down() {
		SeoKit::clear();
		parent::tear_down();
	}

	private function row() {
		return ApplyKit::plain(
			'new_post',
			array(
				'payload' => array(
					'post' => array(
						'title'            => 'Storing widgets',
						'blocks_html'      => "<!-- wp:paragraph -->\n<p>Keep widgets dry.</p>\n<!-- /wp:paragraph -->",
						'status'           => 'draft',
						'seo_title'        => 'Widget storage guide',
						'meta_description' => 'Keep widgets dry and safe.',
					),
				),
			)
		);
	}

	public function test_new_draft_gets_seo_fields_via_adapter() {
		SeoKit::activate( 'yoast' );
		$res = $this->apply->apply( $this->row(), array(), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( array(), $res['seo_pending'] );
		$this->assertSame( 'Widget storage guide', get_post_meta( $res['post_id'], '_yoast_wpseo_title', true ) );
		$this->assertSame( 'Keep widgets dry and safe.', get_post_meta( $res['post_id'], '_yoast_wpseo_metadesc', true ) );
	}

	public function test_adapter_failure_is_warning_and_post_kept() {
		SeoKit::activate( 'yoast', true );
		$res = $this->apply->apply( $this->row(), array(), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertContains( 'seo_failed', $res['warnings'] );
		$this->assertSame( array( 'seo_title', 'meta_description' ), $res['seo_pending'] );
		$this->assertSame( 'draft', get_post( $res['post_id'] )->post_status );
	}

	public function test_no_adapter_leaves_fields_pending() {
		$res = $this->apply->apply( $this->row(), array(), array(), $this->admin );
		$this->assertSame( array( 'seo_title', 'meta_description' ), $res['seo_pending'] );
		$this->assertNotContains( 'seo_failed', $res['warnings'] );
		$this->assertSame( array(), get_post_meta( $res['post_id'], '_yoast_wpseo_title' ) );
	}
}
