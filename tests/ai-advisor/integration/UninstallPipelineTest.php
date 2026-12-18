<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Uninstaller;

/**
 * WP-13a names on uninstall: voice options and pipeline post meta go with the delete-data flag;
 * old `buddybot*` data is never touched.
 *
 * @covers-req TST-046
 * @covers-req PIP-052
 */
class UninstallPipelineTest extends RealTablesTestCase {

	private $post;

	private function seed( $flag ) {
		$this->assertTrue( Migrator::ensure() );
		update_option( Uninstaller::DELETE_DATA, $flag );
		add_option( 'dpwap_ai_voice_default', array( 'version' => 1 ), '', false );
		add_option( 'dpwap_ai_voice_en-gb', array( 'version' => 2 ), '', false );
		$this->post = self::factory()->post->create();
		update_post_meta( $this->post, Options::POST_META_QUARANTINE, array( 'stage' => 'digest' ) );
		update_post_meta( $this->post, Options::POST_META_BUILDER, array( 'builder' => '' ) );
		update_post_meta( $this->post, 'buddybot_keep', 'x' );
		update_option( 'buddybot_wp13_keep', 'x' );
	}

	public function tear_down() {
		delete_option( 'buddybot_wp13_keep' );
		delete_option( 'dpwap_ai_voice_default' );
		delete_option( 'dpwap_ai_voice_en-gb' );
		parent::tear_down();
	}

	public function test_flag_off_keeps_voice_profiles() {
		$this->seed( '0' );
		Uninstaller::purge_site();
		wp_cache_flush();
		$this->assertNotFalse( get_option( 'dpwap_ai_voice_default' ) );
		$this->assertNotSame( '', get_post_meta( $this->post, Options::POST_META_QUARANTINE, true ) );
		$this->assertSame( 'x', get_option( 'buddybot_wp13_keep' ) );
	}

	public function test_flag_on_removes_voice_profiles_and_pipeline_meta() {
		$this->seed( '1' );
		Uninstaller::purge_site();
		wp_cache_flush();
		$this->assertFalse( get_option( 'dpwap_ai_voice_default' ) );
		$this->assertFalse( get_option( 'dpwap_ai_voice_en-gb' ) );
		$this->assertSame( '', get_post_meta( $this->post, Options::POST_META_QUARANTINE, true ) );
		$this->assertSame( '', get_post_meta( $this->post, Options::POST_META_BUILDER, true ) );
		$this->assertSame( 'x', get_post_meta( $this->post, 'buddybot_keep', true ) );
		$this->assertSame( 'x', get_option( 'buddybot_wp13_keep' ) );
	}
}
