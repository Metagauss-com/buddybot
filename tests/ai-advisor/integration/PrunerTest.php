<?php
namespace BuddyBot\Advisor\Tests\Integration;


use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Pruner;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\Settings;

/**
 * @covers-req DAT-022
 * @covers-req DAT-023
 * @covers-req DAT-024
 * @covers-req DAT-040
 * @covers-req GOO-092
 * @covers-req TST-057
 * @covers-req NFR-095
 */
class PrunerTest extends RealTablesTestCase {

	const NOW = 1797508800; // 2026-12-17.

	/** @var SnapshotRepository */
	private $snaps;

	/** @var float */
	private $tick = 0.0;

	/** @var float */
	private $step = 0.0;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::NOW );
		$this->snaps = new SnapshotRepository();
	}

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_retention_snapshots_days' );
		remove_all_filters( 'dpwap_ai_retention' );
		parent::tear_down();
	}

	private function pruner( $logger = null ) {
		return new Pruner(
			$this->snaps,
			new PageMapRepository(),
			$logger,
			fn() => self::NOW,
			function () {
				$this->tick += $this->step;
				return $this->tick;
			}
		);
	}

	private function week( $start, $page, $kind, $q, $impr, $clicks = 0, $pos = 5.0, $source = 'gsc' ) {
		$end = gmdate( 'Y-m-d', strtotime( $start . ' +6 days' ) );
		return array(
			'source'       => $source,
			'period_type'  => 'week',
			'period_start' => $start,
			'period_end'   => $end,
			'page_id'      => $page,
			'post_id'      => $page * 10,
			'query_hash'   => 'query' === $kind ? Hasher::sha1( $q ) : ( 'other' === $kind ? SnapshotWriter::other_hash() : '' ),
			'query'        => 'query' === $kind ? $q : '',
			'row_kind'     => $kind,
			'clicks'       => $clicks,
			'impressions'  => $impr,
			'ctr'          => $impr ? $clicks / $impr : 0,
			'position'     => $pos,
		);
	}

	private function rows( $where = '1=1' ) {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . $this->snaps->table() . ' WHERE ' . $where . ' ORDER BY id', ARRAY_A );
	}

	public function test_eight_week_merge_sums_weighted_position_top10_other() {
		$rows = array();
		// Two old weeks in September 2026 (start in Sept, end before 2026-10-22 cutoff), one recent week.
		foreach ( array( '2026-09-07', '2026-09-14' ) as $wk ) {
			$rows[] = $this->week( $wk, 1, 'page', '', 100, 10, 4.0 );
			for ( $q = 1; $q <= 12; $q++ ) {
				$rows[] = $this->week( $wk, 1, 'query', sprintf( 'widget %02d', $q ), 50 - $q, 1, 6.0 );
			}
			$rows[] = $this->week( $wk, 1, 'other', '', 7, 0, 9.0 );
		}
		$rows[] = $this->week( '2026-12-07', 1, 'page', '', 30, 1, 2.0 );
		$this->snaps->upsert_many( $rows );
		$s = $this->pruner()->prune( 20 );
		$this->assertTrue( $s['done'] );
		$this->assertSame( 2, $s['merged_weeks'] );
		$this->assertCount( 0, $this->rows( "period_type = 'week' AND period_start < '2026-10-01'" ) );
		$this->assertCount( 1, $this->rows( "period_type = 'week'" ), 'recent week kept' );
		$m = $this->rows( "period_type = 'month'" );
		$page = array_values( array_filter( $m, fn( $r ) => 'page' === $r['row_kind'] ) );
		$this->assertSame( array( '2026-09-01', '2026-09-30', '200', '20', '0.100000', '4.00' ), array( $page[0]['period_start'], $page[0]['period_end'], $page[0]['impressions'], $page[0]['clicks'], $page[0]['ctr'], $page[0]['position'] ) );
		$this->assertCount( 10, array_filter( $m, fn( $r ) => 'query' === $r['row_kind'] ) );
		$other = array_values( array_filter( $m, fn( $r ) => 'other' === $r['row_kind'] ) );
		$this->assertCount( 1, $other );
		// Queries 11 and 12 (39 + 38 per week) plus both other rows (7 each).
		$this->assertSame( (string) ( 2 * ( 39 + 38 ) + 14 ), $other[0]['impressions'] );
		$q_total = 0;
		foreach ( $m as $r ) {
			if ( 'page' !== $r['row_kind'] ) {
				$q_total += (int) $r['impressions'];
			}
		}
		$this->assertSame( 2 * ( array_sum( range( 38, 49 ) ) + 7 ), $q_total, 'query sums preserved' );
		$wpos = ( 2 * ( 77 * 6.0 ) + 14 * 9.0 ) / 168;
		$this->assertSame( number_format( $wpos, 2 ), $other[0]['position'] );
		$this->assertSame( array( '2026-09-07', '2026-09-14' ), json_decode( $other[0]['extra'], true )['merged_weeks'] );
	}

	public function test_crash_after_month_write_converges_without_double_count() {
		$this->snaps->upsert_many( array( $this->week( '2026-09-07', 1, 'page', '', 100, 10 ), $this->week( '2026-09-14', 1, 'page', '', 50, 5 ) ) );
		$p = $this->pruner();
		$p->merge_group( 'gsc', 1, '2026-09-07', '2026-10-22' );
		// Simulate the crash: week rows come back (deleted after the month write in the real flow).
		$this->snaps->upsert_many( array( $this->week( '2026-09-07', 1, 'page', '', 100, 10 ) ) );
		$p->prune( 20 );
		$m = $this->rows( "period_type = 'month'" );
		$this->assertCount( 1, $m );
		$this->assertSame( '150', $m[0]['impressions'] );
		$this->assertCount( 0, $this->rows( "period_type = 'week'" ) );
		// A later old week of the same month adds to the month row.
		$this->snaps->upsert_many( array( $this->week( '2026-09-21', 1, 'page', '', 25, 1 ) ) );
		$p->prune( 20 );
		$this->assertSame( '175', $this->rows( "period_type = 'month'" )[0]['impressions'] );
	}

	public function test_retention_180_default_and_485_max() {
		$this->assertSame( 180, Settings::retention_days() );
		add_filter( 'dpwap_ai_retention_snapshots_days', fn() => 9999 );
		$this->assertSame( 485, Settings::retention_days() );
		remove_all_filters( 'dpwap_ai_retention_snapshots_days' );
		add_filter( 'dpwap_ai_retention', fn() => array( 'snapshots' => 30 ) );
		$this->assertSame( 30, Settings::retention_days() );
		remove_all_filters( 'dpwap_ai_retention' );
		$m = array( $this->week( '2026-05-04', 1, 'page', '', 10 ), $this->week( '2026-07-06', 1, 'page', '', 10 ) );
		foreach ( $m as &$r ) {
			$r['period_type']  = 'month';
			$r['period_start'] = substr( $r['period_start'], 0, 7 ) . '-01';
			$r['period_end']   = gmdate( 'Y-m-t', strtotime( $r['period_start'] ) );
		}
		unset( $r );
		$this->snaps->upsert_many( $m );
		$s = $this->pruner()->prune( 20 );
		$this->assertSame( 1, $s['deleted_retention'], 'May ended before 2026-06-20' );
		$this->assertSame( array( '2026-07-01' ), array_column( $this->rows(), 'period_start' ) );
	}

	public function test_row_cap_zero_click_queries_first_then_months_warning_once() {
		$this->set_setting( Settings::SNAPSHOT_MAX_ROWS, 1000 );
		$rows = array();
		for ( $i = 0; $i < 1003; $i++ ) {
			$rows[] = $this->week( '2026-12-07', 1 + intdiv( $i, 100 ), 'query', 'q' . $i, 10, $i < 3 ? 0 : 1 );
		}
		foreach ( array( 1, 2 ) as $p ) {
			$m                 = $this->week( '2026-11-02', 200 + $p, 'page', '', 10, 1 );
			$m['period_type']  = 'month';
			$m['period_start'] = '2026-11-01';
			$m['period_end']   = '2026-11-30';
			$rows[]            = $m;
		}
		$this->snaps->upsert_many( $rows );
		$log = new class() implements \BuddyBot\Advisor\Contracts\Logger {
			public $warnings = 0;
			public function error( $message, array $context = array() ): void {}
			public function warning( $message, array $context = array() ): void {
				++$this->warnings;
			}
			public function info( $message, array $context = array() ): void {}
			public function debug( $message, array $context = array() ): void {}
			public function log( $level, $message, array $context = array() ): void {}
			public function is_enabled( string $level ): bool {
				return true;
			}
		};
		$s = $this->pruner( $log )->prune( 20 );
		$this->assertSame( 5, $s['deleted_cap'] );
		$this->assertSame( 1000, $this->snaps->count_rows() );
		$this->assertSame( array(), $this->rows( "row_kind = 'query' AND clicks = 0" ), 'zero-click query rows first' );
		$this->assertSame( array(), $this->rows( "period_type = 'month'" ), 'then the oldest month rows' );
		$this->assertCount( 1000, $this->rows( "row_kind = 'query' AND clicks > 0" ) );
		$this->snaps->upsert_many( array( $this->week( '2026-11-30', 99, 'query', 'again', 10, 1 ) ) );
		wp_cache_flush();
		$this->pruner( $log )->prune( 20 );
		$this->assertSame( 1, $log->warnings, 'warning once per day' );
		$this->assertNotFalse( get_transient( Options::TRANSIENT_SNAPSHOT_WARNED ) );
	}

	private function set_setting( $k, $v ) {
		$all       = get_option( Options::SETTINGS, array() );
		$all[ $k ] = $v;
		update_option( Options::SETTINGS, $all, false );
	}

	public function test_batches_and_cursor_resume_after_budget_stop() {
		$rows = array();
		for ( $i = 0; $i < 2500; $i++ ) {
			$rows[] = $this->week( '2026-01-05', 1 + intdiv( $i, 50 ), 'query', 'q' . $i, 10 );
		}
		foreach ( $rows as &$r ) {
			$r['period_type'] = 'month';
			$r['period_start'] = '2026-01-01';
			$r['period_end']   = '2026-01-31';
		}
		unset( $r );
		$this->snaps->upsert_many( $rows );
		$this->step = 1.0;
		$s          = $this->pruner()->prune( 0.5 );
		$this->assertFalse( $s['done'] );
		$this->assertSame( 'retention', $s['cursor'] );
		$this->assertSame( array( 'phase' => 'retention' ), get_option( Options::PRUNE_CURSOR ) );
		$this->assertSame( 1000, $s['deleted_retention'], 'one batch of at most 1,000 per statement' );
		$this->step = 0.0;
		$s2         = $this->pruner()->prune( 20 );
		$this->assertTrue( $s2['done'] );
		$this->assertSame( 1500, $s2['deleted_retention'] );
		$this->assertFalse( get_option( Options::PRUNE_CURSOR ) );
	}

	public function test_page_map_gone_and_unseen_pruned() {
		$map = new PageMapRepository();
		Clock::freeze( self::NOW - 200 * DAY_IN_SECONDS );
		$old = $map->upsert( array( 'url_hash' => sha1( 'a' ), 'url' => 'https://example.test/a/', 'status' => 'unmapped' ) );
		Clock::freeze( self::NOW - 40 * DAY_IN_SECONDS );
		$gone = $map->upsert( array( 'url_hash' => sha1( 'b' ), 'url' => 'https://example.test/b/', 'status' => 'gone', 'resolved_gmt' => Clock::now_gmt() ) );
		Clock::freeze( self::NOW );
		$keep = $map->upsert( array( 'url_hash' => sha1( 'c' ), 'url' => 'https://example.test/c/', 'status' => 'mapped', 'post_id' => 3 ) );
		$s    = $this->pruner()->prune( 20 );
		$this->assertSame( 2, $s['page_map_pruned'] );
		$this->assertNull( $map->find( $old ) );
		$this->assertNull( $map->find( $gone ) );
		$this->assertNotNull( $map->find( $keep ) );
	}

	public function test_other_tables_untouched() {
		$d = new DiscardRepository();
		Clock::freeze( self::NOW - 900 * DAY_IN_SECONDS );
		$id = $d->insert( array( 'scope' => 'permanent', 'post_id' => 1, 'type' => 'edit_existing', 'fp_exact' => sha1( 'p' ) ) );
		Clock::freeze( self::NOW );
		$this->snaps->upsert_many( array( $this->week( '2024-01-01', 1, 'page', '', 10 ) ) );
		$this->pruner()->prune( 20 );
		$this->assertNotNull( $d->find( $id ) );
		$src = file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Storage/Pruner.php' );
		$this->assertDoesNotMatchRegularExpression( '/Discard|Suggestion|RunRepository|Ledger|\$wpdb/', $src );
	}
}
