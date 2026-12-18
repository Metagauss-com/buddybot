<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Support\Clock;

class DiscardRetentionTest extends RealTablesTestCase {

	/** @var DiscardRepository */
	private $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new DiscardRepository();
	}

	/**
	 * @covers-req DAT-060
	 * @covers-req TST-057
	 */
	public function test_expiry_per_scope_and_purge_never_returns_active_permanent() {
		$t0 = strtotime( '2026-01-01 00:00:00 UTC' );
		Clock::freeze( $t0 );
		$v = $this->repo->insert( array( 'scope' => 'variant', 'post_id' => 1, 'type' => 'edit_existing', 'fp_exact' => sha1( 'v' ), 'created_by' => 4 ) );
		$i = $this->repo->insert( array( 'scope' => 'idea', 'post_id' => 1, 'type' => 'edit_existing', 'fp_exact' => sha1( 'i' ), 'fp_topic' => sha1( 'topic' ) ) );
		$p = $this->repo->insert( array( 'scope' => 'permanent', 'post_id' => 0, 'type' => 'new_post', 'fp_exact' => sha1( 'p' ), 'fp_topic' => sha1( 'ptopic' ) ) );
		$this->assertSame( '2026-04-01 00:00:00', $this->repo->find( $v )['expires_gmt'] );
		$this->assertSame( '2027-01-01 00:00:00', $this->repo->find( $i )['expires_gmt'] );
		$this->assertNull( $this->repo->find( $p )['expires_gmt'] );
		$this->assertCount( 2, $this->repo->active_for_post( 1 ) );

		// Matching: exact key, topic with same type, permanent topic with any type.
		$this->assertSame( array( $i ), array_column( $this->repo->find_matches( 1, 'edit_existing', sha1( 'i' ), '' ), 'id' ) );
		$this->assertSame( array( $i ), array_column( $this->repo->find_matches( 9, 'edit_existing', '', sha1( 'topic' ) ), 'id' ) );
		$this->assertSame( array(), $this->repo->find_matches( 9, 'new_post', '', sha1( 'topic' ) ) );
		$this->assertSame( array( $p ), array_column( $this->repo->find_matches( 9, 'edit_existing', '', sha1( 'ptopic' ) ), 'id' ) );

		// Ten years later only the permanent row survives purge.
		$far = gmdate( 'Y-m-d H:i:s', $t0 + 3650 * DAY_IN_SECONDS );
		$ids = $this->repo->purge_ids( $far );
		$this->assertSame( array( $v, $i ), $ids );
		$this->assertNotContains( $p, $ids );

		// After 100 days the variant is expired and does not match.
		Clock::freeze( $t0 + 100 * DAY_IN_SECONDS );
		$this->assertSame( array(), $this->repo->find_matches( 1, 'edit_existing', sha1( 'v' ), '' ) );
		$this->assertSame( array( $v ), $this->repo->purge_ids( Clock::now_gmt() ) );
	}

	public function test_restored_rows_purged_only_after_30_days() {
		$t0 = strtotime( '2026-01-01 00:00:00 UTC' );
		Clock::freeze( $t0 );
		$p = $this->repo->insert( array( 'scope' => 'permanent', 'post_id' => 3, 'type' => 'edit_existing', 'fp_exact' => sha1( 'p' ) ) );
		$this->assertTrue( $this->repo->restore( $p ) );
		$this->assertFalse( $this->repo->restore( $p ) );
		$this->assertSame( array(), $this->repo->find_matches( 3, 'edit_existing', sha1( 'p' ), '' ) );
		$this->assertSame( array(), $this->repo->purge_ids( gmdate( 'Y-m-d H:i:s', $t0 + 29 * DAY_IN_SECONDS ) ) );
		$this->assertSame( array( $p ), $this->repo->purge_ids( gmdate( 'Y-m-d H:i:s', $t0 + 31 * DAY_IN_SECONDS ) ) );
		// Re-discarding clears the restore.
		$this->assertSame( $p, $this->repo->insert( array( 'scope' => 'permanent', 'post_id' => 3, 'type' => 'edit_existing', 'fp_exact' => sha1( 'p' ) ) ) );
		$this->assertNull( $this->repo->find( $p )['restored_gmt'] );
		$this->assertSame( array(), $this->repo->purge_ids( gmdate( 'Y-m-d H:i:s', $t0 + 3650 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 1, $this->repo->delete_for_post( 3 ) );
		$this->assertSame( 0, $this->repo->delete_for_post( 0 ) );
	}

	public function test_privacy_helpers_and_bad_scope() {
		$this->repo->insert( array( 'scope' => 'idea', 'post_id' => 1, 'fp_exact' => 'x', 'created_by' => 5 ) );
		$this->assertCount( 1, $this->repo->user_refs( 5, 10, 0 ) );
		$this->assertSame( 1, $this->repo->anonymise_user( 5 ) );
		$this->assertSame( array(), $this->repo->user_refs( 5, 10, 0 ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->insert( array( 'scope' => 'forever' ) );
	}
}
