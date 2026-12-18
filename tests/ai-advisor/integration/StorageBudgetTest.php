<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;

/**
 * TST-057 part: measured table sizes for 200 posts (SRS 03 section 5 shape).
 * Writes a markdown table to DPWAP_STORAGE_BUDGET_OUT (or the system temp dir); not committed.
 *
 * @group slow
 */
class StorageBudgetTest extends RealTablesTestCase {

	/**
	 * @covers-req TST-057
	 */
	public function test_storage_budget_200_posts() {
		global $wpdb;
		$this->assertTrue( Migrator::ensure() );
		$pm = new PageMapRepository();
		for ( $i = 0; $i < 300; $i++ ) {
			$url = 'https://example.org/post-' . ( $i % 200 ) . '/' . ( $i >= 200 ? '?p=' . $i : '' );
			$pm->upsert( array( 'url_hash' => sha1( $url ), 'url' => $url, 'post_id' => $i % 200 + 1, 'status' => 'mapped', 'resolver' => 'url_to_postid' ) );
		}
		$dg   = new DigestRepository();
		$json = array( 'topic' => str_repeat( 't', 60 ), 'summary' => str_repeat( 'word ', 120 ), 'main_keywords' => array_fill( 0, 10, 'keyword' ), 'headings' => array_fill( 0, 20, str_repeat( 'h', 60 ) ) );
		for ( $p = 1; $p <= 200; $p++ ) {
			$dg->save( $p, array( 'status' => 'fresh', 'content_hash' => hash( 'sha256', (string) $p ), 'digest_version' => 'v1.1', 'digest_json' => $json, 'keywords_text' => str_repeat( 'token ', 40 ), 'links_out' => '1,2,3,4,5', 'word_count' => 1200 ) );
		}
		$sn   = new SnapshotRepository();
		$rows = array();
		for ( $p = 1; $p <= 200; $p++ ) {
			for ( $w = 0; $w < 8; $w++ ) {
				$start = gmdate( 'Y-m-d', strtotime( '2026-01-05 UTC' ) + $w * 7 * DAY_IN_SECONDS );
				$end   = gmdate( 'Y-m-d', strtotime( $start . ' UTC' ) + 6 * DAY_IN_SECONDS );
				for ( $q = 0; $q < 16; $q++ ) {
					$kind   = 0 === $q ? 'page' : ( 15 === $q ? 'other' : 'query' );
					$query  = 'query' === $kind ? 'how to download plugin number ' . $p . ' variant ' . $q : '';
					$rows[] = array( 'source' => 'gsc', 'period_start' => $start, 'period_end' => $end, 'page_id' => $p, 'post_id' => $p, 'query_hash' => 'page' === $kind ? '' : sha1( $kind . $query . $q ), 'query' => $query, 'row_kind' => $kind, 'clicks' => $q, 'impressions' => 100 + $q, 'ctr' => 0.05, 'position' => 7.5 );
				}
			}
		}
		$this->assertSame( 25600, $sn->upsert_many( $rows ) );
		$dc = new DiscardRepository();
		$dc->insert( array( 'scope' => 'permanent', 'post_id' => 1, 'fp_exact' => 'p' ) );
		$dc->insert( array( 'scope' => 'variant', 'post_id' => 1, 'fp_exact' => 'v' ) );
		$perm = array_column( $dc->active_for_post( 1 ), 'id', 'scope' )['permanent'];
		$this->assertNotContains( $perm, $dc->purge_ids( '2100-01-01 00:00:00' ) );

		$wpdb->query( 'ANALYZE TABLE ' . implode( ', ', Schema::tables() ) );
		$out = "| Table | Rows | Data MB | Index MB | Total MB |\n|---|---:|---:|---:|---:|\n";
		foreach ( Schema::tables() as $name => $table ) {
			$size = $wpdb->get_row( $wpdb->prepare( 'SELECT DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ), ARRAY_A );
			$this->assertNotNull( $size, $name );
			$mb    = ( (int) $size['d'] + (int) $size['i'] ) / 1048576;
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			$out  .= sprintf( "| %s | %d | %.2f | %.2f | %.2f |\n", $name, $count, $size['d'] / 1048576, $size['i'] / 1048576, $mb );
			if ( 'snapshots' === $name ) {
				$snap_mb = $mb;
			}
		}
		$file = getenv( 'DPWAP_STORAGE_BUDGET_OUT' ) ? getenv( 'DPWAP_STORAGE_BUDGET_OUT' ) : sys_get_temp_dir() . '/dpwap-storage-budget.md';
		file_put_contents( $file, $out );
		fwrite( STDERR, "\n" . $out );
		$this->assertLessThan( 20, $snap_mb, 'snapshots over the 20 MB budget for 200 posts' );
	}
}
