<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;

/**
 * TST-041 guard: a front-end request with no module event builds no logger and runs no log query.
 *
 * @covers-req TST-041
 */
class FrontEndNoLoggerTest extends \WP_UnitTestCase {

	private $queries = array();

	public function capture( $q ) {
		$this->queries[] = $q;
		return $q;
	}

	public function test_front_boot_constructs_no_logger() {
		$built = 0;
		Bootstrap::reset_for_tests();
		add_filter( 'query', array( $this, 'capture' ) );
		Bootstrap::run( 'front' );
		$real = Bootstrap::container();
		$real->set(
			'logger',
			function () use ( &$built ) {
				++$built;
				return null;
			}
		);
		do_action( 'wp_loaded' );
		remove_filter( 'query', array( $this, 'capture' ) );
		$this->assertSame( 0, $built );
		foreach ( $this->queries as $q ) {
			$this->assertStringNotContainsString( 'dpwap_ai_log', $q );
		}
		$this->assertNotFalse( has_action( 'dpwap_ai_security_event' ) );
		$this->assertNotFalse( has_action( 'dpwap_ai_http_response' ) );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}
}
