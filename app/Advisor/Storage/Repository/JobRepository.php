<?php
/**
 * Jobs: unit of work and idempotence (SRS 03 section 3.7, 8.2, DAT-125).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;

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
	 * @param int      $run_id            Run id.
	 * @param int      $lease_seconds     Lease length.
	 * @param string[] $exclude_providers Providers whose circuit is open or that are rate limited (WP-12).
	 * @param string   $stage             Only jobs of this stage ('' = any; WP-21a early finish).
	 * @return array|null The leased job, or null when none is due.
	 */
	public function claim( int $run_id, int $lease_seconds, array $exclude_providers = array(), string $stage = '' ): ?array {
		$table = $this->table();
		$token = bin2hex( random_bytes( 16 ) );
		$now   = Clock::now_gmt();
		$until = Clock::now_gmt( $lease_seconds );
		$sql   = "UPDATE {$table} SET status = 'leased', lease_token = %s, lease_expires_gmt = %s, attempts = attempts + 1, started_gmt = IFNULL(started_gmt, %s) WHERE status IN ('pending','retry_wait') AND (next_attempt_gmt IS NULL OR next_attempt_gmt <= %s) AND run_id = %d";
		$args  = array( $token, $until, $now, $now, $run_id );
		$skip  = array_values( array_unique( array_filter( array_map( 'strval', $exclude_providers ) ) ) );
		if ( array() !== $skip ) {
			$sql .= ' AND provider NOT IN (' . $this->placeholders( $skip, '%s' ) . ')';
			$args = array_merge( $args, $skip );
		}
		if ( '' !== $stage ) {
			$sql   .= ' AND stage = %s';
			$args[] = $stage;
		}
		$sql .= ' ORDER BY priority DESC, id ASC LIMIT 1';
		if ( 1 !== $this->write( $sql, $args ) ) {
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
	 * Extends a lease (CAS on the token).
	 *
	 * @param int    $id        Job id.
	 * @param string $token     Lease token.
	 * @param string $until_gmt New expiry.
	 * @return bool
	 */
	public function extend_lease( int $id, string $token, string $until_gmt ): bool {
		return $this->cas_update( $id, 'leased', array( 'lease_expires_gmt' => $until_gmt ), array( 'lease_token' => $token ) );
	}

	/**
	 * Leased job -> awaiting_batch with the batch id (lease cleared; the reaper never touches it).
	 *
	 * @param int    $id        Job id.
	 * @param string $token     Lease token.
	 * @param string $batch_ref Batch id.
	 * @return bool
	 */
	public function set_awaiting_batch( int $id, string $token, string $batch_ref ): bool {
		return $this->cas_update(
			$id,
			'leased',
			array(
				'status'            => 'awaiting_batch',
				'exec_mode'         => 'batch',
				'batch_ref'         => substr( $batch_ref, 0, 100 ),
				'lease_token'       => '',
				'lease_expires_gmt' => null,
			),
			array( 'lease_token' => $token )
		);
	}

	/**
	 * Awaiting job -> leased (to settle its batch result through the normal paths). Attempts unchanged.
	 *
	 * @param int    $id            Job id.
	 * @param string $batch_ref     Batch id.
	 * @param int    $lease_seconds Lease.
	 * @return string|null New token, or null when the job is no longer waiting on this batch.
	 */
	public function lease_awaiting( int $id, string $batch_ref, int $lease_seconds ): ?string {
		$token = bin2hex( random_bytes( 16 ) );
		$ok    = $this->cas_update(
			$id,
			'awaiting_batch',
			array(
				'status'            => 'leased',
				'lease_token'       => $token,
				'lease_expires_gmt' => Clock::now_gmt( $lease_seconds ),
			),
			array( 'batch_ref' => $batch_ref )
		);
		return $ok ? $token : null;
	}

	/**
	 * Awaiting job -> pending with a new exec mode (expired/abandoned batch, JOB-125).
	 *
	 * @param int    $id        Job id.
	 * @param string $batch_ref Batch id.
	 * @param string $mode      New exec mode.
	 * @return bool
	 */
	public function unbatch( int $id, string $batch_ref, string $mode ): bool {
		return $this->cas_update(
			$id,
			'awaiting_batch',
			array(
				'status'    => 'pending',
				'exec_mode' => self::must_be( $mode, self::EXEC_MODES ),
				'batch_ref' => '',
			),
			array( 'batch_ref' => $batch_ref )
		);
	}

	/**
	 * Jobs of a run waiting on a batch.
	 *
	 * @param int    $run_id    Run id.
	 * @param string $batch_ref Batch id.
	 * @return array[]
	 */
	public function by_batch( int $run_id, string $batch_ref ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE run_id = %d AND batch_ref = %s AND status = 'awaiting_batch' ORDER BY id ASC LIMIT %d", array( $run_id, $batch_ref, self::MAX_BATCH ) );
	}

	/**
	 * Jobs of a run stage, id order (WP-14: verify reads drafts, finalize reads verdicts).
	 *
	 * @param int    $run_id Run id.
	 * @param string $stage  Stage.
	 * @return array[]
	 */
	public function in_stage( int $run_id, string $stage ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE run_id = %d AND stage = %s ORDER BY id ASC LIMIT %d", array( $run_id, $stage, self::MAX_BATCH ) );
	}

	/**
	 * Open jobs of a stage (pending|leased|retry_wait|awaiting_batch): the advancer barrier.
	 *
	 * @param int    $run_id Run id.
	 * @param string $stage  Stage.
	 * @return int
	 */
	public function open_in_stage( int $run_id, string $stage ): int {
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE run_id = %d AND stage = %s AND status IN ('pending','leased','retry_wait','awaiting_batch')", array( $run_id, $stage ) );
	}

	/**
	 * Retry failed (JOB-105): failed jobs back to pending with attempts 0.
	 *
	 * @param int $run_id Run id.
	 * @return int Rows changed.
	 */
	public function reset_failed( int $run_id ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_gmt = NULL, finished_gmt = NULL, error_code = '', error_message = '' WHERE run_id = %d AND status = 'failed'", array( $run_id ) );
	}

	/**
	 * Host killed the request while this job was leased (JOB-124): back to pending, never sync again.
	 *
	 * @param string $token Lease token.
	 * @return bool
	 */
	public function mark_host_time_limit( string $token ): bool {
		if ( '' === $token ) {
			return false;
		}
		$table = $this->table();
		$sql   = "UPDATE {$table} SET status = IF(attempts >= max_attempts, 'failed', 'pending'), finished_gmt = IF(attempts >= max_attempts, %s, finished_gmt), exec_mode = IF(exec_mode = 'sync', 'split', exec_mode), error_code = 'host_time_limit', lease_token = '', lease_expires_gmt = NULL WHERE status = 'leased' AND lease_token = %s";
		return 1 === $this->write( $sql, array( Clock::now_gmt(), $token ) );
	}

	/**
	 * Sets the exec mode of a job.
	 *
	 * @param int    $id   Job id.
	 * @param string $mode Mode.
	 * @return bool
	 */
	public function set_exec_mode( int $id, string $mode ): bool {
		$table = $this->table();
		return 1 === $this->write( "UPDATE {$table} SET exec_mode = %s WHERE id = %d", array( self::must_be( $mode, self::EXEC_MODES ), $id ) );
	}

	/**
	 * Leased job -> skipped.
	 *
	 * @param int    $id     Job id.
	 * @param string $token  Lease token.
	 * @param string $reason Reason code.
	 * @return bool
	 */
	public function skip( int $id, string $token, string $reason ): bool {
		return $this->cas_update(
			$id,
			'leased',
			array(
				'status'            => 'skipped',
				'finished_gmt'      => Clock::now_gmt(),
				'error_code'        => substr( $reason, 0, 40 ),
				'lease_expires_gmt' => null,
			),
			array( 'lease_token' => $token )
		);
	}

	/**
	 * Leased job -> pending again without using an attempt (time or memory ran out before it started).
	 *
	 * @param int    $id    Job id.
	 * @param string $token Lease token.
	 * @return bool
	 */
	public function unclaim( int $id, string $token ): bool {
		$table = $this->table();
		return 1 === $this->write( "UPDATE {$table} SET status = 'pending', attempts = GREATEST(attempts - 1, 0), lease_token = '', lease_expires_gmt = NULL WHERE id = %d AND status = 'leased' AND lease_token = %s", array( $id, $token ) );
	}

	/**
	 * Sets max_attempts for the pending jobs of a stage (JOB-140 per-stage limits).
	 *
	 * @param int    $run_id Run id.
	 * @param string $stage  Stage.
	 * @param int    $max    Max attempts (1..20).
	 * @return int Rows changed.
	 */
	public function set_max_attempts( int $run_id, string $stage, int $max ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET max_attempts = %d WHERE run_id = %d AND stage = %s AND status = 'pending' AND attempts = 0", array( max( 1, min( 20, $max ) ), $run_id, self::must_be( $stage, self::STAGES ) ) );
	}

	/**
	 * Durations of recent successful sync calls of a provider+model (JOB-121).
	 *
	 * @param string $provider Provider.
	 * @param string $model    Model.
	 * @param int    $limit    Max rows (1..200).
	 * @return array<int,array{seconds:int,tokens_out:int}>
	 */
	public function recent_durations( string $provider, string $model, int $limit = 50 ): array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT TIMESTAMPDIFF(SECOND, started_gmt, finished_gmt) AS seconds, tokens_out FROM {$table} WHERE status = 'succeeded' AND provider = %s AND model = %s AND exec_mode = 'sync' AND started_gmt IS NOT NULL AND finished_gmt IS NOT NULL ORDER BY id DESC LIMIT %d", array( $provider, $model, self::limit( $limit ) ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'seconds'    => (int) $r['seconds'],
				'tokens_out' => (int) $r['tokens_out'],
			);
		}
		return $out;
	}

	/**
	 * Longest successful sync job duration among the last 200 (host profile, JOB-120).
	 *
	 * @return int Seconds.
	 */
	public function longest_success_seconds(): int {
		$table = $this->table();
		return (int) $this->value( "SELECT MAX(d) FROM (SELECT TIMESTAMPDIFF(SECOND, started_gmt, finished_gmt) AS d FROM {$table} WHERE status = 'succeeded' AND exec_mode = 'sync' AND started_gmt IS NOT NULL AND finished_gmt IS NOT NULL ORDER BY id DESC LIMIT %d) t", array( 200 ) );
	}

	/**
	 * Distinct batch refs of a run's awaiting jobs.
	 *
	 * @param int $run_id Run id.
	 * @return string[]
	 */
	public function awaiting_batches( int $run_id ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT DISTINCT batch_ref FROM {$table} WHERE run_id = %d AND status = 'awaiting_batch' LIMIT %d", array( $run_id, 100 ) ) as $r ) {
			$out[] = (string) $r['batch_ref'];
		}
		return $out;
	}

	/**
	 * Whether a run has any job that can be claimed now or later (not final, not awaiting a batch).
	 *
	 * @param int $run_id Run id.
	 * @return array{due:int,later:int,awaiting:int}
	 */
	public function work_summary( int $run_id ): array {
		$table = $this->table();
		$now   = Clock::now_gmt();
		$rows  = $this->rows( "SELECT SUM(status IN ('pending','retry_wait') AND (next_attempt_gmt IS NULL OR next_attempt_gmt <= %s)) AS due, SUM(status IN ('pending','retry_wait','leased')) AS open_jobs, SUM(status = 'awaiting_batch') AS awaiting FROM {$table} WHERE run_id = %d", array( $now, $run_id ) );
		$r     = $rows ? $rows[0] : array();
		return array(
			'due'      => (int) ( $r['due'] ?? 0 ),
			'later'    => (int) ( $r['open_jobs'] ?? 0 ),
			'awaiting' => (int) ( $r['awaiting'] ?? 0 ),
		);
	}

	/**
	 * Earliest next_attempt_gmt of a run's waiting retries, or null.
	 *
	 * @param int $run_id Run id.
	 * @return string|null
	 */
	public function next_retry_gmt( int $run_id ): ?string {
		$table = $this->table();
		$v     = $this->value( "SELECT MIN(next_attempt_gmt) FROM {$table} WHERE run_id = %d AND status IN ('pending','retry_wait') AND next_attempt_gmt IS NOT NULL", array( $run_id ) );
		return null === $v || '' === $v ? null : (string) $v;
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

	/**
	 * Newest succeeded job of a stage with this input hash, any run (06 PIP-002; WP-13a).
	 * Note: jobs.input_hash has no index yet (hardening item; WP-13a report).
	 *
	 * @param string $stage      Stage.
	 * @param string $input_hash Input hash.
	 * @return array|null
	 */
	public function find_succeeded_by_hash( string $stage, string $input_hash ): ?array {
		if ( '' === $input_hash ) {
			return null;
		}
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE stage = %s AND input_hash = %s AND status = 'succeeded' ORDER BY id DESC LIMIT 1", array( self::must_be( $stage, self::STAGES ), $input_hash ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Stores the pending action and the latest raw output on a leased job (06 PIP-024; A-13a-5).
	 *
	 * @param int    $id           Job id.
	 * @param string $lease_token  Lease token.
	 * @param array  $output       output_json.
	 * @param string $raw_response Raw model text of the latest attempt.
	 * @return bool
	 */
	public function stash_attempt( int $id, string $lease_token, array $output, string $raw_response ): bool {
		return $this->cas_update(
			$id,
			'leased',
			array(
				'output_json'  => $output,
				'raw_response' => substr( $raw_response, 0, 65535 ),
			),
			array( 'lease_token' => $lease_token )
		);
	}

	/**
	 * Sets the provider of the open jobs of a stage (batch routing and circuit exclusion; WP-13a).
	 *
	 * @param int    $run_id   Run id.
	 * @param string $stage    Stage.
	 * @param string $provider Provider id.
	 * @return int Rows changed.
	 */
	public function set_provider_for_stage( int $run_id, string $stage, string $provider ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET provider = %s WHERE run_id = %d AND stage = %s AND status IN ('pending','retry_wait') AND provider = ''", array( substr( $provider, 0, 20 ), $run_id, self::must_be( $stage, self::STAGES ) ) );
	}
}
