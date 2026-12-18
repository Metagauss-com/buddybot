<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';

use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\Doubles\SeoKit;

/**
 * Stage-5 inputs list the writable fields (WP-16b).
 *
 * @covers-req SUG-115
 */
class WritableFieldsTest extends \WP_UnitTestCase {

	public function tear_down() {
		SeoKit::clear();
		parent::tear_down();
	}

	private function facts() {
		$d = new DigestRepository();
		return ( new Generation_Inputs( new RunRepository(), $d, new Voice_Profile( $d ) ) )->site_facts( 'en' );
	}

	public function test_fields_for_yoast_and_none() {
		$this->assertSame( array( 'title', 'excerpt', 'image_alt' ), $this->facts()['writable_fields'] );
		SeoKit::activate( 'yoast' );
		$this->assertSame( array( 'title', 'excerpt', 'image_alt', 'seo_title', 'meta_description', 'focus_keyphrase' ), $this->facts()['writable_fields'] );
		$this->assertSame( 'en', $this->facts()['language'] );
	}
}
