<?php
/**
 * Run routes of bbai/v1 (SRS 08 1.4, 2, 5.2 Runs block except step, 5.3 RunCreate / RunStatus; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\Cron_Health;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Run_Control;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List, show, active status, create (analysis or dry run) and admin control of runs. Starting a run
 * never publishes anything; a dry run creates no row and makes no AI call. The step route stays in
 * RunnerController (same path family).
 */
final class RunsController {

	public const BASE = '/runs';
	public const ID   = '/runs/(?P<id>\d+)';

	/**
	 * Public run fields (no tokens, models, prompts or estimate internals).
	 */
	public const FIELDS = array( 'id', 'trigger_type', 'mode', 'status', 'stage', 'pause_reason', 'jobs_total', 'jobs_done', 'jobs_failed', 'spent_micros', 'budget_cap_micros', 'error_code', 'created_by', 'created_gmt', 'started_gmt', 'finished_gmt' );

	public const SCOPE_KEYS  = array( 'post_ids', 'categories', 'max_suggestions', 'max_new_posts' );
	public const CREATE_KEYS = array( 'mode', 'scope', 'estimate_id', 'budget_cap_micros', 'quality' );
	public const MAX_IDS     = 100;

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback, schema].
	 */
	public const ROUTES = array(
		'list'         => array( 'GET', self::BASE, Capabilities::REVIEW, false, array( 120, 60 ), 'list_items', 'Run' ),
		'create'       => array( 'POST', self::BASE, Capabilities::MANAGE, true, array( 6, 3600 ), 'create', 'Run' ),
		'active'       => array( 'GET', self::BASE . '/active', Capabilities::REVIEW, false, array( 120, 60 ), 'active', 'RunStatus' ),
		'show'         => array( 'GET', self::ID, Capabilities::REVIEW, false, array( 120, 60 ), 'show', 'Run' ),
		'pause'        => array( 'POST', self::ID . '/pause', Capabilities::MANAGE, true, array( 30, 60 ), 'control', 'Run' ),
		'resume'       => array( 'POST', self::ID . '/resume', Capabilities::MANAGE, true, array( 30, 60 ), 'control', 'Run' ),
		'cancel'       => array( 'POST', self::ID . '/cancel', Capabilities::MANAGE, true, array( 30, 60 ), 'control', 'Run' ),
		'retry_failed' => array( 'POST', self::ID . '/retry-failed', Capabilities::MANAGE, true, array( 12, 3600 ), 'control', 'Run' ),
		'finish'       => array( 'POST', self::ID . '/finish', Capabilities::MANAGE, true, array( 12, 3600 ), 'control', 'Run' ),
	);

	/**
	 * Test seams.
	 *
	 * @var Run_Factory|null
	 */
	private static ?Run_Factory $factory = null;

	/**
	 * Test seam: control.
	 *
	 * @var Run_Control|null
	 */
	private static ?Run_Control $control = null;

	/**
	 * Test seam: readiness fn(): array{consent:bool,ai:bool,data:bool}.
	 *
	 * @var callable|null
	 */
	private static $ready = null;

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$by_path = array();
		foreach ( self::ROUTES as $key => $r ) {
			$by_path[ $r[1] ][] = array(
				'methods'             => $r[0],
				'callback'            => array( self::class, 'dispatch' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => self::args( $key ),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$schema             = self::ROUTES[ $handlers[0]['bbai_route'] ][6];
			$handlers['schema'] = static function () use ( $schema ) {
				return Schema::get( $schema );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Test seams (null restores the container services).
	 *
	 * @param Run_Factory|null $factory Factory.
	 * @param Run_Control|null $control Control.
	 * @param callable|null    $ready   Readiness.
	 * @return void
	 */
	public static function set_services( ?Run_Factory $factory, ?Run_Control $control = null, ?callable $ready = null ): void {
		self::$factory = $factory;
		self::$control = $control;
		self::$ready   = $ready;
	}

	/**
	 * Declared args.
	 *
	 * @param string $key Route key.
	 * @return array
	 */
	public static function args( string $key ): array {
		if ( 'list' === $key ) {
			return BaseController::list_args( RunRepository::ORDERBY ) + array(
				'mode'   => array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
						'enum' => RunRepository::MODES,
					),
				),
				'status' => array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
						'enum' => RunRepository::STATUSES,
					),
				),
			);
		}
		if ( in_array( $key, array( 'create', 'active' ), true ) ) {
			return array();
		}
		return array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
	}

	/**
	 * Guard per route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$r     = self::ROUTES[ $key ];
		$guard = BaseController::guard( $request, $r[2], $r[3] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DECISION );
		return null === $cap ? true : $cap;
	}

	/**
	 * Limiter, then the route callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		// A dry run only estimates (JOB-051 needs one before every run), so it uses the /estimate allowance, not the run-start allowance.
		$json = 'create' === $key ? $request->get_json_params() : null;
		if ( is_array( $json ) && 'dry_run' === ( $json['mode'] ?? '' ) ) {
			$lim = BaseController::limit( 'runs_dry_run', get_current_user_id(), 30, 60 );
		} else {
			$lim = BaseController::limit( 'runs_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		}
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request, $key );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /runs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_items( $request ) {
		$p       = BaseController::page( $request, RunRepository::ORDERBY );
		$filters = array();
		foreach ( array( 'mode', 'status' ) as $f ) {
			if ( ! empty( $request[ $f ] ) ) {
				$filters[ $f ] = array_map( 'strval', (array) $request[ $f ] );
			}
		}
		$repo  = self::runs();
		$items = array_map( array( self::class, 'public_run' ), $repo->search( $filters, $p['orderby'], $p['order'], $p['per_page'], $p['offset'] ) );
		return BaseController::paged( $items, $repo->search_count( $filters ), $p['per_page'] );
	}

	/**
	 * GET /runs/{id}: Run + stage counts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function show( $request ) {
		$run = self::runs()->find( (int) $request['id'] );
		if ( null === $run ) {
			return BaseController::error( 'not_found' );
		}
		return self::public_run( $run, true );
	}

	/**
	 * GET /runs/active: RunStatus.
	 *
	 * @return array
	 */
	public static function active() {
		return self::status( self::runs()->active() );
	}

	/**
	 * POST /runs (RunCreate). dry_run -> estimate, no row; analysis -> 201 Run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error|array
	 */
	public static function create( $request ) {
		$body = BaseController::body( $request, self::CREATE_KEYS );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$mode = isset( $body['mode'] ) && is_string( $body['mode'] ) ? $body['mode'] : '';
		if ( ! in_array( $mode, array( 'dry_run', 'analysis' ), true ) ) {
			return BaseController::invalid( 'mode' );
		}
		$scope = self::scope( $body['scope'] ?? array() );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		$quality = $body['quality'] ?? null;
		if ( null !== $quality && ( ! is_string( $quality ) || ! in_array( $quality, StatusController::QUALITIES, true ) ) ) {
			return BaseController::invalid( 'quality' );
		}
		if ( isset( $body['estimate_id'] ) && ! is_string( $body['estimate_id'] ) ) {
			return BaseController::invalid( 'estimate_id' );
		}
		$cap = $body['budget_cap_micros'] ?? null;
		if ( null !== $cap && ( ! is_int( $cap ) || $cap < 0 ) ) {
			return BaseController::invalid( 'budget_cap_micros' );
		}
		if ( 'dry_run' === $mode ) {
			return StatusController::estimate_payload( is_string( $quality ) ? $quality : null, $scope );
		}
		$ready = (array) call_user_func( null !== self::$ready ? self::$ready : array( Run_Factory::class, 'default_ready' ) );
		if ( empty( $ready['data'] ) ) {
			return BaseController::error( 'no_data_source' );
		}
		if ( empty( $ready['consent'] ) ) {
			return BaseController::error( 'consent_required' );
		}
		if ( empty( $ready['ai'] ) ) {
			return BaseController::error( 'no_provider' );
		}
		$ticket_id = isset( $body['estimate_id'] ) && is_string( $body['estimate_id'] ) ? $body['estimate_id'] : '';
		$refused   = self::admission( $ticket_id, is_string( $quality ) ? $quality : null, $cap );
		if ( null !== $refused ) {
			return $refused;
		}
		$settings = array();
		if ( null !== $cap ) {
			$settings['budget_cap_micros'] = $cap;
		}
		if ( isset( $scope['max_new_posts'] ) ) {
			$settings['max_new_posts_per_run'] = (int) $scope['max_new_posts'];
		}
		$factory = self::factory();
		if ( null === $factory ) {
			return BaseController::error( 'internal' );
		}
		$run = $factory->create( 'manual', 'analysis', $scope, $settings );
		if ( is_wp_error( $run ) ) {
			return self::refusal( $run );
		}
		Estimate_Ticket::consume( $ticket_id );
		$response = rest_ensure_response( self::public_run( $run ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Cost-control admission shared by every route that starts an AI run (H-01, WP-21d F-12): the day or month
	 * cap is not already reached, then a valid estimate ticket whose maximum fits the remaining budget.
	 *
	 * @param string      $ticket_id Estimate id from the request ('' = none).
	 * @param string|null $quality   Quality level the run was requested at.
	 * @param int|null    $cap       Run cap override from the request.
	 * @return \WP_Error|null Null when the run may start.
	 */
	public static function admission( string $ticket_id, ?string $quality, ?int $cap ): ?\WP_Error {
		$over = self::budget_reached();
		if ( '' !== $over ) {
			return BaseController::error( 'budget_exceeded', array( 'scope' => $over ) );
		}
		return self::estimate_guard( $ticket_id, $quality, $cap );
	}

	/**
	 * JOB-051 cost-control guard: a run needs a valid estimate (issued to this user in the last 60
	 * minutes) and the estimated maximum must fit the remaining run, day and month budget. Nothing is
	 * written on refusal and no AI call is made.
	 *
	 * @param string      $ticket_id Estimate id from the request ('' = none).
	 * @param string|null $quality   Quality level the run was requested at.
	 * @param int|null    $cap       Run cap override from the request.
	 * @return \WP_Error|null Null when the run may start.
	 */
	private static function estimate_guard( string $ticket_id, ?string $quality, ?int $cap ): ?\WP_Error {
		$ticket = '' === $ticket_id ? null : Estimate_Ticket::find( $ticket_id );
		if ( null === $ticket ) {
			return BaseController::error( 'estimate_required', array( 'field' => 'estimate_id' ) );
		}
		$levels = (array) ( $ticket['levels'] ?? array() );
		$level  = null !== $quality && isset( $levels[ $quality ] ) ? $quality : ( isset( $levels['balanced'] ) ? 'balanced' : (string) key( $levels ) );
		$max    = (int) ( $levels[ $level ] ?? 0 );
		$caps   = Budget_Guard::settings();
		$guard  = self::container_get( 'budget' );
		$spent  = $guard instanceof Budget_Guard ? $guard->spent( 0, 'usd_micros' ) : array(
			'day'   => 0,
			'month' => 0,
		);
		$room   = array(
			'run'   => null !== $cap ? $cap : (int) $caps['run_cap_micros'],
			'day'   => (int) $caps['day_cap_micros'] - (int) $spent['day'],
			'month' => (int) $caps['month_cap_micros'] - (int) $spent['month'],
		);
		foreach ( $room as $scope => $left ) {
			if ( $max > max( 0, $left ) ) {
				$error = BaseController::error( 'budget_exceeded', array( 'scope' => $scope ) );
				return new \WP_Error(
					'bbai_budget_exceeded',
					__( 'This run could go over your spending limit, so BuddyBot didn\'t start it. Raise the limit or run a smaller set of posts.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					$error->get_error_data()
				);
			}
		}
		return null;
	}

	/**
	 * POST /runs/{id}/{pause|resume|cancel|retry-failed|finish}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $key     Route key.
	 * @return array|\WP_Error
	 */
	public static function control( $request, string $key ) {
		$body = BaseController::body( $request, 'cancel' === $key ? array( 'keep_ready' ) : array() );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( isset( $body['keep_ready'] ) && ! is_bool( $body['keep_ready'] ) ) {
			return BaseController::invalid( 'keep_ready' );
		}
		$control = self::control_service();
		if ( null === $control ) {
			return BaseController::error( 'internal' );
		}
		$id = (int) $request['id'];
		switch ( $key ) {
			case 'pause':
				$out = $control->pause( $id );
				break;
			case 'resume':
				$out = $control->resume( $id );
				break;
			case 'cancel':
				$out = $control->cancel( $id, (bool) ( $body['keep_ready'] ?? true ) );
				break;
			case 'retry_failed':
				$out = $control->retry_failed( $id );
				break;
			default:
				$out = $control->finish( $id );
		}
		return is_wp_error( $out ) ? BaseController::from_service( $out ) : self::public_run( $out );
	}

	/**
	 * Public Run shape.
	 *
	 * @param array $run        Row.
	 * @param bool  $with_stage Add stage counts (jobs per status).
	 * @return array
	 */
	public static function public_run( array $run, bool $with_stage = false ): array {
		$out = array();
		foreach ( self::FIELDS as $f ) {
			$out[ $f ] = $run[ $f ] ?? null;
		}
		foreach ( array( 'id', 'jobs_total', 'jobs_done', 'jobs_failed', 'spent_micros', 'budget_cap_micros', 'created_by' ) as $f ) {
			$out[ $f ] = (int) $out[ $f ];
		}
		$out['stage']  = (string) $out['stage'];
		$scope         = is_array( $run['scope_json'] ?? null ) ? $run['scope_json'] : array();
		$out['scope']  = array_intersect_key( $scope, array_flip( self::SCOPE_KEYS ) );
		$stats         = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$out['counts'] = is_array( $stats['counts'] ?? null ) ? array_map( 'intval', $stats['counts'] ) : array();
		if ( $with_stage ) {
			$out['stage_counts'] = array_map( 'intval', ( new JobRepository() )->counts_by_status( (int) $run['id'] ) );
		}
		return $out;
	}

	/**
	 * RunStatus for a run (or the idle shape for none).
	 *
	 * @param array|null $run Active run.
	 * @return array
	 */
	public static function status( ?array $run ): array {
		$health = new Cron_Health( self::runs() );
		$lock   = self::container_get( 'lock' );
		$next   = null;
		foreach ( CronQueue::events( CronQueue::TICK ) as $e ) {
			if ( null !== $run && (int) ( $e[1][0] ?? 0 ) === (int) $run['id'] ) {
				$next = gmdate( 'Y-m-d H:i:s', (int) $e[0] );
				break;
			}
		}
		if ( null === $next ) {
			$daily = wp_next_scheduled( CronQueue::DAILY );
			$next  = false === $daily ? null : gmdate( 'Y-m-d H:i:s', (int) $daily );
		}
		$status = null === $run ? '' : (string) $run['status'];
		return array(
			'id'                 => null === $run ? 0 : (int) $run['id'],
			'status'             => $status,
			'stage'              => null === $run ? '' : (string) $run['stage'],
			'pause_reason'       => null === $run ? '' : (string) $run['pause_reason'],
			'jobs_total'         => null === $run ? 0 : (int) $run['jobs_total'],
			'jobs_done'          => null === $run ? 0 : (int) $run['jobs_done'],
			'jobs_failed'        => null === $run ? 0 : (int) $run['jobs_failed'],
			'spent_micros'       => null === $run ? 0 : (int) $run['spent_micros'],
			'budget_cap_micros'  => null === $run ? 0 : (int) $run['budget_cap_micros'],
			'cron_stale'         => $health->stale(),
			'lock_held'          => null !== $lock && null !== $lock->holder( 'runner' ),
			'next_scheduled_gmt' => $next,
			'message_key'        => '' === $status ? 'run.idle' : 'run.' . $status . ( 'paused' === $status && '' !== (string) $run['pause_reason'] ? '.' . (string) $run['pause_reason'] : '' ),
		);
	}

	/**
	 * Validates RunCreate.scope; unknown keys refused.
	 *
	 * @param mixed $scope Scope.
	 * @return array|\WP_Error
	 */
	private static function scope( $scope ) {
		if ( ! is_array( $scope ) ) {
			return BaseController::invalid( 'scope' );
		}
		$out = array();
		foreach ( $scope as $k => $v ) {
			if ( ! in_array( (string) $k, self::SCOPE_KEYS, true ) ) {
				return BaseController::invalid( 'scope.' . $k );
			}
			if ( in_array( $k, array( 'post_ids', 'categories' ), true ) ) {
				if ( ! is_array( $v ) || count( $v ) > self::MAX_IDS ) {
					return BaseController::invalid( $k );
				}
				foreach ( $v as $one ) {
					if ( ! is_int( $one ) || $one < 1 ) {
						return BaseController::invalid( $k );
					}
				}
				$out[ $k ] = array_values( array_unique( $v ) );
				continue;
			}
			$max = 'max_suggestions' === $k ? 30 : 10;
			$min = 'max_suggestions' === $k ? 1 : 0;
			if ( ! is_int( $v ) || $v < $min || $v > $max ) {
				return BaseController::invalid( $k );
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	/**
	 * Cap already reached today or this month ('' = none). Per-run caps are handled by the runner.
	 *
	 * @return string day|month|''
	 */
	private static function budget_reached(): string {
		$guard = self::container_get( 'budget' );
		if ( ! $guard instanceof Budget_Guard ) {
			return '';
		}
		$caps  = Budget_Guard::settings();
		$spent = $guard->spent( 0, 'usd_micros' );
		foreach ( array( 'day', 'month' ) as $c ) {
			if ( (int) $spent[ $c ] >= (int) $caps[ $c . '_cap_micros' ] ) {
				return $c;
			}
		}
		return '';
	}

	/**
	 * Run_Factory refusal -> REST error (D-007: throttled 429, not entitlement_required).
	 *
	 * @param \WP_Error $e Error.
	 * @return \WP_Error
	 */
	private static function refusal( \WP_Error $e ): \WP_Error {
		$data = (array) $e->get_error_data();
		if ( 'bbai_throttled' === $e->get_error_code() ) {
			return BaseController::error( 'throttled', array( 'resets_gmt' => (string) ( $data['deferred_until'] ?? '' ) ) );
		}
		return BaseController::from_service( $e );
	}

	/**
	 * Route key from the handler attribute.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function key( $request ): string {
		$attr = $request->get_attributes();
		$key  = is_array( $attr ) ? (string) ( $attr['bbai_route'] ?? '' ) : '';
		return isset( self::ROUTES[ $key ] ) ? $key : '';
	}

	/**
	 * Container service or null.
	 *
	 * @param string $id Id.
	 * @return mixed
	 */
	private static function container_get( string $id ) {
		$c = Bootstrap::container();
		return null !== $c && $c->has( $id ) ? $c->get( $id ) : null;
	}

	/**
	 * Runs repository.
	 *
	 * @return RunRepository
	 */
	private static function runs(): RunRepository {
		$r = self::container_get( 'repo.runs' );
		return $r instanceof RunRepository ? $r : new RunRepository();
	}

	/**
	 * Factory.
	 *
	 * @return Run_Factory|null
	 */
	private static function factory(): ?Run_Factory {
		if ( null !== self::$factory ) {
			return self::$factory;
		}
		$f = self::container_get( 'runs.factory' );
		return $f instanceof Run_Factory ? $f : null;
	}

	/**
	 * Control.
	 *
	 * @return Run_Control|null
	 */
	private static function control_service(): ?Run_Control {
		if ( null !== self::$control ) {
			return self::$control;
		}
		$c = self::container_get( 'runs.control' );
		return $c instanceof Run_Control ? $c : null;
	}
}
