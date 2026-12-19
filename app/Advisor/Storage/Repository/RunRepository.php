<?php
/**
 * Runs table repository (SRS 03 section 3.6, DAT-050, 8.2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pipeline runs with idempotent creation and compare-and-set status changes.
 */
final class RunRepository extends BaseRepository {

	protected const NAME = 'runs';

	public const STATUSES       = array( 'queued', 'running', 'paused', 'waiting', 'completed', 'completed_with_errors', 'failed', 'cancelled' );
	public const ACTIVE         = array( 'queued', 'running', 'paused', 'waiting' );
	public const FINAL_STATUSES = array( 'completed', 'completed_with_errors', 'failed', 'cancelled' );
	public const PAUSE_REASONS  = array( 'budget_run', 'budget_day', 'budget_month', 'circuit_open', 'admin', 'rate_limited', 'consent_revoked', 'no_cron', 'host_time_limit', 'throttled' );
	public const TRIGGER_TYPES  = array( 'daily', 'schedule', 'manual', 'publish', 'retry', 'onboarding' );
	public const MODES          = array( 'refresh', 'analysis', 'dry_run', 'post' );

	protected const COLUMNS      = array( 'id', 'idempotency_key', 'trigger_type', 'mode', 'status', 'stage', 'pause_reason', 'scope_json', 'settings_json', 'cursor_json', 'estimate_json', 'stats_json', 'budget_cap_micros', 'spent_micros', 'tokens_in', 'tokens_out', 'jobs_total', 'jobs_done', 'jobs_failed', 'error_code', 'error_message', 'created_by', 'created_gmt', 'started_gmt', 'heartbeat_gmt', 'finished_gmt' );
	protected const JSON_COLUMNS = array( 'scope_json', 'settings_json', 'cursor_json', 'estimate_json', 'stats_json' );
	protected const INT_COLUMNS  = array( 'id', 'budget_cap_micros', 'spent_micros', 'tokens_in', 'tokens_out', 'jobs_total', 'jobs_done', 'jobs_failed', 'created_by' );

	/**
	 * Creates a run, or returns the existing run with the same idempotency key (DAT-050).
	 *
	 * @param array $row Column => value; trigger_type required.
	 * @return array The stored row.
	 * @throws \InvalidArgumentException On a bad trigger/mode/status or a missing key for non-manual runs.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	public function create( array $row ): array {
		unset( $row['id'] );
		$trigger = self::must_be( (string) ( $row['trigger_type'] ?? '' ), self::TRIGGER_TYPES );
		$key     = (string) ( $row['idempotency_key'] ?? '' );
		if ( '' === $key ) {
			if ( 'manual' !== $trigger ) {
				throw new \InvalidArgumentException( 'Idempotency key required.' );
			}
			$key = 'manual:' . Hasher::uuid4();
		}
		$row['idempotency_key'] = $key;
		$row['mode']            = self::must_be( (string) ( $row['mode'] ?? 'analysis' ), self::MODES );
		$row['status']          = self::must_be( (string) ( $row['status'] ?? 'queued' ), self::STATUSES );
		$row['created_gmt']     = $row['created_gmt'] ?? Clock::now_gmt();

		$id  = $this->upsert_row( $row, array() );
		$out = $id > 0 ? $this->find( $id ) : null;
		if ( null === $out ) {
			throw new \RuntimeException( 'Run could not be stored.' );
		}
		return $out;
	}

	/**
	 * Compare-and-set status change.
	 *
	 * @param int    $id   Run id.
	 * @param string $from Expected status.
	 * @param string $to   New status.
	 * @param array  $set  Other columns to set.
	 * @return bool
	 */
	public function transition( int $id, string $from, string $to, array $set = array() ): bool {
		self::must_be( $from, self::STATUSES );
		$set['status'] = self::must_be( $to, self::STATUSES );
		if ( isset( $set['pause_reason'] ) && '' !== $set['pause_reason'] ) {
			self::must_be( (string) $set['pause_reason'], self::PAUSE_REASONS );
		}
		return $this->cas_update( $id, $from, $set );
	}

	/**
	 * The newest run that is not final.
	 *
	 * @return array|null
	 */
	public function active(): ?array {
		$table = $this->table();
		$in    = $this->placeholders( self::ACTIVE, '%s' );
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE status IN ({$in}) ORDER BY id DESC LIMIT 1", self::ACTIVE );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Sets heartbeat_gmt to now.
	 *
	 * @param int $id Run id.
	 * @return bool True when the run exists.
	 */
	public function heartbeat( int $id ): bool {
		$table = $this->table();
		$n     = $this->write( "UPDATE {$table} SET heartbeat_gmt = %s WHERE id = %d", array( Clock::now_gmt(), $id ) );
		return 1 === $n || $this->exists( $id );
	}

	/**
	 * Atomically adds usage to the run totals.
	 *
	 * @param int $id          Run id.
	 * @param int $tokens_in   Input tokens.
	 * @param int $tokens_out  Output tokens.
	 * @param int $cost_micros Cost in micro-units.
	 * @return bool True when the run exists.
	 */
	public function add_usage( int $id, int $tokens_in, int $tokens_out, int $cost_micros ): bool {
		$table = $this->table();
		$sql   = "UPDATE {$table} SET spent_micros = spent_micros + %d, tokens_in = tokens_in + %d, tokens_out = tokens_out + %d WHERE id = %d";
		$n     = $this->write( $sql, array( max( 0, $cost_micros ), max( 0, $tokens_in ), max( 0, $tokens_out ), $id ) );
		return 1 === $n || $this->exists( $id );
	}

	/**
	 * Prune candidates: final runs finished before the cutoff.
	 *
	 * @param string $finished_before_gmt Cutoff.
	 * @param int    $limit               Max ids.
	 * @return int[]
	 */
	public function prune_ids( string $finished_before_gmt, int $limit = 1000 ): array {
		$in = $this->placeholders( self::FINAL_STATUSES, '%s' );
		return $this->select_ids( "finished_gmt IS NOT NULL AND finished_gmt < %s AND status IN ({$in})", array_merge( array( $finished_before_gmt ), self::FINAL_STATUSES ), $limit );
	}

	/**
	 * Decoded stats_json of the most recent completed runs, newest first (estimator calibration, AIP-133; WP-06).
	 *
	 * @param int $limit Max runs (1..100).
	 * @return array[] One stats array per run.
	 */
	public function recent_stats( int $limit = 20 ): array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT id, stats_json FROM {$table} WHERE status IN (%s, %s) AND finished_gmt IS NOT NULL ORDER BY finished_gmt DESC, id DESC LIMIT %d", array( 'completed', 'completed_with_errors', max( 1, min( 100, $limit ) ) ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = is_array( $row['stats_json'] ?? null ) ? $row['stats_json'] : array();
		}
		return $out;
	}

	/**
	 * Latest `started_gmt` of runs in the given modes (SRS 11 LIC-062 interval rule, WP-11).
	 *
	 * @param string[]    $modes      Run modes (unknown ones ignored).
	 * @param string|null $before_gmt Only runs started strictly before this time (excludes the asking run).
	 * @return string|null
	 */
	public function last_started_gmt( array $modes, ?string $before_gmt = null ): ?string {
		$modes = array_values( array_intersect( $modes, self::MODES ) );
		if ( array() === $modes ) {
			return null;
		}
		$table = $this->table();
		$sql   = "SELECT MAX(started_gmt) FROM {$table} WHERE started_gmt IS NOT NULL AND mode IN (" . $this->placeholders( $modes, '%s' ) . ')';
		$args  = $modes;
		if ( null !== $before_gmt ) {
			$sql   .= ' AND started_gmt < %s';
			$args[] = $before_gmt;
		}
		$v = $this->value( $sql, $args );
		return null === $v || '' === $v ? null : (string) $v;
	}

	/**
	 * Active runs whose heartbeat is older than the cutoff (run reaper, JOB-106).
	 *
	 * @param string $heartbeat_before_gmt Cutoff.
	 * @return array[]
	 */
	public function stale_active( string $heartbeat_before_gmt ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE status IN ('running','waiting') AND (heartbeat_gmt IS NULL OR heartbeat_gmt < %s) ORDER BY id ASC LIMIT %d", array( $heartbeat_before_gmt, 20 ) );
	}

	/**
	 * Replaces cursor_json.
	 *
	 * @param int   $id     Run id.
	 * @param array $cursor Cursor.
	 * @return bool True when the run exists.
	 */
	public function set_cursor( int $id, array $cursor ): bool {
		return $this->set_columns( $id, array( 'cursor_json' => $cursor ) );
	}

	/**
	 * Moves the run to the next stage only when it is still at the expected one (CAS on stage).
	 *
	 * @param int    $id     Run id.
	 * @param string $from   Expected stage ('' = none yet).
	 * @param string $to     New stage.
	 * @param array  $cursor New cursor.
	 * @return bool
	 */
	public function advance_stage( int $id, string $from, string $to, array $cursor ): bool {
		$table                  = $this->table();
		list( $set_sql, $args ) = $this->set_clause(
			$this->dehydrate(
				array(
					'stage'       => $to,
					'cursor_json' => $cursor,
				)
			)
		);
		$args[]                 = $id;
		$args[]                 = $from;
		return 1 === $this->write( "UPDATE {$table} SET {$set_sql} WHERE id = %d AND IFNULL(stage, '') = %s", $args );
	}

	/**
	 * Shallow-merges keys into stats_json (read-modify-write; callers hold the runner lock).
	 *
	 * @param int   $id    Run id.
	 * @param array $stats Keys.
	 * @return bool
	 */
	public function merge_stats( int $id, array $stats ): bool {
		$run = $this->find( $id );
		if ( null === $run ) {
			return false;
		}
		$cur = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		return $this->set_columns( $id, array( 'stats_json' => array_merge( $cur, $stats ) ) );
	}

	/**
	 * Sets job counters.
	 *
	 * @param int $id     Run id.
	 * @param int $total  Jobs total.
	 * @param int $done   Jobs done.
	 * @param int $failed Jobs failed.
	 * @return bool
	 */
	public function set_progress( int $id, int $total, int $done, int $failed ): bool {
		return $this->set_columns(
			$id,
			array(
				'jobs_total'  => max( 0, $total ),
				'jobs_done'   => max( 0, $done ),
				'jobs_failed' => max( 0, $failed ),
			)
		);
	}

	/**
	 * Newest run of a mode.
	 *
	 * @param string $mode Mode.
	 * @return array|null
	 */
	public function latest_by_mode( string $mode ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE mode = %s ORDER BY id DESC LIMIT 1", array( self::must_be( $mode, self::MODES ) ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Run by idempotency key.
	 *
	 * @param string $key Key.
	 * @return array|null
	 */
	public function find_by_key( string $key ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE idempotency_key = %s LIMIT 1", array( $key ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Writes columns of a run (no status change).
	 *
	 * @param int   $id  Run id.
	 * @param array $set Columns.
	 * @return bool True when the run exists.
	 */
	private function set_columns( int $id, array $set ): bool {
		unset( $set['status'], $set['id'] );
		$table                  = $this->table();
		list( $set_sql, $args ) = $this->set_clause( $this->dehydrate( $set ) );
		$args[]                 = $id;
		$n                      = $this->write( "UPDATE {$table} SET {$set_sql} WHERE id = %d", $args );
		return 1 === $n || $this->exists( $id );
	}

	/**
	 * Rows referencing a user (privacy exporter, WP-04).
	 *
	 * @param int $user_id User id.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return array[]
	 */
	public function user_refs( int $user_id, int $limit, int $offset ): array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT id, created_gmt FROM {$table} WHERE created_by = %d ORDER BY id ASC LIMIT %d OFFSET %d", array( $user_id, self::limit( $limit ), max( 0, $offset ) ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'table'  => self::NAME,
				'id'     => (int) $r['id'],
				'column' => 'created_by',
				'gmt'    => $r['created_gmt'],
			);
		}
		return $out;
	}

	/**
	 * Blanks a user's id (privacy eraser, D-067(4)); rows are kept.
	 *
	 * @param int $user_id User id.
	 * @return int Rows changed.
	 */
	public function anonymise_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET created_by = 0 WHERE created_by = %d", array( $user_id ) );
	}

	/**
	 * Whether a run exists.
	 *
	 * @param int $id Run id.
	 * @return bool
	 */
	private function exists( int $id ): bool {
		$table = $this->table();
		return null !== $this->value( "SELECT id FROM {$table} WHERE id = %d", array( $id ) );
	}

	/**
	 * Stats of runs finished since a time (PIP-218 (a) counts plan items of other runs, WP-13b).
	 *
	 * @param string $since_gmt Start (inclusive).
	 * @param int    $limit     Max runs (1..100).
	 * @return array[] Rows with id, stats_json.
	 */
	public function stats_since( string $since_gmt, int $limit = 50 ): array {
		$table = $this->table();
		return $this->rows( "SELECT id, stats_json FROM {$table} WHERE finished_gmt IS NOT NULL AND finished_gmt >= %s ORDER BY id DESC LIMIT %d", array( $since_gmt, max( 1, min( 100, $limit ) ) ) );
	}

	/**
	 * Orderable columns of the REST list (WP-17b; first = default).
	 */
	public const ORDERBY = array( 'id', 'created_gmt', 'finished_gmt' );

	/**
	 * REST list page (WP-17b): filters mode[], status[]; full rows (callers pick the fields).
	 *
	 * @param array  $filters Filters mode, status (string or string[]).
	 * @param string $orderby One of ORDERBY.
	 * @param string $order   ASC|DESC.
	 * @param int    $limit   Page size.
	 * @param int    $offset  Offset.
	 * @return array[]
	 */
	public function search( array $filters, string $orderby, string $order, int $limit, int $offset ): array {
		$where = $this->search_where( $filters );
		if ( null === $where ) {
			return array();
		}
		$table  = $this->table();
		$col    = self::orderby( $orderby, self::ORDERBY, 'id' );
		$dir    = self::order( $order );
		$args   = $where[1];
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		return $this->rows( "SELECT * FROM {$table} WHERE {$where[0]} ORDER BY {$col} {$dir}, id {$dir} LIMIT %d OFFSET %d", $args );
	}

	/**
	 * Row count for search() filters.
	 *
	 * @param array $filters Filters.
	 * @return int
	 */
	public function search_count( array $filters ): int {
		$where = $this->search_where( $filters );
		if ( null === $where ) {
			return 0;
		}
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where[0]}", $where[1] );
	}

	/**
	 * WHERE clause and values for search(); null when a filter can match nothing.
	 *
	 * @param array $filters Filters.
	 * @return array{0:string,1:array}|null
	 */
	private function search_where( array $filters ): ?array {
		$where = array( '1=1' );
		$args  = array();
		foreach ( array(
			'status' => self::STATUSES,
			'mode'   => self::MODES,
		) as $col => $allowed ) {
			if ( empty( $filters[ $col ] ) ) {
				continue;
			}
			$values = array_values( array_intersect( (array) $filters[ $col ], $allowed ) );
			if ( array() === $values ) {
				return null;
			}
			$where[] = "{$col} IN (" . $this->placeholders( $values, '%s' ) . ')';
			$args    = array_merge( $args, $values );
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Deletes rows by id (WP-QA-b demo clear; additive).
	 *
	 * @param int[] $ids Ids.
	 * @return int Rows deleted.
	 */
	public function delete_by_ids( array $ids ): int {
		return $this->delete_ids( $ids );
	}
}
