<?php
/**
 * Abstract provider base: consent, circuit, budget, ledger and logging around every call
 * (SRS 05 AIP-002, AIP-005, AIP-110..113, AIP-120, AIP-160..162; 08 JOB-153).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Contracts\AiProvider;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapters (WP-07/08) implement do_complete() only. complete() is final so no adapter can skip
 * consent, the budget guard or the ledger. complete() never throws.
 */
abstract class Provider_Base implements AiProvider {

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	protected Catalogue $catalogue;

	/**
	 * Transport (adapters send through it).
	 *
	 * @var Transport
	 */
	protected Transport $transport;

	/**
	 * Budget guard.
	 *
	 * @var Budget_Guard
	 */
	protected Budget_Guard $guard;

	/**
	 * Ledger writer.
	 *
	 * @var Ledger_Writer
	 */
	protected Ledger_Writer $ledger;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	protected Logger $logger;

	/**
	 * Circuit breaker.
	 *
	 * @var Circuit_Breaker
	 */
	protected Circuit_Breaker $breaker;

	/**
	 * Budget admission (lock + guard + reservation).
	 *
	 * @var Budget_Gate
	 */
	private Budget_Gate $gate;

	/**
	 * Constructor.
	 *
	 * @param Catalogue        $catalogue Catalogue.
	 * @param Transport        $transport Transport.
	 * @param Budget_Guard     $guard     Budget guard.
	 * @param Ledger_Writer    $ledger    Ledger writer.
	 * @param Logger           $logger    Logger.
	 * @param Circuit_Breaker  $breaker   Circuit breaker.
	 * @param Budget_Lock|null $lock      Per-run budget lock (tests inject one with a fake sleeper).
	 */
	public function __construct( Catalogue $catalogue, Transport $transport, Budget_Guard $guard, Ledger_Writer $ledger, Logger $logger, Circuit_Breaker $breaker, ?Budget_Lock $lock = null ) {
		$this->catalogue = $catalogue;
		$this->transport = $transport;
		$this->guard     = $guard;
		$this->ledger    = $ledger;
		$this->logger    = $logger;
		$this->breaker   = $breaker;
		$this->gate      = new Budget_Gate( $guard, $ledger, null === $lock ? new Budget_Lock() : $lock );
	}

	/**
	 * Adapter call: build the body, send through $this->transport, parse.
	 *
	 * @param Request    $request Request (max_output_tokens already clamped).
	 * @param Model_Info $model   Model to call.
	 * @return Result|\WP_Error
	 */
	abstract protected function do_complete( Request $request, Model_Info $model );

	/**
	 * One paid call through consent, circuit, budget and ledger. Never throws.
	 *
	 * @param Request $request Request.
	 * @return Result|\WP_Error
	 */
	final public function complete( Request $request ) {
		try {
			return $this->run( clone $request );
		} catch ( \Throwable $e ) {
			return Errors::from_throwable( $e, $this->safe_id() );
		}
	}

	/**
	 * Template body of complete().
	 *
	 * @param Request $request Request (own copy).
	 * @return Result|\WP_Error
	 */
	private function run( Request $request ) {
		$id      = $this->id();
		$invalid = $request->validate();
		if ( null !== $invalid ) {
			return $this->log_error( $invalid, $request, '' );
		}
		if ( ! $this->is_configured() ) {
			return $this->log_error( Errors::make( Errors::NOT_CONFIGURED, $id ), $request, '' );
		}
		$consent = ConsentGate::record();
		if ( ! ConsentGate::is_valid() || null === $consent || ! in_array( $id, $consent['providers'], true ) ) {
			return $this->log_error( Errors::make( Errors::NOT_CONSENTED, $id, array( 'raw_code' => 'not_consented' ) ), $request, '' );
		}
		if ( $this->breaker->is_open( $id ) ) {
			$err = Errors::make(
				Errors::OVERLOADED,
				$id,
				array(
					'raw_code'    => 'circuit_open',
					'retryable'   => true,
					'retry_after' => $this->breaker->retry_in( $id ),
				)
			);
			return $this->log_error( $err, $request, '' );
		}
		$model = $this->resolve_model( $request->tier, $request );
		if ( null === $model ) {
			return $this->log_error( Errors::make( Errors::MODEL_UNAVAILABLE, $id, array( 'raw_code' => 'no_model_for_tier' ) ), $request, '' );
		}
		if ( $model->max_output > 0 && $request->max_output_tokens > $model->max_output ) {
			$request->max_output_tokens = $model->max_output;
		}

		$admit = $this->gate->admit(
			$request,
			$model,
			$id,
			function ( Model_Info $m ) use ( $request ) {
				return $this->estimate_for( $request, $m );
			},
			$request->run_state
		);
		if ( null !== $admit['error'] ) {
			return $this->log_error( $admit['error'], $request, $model->id );
		}
		$model    = $admit['model'];
		$decision = $admit['decision'];
		$res_id   = (int) $admit['reservation'];
		if ( null !== $decision && 'tokens' === $decision->mode ) {
			// AIP-113: never ask for more output than the token cap still allows.
			$room = (int) ( $decision->remaining['run'] ?? 0 ) - $admit['estimate']->tokens_in;
			if ( $room > 0 && $request->max_output_tokens > $room ) {
				$request->max_output_tokens = $room;
			}
		}

		$start  = microtime( true );
		$result = $this->safe_call(
			function () use ( $request, $model ) {
				return $this->do_complete( $request, $model );
			}
		);
		$ms     = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( $result instanceof Result ) {
			$result->provider   = '' === $result->provider ? $id : $result->provider;
			$result->model      = '' === $result->model ? $model->id : $result->model;
			$result->latency_ms = $ms;
			if ( null !== $decision ) {
				$result->meta['downgraded']     = Budget_Decision::DOWNGRADE === $decision->action || ! empty( $request->run_state['downgraded'] );
				$result->meta['budget_notices'] = $decision->notices;
			}
			$this->ledger->settle( $res_id, $result, $model );
			$this->breaker->success( $id );
			$this->log_call( $request, $result );
			return $result;
		}

		$err   = $result instanceof \WP_Error ? $result : Errors::make( Errors::INTERNAL, $id, array( 'raw_code' => 'bad_adapter_result' ) );
		$data  = $err->get_error_data();
		$data  = is_array( $data ) ? $data : array();
		$usage = $data['usage'] ?? null;
		if ( is_array( $usage ) ) {
			$usage = Usage::from_array( $usage );
		}
		if ( $usage instanceof Usage ) {
			$this->ledger->fail( $res_id, $usage, $model, (string) ( $data['request_id'] ?? '' ), (int) ( $data['status'] ?? 0 ) );
		} else {
			$this->ledger->void( $res_id );
		}
		if ( Errors::is_retryable( $err->get_error_code() ) ) {
			$this->breaker->failure( $id );
		}
		return $this->log_error( $err, $request, $model->id, $ms );
	}

	/**
	 * Estimate for the model this request resolves to (AIP-121, AIP-122, AIP-132).
	 *
	 * @param Request $request Request.
	 * @return Cost_Estimate
	 */
	public function estimate_cost( Request $request ): Cost_Estimate {
		$model = $this->resolve_model( $request->tier, $request );
		if ( null === $model ) {
			$e              = new Cost_Estimate();
			$e->price_known = false;
			return $e;
		}
		return $this->estimate_for( $request, $model );
	}

	/**
	 * Estimate for a given model: chars/4 (x1.3 on anthropic) + max output (+50 % for reasoning);
	 * low/expected/max = 0.7/1.0/1.5.
	 *
	 * @param Request    $request Request.
	 * @param Model_Info $model   Model.
	 * @return Cost_Estimate
	 */
	protected function estimate_for( Request $request, Model_Info $model ): Cost_Estimate {
		$in = Cost_Calculator::tokens_from_chars( $request->chars() );
		if ( Provider_Ids::ANTHROPIC === $model->provider ) {
			$in = Cost_Calculator::anthropic_heuristic( $in );
		}
		$out = max( 0, $request->max_output_tokens );
		if ( $model->reasoning ) {
			$out = intdiv( $out * 3 + 1, 2 );
		}
		$e                = new Cost_Estimate();
		$e->tokens_in     = $in;
		$e->tokens_out    = $out;
		$e->model         = $model->id;
		$e->unit          = $model->unit;
		$e->price_version = $this->catalogue->version();
		$expected         = Cost_Calculator::estimate( $model, $in, $out );
		if ( null === $expected ) {
			$e->price_known = false;
			return $e;
		}
		$e->expected_micros = $expected;
		$e->low_micros      = intdiv( $expected * 7, 10 );
		$e->max_micros      = intdiv( $expected * 3 + 1, 2 );
		return $e;
	}

	/**
	 * Request::$model_override > Catalogue::resolve().
	 *
	 * @param string       $tier    Tier.
	 * @param Request|null $request Request carrying an override.
	 * @return Model_Info|null
	 */
	public function resolve_model( string $tier, ?Request $request = null ): ?Model_Info {
		if ( null !== $request && null !== $request->model_override && '' !== $request->model_override ) {
			return $this->catalogue->model( $this->id(), $request->model_override );
		}
		$profile = null === $request ? '' : (string) ( $request->run_state['profile'] ?? '' );
		return $this->catalogue->resolve( $this->id(), $tier, $profile );
	}

	/**
	 * Catalogue models of this provider.
	 *
	 * @return Model_Info[]
	 */
	public function list_models(): array {
		return $this->catalogue->models( $this->id() );
	}

	/**
	 * Batch is not supported unless an adapter overrides (WP-08).
	 *
	 * @param array $requests Requests.
	 * @return \WP_Error
	 */
	public function submit_batch( array $requests ) {
		unset( $requests );
		return Errors::make( Errors::NOT_SUPPORTED, $this->id() );
	}

	/**
	 * Not supported.
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return \WP_Error
	 */
	public function poll_batch( Batch_Handle $handle ) {
		unset( $handle );
		return Errors::make( Errors::NOT_SUPPORTED, $this->id() );
	}

	/**
	 * Not supported.
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return \WP_Error
	 */
	public function fetch_batch_results( Batch_Handle $handle ) {
		unset( $handle );
		return Errors::make( Errors::NOT_SUPPORTED, $this->id() );
	}

	/**
	 * Runs adapter code; any throwable becomes a 6.1 WP_Error (AIP-002).
	 *
	 * @param callable $callback Callable.
	 * @return mixed|\WP_Error
	 */
	protected function safe_call( callable $callback ) {
		try {
			return call_user_func( $callback );
		} catch ( \Throwable $e ) {
			return Errors::from_throwable( $e, $this->safe_id() );
		}
	}

	/**
	 * One info line per call (AIP-005): ids, tokens, cost, latency. Never text, headers or keys.
	 *
	 * @param Request $request Request.
	 * @param Result  $result  Result.
	 * @return void
	 */
	private function log_call( Request $request, Result $result ): void {
		$u = null === $result->usage ? new Usage() : $result->usage;
		Provider_Log::write(
			'info',
			'Provider call completed.',
			array(
				'provider'    => $result->provider,
				'model'       => $result->model,
				'tier'        => $request->tier,
				'stage'       => $request->stage,
				'tokens_in'   => $u->input,
				'tokens_out'  => $u->output,
				'cost_micros' => $result->cost_micros,
				'latency_ms'  => $result->latency_ms,
				'request_id'  => substr( $result->request_id, 0, 100 ),
				'run_id'      => $request->run_id,
				'job_id'      => $request->job_id,
			),
			$this->logger
		);
	}

	/**
	 * Warning line with the catalogue code; returns the error.
	 *
	 * @param \WP_Error $err     Error.
	 * @param Request   $request Request.
	 * @param string    $model   Model id or ''.
	 * @param int       $ms      Latency.
	 * @return \WP_Error
	 */
	private function log_error( \WP_Error $err, Request $request, string $model, int $ms = 0 ): \WP_Error {
		$code = (string) $err->get_error_code();
		$data = $err->get_error_data();
		$data = is_array( $data ) ? $data : array();
		Provider_Log::write(
			'warning',
			'Provider call failed.',
			array(
				'code'          => ErrorCatalogue::for_code( $code ),
				'original_code' => $code,
				'raw_code'      => substr( (string) ( $data['raw_code'] ?? '' ), 0, 100 ),
				'provider'      => $this->safe_id(),
				'model'         => $model,
				'tier'          => $request->tier,
				'stage'         => $request->stage,
				'latency_ms'    => $ms,
				'request_id'    => substr( (string) ( $data['request_id'] ?? '' ), 0, 100 ),
				'run_id'        => $request->run_id,
				'job_id'        => $request->job_id,
			),
			$this->logger
		);
		return $err;
	}

	/**
	 * Provider id without throwing.
	 *
	 * @return string
	 */
	private function safe_id(): string {
		try {
			return $this->id();
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
	}
}
