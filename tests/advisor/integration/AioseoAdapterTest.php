<?php
namespace BuddyBot\Advisor\Tests\Integration;

use AIOSEO\Plugin\Common\Models\Post as AioseoPost;
use BuddyBot\Advisor\Seo\AioseoAdapter;

/**
 * AIOSEO through its model API only (WP-16b).
 *
 * @covers-req SUG-112
 * @covers-req TST-034
 */
class AioseoAdapterTest extends \WP_UnitTestCase {

	public function test_without_model_class_nothing_supported() {
		$a = new AioseoAdapter(
			static function () {
				return true;
			},
			'\\AIOSEO\\Plugin\\Common\\Models\\Missing'
		);
		$this->assertFalse( $a->supports( 'seo_title' ) );
		$this->assertFalse( $a->set( 1, 'seo_title', 'X' ) );
		$this->assertFalse( ( new AioseoAdapter() )->is_active() );
	}

	public function test_writes_through_model_save_post() {
		require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';
		$a   = new AioseoAdapter(
			static function () {
				return true;
			}
		);
		$pid = self::factory()->post->create();
		$this->assertTrue( $a->supports( 'seo_title' ) );
		$this->assertFalse( $a->supports( 'slug' ) );
		$this->assertTrue( $a->set( $pid, 'seo_title', '<i>Widget</i> care' ) );
		$this->assertTrue( $a->set( $pid, 'meta_description', 'How to care for widgets.' ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'widget care' ) );
		$this->assertSame( 'Widget care', AioseoPost::$rows[ $pid ]['title'] );
		$this->assertSame( 'How to care for widgets.', $a->get( $pid, 'meta_description' ) );
		$this->assertSame( 'widget care', AioseoPost::$rows[ $pid ]['focus_keyword'] );
		$this->assertNull( AioseoPost::$rows[ $pid ]['keyphrases'] );
		$this->assertSame( 'Widget care', get_post_meta( $pid, '_aioseo_title', true ) );
	}

	private function adapter() {
		require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';
		return new AioseoAdapter(
			static function () {
				return true;
			}
		);
	}

	/** WP-16b2 M1: focus keyphrase goes to the canonical focus_keyword column; legacy JSON synced. */
	public function test_focus_keyword_column_is_canonical() {
		$a   = $this->adapter();
		$pid = self::factory()->post->create();
		AioseoPost::savePost(
			$pid,
			array(
				'focus_keyword' => 'aio kw',
				'keyphrases'    => array( 'focus' => array( 'keyphrase' => 'aio kw', 'score' => 50 ) ),
			)
		);
		$this->assertSame( 'aio kw', $a->get( $pid, 'focus_keyphrase' ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'new kw' ) );
		$this->assertSame( 'new kw', AioseoPost::getPost( $pid )->focus_keyword );
		$this->assertSame( 'new kw', get_post_meta( $pid, '_aioseo_focus_keyword', true ) );
		$k = json_decode( AioseoPost::$rows[ $pid ]['keyphrases'], true );
		$this->assertSame( 'new kw', $k['focus']['keyphrase'] );
		$this->assertSame( 50, $k['focus']['score'] );
		// Undo restores the exact old value.
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'aio kw' ) );
		$this->assertSame( 'aio kw', AioseoPost::getPost( $pid )->focus_keyword );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', '' ) );
		$this->assertNull( AioseoPost::getPost( $pid )->focus_keyword );
		$this->assertSame( '', $a->get( $pid, 'focus_keyphrase' ) );
	}

	/** WP-16b2 M1: legacy JSON read only while the column is empty; length capped at 255. */
	public function test_legacy_json_fallback_and_cap() {
		$a   = $this->adapter();
		$pid = self::factory()->post->create();
		AioseoPost::$rows[ $pid ] = array(
			'post_id'    => $pid,
			'keyphrases' => wp_json_encode( array( 'focus' => array( 'keyphrase' => 'legacy kw' ) ) ),
		);
		$this->assertSame( 'legacy kw', $a->get( $pid, 'focus_keyphrase' ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', str_repeat( 'k', 300 ) ) );
		$this->assertSame( 255, strlen( AioseoPost::getPost( $pid )->focus_keyword ) );
	}

	/** WP-16b2 M2: title and description mirrored to the _aioseo_* post meta, undo restores them. */
	public function test_title_description_meta_mirror() {
		$a   = $this->adapter();
		$pid = self::factory()->post->create();
		AioseoPost::savePost( $pid, array( 'title' => 'AIO Title', 'description' => 'AIO desc' ) );
		$this->assertTrue( $a->set( $pid, 'seo_title', 'New Title' ) );
		$this->assertTrue( $a->set( $pid, 'meta_description', 'New desc' ) );
		$this->assertSame( 'New Title', get_post_meta( $pid, '_aioseo_title', true ) );
		$this->assertSame( 'New desc', get_post_meta( $pid, '_aioseo_description', true ) );
		$this->assertTrue( $a->set( $pid, 'seo_title', 'AIO Title' ) );
		$this->assertTrue( $a->set( $pid, 'meta_description', 'AIO desc' ) );
		$this->assertSame( 'AIO Title', AioseoPost::getPost( $pid )->title );
		$this->assertSame( 'AIO desc', get_post_meta( $pid, '_aioseo_description', true ) );
	}

	public function test_no_wpdb_in_seo_folder() {
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/Seo/*.php' ) as $file ) {
			$this->assertStringNotContainsString( '$wpdb', file_get_contents( $file ), basename( $file ) );
		}
	}
}
