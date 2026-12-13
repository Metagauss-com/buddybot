<?php
/**
 * Jobs: unit of work and idempotence (SRS 03 section 3.7, 8.2, DAT-125).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Storage\Repository;

use DPWAP\AIAdvisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job rows with the atomic claim and lease-token compare-and-set.
 */
final class JobRepository extends BaseRepository {

	protected const NAME = 'jobs';

	public const STATUSES   = array( 'pending', 'leased', 'retry_wait', 'succeeded', 'failed', 'skipped', 'cancelled', 'awaiting_batch' );
	public const STAGES     = array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' );
	public const EXEC_MODES = array( 'sync', 'batch', 'split' );
	public const CHUNK      = 200;

	protected const COLUMNS      = array( 'id', 'run_id', 'stage', 'item_type', 'item_id', 'item_key', 'status', 'priority', 'attempts', 'max_attempts', 'next_attempt_gmt', 'lease_token', 'lease_expires_gmt', 'input_hash', 'input_json', 'output_json', 'raw_response', 'provider', 'model', 'schema_version', 'prompt_version', 'expected_seconds', 'exec_mode', 'batch_ref', 'tokens_in', 'tokens_out', 'cost_micros', 'error_code', 'error_message', 'created_gmt', 'started_gmt', 'finished_gmt' );
	protected const JSON_COLUMNS = array( 'input_json', 'output_json' );
	protected const INT_COLUMNS  = array( 'id', 'run_id', 'item_id', 'priority', 'attempts', 'max_attempts', 'schema_version', 'expected_seconds', 'tokens_in', 'tokens_out', 'cost_micros' );

	/**
	 * Columns written by enqueue_many, in order.
	 */
	private const ENQUEUE_COLUMNS = array( 'run_id', 'stage', 'item_type', 'item_id', 'item_key', 'priority', 'input_json', 'input_hash', 'expected_seconds', 'exec_mode', 'created_gmt' );

	/**
	 * Enqueues items; duplicates of (run_id, stage, item_key) are ignored.
	 *
	 * @param int     $run_id Run id.
	 * @param string  $stage  Stage.
	 * @param array[] $items  item_key required; item_type, item_id, priority, input_json, input_hash, expected_seconds, exec_mode optional.
	 * @return int Rows inserted.
	 * @throws \InvalidArgumentException On a bad stage, exec mode or empty item key.
	 */
	public function enqueue_many( int $run_id, string $stage, array $items ): int {
		self::must_be( $stage, self::STAGES );
		$table = $this->table();
		$cols  = implode( ', ', self::ENQUEUE_COLUMNS );
		$now   = Clock::now_gmt();
		$n     = 0;
		foreach ( array_chunk( $items, self::CHUNK ) as $chunk ) {
			$tuples = array();
			$args   = array();
			foreach ( $chunk as $item ) {
				$key = (string) ( $item['item_key'] ?? '' );
				if ( '' === $key ) {
					throw new \InvalidArgumentException( 'item_key is required.' );
				}
				$row   = $this->dehydrate(
					array(
						'run_id'           => $run_id,
						'stage'            => $stage,
						'item_type'        => (string) ( $item['item_type'] ?? '' ),
						'item_id'          => (int) ( $item['item_id'] ?? 0 ),
						'item_key'         => $key,
						'priority'         => (int) ( $item['priority'] ?? 10 ),
						'input_json'       => $item['input_json'] ?? null,
						'input_hash'       => (string) ( $item['input_hash'] ?? '' ),
						'expected_seconds' => (int) ( $item['expected_seconds'] ?? 0 ),
						'exec_mode'        => self::must_be( (string) ( $item['exec_mode'] ?? 'sync' ), self::EXEC_MODES ),
						'created_gmt'      => $now,
					)
				);
				$tuple = array();
				foreach ( self::ENQUEUE_COLUMNS as $col ) {
					if ( null === $row[ $col ] ) {
						$tuple[] = 'NULL';
						continue;
					}
					$tuple[] = in_array( $col, self::INT_COLUMNS, true ) ? '%d' : '%s';
					$args[]  = $row[ $col ];
				}
				$tuples[] = '(' . implode( ',', $tuple ) . ')';
			}
			$n += $this->write( "INSERT IGNORE INTO {$table} ({$cols}) VALUES " . implode( ',', $tuples ), $args );
		}
		return $n;
	}

	/**
	 * Claims the next due job of a run (DAT-125): one UPDATE with ORDER BY/LIMIT is the compare-and-set.
	 *
	 * @param int $run_id        Run id.
	 * @param int $lease_seconds Lease length.
	 * @return array|null The leased job, or null when none is due.
	 */
	public function claim( int $run_id, int $lease_seconds ): ?array {
		$table = $this->table();
		$token = bin2hex( random_bytes( 16 ) );
		$now   = Clock::now_gmt();
		$until = Clock::now_gmt( $lease_seconds );
		$sql   = "UPDATE {$table} SET status = 'leased', lease_token = %s, lease_expires_gmt = %s, attempts = attempts + 1, started_gmt = IFNULL(started_gmt, %s) WHERE status IN ('pending','retry_wait') AND (next_attempt_gmt IS NULL OR next_attempt_gmt <= %s) AND run_id = %d ORDER BY priority DESC, id ASC LIMIT 1";
		if ( 1 !== $this->write( $sql, array( $token, $until, $now, $now, $run_id ) ) ) {
			return null;
		}
		$rows = $this->rows( "SELECT * FROM {$table} WHERE lease_token = %s", array( $token ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Marks a leased job succeeded (CAS on status and lease token).
	 *
	 * @param int    $id          Job id.
	 * @param string $lease_token Token from claim().
	 * @param array  $set         Other columns (output_json, tokens, cost, ...).
	 * @return bool
	 */
	public function complete( int $id, string $lease_token, array $set ): bool {
		unset( $set['status'], $set['lease_token'] );
		$set['status']            = 'succeeded';
		$set['finished_gmt']      = $set['finished_gmt'] ?? Clock::now_gmt();
		$set['lease_expires_gmt'] = null;
		return $this->cas_update( $id, 'leased', $set, array( 'lease_token' => $lease_token ) );
	}

	/**
	 * Schedules a retry, or fails the job when attempts are exhausted.
	 *
	 * @param int    $id               Job id.
	 * @param string $lease_token      Token from claim().
	 * @param string $next_attempt_gmt When to retry.
	 * @param string $error_code       Error code.
	 * @param string $error_message    Error message.
	 * @return bool
	 */
	public function retry_later( int $id, string $lease_token, string $next_attempt_gmt, string $error_code, string $error_message ): bool {
		$table = $this->table();
		$sql   = "UPDATE {$table} SET status = IF(attempts >= max_attempts, 'failed', 'retry_wait'), finished_gmt = IF(attempts >= max_attempts, %s, finished_gmt), next_attempt_gmt = %s, error_code = %s, error_message = %s, lease_token = '', lease_expires_gmt = NULL WHERE id = %d AND status = 'leased' AND lease_token = %s";
		$args  = array( Clock::now_gmt(), $next_attempt_gmt, substr( $error_code, 0, 40 ), substr( $error_message, 0, 500 ), $id, $lease_token );
		return 1 === $this->write( $sql, $args );
	}

	/**
	 * Fails a leased job.
	 *
	 * @param int    $id            Job id.
	 * @param string $lease_token   Token from claim().
	 * @param string $error_code    Error code.
	 * @param string $error_message Error message.
	 * @return bool
	 */
	public function fail( int $id, string $lease_token, string $error_code, string $error_message ): bool {
		return $this->cas_update(
			$id,
			'leased',
			array(
				'status'            => 'failed',
				'finished_gmt'      => Clock::now_gmt(),
				'error_code'        => substr( $error_code, 0, 40 ),
				'error_message'     => substr( $error_message, 0, 500 ),
				'lease_expires_gmt' => null,
			),
			array( 'lease_token' => $lease_token )
		);
	}

	/**
	 * Reaper (8.2): expired leases go back to pending; attempts are not reset, so a crash-looping
	 * job that already used max_attempts is failed instead of re-queued.
	 *
	 * @param int $limit Max rows.
	 * @return int Rows changed.
	 */
	public function release_expired( int $limit = 100 ): int {
		$table = $this->table();
		$now   = Clock::now_gmt();
		$sql   = "UPDATE {$table} SET status = IF(attempts >= max_attempts, 'failed', 'pending'), finished_gmt = IF(attempts >= max_attempts, %s, finished_gmt), error_code = IF(attempts >= max_attempts, 'lease_expired', error_code), lease_token = '', lease_expires_gmt = NULL WHERE status = 'leased' AND lease_expires_gmt < %s ORDER BY id ASC LIMIT %d";
		return $this->write( $sql, array( $now, $now, max( 1, min( self::MAX_BATCH, $limit ) ) ) );
	}

	/**
	 * Moves due retry_wait jobs of a run to pending (status displays; claim() also takes due retries).
	 *
	 * @param int $run_id Run id.
	 * @return int Rows changed.
	 */
	public function promote_due_retries( int $run_id ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET status = 'pending' WHERE run_id = %d AND status = 'retry_wait' AND (next_attempt_gmt IS NULL OR next_attempt_gmt <= %s)", array( $run_id, Clock::now_gmt() ) );
	}

	/**
	 * Count per status for a run.
	 *
	 * @param int $run_id Run id.
	 * @return array<string,int>
	 */
	public function counts_by_status( int $run_id ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT status, COUNT(*) AS n FROM {$table} WHERE run_id = %d GROUP BY status", array( $run_id ) ) as $r ) {
			$out[ (string) $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Nulls raw_response and input_json of jobs finished before the cutoff (14-day rule, DAT-041),
	 * except failed jobs and jobs of the kept runs.
	 *
	 * @param string $before_gmt   Cutoff.
	 * @param int[]  $keep_run_ids Runs to keep (the 3 most recent).
	 * @param int    $limit        Max rows.
	 * @return int Rows changed.
	 */
	public function null_old_payloads( string $before_gmt, array $keep_run_ids, int $limit = 1000 ): int {
		$table = $this->table();
		$sql   = "UPDATE {$table} SET raw_response = NULL, input_json = NULL WHERE finished_gmt IS NOT NULL AND finished_gmt < %s AND status <> 'failed' AND (raw_response IS NOT NULL OR input_json IS NOT NULL)";
		$args  = array( $before_gmt );
		$keep  = array_values( array_unique( array_map( 'intval', $keep_run_ids ) ) );
		if ( array() !== $keep ) {
			$sql .= ' AND run_id NOT IN (' . $this->placeholders( $keep, '%d' ) . ')';
			$args = array_merge( $args, $keep );
		}
		$args[] = max( 1, min( self::MAX_BATCH, $limit ) );
		return $this->write( $sql . ' LIMIT %d', $args );
	}

	/**
	 * Prune candidates: jobs finished before the cutoff.
	 *
	 * @param string $finished_before_gmt Cutoff.
	 * @param int    $limit               Max ids.
	 * @return int[]
	 */
	public function prune_ids( string $finished_before_gmt, int $limit = 1000 ): array {
		return $this->select_ids( 'finished_gmt IS NOT NULL AND finished_gmt < %s', array( $finished_before_gmt ), $limit );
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
}
