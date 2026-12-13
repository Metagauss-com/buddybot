<?php
/**
 * Token and cost accounting (SRS 03 section 3.8; 05 AIP-120/121/152).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Storage\Repository;

use DPWAP\AIAdvisor\Support\Cache;
use DPWAP\AIAdvisor\Support\Clock;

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
}
