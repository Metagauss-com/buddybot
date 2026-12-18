<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Triggers\PostHooks;

/**
 * Post hooks (JOB-030..033 acceptance, JOB-040 debounce).
 *
 * @covers-req JOB-030
 * @covers-req JOB-031
 * @covers-req JOB-032
 * @covers-req JOB-033
 * @covers-req JOB-040
 */
class PostHooksTest extends RunnerTestCase {

	private $repo;

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		$this->repo = new DigestRepository();
		PostHooks::set_services( $this->repo, new CronQueue() );
		PostHooks::register();
	}

	public function tear_down() {
		PostHooks::unregister();
		PostHooks::set_services( null, null );
		PostHooks::$applying = false;
		remove_all_filters( 'dpwap_ai_post_eligible' );
		_set_cron_array( array() );
		parent::tear_down();
	}

	private function row( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->repo->table()} WHERE post_id = %d", $id ), ARRAY_A );
	}

	public function test_five_saves_one_dirty_row_one_event() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => 'Body ' . $i ) );
		}
		$row = $this->row( $id );
		$this->assertSame( 'dirty', $row['status'] );
		$this->assertCount( 1, CronQueue::events( CronQueue::DIRTY ) );
	}

	public function test_query_budget_per_save() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		global $wpdb;
		$this->repo->table();
		$before = $wpdb->num_queries;
		$after  = get_post( $id );
		$prev   = clone $after;
		$after->post_content = 'changed';
		$q0 = $wpdb->num_queries;
		PostHooks::on_updated( $id, $after, $prev );
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $q0, 'one upsert plus at most one cron option write' );
		unset( $before );
	}

	public function test_ignores_unsupported_type_revision_and_filter_veto() {
		$id = self::factory()->post->create( array( 'post_type' => 'attachment', 'post_status' => 'publish' ) );
		$this->assertNull( $this->row( $id ) );
		add_filter( 'dpwap_ai_post_eligible', '__return_false' );
		$id2 = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertNull( $this->row( $id2 ) );
		remove_all_filters( 'dpwap_ai_post_eligible' );
		$id3 = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$rev = wp_save_post_revision( $id3 );
		if ( $rev ) {
			$r      = get_post( $rev );
			$before = clone $r;
			$r->post_content = 'x';
			PostHooks::on_updated( $rev, $r, $before );
			$this->assertNull( $this->row( $rev ) );
		}
		$this->assertSame( 'dirty', $this->row( $id3 )['status'] );
	}

	public function test_leaving_publish_excludes_and_applying_flag() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		$this->assertSame( 'excluded', $this->row( $id )['status'] );
		_set_cron_array( array() );
		PostHooks::$applying = true;
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'automator_apply', $this->row( $id )['dirty_reason'] );
		$this->assertSame( array(), CronQueue::events( CronQueue::DIRTY ), 'own apply schedules no follow-up' );
	}
}
