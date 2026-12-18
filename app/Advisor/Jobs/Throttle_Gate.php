<?php
/**
 * Applies WP-11 entitlements to runs (SRS 11 LIC-060..066; 08 JOB-021/022; D-096).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\Entitlement;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Licensing\ThrottleDecision;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Throttle, never disable: a generating run asks for the `runs` meter at creation (interval rule)
 * and for `suggestions` when the plan stage fixes the count (WP-13 calls grant()). Every reserve()
 * passes `run_started_gmt` so a run never blocks itself (D-096). Decisions persist in
 * runs.stats_json.throttle (A-12-12). Nothing here touches review, apply, discard or undo, and
 * nothing pauses a run that already generated output. No plan-key comparison.
 */
final class Throttle_Gate {

	public const GENERATING = array( 'analysis', 'post' );

	/**
	 * Entitlements.
	 *
	 * @var Entitlement
	 */
	private Entitlement $e;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Entitlement   $e      Entitlements.
	 * @param RunRepository $runs   Runs.
	 * @param Logger        $logger Logger.
	 */
	public function __construct( Entitlement $e, RunRepository $runs, Logger $logger ) {
		$this->e      = $e;
		$this->runs   = $runs;
		$this->logger = $logger;
	}

	/**
	 * Whether a mode generates suggestions (dry_run and refresh never ask; A-11-8).
	 *
	 * @param string $mode Run mode.
	 * @return bool
	 */
	public static function generating( string $mode ): bool {
		return in_array( $mode, self::GENERATING, true );
	}

	/**
	 * Runs meter at creation. Null = admitted; WP_Error dpwap_ai_throttled with the decision.
	 *
	 * @param string      $mode            Run mode.
	 * @param string      $trigger_type    Trigger type.
	 * @param string|null $run_started_gmt Start time of the asking run (null = now; D-096).
	 * @return \WP_Error|null
	 */
	public function admit_run( string $mode, string $trigger_type, ?string $run_started_gmt = null ): ?\WP_Error {
		if ( ! self::generating( $mode ) ) {
			return null;
		}
		$d = $this->e->reserve( 'runs', 1, array( 'run_started_gmt' => null === $run_started_gmt ? Clock::now_gmt() : $run_started_gmt ) );
		if ( $d->granted() >= 1 ) {
			return null;
		}
		return Run_Errors::make(
			'throttled',
			array(
				'deferred_until' => $d->deferred_until_gmt(),
				'decision'       => $d->to_array(),
				'trigger_type'   => $trigger_type,
				'status'         => 429,
			)
		);
	}

	/**
	 * Suggestions meter for a run; idempotent per run (a second call returns the stored grant).
	 *
	 * @param int   $run_id    Run id.
	 * @param int   $requested Units.
	 * @param array $context   new_posts (int).
	 * @return ThrottleDecision
	 */
	public function grant( int $run_id, int $requested, array $context = array() ): ThrottleDecision {
		$run    = $this->runs->find( $run_id );
		$stored = is_array( $run['stats_json']['throttle'] ?? null ) ? $run['stats_json']['throttle'] : null;
		if ( null !== $stored && 'suggestions' === ( $stored['meter'] ?? '' ) ) {
			return self::from_stored( $stored );
		}
		$context['run_started_gmt'] = (string) ( $run['started_gmt'] ?? '' ) !== '' ? (string) $run['started_gmt'] : Clock::now_gmt();
		$d                          = $this->e->reserve( 'suggestions', $requested, $context );
		$this->runs->merge_stats( $run_id, array( 'throttle' => self::to_stored( $d ) ) );
		if ( $d->granted() < $d->requested() ) {
			$this->logger->info(
				'Run trimmed by the plan allowance.',
				array(
					'channel' => 'runner',
					'code'    => '' !== $d->reason_code() ? $d->reason_code() : 'AI-RUN-012',
					'run_id'  => $run_id,
					'granted' => $d->granted(),
				)
			);
		}
		return $d;
	}

	/**
	 * Records one stored suggestion.
	 *
	 * @param int $run_id        Run id.
	 * @param int $suggestion_id Suggestion id.
	 * @return void
	 */
	public function consume( int $run_id, int $suggestion_id ): void {
		unset( $run_id );
		$this->e->consume( 'suggestions', 1, $suggestion_id );
	}

	/**
	 * Returns the unused part on cancel/fail and marks the stored decision released.
	 *
	 * @param int $run_id Run id.
	 * @return void
	 */
	public function release( int $run_id ): void {
		$run    = $this->runs->find( $run_id );
		$stored = is_array( $run['stats_json']['throttle'] ?? null ) ? $run['stats_json']['throttle'] : null;
		if ( null === $stored || ! empty( $stored['released'] ) ) {
			return;
		}
		$this->e->release( self::from_stored( $stored ) );
		$stored['released'] = true;
		$this->runs->merge_stats( $run_id, array( 'throttle' => $stored ) );
	}

	/**
	 * Stored shape (runs.stats_json.throttle).
	 *
	 * @param ThrottleDecision $d Decision.
	 * @return array
	 */
	public static function to_stored( ThrottleDecision $d ): array {
		return array(
			'meter'              => $d->meter(),
			'requested'          => $d->requested(),
			'granted'            => $d->granted(),
			'limiting_factor'    => $d->limiting_factor(),
			'deferred_until_gmt' => $d->deferred_until_gmt(),
			'reason_code'        => $d->reason_code(),
			'reservation_id'     => $d->reservation_id(),
			'released'           => false,
		);
	}

	/**
	 * Rebuilds a decision.
	 *
	 * @param array $s Stored.
	 * @return ThrottleDecision
	 */
	public static function from_stored( array $s ): ThrottleDecision {
		return ThrottleDecision::make( (int) ( $s['requested'] ?? 0 ), (int) ( $s['granted'] ?? 0 ), (string) ( $s['limiting_factor'] ?? 'none' ), isset( $s['deferred_until_gmt'] ) ? (string) $s['deferred_until_gmt'] : null, (string) ( $s['reason_code'] ?? '' ), (string) ( $s['meter'] ?? '' ), (string) ( $s['reservation_id'] ?? '' ) );
	}
}
