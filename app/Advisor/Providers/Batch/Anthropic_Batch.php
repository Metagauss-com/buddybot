<?php
/**
 * Anthropic Message Batches (SRS 05 section 2.1 batch, AIP-143, AIP-144; 08 JOB-122, JOB-125).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers\Batch;

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Anthropic_Provider;
use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Batch_Status;
use BuddyBot\Advisor\Providers\Budget_Decision;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Calculator;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Provider_Ids;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Submit, poll and fetch one batch. Provider_Base::complete() is bypassed, so this class applies
 * consent, the budget check (once, on the summed batch estimate) and one batch=true ledger
 * reservation per request itself. No cron and no job-table writes (WP-12 drives poll/fetch).
 * Batch_Handle::$custom_ids maps custom_id => array( reservation id, model id ).
 */
final class Anthropic_Batch {

	public const MAX_REQUESTS  = 100;
	public const ABANDON_AFTER = 172800;
	public const POLL_TIMEOUT  = 10;
	public const FETCH_TIMEOUT = 60;
	public const CUSTOM_ID     = '/^[A-Za-z0-9_-]{1,64}$/';
	public const STAGE         = 'digest';
	public const RESULTS_HOST  = 'api.anthropic.com';
	public const ERROR_STATUS  = array(
		'invalid_request_error' => 400,
		'authentication_error'  => 401,
		'billing_error'         => 402,
		'permission_error'      => 403,
		'not_found_error'       => 404,
		'request_too_large'     => 413,
		'rate_limit_error'      => 429,
		'api_error'             => 500,
		'overloaded_error'      => 529,
	);

	/**
	 * Provider.
	 *
	 * @var Anthropic_Provider
	 */
	private Anthropic_Provider $provider;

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
	private Ledger_Writer $ledger;

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Sender: fn( string $method, string $url, ?string $body, int $timeout, bool $jsonl = false ): array|\WP_Error.
	 *
	 * @var callable
	 */
	private $send;

	/**
	 * Parser: fn( array $message, array $response, Model_Info $m ): Result.
	 *
	 * @var callable
	 */
	private $parse;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Per-run budget lock (WP-12, D-089 item 4).
	 *
	 * @var Budget_Lock
	 */
	private Budget_Lock $lock;

	/**
	 * Constructor (built by Anthropic_Provider, which owns the key-bearing sender).
	 *
	 * @param Anthropic_Provider $provider  Provider.
	 * @param Budget_Guard       $guard     Guard.
	 * @param Ledger_Writer      $ledger    Ledger.
	 * @param Catalogue          $catalogue Catalogue.
	 * @param callable           $send      Sender.
	 * @param callable           $parse     Parser.
	 * @param callable|null      $now       Clock.
	 * @param Budget_Lock|null   $lock      Budget lock (null = new Budget_Lock(), same option row).
	 */
	public function __construct( Anthropic_Provider $provider, Budget_Guard $guard, Ledger_Writer $ledger, Catalogue $catalogue, callable $send, callable $parse, ?callable $now = null, ?Budget_Lock $lock = null ) {
		$this->provider  = $provider;
		$this->guard     = $guard;
		$this->ledger    = $ledger;
		$this->catalogue = $catalogue;
		$this->send      = $send;
		$this->parse     = $parse;
		$this->now       = null === $now ? 'time' : $now;
		$this->lock      = null === $lock ? new Budget_Lock() : $lock;
	}

	/**
	 * Submits 1..MAX_REQUESTS digest requests.
	 *
	 * @param Request[] $requests Requests.
	 * @return Batch_Handle|\WP_Error
	 */
	public function submit( array $requests ) {
		$id = Provider_Ids::ANTHROPIC;
		if ( array() === $requests || count( $requests ) > self::MAX_REQUESTS ) {
			return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'batch_size' ) );
		}
		$seen = array();
		foreach ( $requests as $r ) {
			if ( ! $r instanceof Request ) {
				return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'batch_item' ) );
			}
			if ( self::STAGE !== $r->stage ) {
				return Errors::make( Errors::NOT_SUPPORTED, $id, array( 'raw_code' => 'batch_stage' ) );
			}
			if ( 1 !== preg_match( self::CUSTOM_ID, $r->custom_id ) || isset( $seen[ $r->custom_id ] ) ) {
				return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'batch_custom_id' ) );
			}
			$seen[ $r->custom_id ] = true;
			$invalid               = $r->validate();
			if ( null !== $invalid ) {
				return $invalid;
			}
		}
		if ( ! $this->provider->is_configured() ) {
			return Errors::make( Errors::NOT_CONFIGURED, $id );
		}
		$consent = ConsentGate::record();
		if ( ! ConsentGate::is_valid() || null === $consent || ! in_array( $id, $consent['providers'], true ) ) {
			return Errors::make( Errors::NOT_CONSENTED, $id, array( 'raw_code' => 'not_consented' ) );
		}

		// Bodies and per-request batch estimates.
		$items = array();
		$sum   = null;
		foreach ( $requests as $r ) {
			$m = $this->provider->resolve_model( $r->tier, $r );
			if ( null === $m ) {
				return Errors::make( Errors::MODEL_UNAVAILABLE, $id, array( 'raw_code' => 'no_model_for_tier' ) );
			}
			if ( $m->max_output > 0 && $r->max_output_tokens > $m->max_output ) {
				$r->max_output_tokens = $m->max_output;
			}
			$params = $this->provider->build_params( $r, $m );
			if ( $params instanceof \WP_Error ) {
				return $params;
			}
			$est = $this->provider->estimate_cost( $r );
			if ( $est->price_known ) {
				$expected             = Cost_Calculator::estimate( $m, $est->tokens_in, $est->tokens_out, 0, true );
				$est->expected_micros = null === $expected ? $est->expected_micros : $expected;
				$est->low_micros      = intdiv( $est->expected_micros * 7, 10 );
				$est->max_micros      = intdiv( $est->expected_micros * 3 + 1, 2 );
			}
			$items[] = array( $r, $m, $params, $est );
			if ( null === $sum ) {
				$sum = clone $est;
			} else {
				$sum->tokens_in       += $est->tokens_in;
				$sum->tokens_out      += $est->tokens_out;
				$sum->expected_micros += $est->expected_micros;
				$sum->low_micros      += $est->low_micros;
				$sum->max_micros      += $est->max_micros;
				$sum->price_known      = $sum->price_known && $est->price_known;
			}
		}

		// All requests of one batch belong to one run: the budget lock and caps are per run.
		$run_id = (int) $items[0][0]->run_id;
		foreach ( $items as $it ) {
			if ( (int) $it[0]->run_id !== $run_id ) {
				return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'batch_mixed_runs' ) );
			}
		}
		$reserved = $this->reserve_under_lock( $items, $sum, $run_id );
		if ( $reserved instanceof \WP_Error ) {
			return $reserved;
		}
		list( $map, $body ) = $reserved;
		$first              = $items[0];
		$json               = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			$this->void_all( $map );
			return Errors::make( Errors::ENCODE_FAILED, $id, array( 'raw_code' => 'json_encode' ) );
		}
		$response = call_user_func( $this->send, 'POST', Anthropic_Provider::BASE_URL . '/v1/messages/batches', $json, $first[0]->timeout );
		$data     = $response instanceof \WP_Error ? null : json_decode( (string) $response['body'], true, 32 );
		if ( $response instanceof \WP_Error || ! is_array( $data ) || ! is_string( $data['id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $data['id'] ) ) {
			$this->void_all( $map );
			return $response instanceof \WP_Error ? $response : Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'bad_response' ) );
		}
		$h                = new Batch_Handle();
		$h->provider      = $id;
		$h->id            = $data['id'];
		$h->submitted_gmt = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) );
		$h->custom_ids    = $map;
		return $h;
	}

	/**
	 * One status GET (timeout <= 10 s). Older than ABANDON_AFTER -> expired (caller voids, falls back).
	 *
	 * @param Batch_Handle $h Handle.
	 * @return Batch_Status|\WP_Error
	 */
	public function poll( Batch_Handle $h ) {
		$st = new Batch_Status();
		$at = strtotime( $h->submitted_gmt . ' UTC' );
		if ( false !== $at && (int) call_user_func( $this->now ) - $at > self::ABANDON_AFTER ) {
			$st->state = 'expired';
			return $st;
		}
		$data = $this->get_batch( $h );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		$status    = is_string( $data['processing_status'] ?? null ) ? $data['processing_status'] : '';
		$st->state = 'ended' === $status ? 'ended' : ( in_array( $status, array( 'in_progress', 'canceling' ), true ) ? 'in_progress' : 'failed' );
		foreach ( (array) ( $data['request_counts'] ?? array() ) as $k => $v ) {
			if ( is_string( $k ) && is_int( $v ) ) {
				$st->counts[ sanitize_key( $k ) ] = $v;
			}
		}
		return $st;
	}

	/**
	 * Downloads and settles results: succeeded -> settled at batch prices; errored/canceled/expired
	 * -> voided; missing ids -> internal error, reservation kept for void_stale (AIP-144).
	 *
	 * @param Batch_Handle $h Handle.
	 * @return array|\WP_Error custom_id => Result|\WP_Error.
	 */
	public function fetch( Batch_Handle $h ) {
		$id   = Provider_Ids::ANTHROPIC;
		$data = $this->get_batch( $h );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		if ( 'ended' !== ( $data['processing_status'] ?? '' ) ) {
			return Errors::make( Errors::NOT_SUPPORTED, $id, array( 'raw_code' => 'batch_not_ended' ) );
		}
		$url   = is_string( $data['results_url'] ?? null ) ? $data['results_url'] : '';
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || self::RESULTS_HOST !== strtolower( (string) ( $parts['host'] ?? '' ) ) || isset( $parts['port'] ) || isset( $parts['user'] ) ) {
			return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'results_url' ) );
		}
		$response = call_user_func( $this->send, 'GET', $url, null, self::FETCH_TIMEOUT, true );
		if ( $response instanceof \WP_Error ) {
			return $response;
		}
		$out = array();
		foreach ( preg_split( '/\r\n|\n/', (string) $response['body'] ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$row = json_decode( $line, true, 32 );
			$cid = is_array( $row ) && is_string( $row['custom_id'] ?? null ) ? $row['custom_id'] : '';
			if ( ! is_array( $row ) && 1 === preg_match( '/"custom_id"\s*:\s*"([A-Za-z0-9_-]{1,64})"/', $line, $mm ) ) {
				// Malformed (e.g. cut) line: only that request fails (A-08-7).
				$cid = $mm[1];
				$row = array();
			}
			if ( '' === $cid || ! isset( $h->custom_ids[ $cid ] ) || isset( $out[ $cid ] ) ) {
				continue;
			}
			$out[ $cid ] = $this->line( $row, $h->custom_ids[ $cid ], $response );
		}
		foreach ( $h->custom_ids as $cid => $ref ) {
			if ( ! isset( $out[ $cid ] ) ) {
				unset( $ref );
				$out[ $cid ] = Errors::make( Errors::INTERNAL, $id, array( 'raw_code' => 'batch_result_missing' ) );
			}
		}
		return $out;
	}

	/**
	 * One JSONL line.
	 *
	 * @param array $row      Decoded line.
	 * @param array $ref      array( reservation id, model id ).
	 * @param array $response Download response (headers only used).
	 * @return Result|\WP_Error
	 */
	private function line( array $row, array $ref, array $response ) {
		$id     = Provider_Ids::ANTHROPIC;
		$res_id = (int) ( $ref[0] ?? 0 );
		$m      = $this->model( (string) ( $ref[1] ?? '' ) );
		$result = is_array( $row['result'] ?? null ) ? $row['result'] : array();
		$type   = is_string( $result['type'] ?? null ) ? $result['type'] : '';
		if ( 'succeeded' === $type && is_array( $result['message'] ?? null ) ) {
			$r = call_user_func( $this->parse, $result['message'], array( 'headers' => array() ) + $response, $m );
			if ( $r instanceof Result ) {
				$r->provider           = $id;
				$r->meta['batch']      = true;
				$r->meta['batch_type'] = 'succeeded';
				$this->ledger->settle( $res_id, $r, $m, true );
				return $r;
			}
		}
		$this->ledger->void( $res_id );
		if ( 'errored' === $type ) {
			$err    = is_array( $result['error']['error'] ?? null ) ? $result['error']['error'] : ( is_array( $result['error'] ?? null ) ? $result['error'] : array() );
			$etype  = is_string( $err['type'] ?? null ) ? $err['type'] : 'api_error';
			$status = self::ERROR_STATUS[ $etype ] ?? 500;
			$e      = $this->provider->classify(
				array(
					'status'  => $status,
					'headers' => array(),
					'body'    => (string) wp_json_encode( array( 'error' => $err ) ),
				),
				$id
			);
			return null === $e ? Errors::make( Errors::INTERNAL, $id, array( 'raw_code' => 'errored' ) ) : $e;
		}
		if ( in_array( $type, array( 'canceled', 'expired' ), true ) ) {
			return Errors::make( Errors::NOT_SUPPORTED, $id, array( 'raw_code' => $type ) );
		}
		return Errors::make( Errors::BAD_REQUEST, $id, array( 'raw_code' => 'batch_line_malformed' ) );
	}

	/**
	 * GET /v1/messages/batches/{id}.
	 *
	 * @param Batch_Handle $h Handle.
	 * @return array|\WP_Error
	 */
	private function get_batch( Batch_Handle $h ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $h->id ) ) {
			return Errors::make( Errors::BAD_REQUEST, Provider_Ids::ANTHROPIC, array( 'raw_code' => 'batch_id' ) );
		}
		$response = call_user_func( $this->send, 'GET', Anthropic_Provider::BASE_URL . '/v1/messages/batches/' . $h->id, null, self::POLL_TIMEOUT );
		if ( $response instanceof \WP_Error ) {
			return $response;
		}
		$data = json_decode( (string) $response['body'], true, 32 );
		return is_array( $data ) ? $data : Errors::make( Errors::BAD_REQUEST, Provider_Ids::ANTHROPIC, array( 'raw_code' => 'bad_response' ) );
	}

	/**
	 * Catalogue model or synthetic.
	 *
	 * @param string $model_id Id.
	 * @return Model_Info
	 */
	private function model( string $model_id ): Model_Info {
		$m = $this->catalogue->model( Provider_Ids::ANTHROPIC, $model_id );
		return null === $m ? Model_Info::synthetic( Provider_Ids::ANTHROPIC, $model_id ) : $m;
	}

	/**
	 * Budget block (D-089 item 4): under the run's budget lock, one check on the summed estimate,
	 * one reservation per request, then one confirm() on the last reservation; any failure voids
	 * every reservation. The lock is never waited for (held -> retryable budget_locked).
	 *
	 * @param array         $items  [Request, Model_Info, params, Cost_Estimate] per request.
	 * @param Cost_Estimate $sum    Summed estimate.
	 * @param int           $run_id Run id.
	 * @return array|\WP_Error [custom_id map, body]
	 */
	private function reserve_under_lock( array $items, Cost_Estimate $sum, int $run_id ) {
		$id    = Provider_Ids::ANTHROPIC;
		$owner = $this->lock->try_acquire( $run_id );
		if ( null === $owner ) {
			return Errors::make(
				Errors::RATE_LIMIT,
				$id,
				array(
					'raw_code'    => 'budget_locked',
					'retryable'   => true,
					'retry_after' => 5,
				)
			);
		}
		$map = array();
		try {
			$first    = $items[0];
			$decision = $this->guard->check(
				$first[0],
				$sum,
				array(
					'provider' => $id,
					'model'    => $first[1],
				) + $first[0]->run_state
			);
			if ( Budget_Decision::STOP === $decision->action ) {
				return $this->stop( $decision->reason, $decision->remaining );
			}
			$body = array( 'requests' => array() );
			$last = 0;
			foreach ( $items as $it ) {
				$res = $this->ledger->reserve( $it[0], $it[1], $id, $it[3], true );
				if ( $res <= 0 ) {
					$this->void_all( $map );
					return Errors::make( Errors::INTERNAL, $id, array( 'raw_code' => 'reserve_failed' ) );
				}
				$last                     = $res;
				$map[ $it[0]->custom_id ] = array( $res, $it[1]->id );
				$body['requests'][]       = array(
					'custom_id' => $it[0]->custom_id,
					'params'    => $it[2],
				);
			}
			if ( $sum->price_known ) {
				$fail = $this->guard->confirm( $last, $run_id, $sum->unit );
				if ( '' !== $fail ) {
					$this->void_all( $map );
					return $this->stop( $fail, $decision->remaining );
				}
			}
			return array( $map, $body );
		} catch ( \Throwable $e ) {
			$this->void_all( $map );
			return Errors::from_throwable( $e, $id );
		} finally {
			$this->lock->release( $run_id, $owner );
		}
	}

	/**
	 * Budget refusal error.
	 *
	 * @param string $reason    Reason.
	 * @param array  $remaining Remaining amounts.
	 * @return \WP_Error
	 */
	private function stop( string $reason, array $remaining ): \WP_Error {
		return Errors::make(
			'price_unknown' === $reason ? Errors::PRICE_UNKNOWN : Errors::BUDGET_EXCEEDED,
			Provider_Ids::ANTHROPIC,
			array(
				'raw_code'  => $reason,
				'remaining' => $remaining,
			)
		);
	}

	/**
	 * Voids reservations made so far.
	 *
	 * @param array $map custom_id => array( reservation, model ).
	 * @return void
	 */
	private function void_all( array $map ): void {
		foreach ( $map as $ref ) {
			$this->ledger->void( (int) $ref[0] );
		}
	}
}
