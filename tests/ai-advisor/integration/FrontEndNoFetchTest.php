<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Google\Page_Mapper;

/**
 * TST-041 guard for WP-10: a front-end boot constructs none of the fetch, mapping, pruning or
 * signals services and registers no mapping invalidation hook (only the rest_api_init bridge).
 *
 * @covers-req TST-041
 * @covers-req NFR-020
 */
class FrontEndNoFetchTest extends \WP_UnitTestCase {

	public function test_front_boot_builds_nothing_and_hooks_nothing() {
		$ids   = array( 'query_filter', 'page_mapper', 'page_resolver', 'snapshot_writer', 'fetch_job', 'pruner', 'detectors', 'signals' );
		$built = array();
		Page_Mapper::unregister_invalidation_hooks();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		$c = Bootstrap::container();
		foreach ( $ids as $id ) {
			$this->assertTrue( $c->has( $id ), $id );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		$this->assertSame( array(), $built );
		$this->assertFalse( has_action( 'post_updated', array( Page_Mapper::class, 'on_post_updated' ) ) );
		$this->assertFalse( has_action( 'delete_post', array( Page_Mapper::class, 'on_delete_post' ) ) );
		$this->assertFalse( has_action( 'init', array( Page_Mapper::class, 'register_invalidation_hooks' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( Page_Mapper::class, 'register_invalidation_hooks' ) ) );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}

	public function test_admin_boot_registers_invalidation_hooks() {
		Page_Mapper::unregister_invalidation_hooks();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
		$this->assertFalse( has_action( 'post_updated', array( Page_Mapper::class, 'on_post_updated' ) ), 'deferred to init' );
		$this->assertNotFalse( has_action( 'init', array( Page_Mapper::class, 'register_invalidation_hooks' ) ) );
		remove_action( 'init', array( Page_Mapper::class, 'register_invalidation_hooks' ) );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}
}
