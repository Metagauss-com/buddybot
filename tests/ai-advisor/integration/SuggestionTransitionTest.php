<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

class SuggestionTransitionTest extends RealTablesTestCase {

	/** @var SuggestionRepository */
	private $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new SuggestionRepository();
	}

	private function row( $key, array $extra = array() ) {
		return $extra + array(
			'run_id'        => 1,
			'plan_item_key' => $key,
			'post_id'       => 42,
			'type'          => 'edit_existing',
			'fp_exact'      => sha1( $key ),
			'payload'       => array( 'ops' => array( array( 'op_id' => 'a', 'op' => 'replace' ) ) ),
			'priority'      => 5,
		);
	}

	/**
	 * @covers-req DAT-124
	 */
	public function test_compare_and_set_transition() {
		$id = $this->repo->insert( $this->row( 'k1' ) );
		$this->assertTrue( $this->repo->transition( $id, 'proposed', 'accepted' ) );
		$this->assertFalse( $this->repo->transition( $id, 'proposed', 'accepted' ) );
		$this->assertSame( 'accepted', $this->repo->find( $id )['status'] );
	}

	public function test_insert_is_idempotent_on_run_and_plan_item() {
		$a = $this->repo->insert( $this->row( 'k1' ) );
		$b = $this->repo->insert( $this->row( 'k1', array( 'title' => 'other' ) ) );
		$this->assertSame( $a, $b );
		$this->assertSame( 1, $this->repo->count_rows() );
		$row = $this->repo->find( $a );
		$this->assertSame( 42, $row['post_id'] );
		$this->assertSame( 'op_id', array_keys( $row['payload']['ops'][0] )[0] );
	}

	public function test_has_open_for_fingerprint() {
		$id = $this->repo->insert( $this->row( 'k1' ) );
		$this->assertTrue( $this->repo->has_open_for_fingerprint( 42, sha1( 'k1' ) ) );
		$this->assertFalse( $this->repo->has_open_for_fingerprint( 43, sha1( 'k1' ) ) );
		$this->assertTrue( $this->repo->transition( $id, 'proposed', 'accepted' ) );
		$this->assertTrue( $this->repo->transition( $id, 'accepted', 'applied', array( 'applied_gmt' => Clock::now_gmt(), 'decided_by' => 3 ) ) );
		$this->assertFalse( $this->repo->has_open_for_fingerprint( 42, sha1( 'k1' ) ) );
	}

	public function test_invalid_status_throws() {
		$id = $this->repo->insert( $this->row( 'k1' ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->transition( $id, 'proposed', 'done' );
	}

	public function test_list_filters_orderby_allow_list_and_counts() {
		$a = $this->repo->insert( $this->row( 'a', array( 'priority' => 1 ) ) );
		$b = $this->repo->insert( $this->row( 'b', array( 'priority' => 9 ) ) );
		$c = $this->repo->insert( $this->row( 'c', array( 'priority' => 5, 'type' => 'new_post', 'post_id' => 0 ) ) );
		$this->repo->transition( $c, 'proposed', 'needs_input' );
		$this->assertSame( array( $b, $a ), array_column( $this->repo->list( array( 'status' => array( 'proposed' ) ), 'priority', 'DESC', 10, 0 ), 'id' ) );
		// Unknown orderby falls back to priority; injection attempt is ignored.
		$this->assertSame( array( $b, $c, $a ), array_column( $this->repo->list( array(), 'id; DROP TABLE x', 'desc', 10, 0 ), 'id' ) );
		$this->assertSame( array( $a, $b, $c ), array_column( $this->repo->list( array(), 'id', 'ASC', 10, 0 ), 'id' ) );
		$this->assertSame( array( $c ), array_column( $this->repo->list( array( 'type' => 'new_post' ), 'id', 'ASC', 10, 0 ), 'id' ) );
		$this->assertSame( array( $b ), array_column( $this->repo->list( array(), 'id', 'ASC', 1, 1 ), 'id' ) );
		$this->assertSame( array(), $this->repo->list( array( 'status' => array( 'bogus' ) ), 'id', 'ASC', 10, 0 ) );
		$counts = $this->repo->count_by_status();
		$this->assertSame( array( 'needs_input' => 1, 'proposed' => 2 ), array_intersect_key( $counts, array( 'needs_input' => 1, 'proposed' => 1 ) ) );
		$this->repo->transition( $a, 'proposed', 'expired' );
		$this->assertSame( 1, $this->repo->count_by_status()['expired'] ); // Bumped by the write.
	}

	/**
	 * @covers-req DAT-123
	 */
	public function test_oversize_json_rejected() {
		$this->expectException( \LengthException::class );
		$this->repo->insert( $this->row( 'big', array( 'payload' => str_repeat( 'x', 2097153 ) ) ) );
	}

	public function test_null_old_payloads_and_privacy() {
		Clock::freeze( strtotime( '2026-01-01 00:00:00 UTC' ) );
		$a = $this->repo->insert( $this->row( 'a', array( 'decided_by' => 9 ) ) );
		$this->repo->transition( $a, 'proposed', 'discarded_idea', array( 'decided_by' => 9 ) );
		$b = $this->repo->insert( $this->row( 'b', array( 'undo_snapshot' => array( 'x' => 1 ) ) ) );
		$this->repo->transition( $b, 'proposed', 'accepted' );
		$this->repo->transition( $b, 'accepted', 'applied', array( 'applied_gmt' => Clock::now_gmt() ) );
		Clock::freeze( null );
		$this->assertSame( 2, $this->repo->null_old_payloads( '2026-02-01 00:00:00' ) );
		$this->assertNull( $this->repo->find( $a )['payload'] );
		$this->assertNull( $this->repo->find( $b )['undo_snapshot'] );
		$this->assertNotNull( $this->repo->find( $b )['payload'] );
		$this->assertCount( 1, $this->repo->user_refs( 9, 10, 0 ) );
		$this->assertSame( 1, $this->repo->anonymise_user( 9 ) );
		$this->assertSame( 0, $this->repo->find( $a )['decided_by'] );
	}
}
