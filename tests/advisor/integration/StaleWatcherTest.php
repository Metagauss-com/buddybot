<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Suggestions\Stale_Watcher;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * @covers-req SUG-071
 */
class StaleWatcherTest extends SuggestionsTestCase {

	public function set_up() {
		parent::set_up();
		Stale_Watcher::set_repository( $this->repo );
		Stale_Watcher::register();
	}

	public function tear_down() {
		Stale_Watcher::set_repository( null );
		parent::tear_down();
	}

	public function test_post_update_flags_open_rows_with_one_query_and_no_status_change() {
		$pid  = ApplyKit::post( 'block' );
		$open = ApplyKit::insert( $pid, array( ApplyKit::op( 'delete_block', ApplyKit::leaf( $pid, '2' ) ) ) );
		$done = ApplyKit::insert( $pid, array( ApplyKit::op( 'delete_block', ApplyKit::leaf( $pid, '1' ) ) ), array( 'query' => 'seal checks', 'title' => 'Seal checks', 'over' => array( 'status' => 'applied' ) ) );
		$this->assertSame( Stale_Watcher::PRIORITY, has_action( 'post_updated', array( Stale_Watcher::class, 'on_updated' ) ) );

		global $wpdb;
		$before        = get_post( $pid );
		$after         = clone $before;
		$after->post_content .= "\n\n<!-- wp:paragraph -->\n<p>New.</p>\n<!-- /wp:paragraph -->";
		$q             = $wpdb->num_queries;
		Stale_Watcher::on_updated( $pid, $after, $before );
		$this->assertSame( 1, $wpdb->num_queries - $q );
		$this->assertSame( 1, $this->repo->find( $open )['needs_recheck'] );
		$this->assertSame( 0, $this->repo->find( $done )['needs_recheck'] );
		$this->assertSame( 'proposed', $this->repo->find( $open )['status'] );
		$this->assertSame( 'applied', $this->repo->find( $done )['status'] );

		$q = $wpdb->num_queries;
		Stale_Watcher::on_updated( $pid, $before, clone $before );
		$this->assertSame( 0, $wpdb->num_queries - $q );
		$this->assertSame( array(), $this->audits() );
	}

	public function test_real_update_through_core() {
		$pid = ApplyKit::post( 'classic' );
		$id  = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '0' ), '<p>x</p>' ) ) );
		wp_update_post(
			array(
				'ID'         => $pid,
				'post_title' => 'Changed title',
			)
		);
		$this->assertSame( 1, $this->repo->find( $id )['needs_recheck'] );
		$this->assertSame( array( array( 'id' => $id, 'status' => 'proposed' ) ), $this->repo->open_for_post( $pid ) );
	}
}
