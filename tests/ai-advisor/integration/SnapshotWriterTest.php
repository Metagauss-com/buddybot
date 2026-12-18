<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Google\Query_Filter;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

/**
 * @covers-req DAT-020
 * @covers-req DAT-021
 * @covers-req DAT-025
 * @covers-req DAT-026
 * @covers-req GOO-083
 * @covers-req GOO-085
 * @covers-req GOO-086
 * @covers-req TST-022
 */
class SnapshotWriterTest extends RealTablesTestCase {

	const WS = '2026-11-30';
	const WE = '2026-12-06';

	/** @var SnapshotRepository */
	private $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( 1797508800 );
		$this->repo = new SnapshotRepository();
	}

	private function writer() {
		return new SnapshotWriter(
			$this->repo,
			new Query_Filter(
				function () {
					return array( 'Jane Example' );
				}
			)
		);
	}

	private function rows( $where = '' ) {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . $this->repo->table() . ( '' === $where ? '' : ' WHERE ' . $where ) . ' ORDER BY id', ARRAY_A );
	}

	private static function q( $page, $q, $impr, $clicks = 0, $pos = 5.0 ) {
		return array(
			'page_id'     => $page,
			'post_id'     => $page * 10,
			'row_kind'    => 'query',
			'query'       => $q,
			'impressions' => $impr,
			'clicks'      => $clicks,
			'position'    => $pos,
		);
	}

	public function test_top_n_clicks_rule_and_other_row() {
		add_filter( 'dpwap_ai_snapshot_top_n', fn() => 3 );
		$in = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$in[] = self::q( 1, sprintf( 'widget %02d', $i ), 100 - $i, $i >= 15 ? 1 : 0, 4.0 );
		}
		$in[] = self::q( 1, 'tiny widget', 4, 0, 9.0 );
		$s    = $this->writer()->write_week( 'gsc', self::WS, self::WE, $in, 'f1' );
		remove_all_filters( 'dpwap_ai_snapshot_top_n' );
		$kept = $this->rows( "row_kind = 'query'" );
		// Top 3 by impressions plus clicked queries 15..20 (6 rows <= N + 10).
		$this->assertCount( 9, $kept );
		$this->assertSame( array( 'widget 01', 'widget 02', 'widget 03' ), array_slice( array_column( $kept, 'query' ), 0, 3 ) );
		$other = $this->rows( "row_kind = 'other'" );
		$this->assertCount( 1, $other );
		$this->assertSame( Hasher::sha1( '_other' ), $other[0]['query_hash'] );
		$this->assertSame( '', $other[0]['query'] );
		$all_impr = array_sum( array_column( $in, 'impressions' ) );
		$this->assertSame( $all_impr, array_sum( array_map( 'intval', array_column( $kept, 'impressions' ) ) ) + (int) $other[0]['impressions'] );
		$this->assertSame( 1, $s['below_min'] );
		$this->assertSame( 11, $s['compacted'] );
		$this->assertSame( 1, $s['other_rows'] );
	}

	public function test_page_rows_not_compacted_and_variants_merged() {
		$in = array();
		for ( $p = 1; $p <= 40; $p++ ) {
			$in[] = array( 'page_id' => $p, 'post_id' => $p, 'row_kind' => 'page', 'impressions' => 1, 'clicks' => 0, 'position' => 3 );
		}
		$in[] = array( 'page_id' => 1, 'post_id' => 1, 'row_kind' => 'page', 'impressions' => 3, 'clicks' => 1, 'position' => 7 );
		$this->writer()->write_week( 'gsc', self::WS, self::WE, $in, 'f1' );
		$rows = $this->rows( "row_kind = 'page'" );
		$this->assertCount( 40, $rows );
		$this->assertSame( '4', $rows[0]['impressions'] );
		$this->assertSame( '6.00', $rows[0]['position'], 'impression-weighted (1*3 + 3*7) / 4' );
		$this->assertSame( '0.250000', $rows[0]['ctr'] );
	}

	public function test_ctr_recomputed_and_query_normalised() {
		$in = array( self::q( 2, "  Widget   PRICING ", 40, 3, 2.345 ), self::q( 2, 'widget pricing', 10, 2, 4.0 ) );
		$this->writer()->write_week( 'gsc', self::WS, self::WE, $in, 'f1' );
		$r = $this->rows( "row_kind = 'query'" );
		$this->assertCount( 1, $r );
		$this->assertSame( 'widget pricing', $r[0]['query'] );
		$this->assertSame( Hasher::sha1( 'widget pricing' ), $r[0]['query_hash'] );
		$this->assertSame( '50', $r[0]['impressions'] );
		$this->assertSame( '0.100000', $r[0]['ctr'] );
		$this->assertSame( '2.68', $r[0]['position'] );
		$this->assertSame( 'f1', json_decode( $r[0]['extra'], true )['fetch_id'] );
	}

	public function test_pii_dropped_never_stored() {
		$in = array( self::q( 3, 'mail jane@example.test', 50 ), self::q( 3, 'review by Jane Example', 50 ), self::q( 3, 'widget pricing', 50 ) );
		$s  = $this->writer()->write_week( 'gsc', self::WS, self::WE, $in, 'f1' );
		$this->assertSame( 2, $s['dropped_pii'] );
		$dump = wp_json_encode( $this->rows() );
		$this->assertStringNotContainsString( 'jane', strtolower( $dump ) );
		$this->assertCount( 1, $this->rows( "row_kind = 'query'" ) );
	}

	public function test_refetch_replaces_stale_rows_of_same_shape_only() {
		$w = $this->writer();
		$w->write_week( 'gsc', self::WS, self::WE, array( self::q( 1, 'old query', 50 ), self::q( 1, 'kept query', 50 ) ), 'f1' );
		$w->write_week( 'gsc', self::WS, self::WE, array( array( 'page_id' => 1, 'post_id' => 10, 'row_kind' => 'page', 'impressions' => 100, 'clicks' => 1, 'position' => 2 ) ), 'f1' );
		$w->write_week( 'gsc', self::WS, self::WE, array( self::q( 1, 'kept query', 70 ) ), 'f2' );
		$q = $this->rows( "row_kind = 'query'" );
		$this->assertSame( array( 'kept query' ), array_column( $q, 'query' ) );
		$this->assertSame( '70', $q[0]['impressions'] );
		$this->assertCount( 1, $this->rows( "row_kind = 'page'" ), 'page shape untouched by a query re-fetch' );
		$w->write_week( 'gsc', self::WS, self::WE, array(), 'f3', 'query' );
		$this->assertCount( 0, $this->rows( "row_kind = 'query'" ), 'no_data week replaces the shape' );
		$this->assertCount( 1, $this->rows( "row_kind = 'page'" ) );
	}

	public function test_csv_and_gsc_same_week_kept_apart() {
		$w = $this->writer();
		$w->write_week( 'csv', self::WS, self::WE, array( self::q( 1, 'widget pricing', 50 ) ), 'c1' );
		$w->write_week( 'gsc', self::WS, self::WE, array( self::q( 1, 'widget pricing', 60 ) ), 'g1' );
		$this->assertCount( 2, $this->rows( "row_kind = 'query'" ) );
	}

	public function test_ga4_week_extra_flags() {
		$rows = array(
			array( 'page_id' => 5, 'post_id' => 50, 'extra' => array( 'screenPageViews' => 10, 'engagedSessions' => 4, 'userEngagementDuration' => 30.5, 'sessions' => 6 ) ),
			array( 'page_id' => 5, 'post_id' => 50, 'extra' => array( 'screenPageViews' => 5, 'engagedSessions' => 1, 'userEngagementDuration' => 1, 'sessions' => 2 ) ),
		);
		$s    = $this->writer()->write_ga4_week( self::WS, self::WE, $rows, 'g1', array( 'subject_to_thresholding' => true, 'sampling' => array( array( 'x' => 1 ) ) ) );
		$this->assertSame( 1, $s['written'] );
		$r = $this->rows( "source = 'ga4'" );
		$this->assertSame( 'page', $r[0]['row_kind'] );
		$this->assertSame( '0', $r[0]['impressions'] );
		$e = json_decode( $r[0]['extra'], true );
		$this->assertSame( 15, (int) $e['screenPageViews'] );
		$this->assertTrue( $e['thresholded'] );
		$this->assertTrue( $e['sampled'] );
		$this->assertFalse( $e['data_loss_other_row'] );
		$this->assertSame( 'g1', $e['fetch_id'] );
	}
}
