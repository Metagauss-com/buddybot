<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Google\Csv_Importer;
use BuddyBot\Advisor\Google\Csv_Source;
use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;

/**
 * @covers-req GOO-070
 * @covers-req GOO-071
 * @covers-req GOO-072
 * @covers-req GOO-074
 * @covers-req GOO-075
 * @covers-req GOO-090
 * @covers-req TST-017
 * @covers-req TST-022
 */
class CsvImporterTest extends GoogleTestCase {

	private $tmp = array();

	public function tear_down() {
		foreach ( $this->tmp as $f ) {
			if ( file_exists( $f ) ) {
				unlink( $f );
			}
		}
		parent::tear_down();
	}

	private function file( $name ) {
		$p = dirname( __DIR__ ) . '/fixtures/google/csv/' . $name;
		return array(
			'name'     => $name,
			'tmp_name' => $p,
			'size'     => filesize( $p ),
			'error'    => 0,
		);
	}

	private function imp() {
		return new Csv_Importer( 'is_readable' );
	}

	private function temp_count() {
		return count( glob( get_temp_dir() . '*' ) );
	}

	public function test_english_export() {
		$before = $this->temp_count();
		$r      = $this->imp()->parse_upload( $this->file( 'gsc_export_en.zip' ), null );
		$this->assertIsArray( $r );
		$this->assertSame( array( 'start' => '2026-09-01', 'end' => '2026-11-30' ), $r['period'] );
		$this->assertSame( array( 'accepted' => 6, 'skipped' => 0, 'pii_dropped' => 1 ), $r['counts'] );
		$q = $r['rows'][0];
		$this->assertSame( 'query', $q['kind'] );
		$this->assertSame( 1500, $q['impressions'] );
		$this->assertEqualsWithDelta( 0.0825, $q['ctr'], 1e-9 );
		$this->assertSame( 2, $r['unmapped'] );
		$this->assertNotContains( 'Devices.csv', $r['files_read'] );
		$this->assertSame( $before, $this->temp_count(), 'nothing left in the temp dir' );
	}

	public function test_german_export_semicolon_decimal_comma() {
		$r = $this->imp()->parse_upload( $this->file( 'gsc_export_de.zip' ), null );
		$this->assertIsArray( $r );
		$this->assertSame( array( 'start' => '2026-11-01', 'end' => '2026-11-14' ), $r['period'] );
		$this->assertSame( 1234, $r['rows'][0]['clicks'] );
		$this->assertSame( 45678, $r['rows'][0]['impressions'] );
		$this->assertEqualsWithDelta( 0.032, $r['rows'][0]['ctr'], 1e-9 );
		$this->assertEqualsWithDelta( 5.5, $r['rows'][0]['position'], 1e-9 );
		$this->assertSame( 'page', $r['rows'][2]['kind'] );
	}

	public function test_range_required_bom_tab_formula_pii_and_header() {
		$e = $this->imp()->parse_upload( $this->file( 'queries_only.csv' ), null );
		$this->assertSame( 'missing_range', $e->get_error_data()['raw_code'] );
		$r = $this->imp()->parse_upload( $this->file( 'queries_only.csv' ), new Window( '2026-11-01', '2026-11-07' ) );
		$this->assertSame( 1, $r['counts']['skipped'] );
		$r = $this->imp()->parse_upload( $this->file( 'bom_tab.csv' ), new Window( '2026-11-01', '2026-11-07' ) );
		$this->assertSame( 'dummy tab query', $r['rows'][0]['key'] );
		$this->assertEqualsWithDelta( 0.1, $r['rows'][0]['ctr'], 1e-9 );
		$r = $this->imp()->parse_upload( $this->file( 'formula_cells.csv' ), new Window( '2026-11-01', '2026-11-07' ) );
		$this->assertSame( '=', $r['rows'][0]['key'][0], 'formula kept as text' );
		$this->assertSame( 1, $r['counts']['skipped'], 'formula in a number cell is a bad row' );
		$r = $this->imp()->parse_upload( $this->file( 'pii_queries.csv' ), new Window( '2026-11-01', '2026-11-07' ) );
		$this->assertSame( 3, $r['counts']['pii_dropped'] );
		$this->assertSame( array( 'ok query' ), array_column( $r['rows'], 'key' ) );
		$this->assertSame( 'header', $this->imp()->parse_upload( $this->file( 'wrong_header.csv' ), new Window( '2026-11-01', '2026-11-07' ) )->get_error_data()['raw_code'] );
	}

	public function test_zip_safety_and_size() {
		$this->assertSame( 'traversal', $this->imp()->parse_upload( $this->file( 'traversal.zip' ), null )->get_error_data()['raw_code'] );
		$this->assertSame( 'too_many_entries', $this->imp()->parse_upload( $this->file( 'too_many_entries.zip' ), null )->get_error_data()['raw_code'] );
		$big          = wp_tempnam( 'dpwap-oversize' );
		$this->tmp[]  = $big;
		$fh           = fopen( $big, 'wb' );
		fwrite( $fh, "Top queries,Clicks,Impressions,CTR,Position\n" );
		fwrite( $fh, str_repeat( 'x', Csv_Importer::MAX_BYTES ) );
		fclose( $fh );
		$e = $this->imp()->parse_upload( array( 'name' => 'big.csv', 'tmp_name' => $big, 'size' => filesize( $big ), 'error' => 0 ), null );
		$this->assertSame( 'dpwap_ai_file_too_large', $e->get_error_code() );
		$this->assertSame( 413, $e->get_error_data()['status'] );
		// Extension and content must agree; uploads must pass is_uploaded_file by default.
		$this->assertSame( 'type', $this->imp()->parse_upload( array( 'name' => 'x.zip' ) + $this->file( 'queries_only.csv' ), null )->get_error_data()['raw_code'] );
		$this->assertSame( 'no_upload', ( new Csv_Importer() )->parse_upload( $this->file( 'queries_only.csv' ), null )->get_error_data()['raw_code'] );
	}

	public function test_50k_rows_parse() {
		$p           = wp_tempnam( 'dpwap-50k' );
		$this->tmp[] = $p;
		$fh          = fopen( $p, 'wb' );
		fwrite( $fh, "Top pages,Clicks,Impressions,CTR,Position\n" );
		for ( $i = 0; $i < 50000; $i++ ) {
			fwrite( $fh, "https://example.test/p{$i}/,1,10,10%,3.5\n" );
		}
		fclose( $fh );
		add_filter( 'url_to_postid', '__return_zero' );
		$t = microtime( true );
		$r = $this->imp()->parse_upload( array( 'name' => 'p.csv', 'tmp_name' => $p, 'size' => filesize( $p ), 'error' => 0 ), new Window( '2026-11-01', '2026-11-28' ) );
		remove_filter( 'url_to_postid', '__return_zero' );
		$this->assertSame( 50000, $r['counts']['accepted'] );
		$this->assertLessThan( 60, microtime( true ) - $t );
	}

	public function test_preview_commit_idempotent_and_source() {
		$user = self::factory()->user->create();
		$r    = $this->imp()->parse_upload( $this->file( 'gsc_export_en.zip' ), null );
		Csv_Importer::store_preview( $user, $r );
		$prev = get_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . $user );
		$this->assertSame( array( 'rows', 'period', 'counts' ), array_keys( $prev ) );
		$out = Csv_Importer::commit_preview( $user );
		$this->assertSame( 6, $out['rows'] );
		$this->assertFalse( get_transient( Options::TRANSIENT_CSV_PREVIEW_PREFIX . $user ) );
		$repo = new SnapshotRepository();
		$this->assertSame( 6, $repo->count_rows() );
		Csv_Importer::commit( $r['rows'], $r['period'] );
		wp_cache_flush();
		$this->assertSame( 6, ( new SnapshotRepository() )->count_rows(), 're-import replaces through the natural key' );
		$rows = $repo->rows_for_source( 'csv', '2026-09-01', '2026-11-30' );
		$this->assertSame( 'month', $rows[0]['period_type'] );
		$this->assertSame( 'gsc', $rows[0]['extra']['origin'] );
		$this->assertSame( array( 'query', 'query', 'page', 'page', 'other', 'other' ), array_column( $rows, 'row_kind' ) );
		$src = new Csv_Source();
		$this->assertTrue( $src->is_available() );
		$set = $src->fetch_search_analytics( new Window( '2026-10-01', '2026-10-31' ), array( 'query' ), 100 );
		$this->assertInstanceOf( Row_Set::class, $set );
		$this->assertSame( array( 'dummy query a', 'dummy query b' ), array_column( $set->rows, 'query' ) );
		$this->assertSame( 'no_pair_data', $src->fetch_search_analytics( new Window( '2026-10-01', '2026-10-31' ), array( 'page', 'query' ), 100 )->meta['skipped'] );
		$this->assertFalse( $src->status()->capabilities['query_page_pairs'] );
		$this->assertSame( 'dpwap_ai_not_found', Csv_Importer::commit_preview( $user )->get_error_code() );
	}
}
