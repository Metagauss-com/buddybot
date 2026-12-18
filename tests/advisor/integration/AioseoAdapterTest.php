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

	public function test_writes_through_model_save() {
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
		$this->assertSame( 'widget care', json_decode( AioseoPost::$rows[ $pid ]['keyphrases'], true )['focus']['keyphrase'] );
		$this->assertSame( 3, AioseoPost::$saves );
		$this->assertSame( array(), get_post_meta( $pid, '_aioseo_title' ) );
	}

	public function test_no_wpdb_in_seo_folder() {
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/Seo/*.php' ) as $file ) {
			$this->assertStringNotContainsString( '$wpdb', file_get_contents( $file ), basename( $file ) );
		}
	}
}
