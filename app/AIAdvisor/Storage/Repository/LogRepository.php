<?php
/**
 * Module log rows (SRS 03 section 3.10). Content rules (redaction) belong to WP-05.
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Storage\Repository;

use DPWAP\AIAdvisor\Support\Clock;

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
		foreach ( array(
			'channel'    => 24,
			'code'       => 40,
			'message'    => 500,
			'request_id' => 12,
		) as $col => $max ) {
			if ( isset( $row[ $col ] ) ) {
				$row[ $col ] = self::cut( (string) $row[ $col ], $max );
			}
		}
		return $this->insert_row( $row );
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
		$or   = array();
		$args = array();
		foreach ( $level_cutoffs_gmt as $level => $cutoff ) {
			$or[]   = '(level = %d AND created_gmt < %s)';
			$args[] = (int) $level;
			$args[] = (string) $cutoff;
		}
		if ( array() === $or ) {
			return array();
		}
		return $this->select_ids( implode( ' OR ', $or ), $args, $limit );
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
