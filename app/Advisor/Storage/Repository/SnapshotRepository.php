<?php
/**
 * Compacted search/analytics rows (SRS 03 section 3.2, section 5).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Snapshot rows, idempotent on the natural key.
 */
final class SnapshotRepository extends BaseRepository {

	protected const NAME = 'snapshots';

	public const SOURCES      = array( 'gsc', 'ga4', 'csv', 'bing', 'wp' );
	public const PERIOD_TYPES = array( 'week', 'month' );
	public const ROW_KINDS    = array( 'page', 'query', 'other' );
	public const CHUNK        = 200;

	protected const COLUMNS      = array( 'id', 'source', 'period_type', 'period_start', 'period_end', 'page_id', 'post_id', 'query_hash', 'query', 'row_kind', 'clicks', 'impressions', 'ctr', 'position', 'extra', 'fetched_gmt' );
	protected const JSON_COLUMNS = array( 'extra' );
	protected const INT_COLUMNS  = array( 'id', 'page_id', 'post_id', 'clicks', 'impressions' );

	/**
	 * Columns written by upsert_many, in order.
	 */
	private const WRITE_COLUMNS = array( 'source', 'period_type', 'period_start', 'period_end', 'page_id', 'post_id', 'query_hash', 'query', 'row_kind', 'clicks', 'impressions', 'ctr', 'position', 'extra', 'fetched_gmt' );

	/**
	 * Multi-row upsert on the natural key, 200 rows per prepared statement.
	 *
	 * @param array[] $rows Rows (source, period_start, period_end required).
	 * @return int Rows processed.
	 * @throws \InvalidArgumentException On invalid enum values or missing dates.
	 */
	public function upsert_many( array $rows ): int {
		$table = $this->table();
		$cols  = implode( ', ', self::WRITE_COLUMNS );
		$upd   = array();
		foreach ( array_diff( self::WRITE_COLUMNS, array( 'source', 'period_type', 'period_start', 'page_id', 'query_hash' ) ) as $col ) {
			$upd[] = "{$col} = VALUES({$col})";
		}
		$done = 0;
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$tuples = array();
			$args   = array();
			foreach ( $chunk as $row ) {
				$row   = $this->normalise_row( $row );
				$tuple = array();
				foreach ( self::WRITE_COLUMNS as $col ) {
					if ( null === $row[ $col ] ) {
						$tuple[] = 'NULL';
						continue;
					}
					$tuple[] = in_array( $col, self::INT_COLUMNS, true ) ? '%d' : '%s';
					$args[]  = $row[ $col ];
				}
				$tuples[] = '(' . implode( ',', $tuple ) . ')';
			}
			$sql = "INSERT INTO {$table} ({$cols}) VALUES " . implode( ',', $tuples ) . ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $upd );
			$this->write( $sql, $args );
			$done += count( $chunk );
		}
		return $done;
	}

	/**
	 * Rows of a post inside a date window.
	 *
	 * @param int         $post_id Post id.
	 * @param string      $from    First period_start (Y-m-d).
	 * @param string      $to      Last period_end (Y-m-d).
	 * @param string|null $source  Optional source filter.
	 * @return array[]
	 */
	public function rows_for_post( int $post_id, string $from, string $to, ?string $source = null ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE post_id = %d AND period_start >= %s AND period_end <= %s";
		$args  = array( $post_id, $from, $to );
		if ( null !== $source ) {
			$sql   .= ' AND source = %s';
			$args[] = self::must_be( $source, self::SOURCES );
		}
		return $this->rows( $sql . ' ORDER BY period_start ASC, id ASC', $args );
	}

	/**
	 * Rows of one source overlapping a window (WP-09 Csv_Source; additive).
	 *
	 * @param string      $source   Source.
	 * @param string      $from     Window start (Y-m-d).
	 * @param string      $to       Window end (Y-m-d).
	 * @param string|null $row_kind Optional row kind.
	 * @param int         $limit    Max rows.
	 * @return array[]
	 */
	public function rows_for_source( string $source, string $from, string $to, ?string $row_kind = null, int $limit = 25000 ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE source = %s AND period_end >= %s AND period_start <= %s";
		$args  = array( self::must_be( $source, self::SOURCES ), $from, $to );
		if ( null !== $row_kind ) {
			$sql   .= ' AND row_kind = %s';
			$args[] = self::must_be( $row_kind, self::ROW_KINDS );
		}
		$args[] = max( 1, $limit );
		return $this->rows( $sql . ' ORDER BY period_start ASC, id ASC LIMIT %d', $args );
	}

	/**
	 * Inserts the row with impressions 1, or adds 1 on the natural key (WP-09 Search_Logger; additive).
	 *
	 * @param array $row Row (source, period_type, period_start, period_end, page_id, query_hash, query, row_kind).
	 * @return int Row id.
	 */
	public function increment_impressions( array $row ): int {
		$row['impressions'] = 1;
		$row['clicks']      = 0;
		$data               = $this->normalise_row( $row );
		return $this->upsert_row( $data, array( 'fetched_gmt' ), array( 'impressions = impressions + 1' ) );
	}

	/**
	 * Whether a site-logged term (source wp, page 0) already has its row for a week (WP-21d, F-05).
	 *
	 * @param string $period_start Monday of the week (Y-m-d).
	 * @param string $query_hash   Hash of the stored query.
	 * @return bool
	 */
	public function wp_term_exists( string $period_start, string $query_hash ): bool {
		$table = $this->table();
		return null !== $this->value( "SELECT id FROM {$table} WHERE source = 'wp' AND period_type = 'week' AND period_start = %s AND page_id = 0 AND query_hash = %s LIMIT 1", array( $period_start, $query_hash ) );
	}

	/**
	 * Whether any row of a source exists (WP-09; additive).
	 *
	 * @param string $source Source.
	 * @return bool
	 */
	public function has_source( string $source ): bool {
		$table = $this->table();
		return null !== $this->value( "SELECT id FROM {$table} WHERE source = %s LIMIT 1", array( self::must_be( $source, self::SOURCES ) ) );
	}

	/**
	 * Row count (cached 60 s).
	 *
	 * @return int
	 */
	public function count_rows(): int {
		$cached = Cache::get( self::NAME, 'count', $found );
		if ( $found ) {
			return (int) $cached;
		}
		$n = parent::count_rows();
		Cache::set( self::NAME, 'count', $n, MINUTE_IN_SECONDS );
		return $n;
	}

	/**
	 * Prune candidates: rows whose period ended before $date.
	 *
	 * @param string $date  Y-m-d cutoff.
	 * @param int    $limit Max ids.
	 * @return int[]
	 */
	public function prune_ids_older_than( string $date, int $limit = 1000 ): array {
		return $this->select_ids( 'period_end < %s', array( $date ), $limit );
	}

	/**
	 * Deletes rows by id (prune primitive for WP-10's Pruner).
	 *
	 * @param int[] $ids Ids.
	 * @return int
	 */
	public function delete_by_ids( array $ids ): int {
		return $this->delete_ids( $ids );
	}

	/**
	 * Tier-2 merge cursor (DAT-022; WP-10, additive): the oldest week row ending before $before.
	 *
	 * @param string $before Y-m-d.
	 * @return array|null {source, period_start, page_id}
	 */
	public function oldest_week_group( string $before ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT source, period_start, page_id FROM {$table} WHERE period_type = 'week' AND period_end < %s ORDER BY period_start ASC, id ASC LIMIT 1", array( $before ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Rows of one source/page/period type whose period_start lies in [from, to] (WP-10, additive).
	 *
	 * @param string $source      Source.
	 * @param int    $page_id     page_map id.
	 * @param string $period_type week|month.
	 * @param string $from        Y-m-d.
	 * @param string $to          Y-m-d.
	 * @param int    $limit       Max rows (1..1000).
	 * @return array[]
	 */
	public function group_rows( string $source, int $page_id, string $period_type, string $from, string $to, int $limit = 1000 ): array {
		$table = $this->table();
		return $this->rows(
			"SELECT * FROM {$table} WHERE source = %s AND page_id = %d AND period_type = %s AND period_start >= %s AND period_start <= %s ORDER BY period_start ASC, id ASC LIMIT %d",
			array( self::must_be( $source, self::SOURCES ), $page_id, self::must_be( $period_type, self::PERIOD_TYPES ), $from, $to, max( 1, min( self::MAX_BATCH, $limit ) ) )
		);
	}

	/**
	 * Row-cap victims (DAT-024; WP-10, additive): oldest query rows with zero clicks.
	 *
	 * @param int $limit Max ids (1..1000).
	 * @return int[]
	 */
	public function oldest_zero_click_query_ids( int $limit ): array {
		return $this->select_ids( "row_kind = 'query' AND clicks = 0", array(), $limit );
	}

	/**
	 * Row-cap victims, second tier (DAT-024; WP-10, additive): oldest month rows.
	 *
	 * @param int $limit Max ids (1..1000).
	 * @return int[]
	 */
	public function oldest_month_ids( int $limit ): array {
		return $this->select_ids( "period_type = 'month'", array(), $limit );
	}

	/**
	 * Window-atomic replace (GOO-086, A-10-6; WP-10, additive): deletes rows of one source/period whose
	 * `extra.fetch_id` differs from the given one, in batches of 1,000.
	 *
	 * @param string        $source       Source.
	 * @param string        $period_type  week|month.
	 * @param string        $period_start Y-m-d.
	 * @param string        $fetch_id     Fetch id of the rows to keep.
	 * @param string[]|null $row_kinds    Limit to these row kinds (one fetch shape), or null for all.
	 * @return int Rows deleted.
	 */
	public function delete_stale_week( string $source, string $period_type, string $period_start, string $fetch_id, ?array $row_kinds = null ): int {
		$where = 'source = %s AND period_type = %s AND period_start = %s AND (extra IS NULL OR extra NOT LIKE %s)';
		$args  = array( self::must_be( $source, self::SOURCES ), self::must_be( $period_type, self::PERIOD_TYPES ), $period_start, '%' . $this->db->esc_like( '"fetch_id":"' . $fetch_id . '"' ) . '%' );
		if ( null !== $row_kinds ) {
			$kinds = array();
			foreach ( $row_kinds as $k ) {
				$kinds[] = self::must_be( (string) $k, self::ROW_KINDS );
			}
			if ( array() === $kinds ) {
				return 0;
			}
			$where .= ' AND row_kind IN (' . $this->placeholders( $kinds, '%s' ) . ')';
			$args   = array_merge( $args, $kinds );
		}
		$n = 0;
		do {
			$ids  = $this->select_ids( $where, $args, self::MAX_BATCH );
			$n   += $this->delete_ids( $ids );
			$full = self::MAX_BATCH === count( $ids );
		} while ( $full );
		return $n;
	}

	/**
	 * Fills defaults, validates enums and encodes JSON.
	 *
	 * @param array $row Input row.
	 * @return array
	 * @throws \InvalidArgumentException On invalid values.
	 */
	private function normalise_row( array $row ): array {
		if ( empty( $row['period_start'] ) || empty( $row['period_end'] ) ) {
			throw new \InvalidArgumentException( 'period_start and period_end are required.' );
		}
		$out = array(
			'source'       => self::must_be( (string) ( $row['source'] ?? '' ), self::SOURCES ),
			'period_type'  => self::must_be( (string) ( $row['period_type'] ?? 'week' ), self::PERIOD_TYPES ),
			'period_start' => (string) $row['period_start'],
			'period_end'   => (string) $row['period_end'],
			'page_id'      => (int) ( $row['page_id'] ?? 0 ),
			'post_id'      => (int) ( $row['post_id'] ?? 0 ),
			'query_hash'   => (string) ( $row['query_hash'] ?? '' ),
			'query'        => (string) ( $row['query'] ?? '' ),
			'row_kind'     => self::must_be( (string) ( $row['row_kind'] ?? 'query' ), self::ROW_KINDS ),
			'clicks'       => (int) ( $row['clicks'] ?? 0 ),
			'impressions'  => (int) ( $row['impressions'] ?? 0 ),
			'ctr'          => sprintf( '%.6F', (float) ( $row['ctr'] ?? 0 ) ),
			'position'     => sprintf( '%.2F', (float) ( $row['position'] ?? 0 ) ),
			'extra'        => $row['extra'] ?? null,
			'fetched_gmt'  => $row['fetched_gmt'] ?? null,
		);
		return $this->dehydrate( $out );
	}

	/**
	 * Page totals per post over a window (WP-10 Window_Aggregator; additive). Rows overlapping the
	 * window are pro-rated by days; `gsc` is preferred over `csv` per week (DAT-027, A-10-3).
	 *
	 * @param string $from  Window start (Y-m-d).
	 * @param string $to    Window end (Y-m-d).
	 * @param int    $limit Max posts.
	 * @return array[] {post_id, source, clicks, impressions, position}
	 */
	public function window_page_totals( string $from, string $to, int $limit = 25000 ): array {
		return $this->window_rows( 'page', 't.post_id', 't.post_id > 0', $from, $to, 0, $limit );
	}

	/**
	 * Post + query pairs over a window (pro-rated, gsc preferred; additive).
	 *
	 * @param string $from            Window start.
	 * @param string $to              Window end.
	 * @param int    $min_impressions Minimum summed impressions (SQL HAVING).
	 * @param int    $limit           Max pairs.
	 * @return array[] {post_id, query_hash, query, source, clicks, impressions, position}
	 */
	public function window_pairs( string $from, string $to, int $min_impressions = 1, int $limit = 25000 ): array {
		return $this->window_rows( 'query', 't.post_id, t.query_hash', 't.post_id > 0', $from, $to, $min_impressions, $limit );
	}

	/**
	 * Query totals over a window across all pages (pro-rated, gsc preferred; additive).
	 *
	 * @param string $from            Window start.
	 * @param string $to              Window end.
	 * @param int    $min_impressions Minimum summed impressions.
	 * @param int    $limit           Max queries.
	 * @return array[] {post_id(0), query_hash, query, source, clicks, impressions, position}
	 */
	public function window_query_totals( string $from, string $to, int $min_impressions = 1, int $limit = 25000 ): array {
		return $this->window_rows( 'query', 't.query_hash', '1 = 1', $from, $to, $min_impressions, $limit );
	}

	/**
	 * Weekly page totals, newest `$weeks` weeks that have rows, oldest first (WP-QA-d7b-2, Overview
	 * sparklines). Week rows only, whole weeks (no pro-rating), `gsc` preferred over `csv` per week
	 * like the window reads. One grouped query.
	 *
	 * @param int $weeks Max weeks (1-26).
	 * @return array[] {period_start, clicks, impressions} oldest first.
	 */
	public function weekly_page_totals( int $weeks = 12 ): array {
		$table = $this->table();
		$sql   = "SELECT t.period_start AS period_start, SUM(t.clicks) AS clicks, SUM(t.impressions) AS impressions FROM {$table} t"
			. " WHERE t.row_kind = 'page' AND t.period_type = 'week' AND t.post_id > 0"
			. " AND ( t.source = 'gsc' OR ( t.source = 'csv' AND NOT EXISTS ( SELECT 1 FROM {$table} g WHERE g.source = 'gsc' AND g.period_type = t.period_type AND g.period_start = t.period_start AND g.row_kind = t.row_kind ) ) )"
			. ' GROUP BY t.period_start ORDER BY t.period_start DESC LIMIT %d';
		$out   = array();
		foreach ( $this->rows( $sql, array( max( 1, min( 26, $weeks ) ) ) ) as $r ) {
			$out[] = array(
				'period_start' => (string) $r['period_start'],
				'clicks'       => (int) $r['clicks'],
				'impressions'  => (int) $r['impressions'],
			);
		}
		return array_reverse( $out );
	}

	/**
	 * Site search terms (`wp` rows, `_search:` prefix) with counts over a window (additive).
	 *
	 * @param string $from      Window start.
	 * @param string $to        Window end.
	 * @param int    $min_count Minimum count.
	 * @param int    $limit     Max terms.
	 * @return array[] {query, impressions}
	 */
	public function window_search_terms( string $from, string $to, int $min_count = 1, int $limit = 5000 ): array {
		$table = $this->table();
		$sql   = "SELECT query, SUM(impressions) AS impressions FROM {$table} WHERE source = 'wp' AND row_kind = 'query' AND query LIKE %s AND query <> '_search:_other' AND period_end >= %s AND period_start <= %s GROUP BY query_hash, query HAVING SUM(impressions) >= %d ORDER BY impressions DESC, query ASC LIMIT %d";
		return $this->rows( $sql, array( $this->db->esc_like( '_search:' ) . '%', $from, $to, max( 1, $min_count ), max( 1, $limit ) ) );
	}

	/**
	 * Shared aggregate reader: SQL-level grouping, pro-rating and source preference (NFR-096).
	 *
	 * @param string $kind   Row kind (page|query).
	 * @param string $group  GROUP BY list (code constant).
	 * @param string $where  Extra condition (code constant).
	 * @param string $from   Window start.
	 * @param string $to     Window end.
	 * @param int    $min    Minimum impressions (0 = none).
	 * @param int    $limit  Max rows.
	 * @return array[]
	 */
	private function window_rows( string $kind, string $group, string $where, string $from, string $to, int $min, int $limit ): array {
		$table  = $this->table();
		$factor = '( ( DATEDIFF( LEAST( t.period_end, %s ), GREATEST( t.period_start, %s ) ) + 1 ) / ( DATEDIFF( t.period_end, t.period_start ) + 1 ) )';
		$post   = 't.query_hash' === $group ? '0' : 't.post_id';
		$sql    = "SELECT {$post} AS post_id, MAX(t.query_hash) AS query_hash, MAX(t.query) AS query, MAX(t.source) AS source,"
			. " SUM(t.clicks * {$factor}) AS clicks, SUM(t.impressions * {$factor}) AS impressions,"
			. " SUM(t.position * t.impressions * {$factor}) AS pos_weight"
			. " FROM {$table} t WHERE t.row_kind = %s AND {$where} AND t.period_end >= %s AND t.period_start <= %s"
			. " AND ( t.source = 'gsc' OR ( t.source = 'csv' AND NOT EXISTS ( SELECT 1 FROM {$table} g WHERE g.source = 'gsc' AND g.period_type = t.period_type AND g.period_start = t.period_start AND g.row_kind = t.row_kind ) ) )"
			. " GROUP BY {$group} HAVING SUM(t.impressions * {$factor}) >= %d ORDER BY impressions DESC, post_id ASC, query_hash ASC LIMIT %d";
		$args   = array( $to, $from, $to, $from, $to, $from, self::must_be( $kind, self::ROW_KINDS ), $from, $to, $to, $from, max( 0, $min ), max( 1, $limit ) );
		$out    = array();
		foreach ( $this->rows( $sql, $args ) as $r ) {
			$impr  = (float) $r['impressions'];
			$out[] = array(
				'post_id'     => (int) $r['post_id'],
				'query_hash'  => (string) $r['query_hash'],
				'query'       => (string) $r['query'],
				'source'      => (string) $r['source'],
				'clicks'      => round( (float) $r['clicks'], 4 ),
				'impressions' => round( $impr, 4 ),
				'position'    => $impr > 0 ? round( (float) $r['pos_weight'] / $impr, 4 ) : 0.0,
			);
		}
		return $out;
	}
}
