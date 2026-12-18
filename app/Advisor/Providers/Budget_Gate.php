<?php
/**
 * Budget admission: per-run lock, guard check, reservation and post-reserve confirmation (AIP-110..112, JOB-153).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used by Provider_Base::complete() before every paid call. Never throws.
 */
final class Budget_Gate {

	/**
	 * Guard.
	 *
	 * @var Budget_Guard
	 */
	private Budget_Guard $guard;

	/**
	 * Ledger writer.
	 *
	 * @var Ledger_Writer
	 */
	private Ledger_Writer $writer;

	/**
	 * Lock.
	 *
	 * @var Budget_Lock
	 */
	private Budget_Lock $lock;

	/**
	 * Constructor.
	 *
	 * @param Budget_Guard  $guard  Guard.
	 * @param Ledger_Writer $writer Writer.
	 * @param Budget_Lock   $lock   Lock.
	 */
	public function __construct( Budget_Guard $guard, Ledger_Writer $writer, Budget_Lock $lock ) {
		$this->guard  = $guard;
		$this->writer = $writer;
		$this->lock   = $lock;
	}

	/**
	 * Admits one call.
	 *
	 * @param Request    $r         Request.
	 * @param Model_Info $m         Resolved model.
	 * @param string     $provider  Provider id.
	 * @param callable   $estimate  Model_Info => Cost_Estimate for this request.
	 * @param array      $run_state downgraded, trigger_type, profile.
	 * @param bool       $batch     Batch call.
	 * @return array{error:\WP_Error|null,model:Model_Info,estimate:Cost_Estimate|null,reservation:int,decision:Budget_Decision|null}
	 */
	public function admit( Request $r, Model_Info $m, string $provider, callable $estimate, array $run_state = array(), bool $batch = false ): array {
		$out   = array(
			'error'       => null,
			'model'       => $m,
			'estimate'    => null,
			'reservation' => 0,
			'decision'    => null,
		);
		$owner = $this->lock->acquire( $r->run_id );
		if ( null === $owner ) {
			$out['error'] = Errors::make(
				Errors::RATE_LIMIT,
				$provider,
				array(
					'raw_code'    => 'budget_locked',
					'retryable'   => true,
					'retry_after' => 5,
				)
			);
			return $out;
		}
		try {
			$est      = call_user_func( $estimate, $m );
			$decision = $this->guard->check(
				$r,
				$est,
				array(
					'provider' => $provider,
					'model'    => $m,
				) + $run_state
			);
			if ( Budget_Decision::DOWNGRADE === $decision->action && null !== $decision->model ) {
				$m   = $decision->model;
				$est = call_user_func( $estimate, $m );
			}
			$out['model']    = $m;
			$out['estimate'] = $est;
			$out['decision'] = $decision;
			if ( Budget_Decision::STOP === $decision->action ) {
				$out['error'] = $this->stop_error( $decision->reason, $provider, $decision->remaining );
				return $out;
			}
			$id = $this->writer->reserve( $r, $m, $provider, $est, $batch );
			if ( $id <= 0 ) {
				$out['error'] = Errors::make( Errors::INTERNAL, $provider, array( 'raw_code' => 'reserve_failed' ) );
				return $out;
			}
			if ( $est->price_known ) {
				$fail = $this->guard->confirm( $id, $r->run_id, $est->unit );
				if ( '' !== $fail ) {
					$this->writer->void( $id );
					$out['error'] = $this->stop_error( $fail, $provider, $decision->remaining );
					return $out;
				}
			}
			$out['reservation'] = $id;
			return $out;
		} catch ( \Throwable $e ) {
			$out['error'] = Errors::from_throwable( $e, $provider );
			return $out;
		} finally {
			$this->lock->release( $r->run_id, $owner );
		}
	}

	/**
	 * Budget refusal error (model_deprecated -> model_unavailable, AIP-091).
	 *
	 * @param string $reason    Reason.
	 * @param string $provider  Provider.
	 * @param array  $remaining Remaining amounts.
	 * @return \WP_Error
	 */
	private function stop_error( string $reason, string $provider, array $remaining ): \WP_Error {
		if ( 'model_deprecated' === $reason ) {
			return Errors::make( Errors::MODEL_UNAVAILABLE, $provider, array( 'raw_code' => $reason ) );
		}
		if ( 'price_unknown' === $reason ) {
			return Errors::make( Errors::PRICE_UNKNOWN, $provider, array( 'raw_code' => $reason ) );
		}
		return Errors::make(
			Errors::BUDGET_EXCEEDED,
			$provider,
			array(
				'raw_code'  => $reason,
				'remaining' => $remaining,
			)
		);
	}
}
