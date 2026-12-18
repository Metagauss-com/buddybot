<?php
/**
 * Execution mode per job (SRS 08 2.2a, JOB-121..126; D-047, D-089).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sync when 1.3 x expected fits the call budget of the context; else batch (v1: `digest` on a
 * batch-capable provider only, A-12-7); else split. A web context (admin step, piggyback) leaves a
 * job that would fit the cron budget for a cron tick (`defer`, JOB-123); when even the cron budget
 * is too short and the job cannot batch or split, the run pauses `host_time_limit` (JOB-126).
 * A job whose stored exec_mode is no longer `sync` (lowered after a timeout or host kill) never
 * runs sync again (JOB-112, JOB-124).
 */
final class Exec_Mode {

	public const SYNC        = 'sync';
	public const BATCH       = 'batch';
	public const SPLIT       = 'split';
	public const DEFER       = 'defer';
	public const HOST_LIMIT  = 'host_time_limit';
	public const FACTOR      = 1.3;
	public const LEASE_EXTRA = 60;
	public const TTFB        = 3;
	public const TPS         = 40;
	public const BATCH_STAGE = array( 'digest' );

	/**
	 * Host profile.
	 *
	 * @var HostProfile
	 */
	private HostProfile $host;

	/**
	 * Jobs (durations).
	 *
	 * @var JobRepository|null
	 */
	private ?JobRepository $jobs;

	/**
	 * Constructor.
	 *
	 * @param HostProfile        $host Host profile.
	 * @param JobRepository|null $jobs Jobs.
	 */
	public function __construct( HostProfile $host, ?JobRepository $jobs = null ) {
		$this->host = $host;
		$this->jobs = $jobs;
	}

	/**
	 * Mode for a claimed job.
	 *
	 * @param array  $job            Job row (expected_seconds, stage, exec_mode).
	 * @param string $context        cron|cli|admin_step|piggyback.
	 * @param bool   $provider_batch Provider capabilities()->batch.
	 * @param bool   $unattended     Run started without a user waiting (cron).
	 * @return string sync|batch|split|defer|host_time_limit.
	 */
	public function choose( array $job, string $context, bool $provider_batch, bool $unattended ): string {
		$need     = self::FACTOR * max( 0, (int) ( $job['expected_seconds'] ?? 0 ) );
		$lowered  = self::SYNC !== (string) ( $job['exec_mode'] ?? self::SYNC );
		$batch_ok = $provider_batch && in_array( (string) ( $job['stage'] ?? '' ), self::BATCH_STAGE, true );
		if ( ! $lowered && $need <= $this->host->call_budget_s( $context ) ) {
			return self::SYNC;
		}
		if ( $batch_ok ) {
			return self::BATCH;
		}
		if ( ! $lowered && in_array( $context, array( 'admin_step', 'piggyback' ), true ) && $need <= $this->host->cron_budget_s() ) {
			return self::DEFER;
		}
		unset( $unattended );
		return self::SPLIT;
	}

	/**
	 * Lease seconds for a job (expected + 60).
	 *
	 * @param array $job Job.
	 * @return int
	 */
	public static function lease( array $job ): int {
		return max( 1, (int) ( $job['expected_seconds'] ?? 0 ) ) + self::LEASE_EXTRA;
	}

	/**
	 * Predicted seconds = ttfb + max_output / tps (rolling medians of the last 50 successful calls).
	 *
	 * @param string $provider          Provider id.
	 * @param string $model             Model id.
	 * @param int    $max_output_tokens Max output tokens.
	 * @return int
	 */
	public function expected_seconds( string $provider, string $model, int $max_output_tokens ): int {
		$tps  = (float) self::TPS;
		$rows = null === $this->jobs ? array() : $this->jobs->recent_durations( $provider, $model, 50 );
		$rate = array();
		foreach ( $rows as $r ) {
			$s = (float) ( $r['seconds'] ?? 0 ) - self::TTFB;
			$t = (int) ( $r['tokens_out'] ?? 0 );
			if ( $s > 0 && $t > 0 ) {
				$rate[] = $t / $s;
			}
		}
		if ( count( $rate ) >= 5 ) {
			sort( $rate );
			$tps = max( 1.0, $rate[ intdiv( count( $rate ), 2 ) ] );
		}
		return (int) ceil( self::TTFB + max( 0, $max_output_tokens ) / $tps );
	}
}
