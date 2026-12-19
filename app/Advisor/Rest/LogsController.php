<?php
/**
 * Log and ledger routes of bbai/v1: GET|DELETE /logs, GET /logs/{id}, POST /logs/debug,
 * POST /logs/client, GET /ledger (SRS 08 5.2, 10 4.4/4.6; WP-17c).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Logging\LogPruner;
use BuddyBot\Advisor\Logging\TextKeys;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rows are redacted when written; the viewer runs the Redactor again on message and context
 * (defence in depth) and never shows rows older than the retention cutoffs (LOG-042).
 */
final class LogsController {

	public const CLIENT_MAX    = 300;
	public const COUNTS_HEADER = 'X-BBAI-Log-Counts';
	public const TEXT_KEYS     = TextKeys::PATTERN;
	public const GROUPS        = array(
		'day'   => 'usage_date',
		'model' => 'model',
		'run'   => 'run',
	);

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback].
	 */
	public const ROUTES = array(
		'list'   => array( 'GET', '/logs', Capabilities::MANAGE, false, array( 120, 60 ), 'list_logs' ),
		'purge'  => array( 'DELETE', '/logs', Capabilities::MANAGE, true, array( 6, 3600 ), 'purge' ),
		'older'  => array( 'GET', '/logs/older', Capabilities::MANAGE, false, array( 60, 60 ), 'older' ),
		'show'   => array( 'GET', '/logs/(?P<id>\d+)', Capabilities::MANAGE, false, array( 120, 60 ), 'show' ),
		'debug'  => array( 'POST', '/logs/debug', Capabilities::MANAGE, true, array( 12, 3600 ), 'debug' ),
		'client' => array( 'POST', '/logs/client', Capabilities::REVIEW, true, array( 10, 600 ), 'client' ),
		'ledger' => array( 'GET', '/ledger', Capabilities::MANAGE, false, array( 60, 60 ), 'ledger' ),
	);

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
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Declared query args.
	 *
	 * @param string $key Route key.
	 * @return array
	 */
	private static function args( string $key ): array {
		$str = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);
		if ( 'list' === $key ) {
			$args            = BaseController::list_args( array( 'id' ) );
			$args['level']   = array(
				'type' => 'string',
				'enum' => array_keys( LogRepository::LEVELS ),
			);
			$args['channel'] = array(
				'type' => 'string',
				'enum' => LogRepository::CHANNELS,
			);
			$args['code']    = $str;
			$args['run_id']  = array(
				'type'    => 'integer',
				'minimum' => 1,
			);
			$args['from']    = $str;
			$args['to']      = $str;
			return $args;
		}
		if ( 'older' === $key ) {
			return array(
				'days' => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'maximum'  => 3650,
					'required' => true,
				),
			);
		}
		if ( 'ledger' === $key ) {
			return array(
				'from'     => $str,
				'to'       => $str,
				'group_by' => array(
					'type'    => 'string',
					'default' => 'day',
					'enum'    => array_keys( self::GROUPS ),
				),
			);
		}
		return array();
	}

	/**
	 * Capability per route; cookie + nonce for writes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$guard = BaseController::guard( $request, self::ROUTES[ $key ][2], self::ROUTES[ $key ][3] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DECISION );
		return null === $cap ? true : $cap;
	}

	/**
	 * Limiter, then the callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		$lim = BaseController::limit( 'logs_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /logs: filtered, redacted rows inside the viewer window.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_logs( $request ) {
		$p       = BaseController::page( $request, array( 'id' ) );
		$filters = array( 'since' => self::window_start() );
		if ( '' !== (string) $request['level'] ) {
			$filters['level'] = LogRepository::LEVELS[ (string) $request['level'] ] ?? LogRepository::LEVELS['debug'];
		}
		foreach ( array( 'channel', 'code', 'search' ) as $k ) {
			if ( '' !== (string) $request[ $k ] ) {
				$filters[ $k ] = (string) $request[ $k ];
			}
		}
		if ( (int) $request['run_id'] > 0 ) {
			$filters['run_id'] = (int) $request['run_id'];
		}
		foreach ( array( 'from', 'to' ) as $k ) {
			$gmt = self::gmt( (string) $request[ $k ], 'to' === $k );
			if ( '' !== $gmt ) {
				$filters[ $k ] = $gmt;
			}
		}
		$repo  = new LogRepository();
		$items = array();
		foreach ( $repo->search( $filters, $p['per_page'], $p['offset'] ) as $row ) {
			$items[] = self::row( $row );
		}
		$response = BaseController::paged( $items, $repo->search_count( $filters ), $p['per_page'] );
		// The body stays a list, so the per-level totals travel in a header (like /notices unread).
		$response->header( self::COUNTS_HEADER, (string) wp_json_encode( $repo->count_by_level( $filters ) ) );
		return $response;
	}

	/**
	 * GET /logs/{id}: one row plus the catalogue "what happened / what you can do".
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function show( $request ) {
		$row = ( new LogRepository() )->find( (int) $request['id'] );
		if ( null === $row || (string) $row['created_gmt'] < self::window_start() ) {
			return BaseController::error( 'not_found', array( 'id' => (int) $request['id'] ) );
		}
		$out  = self::row( $row );
		$code = (string) $row['code'];
		$e    = ErrorCatalogue::exists( $code ) ? ErrorCatalogue::get( $code ) : null;
		return $out + array(
			'admin_message' => null === $e ? '' : (string) $e['admin_message'],
			'fix_action'    => null === $e ? '' : (string) $e['fix_action'],
		);
	}

	/**
	 * DELETE /logs: `{ older_than_days?, confirm:true }`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function purge( $request ) {
		$body = BaseController::body( $request, array( 'older_than_days', 'confirm' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$confirm = BaseController::confirm( $body );
		if ( null !== $confirm ) {
			return $confirm;
		}
		$repo = new LogRepository();
		if ( ! isset( $body['older_than_days'] ) ) {
			return array( 'deleted' => ( new LogPruner( $repo ) )->clear_all( get_current_user_id() ) );
		}
		$days = $body['older_than_days'];
		if ( ! is_int( $days ) || $days < 1 || $days > 3650 ) {
			return BaseController::invalid( 'older_than_days' );
		}
		$levels  = self::older_levels( $days );
		$deleted = 0;
		for ( $i = 0; $i < 50; $i++ ) {
			$ids = $repo->prune_ids( $levels, 1000 );
			if ( array() === $ids ) {
				break;
			}
			$deleted += $repo->delete_by_ids( $ids );
		}
		self::logger_info(
			'Logs older than a number of days were deleted.',
			array(
				'user_id' => get_current_user_id(),
				'days'    => $days,
				'deleted' => $deleted,
			)
		);
		return array( 'deleted' => $deleted );
	}

	/**
	 * GET /logs/older?days=N: how many entries DELETE /logs with the same `older_than_days` removes (H-49).
	 * It counts with the delete's own condition, so rows hidden from the viewer by the retention
	 * window are counted too.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function older( $request ) {
		$days = (int) $request['days'];
		return array(
			'days'  => $days,
			'count' => ( new LogRepository() )->count_prunable( self::older_levels( $days ) ),
		);
	}

	/**
	 * Level => cutoff map of an older-than-days delete (shared by the count and the delete).
	 *
	 * @param int $days Days.
	 * @return array<int,string>
	 */
	private static function older_levels( int $days ): array {
		$cutoff = Clock::now_gmt( -$days * DAY_IN_SECONDS );
		$levels = array();
		foreach ( LogRepository::LEVELS as $level ) {
			$levels[ $level ] = $cutoff;
		}
		return $levels;
	}

	/**
	 * POST /logs/debug: `{ duration: 15m|1h|24h|off }` -> `{ until }` (auto-expiry, LOG-063/JOB-416).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function debug( $request ) {
		$body = BaseController::body( $request, array( 'duration' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$d = isset( $body['duration'] ) && is_string( $body['duration'] ) ? $body['duration'] : '';
		if ( 'off' === $d ) {
			DebugWindow::stop( get_current_user_id() );
			return array(
				'until'     => 0,
				'until_gmt' => '',
			);
		}
		if ( ! isset( DebugWindow::DURATIONS[ $d ] ) ) {
			return BaseController::invalid( 'duration' );
		}
		$until = DebugWindow::start( $d, get_current_user_id() ); // Audits an info row with the user id.
		return array(
			'until'     => $until,
			'until_gmt' => gmdate( 'Y-m-d H:i:s', $until ),
		);
	}

	/**
	 * POST /logs/client: `{ message<=300, screen, code? }`; first line only, redacted.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function client( $request ) {
		$body = BaseController::body( $request, array( 'message', 'screen', 'code' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$msg = isset( $body['message'] ) && is_string( $body['message'] ) ? $body['message'] : '';
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $msg, 'UTF-8' ) : strlen( $msg );
		if ( '' === trim( $msg ) || $len > self::CLIENT_MAX ) {
			return BaseController::invalid( 'message' );
		}
		$screen = isset( $body['screen'] ) && is_string( $body['screen'] ) ? sanitize_key( $body['screen'] ) : '';
		if ( '' === $screen || strlen( $screen ) > 40 ) {
			return BaseController::invalid( 'screen' );
		}
		$code = isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '';
		if ( '' !== $code && ! preg_match( '/^AI-[A-Z]{3}-\d{3}$/', $code ) ) {
			return BaseController::invalid( 'code' );
		}
		$lines = preg_split( '/\r\n|\r|\n/', $msg ); // No stack text: first line only.
		$line  = sanitize_text_field( (string) ( is_array( $lines ) ? $lines[0] : $msg ) );
		$line  = ( new Redactor() )->redact_string( str_replace( array( '{', '}' ), '', $line ) );
		$c     = Bootstrap::container();
		if ( null !== $c && $c->has( 'logger' ) ) {
			$c->get( 'logger' )->warning(
				'Admin screen error: ' . $line,
				array(
					'channel' => 'rest',
					'code'    => $code,
					'screen'  => $screen,
					'user_id' => get_current_user_id(),
					'source'  => 'client',
				)
			);
			$c->get( 'logger' )->flush();
		}
		return new \WP_REST_Response( array( 'logged' => true ), 201 );
	}

	/**
	 * GET /ledger: counted cost grouped by day, run or model.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function ledger( $request ) {
		$to   = self::day( (string) $request['to'] );
		$from = self::day( (string) $request['from'] );
		if ( null === $to || null === $from ) {
			return BaseController::invalid( null === $to ? 'to' : 'from' );
		}
		$to    = '' === $to ? gmdate( 'Y-m-d', Clock::now() ) : $to;
		$from  = '' === $from ? gmdate( 'Y-m-d', strtotime( $to . ' -29 days' ) ) : $from;
		$group = isset( self::GROUPS[ (string) $request['group_by'] ] ) ? (string) $request['group_by'] : 'day';
		$repo  = new LedgerRepository();
		$rows  = 'run' === $group ? $repo->sum_by_run( $from, $to ) : $repo->sum_by( self::GROUPS[ $group ], $from, $to );
		return array(
			'from'     => $from,
			'to'       => $to,
			'group_by' => $group,
			'rows'     => $rows,
		);
	}

	/**
	 * Public row shape (redacted again).
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function row( array $r ): array {
		$red   = new Redactor();
		$names = array_flip( LogRepository::LEVELS );
		return array(
			'id'      => (int) $r['id'],
			'time'    => (string) $r['created_gmt'],
			'level'   => $names[ (int) $r['level'] ] ?? (string) $r['level'],
			'channel' => (string) $r['channel'],
			'code'    => (string) $r['code'],
			'message' => $red->redact_string( (string) $r['message'] ),
			'context' => self::hide_text( $red->redact( is_array( $r['context'] ) ? $r['context'] : array() ) ),
			'run_id'  => null === $r['run_id'] ? null : (int) $r['run_id'],
			'job_id'  => null === $r['job_id'] ? null : (int) $r['job_id'],
		);
	}

	/**
	 * Drops prompt / content keys from a context array (the viewer never shows prompts or post
	 * text, even when a debug window stored them).
	 *
	 * @param mixed $ctx Context.
	 * @return mixed
	 */
	public static function hide_text( $ctx ) {
		return TextKeys::strip( $ctx );
	}

	/**
	 * Oldest visible time (LOG-042: the longest level retention).
	 *
	 * @return string
	 */
	private static function window_start(): string {
		$cutoffs = ( new LogPruner( new LogRepository() ) )->cutoffs();
		return (string) min( $cutoffs );
	}

	/**
	 * Y-m-d or Y-m-d H:i:s to GMT; '' when empty or invalid.
	 *
	 * @param string $v   Value.
	 * @param bool   $end Day end for a date only.
	 * @return string
	 */
	private static function gmt( string $v, bool $end ): string {
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
			return $v . ( $end ? ' 23:59:59' : ' 00:00:00' );
		}
		return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) ? $v : '';
	}

	/**
	 * Y-m-d, '' when empty, null when invalid.
	 *
	 * @param string $v Value.
	 * @return string|null
	 */
	private static function day( string $v ): ?string {
		if ( '' === $v ) {
			return '';
		}
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;
	}

	/**
	 * Info row.
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private static function logger_info( string $message, array $context ): void {
		$c = Bootstrap::container();
		if ( null !== $c && $c->has( 'logger' ) ) {
			$c->get( 'logger' )->audit( $message, array( 'channel' => 'rest' ) + $context );
			$c->get( 'logger' )->flush();
		}
	}

	/**
	 * Route key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function key( $request ): string {
		$attr = $request->get_attributes();
		$key  = is_array( $attr ) ? (string) ( $attr['bbai_route'] ?? '' ) : '';
		return isset( self::ROUTES[ $key ] ) ? $key : '';
	}
}
