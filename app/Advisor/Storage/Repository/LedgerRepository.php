<?php
/**
 * Token and cost accounting (SRS 03 section 3.8; 05 AIP-120/121/152).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Cache;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ledger rows: reserve before a call, settle or void after it.
 */
final class LedgerRepository extends BaseRepository {

	protected const NAME = 'ledger';

	public const STATUSES   = array( 'reserved', 'settled', 'failed', 'void' );
	public const COUNTED    = array( 'reserved', 'settled', 'failed' );
	public const UNITS      = array( 'usd_micros', 'credit_micros' );
	public const PURPOSES   = array( '', 'digest', 'profile', 'plan', 'execute', 'verify', 'repair', 'regenerate', 'refine', 'test', 'rollup' );
	private const SETTLE_TO = array( 'settled', 'failed' );

	protected const COLUMNS     = array( 'id', 'run_id', 'job_id', 'attempt', 'usage_date', 'provider', 'model', 'tier', 'purpose', 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'unit', 'cost_micros', 'price_version', 'cost_estimated', 'status', 'is_batch', 'request_id', 'http_status', 'created_gmt' );
	protected const INT_COLUMNS = array( 'id', 'run_id', 'job_id', 'attempt', 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'cost_micros', 'cost_estimated', 'is_batch', 'http_status' );

	/**
	 * Writes a reservation (status reserved) before a provider call. job_id null = test/rollup row.
	 *
	 * @param array $row provider and model required.
	 * @return int Id (0 on failure, e.g. a duplicate job/attempt).
	 * @throws \InvalidArgumentException On missing provider/model or bad unit/purpose.
	 */
	public function reserve( array $row ): int {
		if ( empty( $row['provider'] ) || empty( $row['model'] ) ) {
			throw new \InvalidArgumentException( 'provider and model are required.' );
		}
		unset( $row['id'] );
		$row['status']      = 'reserved';
		$row['unit']        = self::must_be( (string) ( $row['unit'] ?? 'usd_micros' ), self::UNITS );
		$row['purpose']     = self::must_be( (string) ( $row['purpose'] ?? '' ), self::PURPOSES );
		$row['usage_date']  = $row['usage_date'] ?? Clock::today_gmt();
		$row['created_gmt'] = $row['created_gmt'] ?? Clock::now_gmt();
		if ( array_key_exists( 'job_id', $row ) && null !== $row['job_id'] ) {
			$row['job_id'] = (int) $row['job_id'];
		}
		return $this->insert_row( $row );
	}

	/**
	 * Settles a reservation with actual usage (CAS reserved -> settled|failed).
	 *
	 * @param int   $id    Ledger id.
	 * @param array $usage tokens_*, cost_micros, cost_estimated, request_id, http_status, price_version; status settled|failed.
	 * @return bool
	 */
	public function settle( int $id, array $usage ): bool {
		$allowed = array( 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'cost_micros', 'cost_estimated', 'request_id', 'http_status', 'price_version', 'is_batch' );
		$set     = array_intersect_key( $usage, array_flip( $allowed ) );
		$to      = self::must_be( (string) ( $usage['status'] ?? 'settled' ), self::SETTLE_TO );
		$set     = array( 'status' => $to ) + $set;
		return $this->cas_update( $id, 'reserved', $set );
	}

	/**
	 * Releases a reservation without usage.
	 *
	 * @param int $id Ledger id.
	 * @return bool
	 */
	public function void( int $id ): bool {
		return $this->cas_update( $id, 'reserved', array( 'status' => 'void' ) );
	}

	/**
	 * Cost sum of one unit over a date range (reserved + settled + failed). Cached 60 s unless $fresh.
	 *
	 * @param string $unit      Unit.
	 * @param string $from_date Y-m-d.
	 * @param string $to_date   Y-m-d.
	 * @param bool   $fresh     Bypass the cache (budget guards, DAT-043).
	 * @return int
	 */
	public function sum_cost( string $unit, string $from_date, string $to_date, bool $fresh = false ): int {
		self::must_be( $unit, self::UNITS );
		$key = 'sum:' . $unit . ':' . $from_date . ':' . $to_date;
		if ( ! $fresh ) {
			$cached = Cache::get( self::NAME, $key, $found );
			if ( $found ) {
				return (int) $cached;
			}
		}
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT COALESCE(SUM(cost_micros), 0) FROM {$table} WHERE unit = %s AND usage_date >= %s AND usage_date <= %s AND status IN ({$in})";
		$sum   = (int) $this->value( $sql, array_merge( array( $unit, $from_date, $to_date ), self::COUNTED ) );
		Cache::set( self::NAME, $key, $sum, MINUTE_IN_SECONDS );
		return $sum;
	}

	/**
	 * Cost sum of a run (never cached: budget enforcement reads the database, DAT-043).
	 *
	 * @param int    $run_id Run id.
	 * @param string $unit   Unit.
	 * @return int
	 */
	public function sum_for_run( int $run_id, string $unit ): int {
		self::must_be( $unit, self::UNITS );
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT COALESCE(SUM(cost_micros), 0) FROM {$table} WHERE run_id = %d AND unit = %s AND status IN ({$in})";
		return (int) $this->value( $sql, array_merge( array( $run_id, $unit ), self::COUNTED ) );
	}

	// WP-06 additions (SRS 05 AIP-112, AIP-123, AIP-114, JOB-124). Existing methods unchanged.

	public const ROLLUP_MARK  = 'rollup:';
	public const SUM_GROUPS   = array( 'purpose', 'provider', 'model', 'usage_date' );
	private const TOKEN_MAX   = 4294967295;
	private const SETTLE_KEYS = array( 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'cost_micros', 'cost_estimated', 'request_id', 'http_status', 'price_version', 'is_batch' );

	/**
	 * Settles a reservation and records the model that answered (CAS reserved -> settled|failed).
	 *
	 * @param int    $id    Ledger id.
	 * @param string $model Model that answered ('' keeps the reserved model).
	 * @param array  $usage As settle().
	 * @return bool
	 */
	public function settle_answered( int $id, string $model, array $usage ): bool {
		$set = array_intersect_key( $usage, array_flip( self::SETTLE_KEYS ) );
		$to  = self::must_be( (string) ( $usage['status'] ?? 'settled' ), self::SETTLE_TO );
		$set = array( 'status' => $to ) + $set;
		if ( '' !== $model ) {
			$set['model'] = substr( $model, 0, 80 );
		}
		return $this->cas_update( $id, 'reserved', $set );
	}

	/**
	 * Reserved rows created before a GMT time, oldest first.
	 *
	 * @param string $before_gmt Y-m-d H:i:s.
	 * @param int    $limit      Max rows (1..MAX_BATCH).
	 * @return array[] id, job_id, is_batch, created_gmt, cost_micros.
	 */
	public function stale_reserved( string $before_gmt, int $limit ): array {
		$table = $this->table();
		$sql   = "SELECT id, job_id, is_batch, created_gmt, cost_micros FROM {$table} WHERE status = %s AND created_gmt < %s ORDER BY id ASC LIMIT %d";
		return $this->rows( $sql, array( 'reserved', $before_gmt, max( 1, min( self::MAX_BATCH, $limit ) ) ) );
	}

	/**
	 * Settled/failed non-rollup rows dated before $before_date, grouped per (Y-m, provider, model, purpose, unit).
	 *
	 * @param string $before_date Y-m-d (exclusive).
	 * @param int    $limit       Max source rows read (1..MAX_BATCH).
	 * @return array[] month (Y-m-01), provider, model, purpose, unit, tokens_*, cost_micros, cost_estimated, ids.
	 */
	public function rollup_candidates( string $before_date, int $limit ): array {
		$table  = $this->table();
		$sql    = "SELECT id, usage_date, provider, model, purpose, unit, tokens_in, tokens_out, tokens_cache_read, tokens_cache_write, tokens_reasoning, cost_micros, cost_estimated FROM {$table} WHERE usage_date < %s AND purpose <> %s AND status IN (%s, %s) ORDER BY id ASC LIMIT %d";
		$rows   = $this->rows( $sql, array( $before_date, 'rollup', 'settled', 'failed', max( 1, min( self::MAX_BATCH, $limit ) ) ) );
		$groups = array();
		foreach ( $rows as $r ) {
			$month = substr( (string) $r['usage_date'], 0, 7 ) . '-01';
			$key   = implode( '|', array( $month, $r['provider'], $r['model'], $r['purpose'], $r['unit'] ) );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'month'              => $month,
					'provider'           => (string) $r['provider'],
					'model'              => (string) $r['model'],
					'purpose'            => (string) $r['purpose'],
					'unit'               => (string) $r['unit'],
					'tokens_in'          => 0,
					'tokens_out'         => 0,
					'tokens_cache_read'  => 0,
					'tokens_cache_write' => 0,
					'tokens_reasoning'   => 0,
					'cost_micros'        => 0,
					'cost_estimated'     => 0,
					'ids'                => array(),
				);
			}
			foreach ( array( 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'cost_micros' ) as $col ) {
				$groups[ $key ][ $col ] += (int) $r[ $col ];
			}
			$groups[ $key ]['cost_estimated'] = max( $groups[ $key ]['cost_estimated'], (int) $r['cost_estimated'] );
			$groups[ $key ]['ids'][]          = (int) $r['id'];
		}
		return array_values( $groups );
	}

	/**
	 * Writes (or adds to) the roll-up row of a group and deletes the source rows, atomically on InnoDB.
	 * Roll-up rows: status settled, purpose rollup, job_id null, usage_date = month start,
	 * request_id = 'rollup:<original purpose>' (the stage of the group).
	 *
	 * @param array $row         Group from rollup_candidates() (month, provider, model, purpose, unit, sums).
	 * @param int[] $replace_ids Source row ids to delete in the same transaction.
	 * @return int Roll-up row id (0 on failure).
	 */
	public function insert_rollup( array $row, array $replace_ids = array() ): int {
		return (int) $this->transaction(
			function () use ( $row, $replace_ids ) {
				$table  = $this->table();
				$mark   = self::ROLLUP_MARK . (string) ( $row['purpose'] ?? '' );
				$unit   = self::must_be( (string) ( $row['unit'] ?? 'usd_micros' ), self::UNITS );
				$month  = (string) $row['month'];
				$cols   = array( 'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'tokens_reasoning', 'cost_micros' );
				$sql    = "SELECT id FROM {$table} WHERE purpose = %s AND usage_date = %s AND provider = %s AND model = %s AND unit = %s AND request_id = %s ORDER BY id ASC LIMIT 1";
				$exists = (int) $this->value( $sql, array( 'rollup', $month, (string) $row['provider'], (string) $row['model'], $unit, $mark ) );
				if ( $exists > 0 ) {
					$parts = array();
					$args  = array();
					foreach ( $cols as $col ) {
						$parts[] = 'cost_micros' === $col ? "{$col} = {$col} + %d" : "{$col} = LEAST({$col} + %d, " . self::TOKEN_MAX . ')';
						$args[]  = max( 0, (int) ( $row[ $col ] ?? 0 ) );
					}
					$parts[] = 'cost_estimated = GREATEST(cost_estimated, %d)';
					$args[]  = (int) ( $row['cost_estimated'] ?? 0 );
					$args[]  = $exists;
					$this->write( "UPDATE {$table} SET " . implode( ', ', $parts ) . ' WHERE id = %d', $args );
					$id = $exists;
				} else {
					$data = array(
						'run_id'         => 0,
						'job_id'         => null,
						'attempt'        => 1,
						'usage_date'     => $month,
						'provider'       => (string) $row['provider'],
						'model'          => (string) $row['model'],
						'tier'           => '',
						'purpose'        => 'rollup',
						'unit'           => $unit,
						'price_version'  => '',
						'cost_estimated' => (int) ( $row['cost_estimated'] ?? 0 ),
						'status'         => 'settled',
						'is_batch'       => 0,
						'request_id'     => $mark,
						'http_status'    => 0,
						'created_gmt'    => Clock::now_gmt(),
					);
					foreach ( $cols as $col ) {
						$data[ $col ] = 'cost_micros' === $col ? max( 0, (int) ( $row[ $col ] ?? 0 ) ) : min( self::TOKEN_MAX, max( 0, (int) ( $row[ $col ] ?? 0 ) ) );
					}
					$id = $this->insert_row( $data );
					if ( 0 === $id ) {
						throw new \RuntimeException( 'Roll-up insert failed.' );
					}
				}
				$this->delete_ids( $replace_ids );
				return $id;
			}
		);
	}

	/**
	 * Deletes rows by id (public wrapper of the BaseRepository primitive).
	 *
	 * @param int[] $ids Ids.
	 * @return int Rows deleted.
	 */
	public function delete_ids( array $ids ): int { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- widens the protected BaseRepository primitive to public for Ledger_Writer
		return parent::delete_ids( $ids );
	}

	/**
	 * All tokens of a run (in + out + cache read + cache write; counted statuses; never cached). Tokens mode, AIP-114.
	 *
	 * @param int $run_id Run id.
	 * @return int
	 */
	public function sum_tokens_for_run( int $run_id ): int {
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT COALESCE(SUM(tokens_in + tokens_out + tokens_cache_read + tokens_cache_write), 0) FROM {$table} WHERE run_id = %d AND status IN ({$in})";
		return (int) $this->value( $sql, array_merge( array( $run_id ), self::COUNTED ) );
	}

	/**
	 * Aggregation for the UI (AIP-123): sums per group value and unit over a date range (counted statuses).
	 *
	 * @param string $group     purpose|provider|model|usage_date.
	 * @param string $from_date Y-m-d.
	 * @param string $to_date   Y-m-d.
	 * @return array[] key, unit, calls, tokens_in, tokens_out, cost_micros.
	 */
	public function sum_by( string $group, string $from_date, string $to_date ): array {
		$col   = self::must_be( $group, self::SUM_GROUPS );
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT {$col} AS group_key, unit, COUNT(*) AS calls, COALESCE(SUM(tokens_in), 0) AS tokens_in, COALESCE(SUM(tokens_out), 0) AS tokens_out, COALESCE(SUM(cost_micros), 0) AS cost_micros FROM {$table} WHERE usage_date >= %s AND usage_date <= %s AND status IN ({$in}) GROUP BY {$col}, unit ORDER BY {$col} ASC";
		$out   = array();
		foreach ( $this->rows( $sql, array_merge( array( $from_date, $to_date ), self::COUNTED ) ) as $r ) {
			$out[] = array(
				'key'         => (string) $r['group_key'],
				'unit'        => (string) $r['unit'],
				'calls'       => (int) $r['calls'],
				'tokens_in'   => (int) $r['tokens_in'],
				'tokens_out'  => (int) $r['tokens_out'],
				'cost_micros' => (int) $r['cost_micros'],
			);
		}
		return $out;
	}

	/**
	 * Counted cost per run between two usage dates (WP-17c `/ledger?group_by=run`; additive).
	 *
	 * @param string $from_date Y-m-d.
	 * @param string $to_date   Y-m-d.
	 * @return array[] key (run id), unit, calls, tokens_in, tokens_out, cost_micros.
	 */
	public function sum_by_run( string $from_date, string $to_date ): array {
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT run_id AS group_key, unit, COUNT(*) AS calls, COALESCE(SUM(tokens_in), 0) AS tokens_in, COALESCE(SUM(tokens_out), 0) AS tokens_out, COALESCE(SUM(cost_micros), 0) AS cost_micros FROM {$table} WHERE usage_date >= %s AND usage_date <= %s AND status IN ({$in}) GROUP BY run_id, unit ORDER BY run_id ASC";
		$out   = array();
		foreach ( $this->rows( $sql, array_merge( array( $from_date, $to_date ), self::COUNTED ) ) as $r ) {
			$out[] = array(
				'key'         => (string) (int) $r['group_key'],
				'unit'        => (string) $r['unit'],
				'calls'       => (int) $r['calls'],
				'tokens_in'   => (int) $r['tokens_in'],
				'tokens_out'  => (int) $r['tokens_out'],
				'cost_micros' => (int) $r['cost_micros'],
			);
		}
		return $out;
	}

	/**
	 * Run/day/month cost sums of counted rows with id <= $max_id (post-reserve confirmation, AIP-112).
	 * Rows reserved concurrently with a higher id are not counted, so the earlier reservation wins.
	 *
	 * @param int    $max_id  Highest id counted (the caller's own reservation).
	 * @param int    $run_id  Run id.
	 * @param string $unit    Unit.
	 * @param array  $periods array( 'day' => array( from, to ), 'month' => array( from, to ) ), Y-m-d.
	 * @return array run|day|month => int.
	 */
	public function sums_upto( int $max_id, int $run_id, string $unit, array $periods ): array {
		self::must_be( $unit, self::UNITS );
		$table = $this->table();
		$in    = $this->placeholders( self::COUNTED, '%s' );
		$sql   = "SELECT COALESCE(SUM(CASE WHEN run_id = %d AND %d > 0 THEN cost_micros ELSE 0 END), 0) AS run_sum, COALESCE(SUM(CASE WHEN usage_date >= %s AND usage_date <= %s THEN cost_micros ELSE 0 END), 0) AS day_sum, COALESCE(SUM(CASE WHEN usage_date >= %s AND usage_date <= %s THEN cost_micros ELSE 0 END), 0) AS month_sum FROM {$table} WHERE id <= %d AND unit = %s AND status IN ({$in})";
		$args  = array_merge( array( $run_id, $run_id, (string) $periods['day'][0], (string) $periods['day'][1], (string) $periods['month'][0], (string) $periods['month'][1], $max_id, $unit ), self::COUNTED );
		$rows  = $this->rows( $sql, $args );
		$r     = $rows[0] ?? array();
		return array(
			'run'   => (int) ( $r['run_sum'] ?? 0 ),
			'day'   => (int) ( $r['day_sum'] ?? 0 ),
			'month' => (int) ( $r['month_sum'] ?? 0 ),
		);
	}
}
