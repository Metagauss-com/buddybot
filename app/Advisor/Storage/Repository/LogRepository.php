<?php
/**
 * Module log rows (SRS 03 section 3.10). Content rules (redaction) belong to WP-05.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Log rows; this class only enforces column sizes.
 */
final class LogRepository extends BaseRepository {

	protected const NAME = 'log';

	public const LEVELS   = array(
		'debug'    => 100,
		'info'     => 200,
		'warning'  => 300,
		'error'    => 400,
		'critical' => 500,
	);
	public const CHANNELS = array( 'runner', 'google', 'provider', 'pipeline', 'apply', 'cron', 'rest', 'storage', 'notify', 'security', 'suggestion' );

	protected const COLUMNS      = array( 'id', 'created_gmt', 'level', 'channel', 'code', 'message', 'context', 'run_id', 'job_id', 'request_id' );
	protected const JSON_COLUMNS = array( 'context' );
	protected const INT_COLUMNS  = array( 'id', 'level', 'run_id', 'job_id' );

	private const SIZES = array(
		'channel'    => 24,
		'code'       => 40,
		'message'    => 500,
		'request_id' => 12,
	);

	/**
	 * Inserts an already-redacted row; strings are cut to their column sizes.
	 *
	 * @param array $row Column => value.
	 * @return int Id.
	 */
	public function insert( array $row ): int {
		unset( $row['id'] );
		$row['created_gmt'] = $row['created_gmt'] ?? Clock::now_gmt();
		$row['level']       = (int) ( $row['level'] ?? self::LEVELS['info'] );
		foreach ( self::SIZES as $col => $max ) {
			if ( isset( $row[ $col ] ) ) {
				$row[ $col ] = self::cut( (string) $row[ $col ], $max );
			}
		}
		return $this->insert_row( $row );
	}

	public const INSERT_CHUNK = 200;

	private const DEFAULTS = array(
		'channel'    => '',
		'code'       => '',
		'message'    => '',
		'run_id'     => 0,
		'job_id'     => 0,
		'request_id' => '',
	);

	private const INSERT_COLUMNS = array( 'created_gmt', 'level', 'channel', 'code', 'message', 'context', 'run_id', 'job_id', 'request_id' );

	/**
	 * Inserts already-redacted rows with one multi-row INSERT per 200 rows (LOG-020).
	 *
	 * @param array[] $rows Rows (column => value; context as array).
	 * @return int Rows inserted.
	 */
	public function insert_many( array $rows ): int {
		$n = 0;
		foreach ( array_chunk( array_values( $rows ), self::INSERT_CHUNK ) as $chunk ) {
			$tuples = array();
			$args   = array();
			foreach ( $chunk as $row ) {
				$row                = is_array( $row ) ? $row : array();
				$row['created_gmt'] = $row['created_gmt'] ?? Clock::now_gmt();
				$row['level']       = (int) ( $row['level'] ?? self::LEVELS['info'] );
				foreach ( self::SIZES as $col => $max ) {
					if ( isset( $row[ $col ] ) ) {
						$row[ $col ] = self::cut( (string) $row[ $col ], $max );
					}
				}
				$data = array();
				foreach ( self::INSERT_COLUMNS as $col ) {
					$data[ $col ] = $row[ $col ] ?? ( self::DEFAULTS[ $col ] ?? null );
				}
				$data = $this->dehydrate( $data );
				$vals = array();
				foreach ( $data as $col => $value ) {
					if ( null === $value ) {
						$vals[] = 'NULL';
						continue;
					}
					$vals[] = in_array( $col, self::INT_COLUMNS, true ) ? '%d' : '%s';
					$args[] = $value;
				}
				$tuples[] = '(' . implode( ', ', $vals ) . ')';
			}
			$table = $this->table();
			$sql   = "INSERT INTO {$table} (" . implode( ', ', self::INSERT_COLUMNS ) . ') VALUES ' . implode( ', ', $tuples );
			$n    += $this->write( $sql, $args );
		}
		return $n;
	}

	/**
	 * Row-cap candidates: ids at or below a level, lowest level first, then oldest (LOG-040).
	 *
	 * @param int $max_level Highest level included (e.g. 300).
	 * @param int $limit     Max ids.
	 * @return int[]
	 */
	public function oldest_ids( int $max_level, int $limit ): array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT id FROM {$table} WHERE level <= %d ORDER BY level ASC, id ASC LIMIT %d", array( $max_level, max( 1, min( self::MAX_BATCH, $limit ) ) ) );
		return array_map(
			static function ( $r ) {
				return (int) $r['id'];
			},
			$rows
		);
	}

	/**
	 * Count per code since a GMT time (bundle `errors`, LOG-071).
	 *
	 * @param string $since_gmt Lower bound.
	 * @return array<string,int>
	 */
	public function count_by_code_since( string $since_gmt ): array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT code, COUNT(*) AS n FROM {$table} WHERE created_gmt >= %s AND code <> '' GROUP BY code ORDER BY n DESC LIMIT %d", array( $since_gmt, self::MAX_LIMIT ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['code'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * "Clear all logs": deletes every row except one (LOG-040), in batches.
	 *
	 * @param int $keep_id Row to keep.
	 * @return int Rows deleted.
	 */
	public function delete_all_except( int $keep_id ): int {
		$n = 0;
		do {
			$ids = $this->select_ids( 'id <> %d', array( $keep_id ), self::MAX_BATCH );
			$got = count( $ids );
			$n  += $this->delete_ids( $ids );
		} while ( $got >= self::MAX_BATCH );
		return $n;
	}

	/**
	 * Filtered page of log rows, newest first.
	 *
	 * @param array $filters level (minimum), channel, run_id, code.
	 * @param int   $limit   Page size (1..200).
	 * @param int   $offset  Offset.
	 * @return array[]
	 */
	public function query( array $filters, int $limit, int $offset ): array {
		$table = $this->table();
		$where = array( '1=1' );
		$args  = array();
		if ( isset( $filters['level'] ) ) {
			$where[] = 'level >= %d';
			$args[]  = (int) $filters['level'];
		}
		if ( isset( $filters['channel'] ) ) {
			$where[] = 'channel = %s';
			$args[]  = (string) $filters['channel'];
		}
		if ( isset( $filters['run_id'] ) ) {
			$where[] = 'run_id = %d';
			$args[]  = (int) $filters['run_id'];
		}
		if ( isset( $filters['code'] ) ) {
			$where[] = 'code = %s';
			$args[]  = (string) $filters['code'];
		}
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		return $this->rows( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d', $args );
	}

	/**
	 * Prune candidates: rows of each level older than that level's cutoff.
	 *
	 * @param array<int,string> $level_cutoffs_gmt Level (exact, e.g. 100) => cutoff GMT.
	 * @param int               $limit             Max ids.
	 * @return int[]
	 */
	public function prune_ids( array $level_cutoffs_gmt, int $limit = 1000 ): array {
		list( $where, $args ) = self::prune_where( $level_cutoffs_gmt );
		if ( '' === $where ) {
			return array();
		}
		return $this->select_ids( $where, $args, $limit );
	}

	/**
	 * How many rows prune_ids() would offer in total: the same condition, no viewer window (H-49).
	 *
	 * @param array<int,string> $level_cutoffs_gmt Level (exact, e.g. 100) => cutoff GMT.
	 * @return int
	 */
	public function count_prunable( array $level_cutoffs_gmt ): int {
		list( $where, $args ) = self::prune_where( $level_cutoffs_gmt );
		if ( '' === $where ) {
			return 0;
		}
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args );
	}

	/**
	 * The one WHERE of the prune candidates: rows of each level older than that level's cutoff.
	 *
	 * @param array<int,string> $level_cutoffs_gmt Level => cutoff GMT.
	 * @return array{0:string,1:array}
	 */
	private static function prune_where( array $level_cutoffs_gmt ): array {
		$or   = array();
		$args = array();
		foreach ( $level_cutoffs_gmt as $level => $cutoff ) {
			$or[]   = '(level = %d AND created_gmt < %s)';
			$args[] = (int) $level;
			$args[] = (string) $cutoff;
		}
		return array( implode( ' OR ', $or ), $args );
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
	 * Log viewer page (WP-17c, LOG-042; additive): level (minimum), channel, code, run_id, search
	 * (message LIKE), from, to (created_gmt), since (viewer window start). Newest first.
	 *
	 * @param array $filters Filters.
	 * @param int   $limit   Page size (1..200).
	 * @param int   $offset  Offset.
	 * @return array[]
	 */
	public function search( array $filters, int $limit, int $offset ): array {
		list( $where, $args ) = $this->search_where( $filters );
		$table                = $this->table();
		$args[]               = self::limit( $limit );
		$args[]               = max( 0, $offset );
		return $this->rows( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $args );
	}

	/**
	 * Row count for search() (WP-17c; additive).
	 *
	 * @param array $filters Filters.
	 * @return int
	 */
	public function search_count( array $filters ): int {
		list( $where, $args ) = $this->search_where( $filters );
		$table                = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args );
	}

	/**
	 * Rows per level for the filters, ignoring any level filter (WP-QA-d7b): one grouped query.
	 * `critical` rows count as `error`, so the four chips add up to the unfiltered total.
	 *
	 * @param array $filters Filters as for search(); `level` is ignored.
	 * @return array{error:int,warning:int,info:int,debug:int}
	 */
	public function count_by_level( array $filters ): array {
		unset( $filters['level'] );
		list( $where, $args ) = $this->search_where( $filters );
		$table                = $this->table();
		$out                  = array(
			'error'   => 0,
			'warning' => 0,
			'info'    => 0,
			'debug'   => 0,
		);
		foreach ( $this->rows( "SELECT level, COUNT(*) AS n FROM {$table} WHERE {$where} GROUP BY level", $args ) as $r ) {
			$level = (int) $r['level'];
			if ( $level >= self::LEVELS['error'] ) {
				$out['error'] += (int) $r['n'];
			} elseif ( $level >= self::LEVELS['warning'] ) {
				$out['warning'] += (int) $r['n'];
			} elseif ( $level >= self::LEVELS['info'] ) {
				$out['info'] += (int) $r['n'];
			} else {
				$out['debug'] += (int) $r['n'];
			}
		}
		return $out;
	}

	/**
	 * WHERE clause for search().
	 *
	 * @param array $f Filters.
	 * @return array{0:string,1:array}
	 */
	private function search_where( array $f ): array {
		$where = array( '1=1' );
		$args  = array();
		$map   = array(
			'level'   => array( 'level >= %d', 'int' ),
			'channel' => array( 'channel = %s', 'str' ),
			'code'    => array( 'code = %s', 'str' ),
			'run_id'  => array( 'run_id = %d', 'int' ),
			'from'    => array( 'created_gmt >= %s', 'str' ),
			'to'      => array( 'created_gmt <= %s', 'str' ),
			'since'   => array( 'created_gmt >= %s', 'str' ),
		);
		foreach ( $map as $key => $sql ) {
			if ( isset( $f[ $key ] ) && '' !== (string) $f[ $key ] ) {
				$where[] = $sql[0];
				$args[]  = 'int' === $sql[1] ? (int) $f[ $key ] : (string) $f[ $key ];
			}
		}
		if ( isset( $f['search'] ) && '' !== (string) $f['search'] ) {
			$where[] = 'message LIKE %s';
			$args[]  = '%' . $this->db->esc_like( (string) $f['search'] ) . '%';
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Multibyte-safe cut.
	 *
	 * @param string $s   Text.
	 * @param int    $max Max characters.
	 * @return string
	 */
	private static function cut( string $s, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}
}
