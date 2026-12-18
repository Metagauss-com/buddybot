<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Support\Capabilities;

/**
 * @covers-req NFR-001
 * @covers-req JOB-400
 */
class CapabilitiesIntegrationTest extends \WP_UnitTestCase {

	private function caps_of( $role ) {
		$u = self::factory()->user->create( array( 'role' => $role ) );
		return array(
			user_can( $u, Capabilities::MANAGE ),
			user_can( $u, Capabilities::REVIEW ),
			user_can( $u, Capabilities::SECRETS ),
		);
	}

	public function test_role_matrix_and_review_filter() {
		global $wpdb;
		$roles_before = get_option( $wpdb->prefix . 'user_roles' );
		$this->assertSame( array( true, true, true ), $this->caps_of( 'administrator' ) );
		foreach ( array( 'editor', 'author', 'subscriber' ) as $role ) {
			$this->assertSame( array( false, false, false ), $this->caps_of( $role ), $role );
		}
		$cb = function ( $c, $ctx ) {
			return 'review' === $ctx ? 'edit_others_posts' : $c;
		};
		add_filter( 'dpwap_ai_capability', $cb, 10, 2 );
		$this->assertSame( array( false, true, false ), $this->caps_of( 'editor' ) );
		remove_filter( 'dpwap_ai_capability', $cb, 10 );
		$this->assertSame( $roles_before, get_option( $wpdb->prefix . 'user_roles' ) );
	}

	/**
	 * @group multisite
	 */
	public function test_super_admin_passes() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'multisite only' );
		}
		$u = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		grant_super_admin( $u );
		$this->assertTrue( user_can( $u, Capabilities::SECRETS ) );
		$this->assertTrue( user_can( $u, Capabilities::MANAGE ) );
		$this->assertTrue( user_can( $u, Capabilities::REVIEW ) );
	}
}
