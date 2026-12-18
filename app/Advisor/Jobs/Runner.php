<?php
/**
 * Resumable slice runner (SRS 08 section 2.2, JOB-100..155).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\JobQueue;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One tick = gates -> runner lock -> reapers -> active run -> resume check -> batch poll -> loop
 * (claim, exec mode, time check, handle, persist, heartbeat) -> batch submit -> stage advance ->
 * continuation -> release. Nothing is kept between ticks except DB rows (jobs, runs, cursor) and the
 * runner state option. Every job is claimed with a lease; a crash leaves the lease to expire and the
 * next tick re-runs it (handlers are idempotent by natural key, JOB-101). Waiting goes through the
 * injected sleeper only; this class never sleeps itself.
 */
final class Runner {

	public const TRIGGERS     = array( 'cron', 'admin_step', 'cli', 'piggyback' );
	public const MAX_ITEMS    = 25;
	public const LOCK         = 'runner';
	public const LOCK_EXTRA   = 60;
	public const MEMORY_SHARE = 0.8;
	public const OTHER_LOCKS  = array( 'migrate', 'prune', 'google_refresh' );

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Clock seconds: fn(): float.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Memory probe: fn(): float share of the limit in use (tests).
	 *
	 * @var callable|null
	 */
	private $memory = null;

	/**
	 * Lease token of the job being handled (shutdown guard, JOB-124).
	 *
	 * @var string
	 */
	private string $current_token = '';

	/**
	 * Clock seconds when the current job started.
	 *
	 * @var float
	 */
	private float $current_start = 0.0;

	/**
	 * Whether the shutdown guard is registered in this request.
	 *
	 * @var bool
	 */
	private bool $guarded = false;

	/**
	 * Runs that already logged a missing handler.
	 *
	 * @var array<int,bool>
	 */
	private array $no_handler_logged = array();

	/**
	 * Constructor.
	 *
	 * @param RunRepository    $runs     Runs.
	 * @param JobRepository    $jobs     Jobs.
	 * @param Lock             $lock     Locks.
	 * @param Handler_Registry $handlers Handlers.
	 * @param StageAdvancer    $advancer Advancer.
	 * @param Backoff          $backoff  Backoff.
	 * @param HostProfile      $host     Host profile.
	 * @param Exec_Mode        $exec     Exec mode.
	 * @param Batch_Driver     $batch    Batch driver.
	 * @param Circuit_Breaker  $circuit  Circuit breaker.
	 * @param Throttle_Gate    $throttle Throttle gate.
	 * @param JobQueue         $queue    Queue.
	 * @param Logger           $logger   Logger.
	 * @param callable|null    $now      Unix time.
	 * @param callable|null    $clock    Clock seconds (float).
	 */
	public function __construct( RunRepository $runs, JobRepository $jobs, Lock $lock, Handler_Registry $handlers, StageAdvancer $advancer, Backoff $backoff, HostProfile $host, Exec_Mode $exec, Batch_Driver $batch, Circuit_Breaker $circuit, Throttle_Gate $throttle, JobQueue $queue, Logger $logger, ?callable $now = null, ?callable $clock = null ) {
		$this->s     = compact( 'runs', 'jobs', 'lock', 'handlers', 'advancer', 'backoff', 'host', 'exec', 'batch', 'circuit', 'throttle', 'queue', 'logger' );
		$this->now   = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->clock = null === $clock ? array( Step_Context::class, 'microtime' ) : $clock;
	}

	/**
	 * Test seam: memory share in use (0..1).
	 *
	 * @internal tests only.
	 * @param callable $probe fn(): float.
	 * @return void
	 */
	public function set_memory_probe( callable $probe ): void {
		$this->memory = $probe;
	}

	/**
	 * Provider lookup used for capabilities (set by Bootstrap).
	 *
	 * @var callable|null
	 */
	private $provider = null;

	/**
	 * Sets the provider lookup fn( string $id ): ?AiProvider.
	 *
	 * @param callable $lookup Lookup.
	 * @return void
	 */
	public function set_provider_lookup( callable $lookup ): void {
		$this->provider = $lookup;
	}

	/**
	 * Entitlements and provider registry handed to handlers.
	 *
	 * @var array
	 */
	private array $ctx_services = array(
		'entitlements' => null,
		'providers'    => null,
	);

	/**
	 * Sets services handed to handlers through Step_Context.
	 *
	 * @param \BuddyBot\Advisor\Contracts\Entitlement|null $entitlements Entitlements.
	 * @param object|null                                  $providers    Provider registry.
	 * @return void
	 */
	public function set_context_services( $entitlements, $providers ): void {
		$this->ctx_services = array(
			'entitlements' => $entitlements,
			'providers'    => $providers,
		);
	}

	/**
	 * One bounded slice.
	 *
	 * @param string     $trigger     cron|admin_step|cli|piggyback.
	 * @param float|null $max_seconds Budget override (piggyback 5 s, CLI --budget).
	 * @return Tick_Result
	 */
	public function tick( string $trigger, ?float $max_seconds = null ): Tick_Result {
		$trigger = in_array( $trigger, self::TRIGGERS, true ) ? $trigger : 'cron';
		$t0      = $this->seconds();
		if ( ! Loader::is_enabled() ) {
			return Tick_Result::make( array( 'status' => 'disabled' ) );
		}
		if ( Migrator::is_safe_mode() || ! Migrator::is_installed() ) {
			return Tick_Result::make( array( 'status' => 'blocked' ) );
		}
		$budget = $this->s['host']->time_budget();
		if ( null !== $max_seconds && $max_seconds > 0 ) {
			$budget = min( $budget, $max_seconds );
		}
		$ttl = (int) ceil( $budget ) + self::LOCK_EXTRA;
		$h   = $this->s['lock']->try_acquire( self::LOCK, $ttl );
		if ( null === $h ) {
			return Tick_Result::make(
				array(
					'status'    => 'locked',
					'lock_held' => true,
				)
			);
		}
		if ( in_array( $trigger, array( 'cron', 'piggyback', 'cli' ), true ) ) {
			ignore_user_abort( true );
		}
		wp_raise_memory_limit( 'admin' );
		$result = Tick_Result::make( array() );
		try {
			$result = $this->slice( $trigger, $t0, $budget, $h, $ttl );
		} catch ( \Throwable $e ) {
			$this->s['logger']->error(
				'Runner slice stopped by an internal error.',
				array(
					'channel' => 'runner',
					'code'    => 'AI-AIP-015',
					'error'   => get_class( $e ),
				)
			);
		} finally {
			$this->current_token = '';
			$this->s['lock']->release( $h );
			$ms    = (int) round( ( $this->seconds() - $t0 ) * 1000 );
			$state = Runner_State::get();
			Runner_State::update(
				array(
					'last_tick_gmt' => gmdate( 'Y-m-d H:i:s', $this->now() ),
					'last_trigger'  => $trigger,
					'ticks'         => (int) $state['ticks'] + 1,
					'last_slice_ms' => $ms,
				)
			);
		}
		return Tick_Result::make( array( 'slice_ms' => (int) round( ( $this->seconds() - $t0 ) * 1000 ) ) + $result->to_array() );
	}

	/**
	 * Slice body (runner lock held).
	 *
	 * @param string      $trigger Trigger.
	 * @param float       $t0      Start.
	 * @param float       $budget  Budget seconds.
	 * @param Lock_Handle $h       Runner lock.
	 * @param int         $ttl     Lock TTL.
	 * @return Tick_Result
	 */
	private function slice( string $trigger, float $t0, float $budget, Lock_Handle &$h, int $ttl ): Tick_Result {
		$this->reap( $ttl );
		$run = $this->s['runs']->active();
		if ( null === $run ) {
			return Tick_Result::make( array( 'status' => 'idle' ) );
		}
		$id = (int) $run['id'];
		if ( 'paused' === $run['status'] && ! $this->maybe_resume( $run ) ) {
			return $this->result( $id, 'paused' );
		}
		if ( ! ConsentGate::is_valid() && 'refresh' !== $run['mode'] ) {
			$this->pause( $id, 'consent_revoked' );
			return $this->result( $id, 'paused' );
		}
		$run = $this->s['runs']->find( $id );
		if ( 'queued' === $run['status'] ) {
			if ( $this->s['runs']->transition( $id, 'queued', 'running', array( 'started_gmt' => Clock::now_gmt() ) ) ) {
				do_action( 'dpwap_ai_run_status_changed', $id, 'running', 'queued' );
			}
		} elseif ( 'waiting' === $run['status'] ) {
			$this->s['runs']->transition( $id, 'waiting', 'running' );
		}
		$this->s['runs']->heartbeat( $id );
		$run = $this->s['runs']->find( $id );
		if ( '' === (string) $run['stage'] ) {
			$this->s['advancer']->advance( $run );
			$run = $this->s['runs']->find( $id );
			if ( null === $run || ! in_array( $run['status'], RunRepository::ACTIVE, true ) ) {
				return $this->result( $id, null === $run ? 'idle' : (string) $run['status'] );
			}
		}
		$deadline = $t0 + $budget;
		$ctx      = new Step_Context( $run, $trigger, $deadline, $this->s['host']->call_budget_s( $trigger ), $this->s['logger'], $this->ctx_services['entitlements'], $this->ctx_services['providers'], $this->clock );
		$persist  = function ( array $job, Step_Result $r ) use ( $id ) {
			$this->persist( $id, $job, $r );
		};
		$this->s['batch']->poll( $run, $ctx, $persist );

		$handled = 0;
		$batched = array();
		$probing = array();
		$max     = max( 1, (int) apply_filters( 'dpwap_ai_slice_max_items', self::MAX_ITEMS ) );
		$memory  = false;
		$this->guard_shutdown();
		while ( $handled < $max ) {
			if ( $this->memory_share() >= self::MEMORY_SHARE ) {
				$memory = true;
				break;
			}
			if ( $this->seconds() >= $deadline ) {
				break;
			}
			$fresh = $this->s['runs']->find( $id );
			if ( null === $fresh || 'running' !== $fresh['status'] ) {
				break;
			}
			$this->s['jobs']->promote_due_retries( $id );
			$job = $this->s['jobs']->claim( $id, max( 1, (int) ceil( $deadline - $this->seconds() ) ) + self::LOCK_EXTRA, $this->excluded( $probing ) );
			if ( null === $job ) {
				break;
			}
			$handled += $this->run_job( $fresh, $job, $ctx->with_run( $fresh ), $trigger, $deadline, $batched, $probing );
			// Heartbeat after every job (a job never runs longer than its lease, JOB-130).
			$this->s['runs']->heartbeat( $id );
			$nh = $this->s['lock']->extend( $h, $ttl );
			if ( null === $nh ) {
				break; // Lock taken over: stop work at once.
			}
			$h = $nh;
			if ( $this->stop_loop ) {
				break;
			}
		}
		$this->stop_loop = false;
		if ( array() !== $batched ) {
			$sub = $this->s['batch']->collect_and_submit( $this->s['runs']->find( $id ), $batched, $ctx );
			if ( $sub instanceof \WP_Error ) {
				$this->map_error( $id, array(), $sub, $sub->get_error_data() );
			}
		}
		$run = $this->s['runs']->find( $id );
		if ( null !== $run && 'running' === $run['status'] ) {
			$this->s['advancer']->advance( $run );
		}
		return $this->finish( $id, $trigger, $handled, $memory );
	}

	/**
	 * Set when a job outcome must end the loop (pause, lock lost, defer).
	 *
	 * @var bool
	 */
	private bool $stop_loop = false;

	/**
	 * Handles one claimed job. Returns 1 when it counted as handled.
	 *
	 * @param array        $run      Run.
	 * @param array        $job      Leased job.
	 * @param Step_Context $ctx      Context.
	 * @param string       $trigger  Trigger.
	 * @param float        $deadline Deadline.
	 * @param array        $batched  Jobs for the batch driver (by reference).
	 * @param array        $probing  Providers probed this slice (by reference).
	 * @return int
	 */
	private function run_job( array $run, array $job, Step_Context $ctx, string $trigger, float $deadline, array &$batched, array &$probing ): int {
		$id      = (int) $run['id'];
		$handler = $this->s['handlers']->get( (string) $job['stage'] );
		if ( null === $handler ) {
			$this->s['jobs']->skip( (int) $job['id'], (string) $job['lease_token'], 'no_handler' );
			if ( empty( $this->no_handler_logged[ $id ] ) ) {
				$this->no_handler_logged[ $id ] = true;
				$this->s['logger']->info(
					'A run stage has no handler yet; its jobs are skipped.',
					array(
						'channel' => 'runner',
						'run_id'  => $id,
						'stage'   => (string) $job['stage'],
					)
				);
			}
			return 1;
		}
		$pid = (string) $job['provider'];
		if ( '' !== $pid && $this->s['circuit']->retry_in( $pid ) <= 0 && 'closed' !== $this->s['circuit']->state( $pid )['state'] ) {
			if ( ! $this->s['circuit']->allow_probe( $pid ) ) {
				$this->s['jobs']->unclaim( (int) $job['id'], (string) $job['lease_token'] );
				$this->stop_loop = true;
				return 0;
			}
			$probing[ $pid ] = true;
		}
		$expected = (int) $job['expected_seconds'];
		if ( $expected <= 0 ) {
			$expected                = max( 1, $handler->expected_seconds( $job, $ctx ) );
			$job['expected_seconds'] = $expected;
		}
		$mode = $this->s['exec']->choose( $job, $trigger, $this->provider_batch( $pid ), in_array( $trigger, array( 'cron', 'cli' ), true ) );
		// D-101: a sync step longer than the whole host slice never starts; it splits (or the run
		// pauses host_time_limit, AI-RUN-006). Longer than the rest of this slice only: next tick below.
		$too_long = Exec_Mode::SYNC === $mode && $expected > $this->s['host']->time_budget();
		if ( $too_long ) {
			$mode = Exec_Mode::SPLIT;
		}
		if ( Exec_Mode::BATCH === $mode ) {
			$batched[] = $job;
			return 1;
		}
		if ( Exec_Mode::DEFER === $mode ) {
			$this->s['jobs']->unclaim( (int) $job['id'], (string) $job['lease_token'] );
			$this->stop_loop = true;
			return 0;
		}
		if ( Exec_Mode::SPLIT === $mode ) {
			$items = $handler->split( $job, $ctx );
			if ( array() !== $items ) {
				$this->s['jobs']->enqueue_many( $id, (string) $job['stage'], $items );
				$out = array( 'split' => count( $items ) );
				if ( $too_long ) {
					$out['reason'] = Exec_Mode::HOST_LIMIT;
				}
				$this->s['jobs']->complete( (int) $job['id'], (string) $job['lease_token'], array( 'output_json' => $out ) );
				return 1;
			}
			$this->s['jobs']->unclaim( (int) $job['id'], (string) $job['lease_token'] );
			$this->pause( $id, 'host_time_limit', array( 'paused_cron_budget' => $this->s['host']->cron_budget_s() ) );
			$this->s['logger']->warning(
				'A step is too long for this host; the run paused.',
				array(
					'channel' => 'runner',
					'code'    => 'AI-RUN-006',
					'run_id'  => $id,
					'job_id'  => (int) $job['id'],
				)
			);
			$this->stop_loop = true;
			return 0;
		}
		if ( $deadline - $this->seconds() < $expected ) {
			$this->s['jobs']->unclaim( (int) $job['id'], (string) $job['lease_token'] );
			$this->stop_loop = true;
			return 0;
		}
		$this->s['jobs']->extend_lease( (int) $job['id'], (string) $job['lease_token'], gmdate( 'Y-m-d H:i:s', $this->now() + Exec_Mode::lease( $job ) ) );
		$this->current_token = (string) $job['lease_token'];
		$this->current_start = $this->seconds();
		if ( function_exists( 'set_time_limit' ) && in_array( $trigger, array( 'cron', 'cli' ), true ) ) {
			// JOB-123: give the call its expected time plus 30 s where the host allows it.
			set_time_limit( $expected + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- JOB-123 long cron/CLI step, never on web requests
		}
		try {
			$r = $handler->handle( $job, $ctx );
		} catch ( \Throwable $e ) {
			$r = Step_Result::failed( 'internal', get_class( $e ) );
		}
		$this->current_token = '';
		if ( isset( $probing[ $pid ] ) ) {
			$this->s['circuit']->probe_result( $pid, Step_Result::ERROR !== $r->kind() || ! in_array( $r->code(), Errors::RETRYABLE, true ) );
		}
		$this->persist( $id, $job, $r );
		return 1;
	}

	/**
	 * Persists a handler result (also used for batch results).
	 *
	 * @param int         $run_id Run id.
	 * @param array       $job    Leased job.
	 * @param Step_Result $r      Result.
	 * @return void
	 */
	public function persist( int $run_id, array $job, Step_Result $r ): void {
		$jid   = (int) $job['id'];
		$token = (string) $job['lease_token'];
		$jobs  = $this->s['jobs'];
		switch ( $r->kind() ) {
			case Step_Result::SUCCEEDED:
			case Step_Result::SPAWN:
				if ( Step_Result::SPAWN === $r->kind() && array() !== $r->items() ) {
					$jobs->enqueue_many( $run_id, $r->stage(), $r->items() );
				}
				$u = $r->usage();
				$jobs->complete(
					$jid,
					$token,
					array(
						'output_json' => $r->output(),
						'tokens_in'   => (int) ( $u['tokens_in'] ?? 0 ),
						'tokens_out'  => (int) ( $u['tokens_out'] ?? 0 ),
						'cost_micros' => (int) ( $u['cost_micros'] ?? 0 ),
					)
				);
				if ( in_array( (string) $job['stage'], array( 'execute', 'verify', 'finalize' ), true ) ) {
					$this->s['runs']->merge_stats( $run_id, array( 'generated' => true ) );
				}
				if ( array() !== $u ) {
					$this->s['runs']->add_usage( $run_id, (int) ( $u['tokens_in'] ?? 0 ), (int) ( $u['tokens_out'] ?? 0 ), (int) ( $u['cost_micros'] ?? 0 ) );
				}
				return;
			case Step_Result::SKIPPED:
				$jobs->skip( $jid, $token, $r->code() );
				return;
			case Step_Result::FAILED:
				$jobs->fail( $jid, $token, $r->code(), $r->message() );
				return;
			case Step_Result::AWAITING_BATCH:
				$jobs->set_awaiting_batch( $jid, $token, $r->batch_ref() );
				return;
			case Step_Result::RETRY:
				$this->retry( $run_id, $job, $r->delay_hint() > 0 ? (string) $r->delay_hint() : null, $r->code(), $r->response() );
				return;
			default:
				$this->map_error( $run_id, $job, new \WP_Error( $r->code(), $r->message() ), $r->data() );
		}
	}

	/**
	 * Error mapping (JOB-141, JOB-150..153; LIC-060..066).
	 *
	 * @param int       $run_id Run id.
	 * @param array     $job    Leased job ([] when none).
	 * @param \WP_Error $e      Error.
	 * @param mixed     $data   Error data.
	 * @return void
	 */
	private function map_error( int $run_id, array $job, \WP_Error $e, $data ): void {
		$code  = (string) $e->get_error_code();
		$data  = is_array( $data ) ? $data : array();
		$raw   = (string) ( $data['raw_code'] ?? '' );
		$pid   = (string) ( empty( $job['provider'] ) ? ( $data['provider'] ?? '' ) : $job['provider'] );
		$jid   = (int) ( $job['id'] ?? 0 );
		$token = (string) ( $job['lease_token'] ?? '' );
		$jobs  = $this->s['jobs'];
		if ( in_array( $code, array( Errors::RATE_LIMIT, Errors::OVERLOADED, Errors::TIMEOUT, Errors::NETWORK ), true ) ) {
			if ( $jid > 0 ) {
				if ( Errors::TIMEOUT === $code ) {
					$jobs->set_exec_mode( $jid, $this->provider_batch( $pid ) && 'digest' === ( $job['stage'] ?? '' ) ? 'batch' : 'split' );
				}
				$ra = isset( $data['retry_after'] ) && null !== $data['retry_after'] ? (string) $data['retry_after'] : null;
				$this->retry( $run_id, $job, $ra, $raw ? $raw : $code, $data );
			}
			return;
		}
		if ( in_array( $code, array( Errors::AUTH, 'dpwap_ai_provider_auth', Errors::SPEND_CAP ), true ) ) {
			if ( '' !== $pid ) {
				$this->s['circuit']->open_auth( $pid, Errors::SPEND_CAP === $code ? 'spend_cap' : 'auth' );
			}
			if ( $jid > 0 ) {
				if ( Errors::SPEND_CAP === $code ) {
					$jobs->unclaim( $jid, $token );
				} else {
					$jobs->fail( $jid, $token, $code, 'Provider refused the key.' );
				}
			}
			$this->pause( $run_id, 'circuit_open' );
			return;
		}
		if ( Errors::BUDGET_EXCEEDED === $code || Errors::PRICE_UNKNOWN === $code ) {
			$reason = in_array( $raw, array( 'budget_run', 'budget_day', 'budget_month' ), true ) ? $raw : 'budget_run';
			if ( $jid > 0 ) {
				$jobs->unclaim( $jid, $token );
			}
			$this->pause( $run_id, $reason );
			do_action( 'dpwap_ai_budget_paused', $run_id, substr( $reason, 7 ) );
			$this->s['logger']->warning(
				'The run paused at the spending limit.',
				array(
					'channel' => 'runner',
					'code'    => 'AI-RUN-001',
					'run_id'  => $run_id,
					'scope'   => $reason,
				)
			);
			return;
		}
		if ( in_array( $code, array( 'dpwap_ai_consent_required', Errors::NOT_CONSENTED ), true ) ) {
			if ( $jid > 0 ) {
				$jobs->unclaim( $jid, $token );
			}
			$this->pause( $run_id, 'consent_revoked' );
			return;
		}
		if ( 'dpwap_ai_throttled' === $code ) {
			if ( $jid > 0 && ! $this->generated( $run_id ) ) {
				$jobs->unclaim( $jid, $token );
				$this->pause( $run_id, 'throttled', array( 'resume_after' => (string) ( $data['deferred_until'] ?? '' ) ) );
			} elseif ( $jid > 0 ) {
				$jobs->skip( $jid, $token, 'throttled' ); // Never pause mid-way (LIC-064).
			}
			return;
		}
		if ( $jid > 0 ) {
			$jobs->fail( $jid, $token, '' === $raw ? $code : $raw, '' );
		}
	}

	/**
	 * Schedules a retry through the backoff (or pauses `rate_limited` above 6 h).
	 *
	 * @param int         $run_id      Run id.
	 * @param array       $job         Job.
	 * @param string|null $retry_after Retry-After / hint.
	 * @param string      $code        Code.
	 * @param array       $response    Response facts.
	 * @return void
	 */
	private function retry( int $run_id, array $job, ?string $retry_after, string $code, array $response ): void {
		$delay = $this->s['backoff']->delay( max( 1, (int) $job['attempts'] ), $retry_after, $job, $response );
		if ( $this->s['backoff']->pauses_run( $delay ) ) {
			$this->s['jobs']->unclaim( (int) $job['id'], (string) $job['lease_token'] );
			$this->pause( $run_id, 'rate_limited', array( 'resume_after' => gmdate( 'Y-m-d H:i:s', $this->now() + $delay ) ) );
			return;
		}
		$this->s['jobs']->retry_later( (int) $job['id'], (string) $job['lease_token'], gmdate( 'Y-m-d H:i:s', $this->now() + $delay ), $code, '' );
	}

	/**
	 * Pauses the active run.
	 *
	 * @param int    $run_id Run id.
	 * @param string $reason Pause reason.
	 * @param array  $stats  Extra stats keys.
	 * @return bool
	 */
	public function pause( int $run_id, string $reason, array $stats = array() ): bool {
		$run = $this->s['runs']->find( $run_id );
		if ( null === $run || ! in_array( $run['status'], array( 'queued', 'running', 'waiting' ), true ) ) {
			return false;
		}
		$ok = $this->s['runs']->transition( $run_id, (string) $run['status'], 'paused', array( 'pause_reason' => $reason ) );
		if ( $ok ) {
			$this->s['runs']->merge_stats( $run_id, $stats + array( 'paused_gmt' => gmdate( 'Y-m-d H:i:s', $this->now() ) ) );
			do_action( 'dpwap_ai_run_status_changed', $run_id, 'paused', (string) $run['status'] );
			$this->stop_loop = true;
		}
		return $ok;
	}

	/**
	 * Resumes a paused run when its reason has cleared (JOB-151, JOB-153; AIP-111 rule 5).
	 *
	 * @param array $run Paused run.
	 * @return bool True when the run is running again.
	 */
	public function maybe_resume( array $run ): bool {
		$reason = (string) $run['pause_reason'];
		$stats  = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$paused = isset( $stats['paused_gmt'] ) ? strtotime( $stats['paused_gmt'] . ' UTC' ) : false;
		$now    = $this->now();
		$ok     = false;
		switch ( $reason ) {
			case 'budget_day':
			case 'budget_month':
				$ok = Budget_Guard::can_resume( $reason, (string) $run['trigger_type'], $now, false === $paused ? null : (int) $paused );
				break;
			case 'circuit_open':
				$ok = true;
				foreach ( $this->known_providers() as $pid ) {
					if ( $this->s['circuit']->is_open( $pid ) ) {
						$ok = false;
					}
				}
				break;
			case 'rate_limited':
			case 'throttled':
				$after = isset( $stats['resume_after'] ) && '' !== $stats['resume_after'] ? strtotime( $stats['resume_after'] . ' UTC' ) : false;
				$ok    = false === $after || $now >= $after;
				break;
			case 'host_time_limit':
				$ok = $this->s['host']->cron_budget_s() > (int) ( $stats['paused_cron_budget'] ?? PHP_INT_MAX );
				break;
			default:
				$ok = false; // budget_run, admin, consent_revoked, no_cron: never automatic.
		}
		if ( ! $ok ) {
			return false;
		}
		$done = $this->s['runs']->transition( (int) $run['id'], 'paused', 'running', array( 'pause_reason' => '' ) );
		if ( $done ) {
			do_action( 'dpwap_ai_run_status_changed', (int) $run['id'], 'running', 'paused' );
			$this->s['logger']->info(
				'A paused run resumed.',
				array(
					'channel' => 'runner',
					'code'    => 'AI-RUN-005',
					'run_id'  => (int) $run['id'],
					'reason'  => $reason,
				)
			);
		}
		return $done;
	}

	/**
	 * Reapers (JOB-106, JOB-131): job leases, stale named locks, stale runs.
	 *
	 * @param int $ttl Runner lock TTL.
	 * @return void
	 */
	private function reap( int $ttl ): void {
		$this->s['jobs']->release_expired();
		foreach ( self::OTHER_LOCKS as $name ) {
			$this->s['lock']->reap( $name );
		}
		$cut = gmdate( 'Y-m-d H:i:s', $this->now() - $ttl - Lock::GRACE );
		foreach ( $this->s['runs']->stale_active( $cut ) as $run ) {
			if ( '' === (string) ( $run['heartbeat_gmt'] ?? '' ) ) {
				continue; // Never ticked yet: nothing was interrupted.
			}
			$this->s['logger']->info(
				'A run was interrupted and was resumed.',
				array(
					'channel' => 'runner',
					'code'    => 'AI-RUN-005',
					'run_id'  => (int) $run['id'],
				)
			);
		}
	}

	/**
	 * Builds the slice result, writes progress, logs the summary and schedules the continuation.
	 *
	 * @param int    $id      Run id.
	 * @param string $trigger Trigger.
	 * @param int    $handled Jobs handled.
	 * @param bool   $memory  Stopped by memory.
	 * @return Tick_Result
	 */
	private function finish( int $id, string $trigger, int $handled, bool $memory ): Tick_Result {
		$run    = $this->s['runs']->find( $id );
		$counts = $this->s['jobs']->counts_by_status( $id );
		$total  = array_sum( $counts );
		$done   = (int) ( $counts['succeeded'] ?? 0 ) + (int) ( $counts['skipped'] ?? 0 );
		$failed = (int) ( $counts['failed'] ?? 0 );
		if ( null !== $run && in_array( $run['status'], RunRepository::ACTIVE, true ) ) {
			$this->s['runs']->set_progress( $id, $total, $done, $failed );
			$work = $this->s['jobs']->work_summary( $id );
			if ( 'running' === $run['status'] && 0 === $work['later'] && $work['awaiting'] > 0 ) {
				$this->s['runs']->transition( $id, 'running', 'waiting' );
			}
			$cursor             = is_array( $run['cursor_json'] ?? null ) ? $run['cursor_json'] : array();
			$slice              = (int) ( $cursor['slice_no'] ?? 0 ) + 1;
			$cursor['slice_no'] = $slice;
			$this->s['runs']->set_cursor( $id, $cursor );
			$stats           = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
			$stats['slices'] = (int) ( $stats['slices'] ?? 0 ) + 1;
			if ( $memory ) {
				$stats['blocked_by_memory'] = (int) ( $stats['blocked_by_memory'] ?? 0 ) + 1;
			}
			$this->s['runs']->merge_stats( $id, $stats );
			$run = $this->s['runs']->find( $id );
			if ( 'paused' !== $run['status'] ) {
				$this->s['queue']->schedule_tick( $id, $slice + 1, $this->next_delay( $id ) );
			}
		}
		$this->s['logger']->info(
			'Runner slice finished.',
			array(
				'channel'   => 'runner',
				'run_id'    => $id,
				'trigger'   => $trigger,
				'handled'   => $handled,
				'stage'     => (string) ( $run['stage'] ?? '' ),
				'status'    => (string) ( $run['status'] ?? '' ),
				'memory'    => $memory,
				'jobs_done' => $done,
			)
		);
		return $this->result( $id, (string) ( $run['status'] ?? 'idle' ), $handled );
	}

	/**
	 * Continuation delay: 60 s, or until the earliest retry when later.
	 *
	 * @param int $id Run id.
	 * @return int
	 */
	private function next_delay( int $id ): int {
		$next = $this->s['jobs']->next_retry_gmt( $id );
		$work = $this->s['jobs']->work_summary( $id );
		if ( null === $next || $work['due'] > 0 ) {
			return 60;
		}
		$ts = strtotime( $next . ' UTC' );
		return false === $ts ? 60 : max( 60, min( 21600, $ts - $this->now() ) );
	}

	/**
	 * Result for a run.
	 *
	 * @param int    $id      Run id.
	 * @param string $status  Status.
	 * @param int    $handled Jobs handled.
	 * @return Tick_Result
	 */
	private function result( int $id, string $status, int $handled = 0 ): Tick_Result {
		$run = $this->s['runs']->find( $id );
		return Tick_Result::make(
			array(
				'status'       => null === $run ? $status : (string) $run['status'],
				'run_id'       => $id,
				'stage'        => (string) ( $run['stage'] ?? '' ),
				'jobs_done'    => (int) ( $run['jobs_done'] ?? 0 ),
				'jobs_total'   => (int) ( $run['jobs_total'] ?? 0 ),
				'jobs_failed'  => (int) ( $run['jobs_failed'] ?? 0 ),
				'spent_micros' => (int) ( $run['spent_micros'] ?? 0 ),
				'pause_reason' => (string) ( $run['pause_reason'] ?? '' ),
				'handled'      => $handled,
			)
		);
	}

	/**
	 * Providers to skip at claim: circuit open (not probe-able), plus providers already probed.
	 *
	 * @param array $probing Providers probed this slice.
	 * @return string[]
	 */
	private function excluded( array $probing ): array {
		$out = array_keys( $probing );
		foreach ( $this->known_providers() as $pid ) {
			if ( $this->s['circuit']->is_open( $pid ) ) {
				$out[] = $pid;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Provider ids with circuits (registry ids plus `google`).
	 *
	 * @return string[]
	 */
	private function known_providers(): array {
		$ids = array( 'anthropic', 'openai', 'gemini', 'compat', 'wp_client', 'hosted', 'google' );
		$reg = $this->ctx_services['providers'];
		if ( is_object( $reg ) && method_exists( $reg, 'ids' ) ) {
			$ids = array_merge( $ids, (array) $reg->ids() );
		}
		return array_values( array_unique( array_map( 'strval', $ids ) ) );
	}

	/**
	 * Whether the provider supports batch.
	 *
	 * @param string $pid Provider id.
	 * @return bool
	 */
	private function provider_batch( string $pid ): bool {
		if ( '' === $pid || null === $this->provider ) {
			return false;
		}
		$p = call_user_func( $this->provider, $pid );
		return null !== $p && $p->capabilities()->batch;
	}

	/**
	 * Whether a run already produced output (a succeeded execute/verify/finalize job).
	 *
	 * @param int $run_id Run id.
	 * @return bool
	 */
	private function generated( int $run_id ): bool {
		$run = $this->s['runs']->find( $run_id );
		return ! empty( $run['stats_json']['generated'] );
	}

	/**
	 * Registers the host-kill guard once per request (JOB-124).
	 *
	 * @return void
	 */
	private function guard_shutdown(): void {
		if ( $this->guarded ) {
			return;
		}
		$this->guarded = true;
		register_shutdown_function( array( $this, 'on_shutdown' ) );
	}

	/**
	 * Shutdown: a fatal "Maximum execution time" while a job was leased marks that job
	 * `host_time_limit` (never the same sync call again) and records the observed ceiling.
	 *
	 * @param array|null $error error_get_last() result (tests pass one).
	 * @return bool True when a job was marked.
	 */
	public function on_shutdown( ?array $error = null ): bool {
		$error = null === $error ? error_get_last() : $error;
		if ( '' === $this->current_token || ! is_array( $error ) || E_ERROR !== (int) ( $error['type'] ?? 0 ) || false === strpos( (string) ( $error['message'] ?? '' ), 'Maximum execution time' ) ) {
			return false;
		}
		$token               = $this->current_token;
		$this->current_token = '';
		$this->s['host']->record_ceiling( max( 1.0, $this->seconds() - $this->current_start ) );
		return $this->s['jobs']->mark_host_time_limit( $token );
	}

	/**
	 * Test seam: the token the shutdown guard would mark.
	 *
	 * @internal tests only.
	 * @param string $token Token.
	 * @param float  $start Start (clock seconds).
	 * @return void
	 */
	public function set_current_job( string $token, float $start ): void {
		$this->current_token = $token;
		$this->current_start = $start;
	}

	/**
	 * Memory share in use.
	 *
	 * @return float
	 */
	private function memory_share(): float {
		if ( null !== $this->memory ) {
			return (float) call_user_func( $this->memory );
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 ? memory_get_usage() / $limit : 0.0;
	}

	/**
	 * Now.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}

	/**
	 * Clock seconds.
	 *
	 * @return float
	 */
	private function seconds(): float {
		return (float) call_user_func( $this->clock );
	}
}
