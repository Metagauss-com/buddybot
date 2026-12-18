<?php
/**
 * Submit, poll and settle provider batches for a run (SRS 08 JOB-122, JOB-125; 05 AIP-143; D-089, D-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Providers\Batch\Anthropic_Batch;
use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Batch_Status;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Claimed `digest` jobs with exec_mode batch are grouped per provider (max 100, custom_id
 * `j<job id>`), submitted through the provider (which reserves budget under the run's budget
 * lock), stored as runs.cursor_json.batches.<id> and set `awaiting_batch`. Each tick polls every
 * stored batch once; an ended batch is fetched and every result is handed to the handler that
 * submitted it (handle() with $ctx->batch_result(), D-093) and persisted like a sync result. An
 * expired/abandoned or failed batch sends its jobs back to `split` (JOB-125).
 */
final class Batch_Driver {

	public const SETTLE_LEASE = 120;

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Handlers.
	 *
	 * @var Handler_Registry
	 */
	private Handler_Registry $handlers;

	/**
	 * Provider lookup: fn( string $id ): ?AiProvider.
	 *
	 * @var callable
	 */
	private $provider;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param JobRepository    $jobs     Jobs.
	 * @param RunRepository    $runs     Runs.
	 * @param Handler_Registry $handlers Handlers.
	 * @param callable         $provider Provider lookup.
	 * @param Logger           $logger   Logger.
	 */
	public function __construct( JobRepository $jobs, RunRepository $runs, Handler_Registry $handlers, callable $provider, Logger $logger ) {
		$this->jobs     = $jobs;
		$this->runs     = $runs;
		$this->handlers = $handlers;
		$this->provider = $provider;
		$this->logger   = $logger;
	}

	/**
	 * Submits claimed batch jobs. Jobs that cannot be submitted go back to pending.
	 *
	 * @param array        $run  Run row.
	 * @param array[]      $jobs Leased job rows (with lease_token).
	 * @param Step_Context $ctx  Context.
	 * @return int|\WP_Error Jobs now awaiting a batch, or the provider error (jobs released).
	 */
	public function collect_and_submit( array $run, array $jobs, Step_Context $ctx ) {
		$groups = array();
		foreach ( $jobs as $job ) {
			$groups[ (string) $job['provider'] ][] = $job;
		}
		$n = 0;
		foreach ( $groups as $pid => $list ) {
			$provider = call_user_func( $this->provider, (string) $pid );
			foreach ( array_chunk( $list, Anthropic_Batch::MAX_REQUESTS ) as $chunk ) {
				$requests = array();
				$keep     = array();
				foreach ( $chunk as $job ) {
					$h   = $this->handlers->get( (string) $job['stage'] );
					$req = null === $h || null === $provider ? null : $h->batch_request( $job, $ctx );
					if ( ! $req instanceof Request ) {
						$this->jobs->unclaim( (int) $job['id'], (string) $job['lease_token'] );
						$this->jobs->set_exec_mode( (int) $job['id'], 'split' );
						continue;
					}
					$req->run_id    = (int) $run['id'];
					$req->job_id    = (int) $job['id'];
					$req->custom_id = 'j' . (int) $job['id'];
					$requests[]     = $req;
					$keep[]         = $job;
				}
				if ( array() === $requests ) {
					continue;
				}
				$handle = $provider->submit_batch( $requests );
				if ( ! $handle instanceof Batch_Handle ) {
					foreach ( $keep as $job ) {
						$this->jobs->unclaim( (int) $job['id'], (string) $job['lease_token'] );
					}
					return $handle instanceof \WP_Error ? $handle : Errors::make( Errors::INTERNAL, (string) $pid, array( 'raw_code' => 'batch_submit' ) );
				}
				$this->store( (int) $run['id'], $handle );
				foreach ( $keep as $job ) {
					if ( $this->jobs->set_awaiting_batch( (int) $job['id'], (string) $job['lease_token'], $handle->id ) ) {
						++$n;
					}
				}
			}
		}
		return $n;
	}

	/**
	 * Polls each stored batch once and settles ended ones.
	 *
	 * @param array        $run     Run row.
	 * @param Step_Context $ctx     Context.
	 * @param callable     $persist fn( array $job, Step_Result $r ): void (the runner's persistence).
	 * @return array{polled:int,settled:int,fallback:int}
	 */
	public function poll( array $run, Step_Context $ctx, callable $persist ): array {
		$out     = array(
			'polled'   => 0,
			'settled'  => 0,
			'fallback' => 0,
		);
		$run_id  = (int) $run['id'];
		$batches = $this->batches( $run_id );
		foreach ( $batches as $bid => $arr ) {
			$h        = Batch_Handle::from_array( is_array( $arr ) ? $arr : array() );
			$provider = call_user_func( $this->provider, $h->provider );
			if ( null === $provider || '' === $h->id ) {
				$out['fallback'] += $this->fallback( $run_id, (string) $bid );
				continue;
			}
			$st = $provider->poll_batch( $h );
			++$out['polled'];
			if ( $st instanceof \WP_Error ) {
				continue; // Try again next tick.
			}
			if ( ! $st instanceof Batch_Status || 'in_progress' === $st->state ) {
				continue;
			}
			if ( 'ended' !== $st->state ) {
				$out['fallback'] += $this->fallback( $run_id, $h->id );
				continue;
			}
			$results = $provider->fetch_batch_results( $h );
			if ( $results instanceof \WP_Error ) {
				continue;
			}
			foreach ( $this->jobs->by_batch( $run_id, $h->id ) as $job ) {
				$token = $this->jobs->lease_awaiting( (int) $job['id'], $h->id, self::SETTLE_LEASE );
				if ( null === $token ) {
					continue;
				}
				$job['lease_token'] = $token;
				$job['status']      = 'leased';
				$res                = $results[ 'j' . (int) $job['id'] ] ?? Errors::make( Errors::INTERNAL, $h->provider, array( 'raw_code' => 'batch_result_missing' ) );
				$handler            = $this->handlers->get( (string) $job['stage'] );
				$r                  = null === $handler ? Step_Result::skipped( 'no_handler' ) : $handler->handle( $job, $ctx->with_batch_result( $res ) );
				call_user_func( $persist, $job, $r );
				++$out['settled'];
			}
			$this->forget( $run_id, $h->id );
		}
		return $out;
	}

	/**
	 * Stored batch handles of a run.
	 *
	 * @param int $run_id Run id.
	 * @return array<string,array>
	 */
	public function batches( int $run_id ): array {
		$run = $this->runs->find( $run_id );
		$b   = $run['cursor_json']['batches'] ?? array();
		return is_array( $b ) ? $b : array();
	}

	/**
	 * Expired/failed batch: its jobs fall back to split (JOB-125).
	 *
	 * @param int    $run_id Run id.
	 * @param string $bid    Batch id.
	 * @return int Jobs moved.
	 */
	private function fallback( int $run_id, string $bid ): int {
		$n = 0;
		foreach ( $this->jobs->by_batch( $run_id, $bid ) as $job ) {
			if ( $this->jobs->unbatch( (int) $job['id'], $bid, 'split' ) ) {
				++$n;
			}
		}
		$this->forget( $run_id, $bid );
		$this->logger->info(
			'Batch ended without results; its jobs fall back to smaller requests.',
			array(
				'channel' => 'runner',
				'code'    => 'AI-RUN-007',
				'run_id'  => $run_id,
				'jobs'    => $n,
			)
		);
		return $n;
	}

	/**
	 * Stores a handle in the run cursor.
	 *
	 * @param int          $run_id Run id.
	 * @param Batch_Handle $h      Handle.
	 * @return void
	 */
	private function store( int $run_id, Batch_Handle $h ): void {
		$run                         = $this->runs->find( $run_id );
		$cursor                      = is_array( $run['cursor_json'] ?? null ) ? $run['cursor_json'] : array();
		$cursor['batches']           = is_array( $cursor['batches'] ?? null ) ? $cursor['batches'] : array();
		$cursor['batches'][ $h->id ] = $h->to_array();
		$this->runs->set_cursor( $run_id, $cursor );
	}

	/**
	 * Removes a handle from the run cursor.
	 *
	 * @param int    $run_id Run id.
	 * @param string $bid    Batch id.
	 * @return void
	 */
	private function forget( int $run_id, string $bid ): void {
		$run    = $this->runs->find( $run_id );
		$cursor = is_array( $run['cursor_json'] ?? null ) ? $run['cursor_json'] : array();
		if ( isset( $cursor['batches'][ $bid ] ) ) {
			unset( $cursor['batches'][ $bid ] );
			$this->runs->set_cursor( $run_id, $cursor );
		}
	}
}
