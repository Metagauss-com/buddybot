<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;

class PageMapSnapshotDigestTest extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
	}

	/**
	 * @covers-req DAT-042
	 * @covers-req DAT-086
	 */
	public function test_page_map_upsert_cache_and_invalidation() {
		$repo = new PageMapRepository();
		$hash = sha1( 'https://example.org/a/' );
		Clock::freeze( strtotime( '2026-01-01 00:00:00 UTC' ) );
		$id = $repo->upsert( array( 'url_hash' => $hash, 'url' => 'https://example.org/a/', 'post_id' => 5, 'status' => 'mapped', 'resolver' => 'url_to_postid' ) );
		$this->assertGreaterThan( 0, $id );
		$row = $repo->find_by_hash( $hash );
		$this->assertSame( 5, $row['post_id'] );
		$this->assertSame( '2026-01-01 00:00:00', $row['first_seen_gmt'] );

		Clock::freeze( strtotime( '2026-02-01 00:00:00 UTC' ) );
		$id2 = $repo->upsert( array( 'url_hash' => $hash, 'url' => 'https://example.org/a/', 'post_id' => 6, 'status' => 'mapped' ) );
		$this->assertSame( $id, $id2 );
		$row = $repo->find_by_hash( $hash ); // Cache bumped by the write: fresh data.
		$this->assertSame( 6, $row['post_id'] );
		$this->assertSame( '2026-01-01 00:00:00', $row['first_seen_gmt'] );
		$this->assertSame( '2026-02-01 00:00:00', $row['last_seen_gmt'] );

		$this->assertNull( $repo->find_by_hash( sha1( 'nope' ) ) );
		$this->assertSame( 1, $repo->mark_recheck_for_post( 6 ) );
		$this->assertCount( 1, $repo->due_for_recheck( 10 ) );
		$this->assertSame( 1, $repo->mark_gone( 6 ) );
		$row = $repo->find( $id );
		$this->assertSame( 'gone', $row['status'] );
		$this->assertSame( 0, $row['post_id'] );
		$this->assertSame( array(), $repo->due_for_recheck( 10 ) );

		Clock::freeze( strtotime( '2026-04-01 00:00:00 UTC' ) );
		$this->assertSame( array( $id ), $repo->prune_ids( '2025-01-01 00:00:00' ) );

		$this->expectException( \InvalidArgumentException::class );
		$repo->upsert( array( 'url_hash' => $hash, 'url' => 'x', 'status' => 'bogus' ) );
	}

	public function test_page_map_prune_keeps_referenced_rows() {
		$repo = new PageMapRepository();
		Clock::freeze( strtotime( '2025-01-01 00:00:00 UTC' ) );
		$a = $repo->upsert( array( 'url_hash' => sha1( 'a' ), 'url' => 'a' ) );
		$b = $repo->upsert( array( 'url_hash' => sha1( 'b' ), 'url' => 'b' ) );
		( new SnapshotRepository() )->upsert_many( array( array( 'source' => 'gsc', 'period_start' => '2025-01-06', 'period_end' => '2025-01-12', 'page_id' => $b, 'row_kind' => 'page' ) ) );
		Clock::freeze( null );
		$this->assertSame( array( $a ), $repo->prune_ids( '2025-06-01 00:00:00' ) );
	}

	/**
	 * @covers-req DAT-021
	 */
	public function test_snapshot_upsert_many_is_idempotent_and_chunked() {
		$repo = new SnapshotRepository();
		$rows = array();
		for ( $i = 0; $i < 450; $i++ ) {
			$rows[] = array(
				'source'       => 'gsc',
				'period_start' => '2026-01-05',
				'period_end'   => '2026-01-11',
				'page_id'      => 1,
				'post_id'      => 10,
				'query_hash'   => sha1( 'q' . $i ),
				'query'        => 'q' . $i,
				'clicks'       => $i,
				'impressions'  => 10 * $i,
				'ctr'          => 0.1,
				'position'     => 3.456,
			);
		}
		$this->assertSame( 450, $repo->upsert_many( $rows ) );
		$this->assertSame( 450, $repo->count_rows() );
		$rows[0]['clicks'] = 999;
		$this->assertSame( 450, $repo->upsert_many( $rows ) );
		$this->assertSame( 450, $repo->count_rows() );
		$got = $repo->rows_for_post( 10, '2026-01-01', '2026-01-31', 'gsc' );
		$this->assertCount( 450, $got );
		$this->assertSame( 999, $got[0]['clicks'] );
		$this->assertSame( '3.46', $got[0]['position'] );
		$this->assertSame( '0.100000', $got[0]['ctr'] );
		$this->assertSame( array(), $repo->rows_for_post( 10, '2026-01-01', '2026-01-31', 'ga4' ) );
		$repo->upsert_many( array( array( 'source' => 'ga4', 'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'post_id' => 10, 'row_kind' => 'page', 'extra' => array( 'sessions' => 5 ) ) ) );
		$ga4 = $repo->rows_for_post( 10, '2026-01-01', '2026-01-31', 'ga4' );
		$this->assertSame( array( 'sessions' => 5 ), $ga4[0]['extra'] );
		$this->assertCount( 451, $repo->prune_ids_older_than( '2026-02-01', 1000 ) );
		$this->assertSame( 0, count( $repo->prune_ids_older_than( '2026-01-01' ) ) );

		$this->expectException( \InvalidArgumentException::class );
		$repo->upsert_many( array( array( 'source' => 'nope', 'period_start' => '2026-01-05', 'period_end' => '2026-01-11' ) ) );
	}

	/**
	 * @covers-req DAT-033
	 */
	public function test_digest_lifecycle() {
		$repo = new DigestRepository();
		Clock::freeze( strtotime( '2026-01-01 00:00:00 UTC' ) );
		$repo->mark_dirty( 11, 'new' );
		Clock::freeze( strtotime( '2026-01-02 00:00:00 UTC' ) );
		$repo->mark_dirty( 12, 'updated' );
		$dirty = $repo->list_dirty( 10 );
		$this->assertSame( array( 11, 12 ), array_column( $dirty, 'post_id' ) );

		$repo->save( 11, array( 'status' => 'fresh', 'content_hash' => str_repeat( 'a', 64 ), 'digest_version' => 'v1.1', 'digest_json' => array( 'topic' => 'x', 'main_keywords' => array( 'a' ) ), 'word_count' => 321 ) );
		$row = $repo->find( 11 );
		$this->assertSame( 'fresh', $row['status'] );
		$this->assertSame( 321, $row['word_count'] );
		$this->assertSame( array( 'topic' => 'x', 'main_keywords' => array( 'a' ) ), $row['digest_json'] );
		$this->assertSame( 11, $repo->find_by_content_key( str_repeat( 'a', 64 ), 'v1.1', 12 )['post_id'] );
		$this->assertNull( $repo->find_by_content_key( str_repeat( 'a', 64 ), 'v1.1', 11 ) );

		$repo->set_excluded( 11 );
		$row = $repo->find( 11 );
		$this->assertSame( 'excluded', $row['status'] );
		$this->assertNull( $row['digest_json'] );
		$repo->delete( 11 );
		$this->assertNull( $repo->find( 11 ) );

		$this->expectException( \InvalidArgumentException::class );
		$repo->mark_dirty( 12, 'because' );
	}
}
