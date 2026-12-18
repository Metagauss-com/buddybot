<?php
/**
 * Ledger writer (SRS 05 AIP-112, AIP-120..124; 08 JOB-124).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One ledger row per provider call attempt. Accepts typed objects only and copies named
 * fields, so prompt text, response text and keys never reach the ledger (AIP-124).
 */
final class Ledger_Writer {

	public const RESERVATION_TTL = 900;
	public const ORPHAN_TTL      = 86400;
	public const BATCH_TTL       = 172800;
	public const ROLLUP_AGE_DAYS = 90;
	public const ORPHAN_ERROR    = 'host_time_limit';

	private const STAGE_PURPOSE = array(
		'digest'   => 'digest',
		'voice'    => 'profile',
		'plan'     => 'plan',
		'generate' => 'execute',
		'section'  => 'execute',
		'outline'  => 'execute',
		'verify'   => 'verify',
		'refine'   => 'refine',
	);

	private const KIND_PURPOSE = array( 'repair', 'regenerate', 'test' );

	/**
	 * Ledger repository.
	 *
	 * @var LedgerRepository
	 */
	private LedgerRepository $ledger;

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Orphan test: job id => bool (JOB-124).
	 *
	 * @var callable|null
	 */
	private $is_orphan;

	/**
	 * Constructor.
	 *
	 * @param LedgerRepository $ledger    Ledger.
	 * @param Catalogue        $catalogue Catalogue.
	 * @param callable|null    $now       Returns unix time; default Clock::now().
	 * @param callable|null    $is_orphan job id => bool; default: the job's error_code is host_time_limit.
	 */
	public function __construct( LedgerRepository $ledger, Catalogue $catalogue, ?callable $now = null, ?callable $is_orphan = null ) {
		$this->ledger    = $ledger;
		$this->catalogue = $catalogue;
		$this->now       = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->is_orphan = $is_orphan;
	}

	/**
	 * Writes the reservation (cost = est.expected; tokens mode: cost 0, token columns carry the estimate).
	 *
	 * @param Request       $r        Request.
	 * @param Model_Info    $m        Model.
	 * @param string        $provider Provider id.
	 * @param Cost_Estimate $est      Estimate.
	 * @param bool          $batch    Batch call.
	 * @return int Id, 0 on duplicate (job, attempt).
	 */
	public function reserve( Request $r, Model_Info $m, string $provider, Cost_Estimate $est, bool $batch = false ): int {
		$purpose = self::purpose_for( $r->stage, $r->purpose_kind );
		$now     = $this->now();
		return $this->ledger->reserve(
			array(
				'run_id'         => max( 0, $r->run_id ),
				'job_id'         => ( $r->job_id > 0 && 'test' !== $purpose ) ? $r->job_id : null,
				'attempt'        => max( 1, min( 255, $r->attempt ) ),
				'usage_date'     => Site_Time::date( $now ),
				'provider'       => $provider,
				'model'          => substr( $m->id, 0, 80 ),
				'tier'           => substr( $r->tier, 0, 12 ),
				'purpose'        => $purpose,
				'tokens_in'      => max( 0, $est->tokens_in ),
				'tokens_out'     => max( 0, $est->tokens_out ),
				'unit'           => $m->unit,
				'cost_micros'    => $est->price_known ? max( 0, $est->expected_micros ) : 0,
				'price_version'  => substr( $this->catalogue->version(), 0, 16 ),
				'cost_estimated' => 1,
				'is_batch'       => $batch ? 1 : 0,
				'created_gmt'    => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
	}

	/**
	 * Settles with actual usage; cost from the catalogue entry in force (AIP-121). Sets the cost on $result.
	 *
	 * @param int        $id          Ledger id.
	 * @param Result     $result      Result.
	 * @param Model_Info $m           Model used for the request.
	 * @param bool       $batch       Batch call.
	 * @param int        $http_status HTTP status.
	 * @return bool
	 */
	public function settle( int $id, Result $result, Model_Info $m, bool $batch = false, int $http_status = 200 ): bool {
		$estimated = false;
		$usage     = $result->usage;
		if ( null === $usage ) {
			$row       = $this->ledger->find( $id );
			$usage     = Usage::from_array(
				array(
					'input'  => is_array( $row ) ? (int) $row['tokens_in'] : 0,
					'output' => Cost_Calculator::tokens_from_chars( strlen( $result->raw_text ) ),
				)
			);
			$estimated = true;
		}
		$answered = $m;
		if ( '' !== $result->model && $result->model !== $m->id ) {
			$found    = $this->catalogue->model( '' !== $result->provider ? $result->provider : $m->provider, $result->model );
			$answered = null === $found ? Model_Info::synthetic( $m->provider, $result->model ) : $found;
		}
		$cost = Cost_Calculator::micros( $answered, $usage, $batch );
		if ( null === $cost ) {
			$cost      = 0;
			$estimated = true;
		} elseif ( $batch && Cost_Calculator::batch_fallback( $answered ) ) {
			$estimated = true;
		}
		$estimated              = $estimated || $result->cost_estimated;
		$result->cost_micros    = $cost;
		$result->cost_estimated = $estimated;
		return $this->ledger->settle_answered( $id, '' !== $result->model ? $result->model : $m->id, $this->usage_columns( $usage, $cost, $estimated, $result->request_id, $http_status, 'settled' ) );
	}

	/**
	 * Marks a failed attempt; counts usage when the provider reported it, else 0 (AIP-120).
	 *
	 * @param int        $id          Ledger id.
	 * @param Usage|null $usage       Reported usage.
	 * @param Model_Info $m           Model.
	 * @param string     $request_id  Request id.
	 * @param int        $http_status HTTP status.
	 * @return bool
	 */
	public function fail( int $id, ?Usage $usage, Model_Info $m, string $request_id = '', int $http_status = 0 ): bool {
		$usage     = null === $usage ? new Usage() : $usage;
		$cost      = Cost_Calculator::micros( $m, $usage );
		$estimated = null === $cost;
		return $this->ledger->settle_answered( $id, '', $this->usage_columns( $usage, null === $cost ? 0 : $cost, $estimated, $request_id, $http_status, 'failed' ) );
	}

	/**
	 * Releases a reservation without usage.
	 *
	 * @param int $id Ledger id.
	 * @return bool
	 */
	public function void( int $id ): bool {
		return $this->ledger->void( $id );
	}

	/**
	 * Cleanup (scheduled by WP-12): sync reservations older than 15 min are voided; batch reservations
	 * are kept until 48 h (AIP-144) then voided; JOB-124 orphans are kept 24 h, then settled at the
	 * reserved amount with cost_estimated = 1 (A-06-13).
	 *
	 * @param int|null $now   Unix time.
	 * @param int      $limit Max rows.
	 * @return int Rows changed.
	 */
	public function void_stale( ?int $now = null, int $limit = 500 ): int {
		$now = null === $now ? $this->now() : $now;
		$n   = 0;
		foreach ( $this->ledger->stale_reserved( gmdate( 'Y-m-d H:i:s', $now - self::RESERVATION_TTL ), $limit ) as $row ) {
			$age = $now - (int) strtotime( $row['created_gmt'] . ' UTC' );
			if ( ! empty( $row['is_batch'] ) ) {
				if ( $age > self::BATCH_TTL && $this->ledger->void( (int) $row['id'] ) ) {
					++$n;
				}
				continue;
			}
			if ( ! empty( $row['job_id'] ) && $this->orphan( (int) $row['job_id'] ) ) {
				if ( $age > self::ORPHAN_TTL && $this->ledger->settle_answered(
					(int) $row['id'],
					'',
					array(
						'status'         => 'settled',
						'cost_micros'    => (int) $row['cost_micros'],
						'cost_estimated' => 1,
					)
				) ) {
					++$n;
				}
				continue;
			}
			if ( $this->ledger->void( (int) $row['id'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * AIP-123 roll-up: settled/failed rows older than 90 days become one row per (month, provider, model, stage).
	 * Batched, resumable (call again while it returns > 0) and idempotent.
	 *
	 * @param int|null $now   Unix time.
	 * @param int      $limit Max source rows per call.
	 * @return int Source rows collapsed.
	 */
	public function rollup( ?int $now = null, int $limit = 1000 ): int {
		$now    = null === $now ? $this->now() : $now;
		$before = Site_Time::date( $now - self::ROLLUP_AGE_DAYS * DAY_IN_SECONDS );
		$n      = 0;
		foreach ( $this->ledger->rollup_candidates( $before, $limit ) as $group ) {
			$ids = $group['ids'];
			unset( $group['ids'] );
			if ( $this->ledger->insert_rollup( $group, $ids ) > 0 ) {
				$n += count( $ids );
			}
		}
		return $n;
	}

	/**
	 * Stage (05 Request::$stage) to ledger purpose (03), A-06-3. Unknown -> ''.
	 *
	 * @param string $stage Stage.
	 * @param string $kind  repair|regenerate|test or ''.
	 * @return string
	 */
	public static function purpose_for( string $stage, string $kind = '' ): string {
		if ( in_array( $kind, self::KIND_PURPOSE, true ) ) {
			return $kind;
		}
		return self::STAGE_PURPOSE[ $stage ] ?? '';
	}

	/**
	 * Ledger columns from a usage.
	 *
	 * @param Usage  $u           Usage.
	 * @param int    $cost        Cost micros.
	 * @param bool   $estimated   Estimated.
	 * @param string $request_id  Request id.
	 * @param int    $http_status HTTP status.
	 * @param string $status      settled|failed.
	 * @return array
	 */
	private function usage_columns( Usage $u, int $cost, bool $estimated, string $request_id, int $http_status, string $status ): array {
		return array(
			'status'             => $status,
			'tokens_in'          => $u->input,
			'tokens_out'         => $u->output,
			'tokens_cache_read'  => $u->cached_read,
			'tokens_cache_write' => $u->cache_write,
			'tokens_reasoning'   => $u->reasoning,
			'cost_micros'        => max( 0, $cost ),
			'cost_estimated'     => $estimated ? 1 : 0,
			'price_version'      => substr( $this->catalogue->version(), 0, 16 ),
			'request_id'         => substr( $request_id, 0, 100 ),
			'http_status'        => max( 0, min( 65535, $http_status ) ),
		);
	}

	/**
	 * Whether a job's reservation is a JOB-124 orphan.
	 *
	 * @param int $job_id Job id.
	 * @return bool
	 */
	private function orphan( int $job_id ): bool {
		if ( null !== $this->is_orphan ) {
			return (bool) call_user_func( $this->is_orphan, $job_id );
		}
		$job = ( new JobRepository() )->find( $job_id );
		return is_array( $job ) && self::ORPHAN_ERROR === ( $job['error_code'] ?? '' );
	}

	/**
	 * Current unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}
}
