<?php
/**
 * Creates runs (SRS 08 JOB-001..053; 11 LIC-060..066).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\JobQueue;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gates (consent + AI connection + data source; refresh runs need only a data source), one active
 * run (JOB-052), idempotency keys (JOB-021), throttle (runs meter), settings copy (JOB-022), then
 * the first slice is scheduled. A throttled scheduled run is not created (info AI-RUN-004, the
 * deferral is kept in the runner state); a throttled manual run answers dpwap_ai_throttled.
 */
final class Run_Factory {

	public const DEFAULT_MAX_NEW_POSTS = 5;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Throttle gate.
	 *
	 * @var Throttle_Gate
	 */
	private Throttle_Gate $throttle;

	/**
	 * Queue.
	 *
	 * @var JobQueue
	 */
	private JobQueue $queue;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Readiness: fn(): array{consent:bool,ai:bool,data:bool}.
	 *
	 * @var callable
	 */
	private $ready;

	/**
	 * Constructor.
	 *
	 * @param RunRepository $runs     Runs.
	 * @param Throttle_Gate $throttle Throttle.
	 * @param JobQueue      $queue    Queue.
	 * @param Logger        $logger   Logger.
	 * @param callable|null $ready    Readiness seam (default: consent record).
	 */
	public function __construct( RunRepository $runs, Throttle_Gate $throttle, JobQueue $queue, Logger $logger, ?callable $ready = null ) {
		$this->runs     = $runs;
		$this->throttle = $throttle;
		$this->queue    = $queue;
		$this->logger   = $logger;
		$this->ready    = null === $ready ? array( self::class, 'default_ready' ) : $ready;
	}

	/**
	 * Default readiness: valid consent naming an AI provider; WP-internal data is always available (JOB-002).
	 *
	 * @return array{consent:bool,ai:bool,data:bool}
	 */
	public static function default_ready(): array {
		$rec = ConsentGate::is_valid() ? ConsentGate::record() : null;
		$ai  = null !== $rec && array() !== array_filter(
			(array) $rec['providers'],
			static function ( $p ) {
				return 0 !== strpos( (string) $p, 'google' );
			}
		);
		return array(
			'consent' => null !== $rec,
			'ai'      => $ai,
			'data'    => true,
		);
	}

	/**
	 * Creates a run.
	 *
	 * @param string $trigger_type RunRepository::TRIGGER_TYPES.
	 * @param string $mode         RunRepository::MODES.
	 * @param array  $scope        Scope (key = idempotency key for scheduled runs).
	 * @param array  $settings     Run settings.
	 * @return array|\WP_Error Run row.
	 */
	public function create( string $trigger_type, string $mode, array $scope = array(), array $settings = array() ) {
		if ( ! in_array( $trigger_type, RunRepository::TRIGGER_TYPES, true ) || ! in_array( $mode, RunRepository::MODES, true ) ) {
			return Run_Errors::make( 'invalid_param', array( 'status' => 400 ) );
		}
		$ready = (array) call_user_func( $this->ready );
		if ( empty( $ready['data'] ) ) {
			return Run_Errors::make( 'no_data_source', array( 'status' => 409 ) );
		}
		if ( 'refresh' !== $mode && ( empty( $ready['consent'] ) || empty( $ready['ai'] ) ) ) {
			return Run_Errors::make( 'consent_required', array( 'status' => 409 ) );
		}
		$key = self::key( $trigger_type, $mode, $scope );
		if ( '' !== $key ) {
			$existing = $this->runs->find_by_key( $key );
			if ( null !== $existing ) {
				return $existing;
			}
		}
		$active = $this->runs->active();
		if ( null !== $active ) {
			return Run_Errors::make(
				'run_active',
				array(
					'status' => 409,
					'run_id' => (int) $active['id'],
				)
			);
		}
		$denied = $this->throttle->admit_run( $mode, $trigger_type );
		if ( null !== $denied ) {
			$data = (array) $denied->get_error_data();
			if ( in_array( $trigger_type, Budget_Guard::SCHEDULED_TYPES, true ) ) {
				Runner_State::update(
					array(
						'deferred_until_gmt' => (string) ( $data['deferred_until'] ?? '' ),
						'deferred_reason'    => 'throttled',
					)
				);
				$this->logger->info(
					'Scheduled run deferred by the plan allowance.',
					array(
						'channel'        => 'runner',
						'code'           => 'AI-RUN-004',
						'deferred_until' => (string) ( $data['deferred_until'] ?? '' ),
					)
				);
			}
			return $denied;
		}
		$row = array(
			'idempotency_key' => $key,
			'trigger_type'    => $trigger_type,
			'mode'            => $mode,
			'status'          => 'queued',
			'scope_json'      => $scope,
			'settings_json'   => $settings + array(
				'max_new_posts_per_run' => max( 0, (int) Settings::get( 'max_new_posts_per_run', self::DEFAULT_MAX_NEW_POSTS ) ),
			),
			'cursor_json'     => array( 'slice_no' => 0 ),
			'stats_json'      => array(),
			'created_by'      => get_current_user_id(),
		);
		try {
			$run = $this->runs->create( $row );
		} catch ( \Throwable $e ) {
			return Run_Errors::make( 'internal', array( 'status' => 500 ) );
		}
		do_action( 'dpwap_ai_run_created', $run );
		$this->queue->schedule_tick( (int) $run['id'], 1, 0 );
		return $run;
	}

	/**
	 * Idempotency key (JOB-021; DAT-050). '' = manual (repository makes a uuid key).
	 *
	 * @param string $trigger_type Trigger.
	 * @param string $mode         Mode.
	 * @param array  $scope        Scope.
	 * @return string
	 */
	public static function key( string $trigger_type, string $mode, array $scope ): string {
		if ( isset( $scope['key'] ) && is_string( $scope['key'] ) && '' !== $scope['key'] ) {
			return substr( $scope['key'], 0, 64 );
		}
		if ( 'refresh' === $mode && 'manual' !== $trigger_type ) {
			return 'refresh:' . gmdate( 'Y-m-d', Clock::now() );
		}
		return 'manual' === $trigger_type ? '' : $trigger_type . ':' . $mode . ':' . gmdate( 'Y-m-d-H', Clock::now() );
	}
}
