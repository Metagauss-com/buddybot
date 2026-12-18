<?php
namespace BuddyBot\Advisor\Tests\Integration;

class SmokeTest extends \WP_UnitTestCase {

	public function test_wordpress_loaded() {
		$this->assertTrue( function_exists( 'add_action' ) );
		$this->assertNotEmpty( get_bloginfo( 'version' ) );
	}

	public function test_http_is_blocked_without_fixture() {
		$result = wp_remote_get( 'https://example.com' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'dpwap_ai_test_network_blocked', $result->get_error_code() );
	}
}
