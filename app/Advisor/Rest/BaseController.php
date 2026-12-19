<?php
/**
 * Shared REST base for bbai/v1 (SRS 08 5.1 JOB-300..305, 5.4; WP-17a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guard, rate limiter, error map, list helpers, body cap and confirm helper used by every
 * controller of the module. Static only: controllers register on rest_api_init.
 */
abstract class BaseController {

	public const NAMESPACE_V1  = 'bbai/v1';
	public const BODY_DECISION = 262144;
	public const BODY_DEFAULT  = 1048576;
	public const PER_PAGE_MAX  = 100;

	/**
	 * Service / internal code (without `bbai_`) => [REST code, HTTP status] (SRS 08 5.4).
	 * Unknown codes become 500 `bbai_internal`.
	 */
	public const ERROR_MAP = array(
		'not_found'                => array( 'not_found', 404 ),
		'invalid_transition'       => array( 'invalid_transition', 409 ),
		'already_applied'          => array( 'invalid_transition', 409 ),
		'reasoning_invalid'        => array( 'invalid_transition', 409 ),
		'post_unavailable'         => array( 'invalid_transition', 409 ),
		'disallowed_markup'        => array( 'invalid_transition', 409 ),
		'conflict'                 => array( 'stale_suggestion', 409 ),
		'stale_suggestion'         => array( 'stale_suggestion', 409 ),
		'apply_locked'             => array( 'post_locked', 409 ),
		'post_locked'              => array( 'post_locked', 409 ),
		'missing_input'            => array( 'missing_input', 422 ),
		'no_op_accepted'           => array( 'no_op_accepted', 422 ),
		'unsupported_op'           => array( 'invalid_param', 400 ),
		'depends_missing'          => array( 'invalid_param', 400 ),
		'invalid_param'            => array( 'invalid_param', 400 ),
		'forbidden'                => array( 'forbidden', 403 ),
		'apply_forbidden'          => array( 'forbidden_post', 403 ),
		'forbidden_post'           => array( 'forbidden_post', 403 ),
		'apply_failed'             => array( 'apply_failed', 500 ),
		'insert_failed'            => array( 'apply_failed', 500 ),
		'rollback_failed'          => array( 'apply_failed', 500 ),
		'undo_expired'             => array( 'undo_expired', 410 ),
		'post_changed_since_apply' => array( 'post_changed_since_apply', 409 ),
		'regen_limit'              => array( 'regen_limit', 409 ),
		'rate_limited'             => array( 'rate_limited', 429 ),
		'confirm_required'         => array( 'confirm_required', 428 ),
		'not_available'            => array( 'not_available', 501 ),
		'file_too_large'           => array( 'file_too_large', 413 ),
		'safe_mode'                => array( 'safe_mode', 409 ),
		'module_disabled'          => array( 'module_disabled', 503 ),
		'cookie_required'          => array( 'cookie_required', 403 ),
		// WP-17b: run and setup routes (SRS 08 5.4).
		'consent_required'         => array( 'consent_required', 412 ),
		'no_provider'              => array( 'no_provider', 412 ),
		'no_data_source'           => array( 'no_data_source', 412 ),
		'entitlement_required'     => array( 'entitlement_required', 403 ),
		'throttled'                => array( 'throttled', 429 ),
		'run_active'               => array( 'run_active', 409 ),
		'run_not_active'           => array( 'run_not_active', 409 ),
		'budget_exceeded'          => array( 'budget_exceeded', 409 ),
		'estimate_required'        => array( 'estimate_required', 412 ), // WP-21a (H-01).
		'circuit_open'             => array( 'circuit_open', 503 ),
		'locked'                   => array( 'locked', 423 ),
		// WP-17c: diagnostics bundle (AI-SYS-009).
		'redaction_failed'         => array( 'redaction_failed', 500 ),
	);

	/**
	 * Data keys a REST error may carry from a service WP_Error (ids and codes only).
	 */
	public const ERROR_DATA_KEYS = array( 'id', 'op_ids', 'reason', 'field', 'result', 'compare_url', 'holder', 'run_id', 'scope', 'resets_gmt', 'upgrade_url' );

	/**
	 * Permission guard (SRS 08 JOB-305, JOB-410): module gate, login, capability, cookie + nonce,
	 * safe mode for writes. Rate limits are counted later, in the callback, so refused requests
	 * never use a budget (A-17a-2).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $cap     Module capability.
	 * @param bool             $cookie  Mutating route that needs cookie auth + nonce.
	 * @return true|\WP_Error
	 */
	public static function guard( $request, string $cap, bool $cookie ) {
		if ( ! Loader::is_enabled() ) {
			return self::error( 'module_disabled' );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You must be logged in to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 401 ) );
		}
		if ( ! Permissions::can( $cap ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		if ( $cookie ) {
			$cookie_error = Permissions::cookie( $request, true );
			if ( null !== $cookie_error ) {
				return $cookie_error;
			}
		}
		if ( 'GET' !== $request->get_method() && Migrator::is_read_only() ) {
			return self::error( 'safe_mode' );
		}
		return true;
	}

	/**
	 * Fixed-window limiter (JOB-303): transient bbai_rl_<bucket>_<user>; filterable through
	 * `bbai_rest_rate_limit( array{0:int,1:int} $limit, string $route )`.
	 *
	 * @param string $bucket  Bucket name (a-z, _); also the route name given to the filter.
	 * @param int    $user_id User id.
	 * @param int    $max     Requests per window.
	 * @param int    $window  Window seconds.
	 * @return \WP_REST_Response|null Error response, or null when allowed.
	 */
	public static function limit( string $bucket, int $user_id, int $max, int $window ) {
		$limit = apply_filters( 'bbai_rest_rate_limit', array( $max, $window ), $bucket );
		if ( is_array( $limit ) && isset( $limit[0], $limit[1] ) && (int) $limit[0] > 0 && (int) $limit[1] > 0 ) {
			$max    = (int) $limit[0];
			$window = (int) $limit[1];
		}
		$key   = 'bbai_rl_' . $bucket . '_' . $user_id;
		$now   = Clock::now();
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || $now - (int) $state['start'] >= $window ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( (int) $state['count'] >= $max ) {
			$retry    = max( 1, (int) $state['start'] + $window - $now );
			$response = new \WP_REST_Response(
				array(
					'code'    => 'bbai_rate_limited',
					'message' => __( 'Too many requests. Wait a moment, then try again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'data'    => array(
						'status'      => 429,
						'retry_after' => $retry,
					),
				),
				429
			);
			$response->header( 'Retry-After', (string) $retry );
			return $response;
		}
		++$state['count'];
		set_transient( $key, $state, $window );
		return null;
	}

	/**
	 * REST error for an internal or REST code; the message is the catalogue admin_message (LOG-104).
	 *
	 * @param string $code Code with or without the `bbai_` prefix.
	 * @param array  $data Extra data (filtered to ERROR_DATA_KEYS plus retry_after / log_id).
	 * @return \WP_Error
	 */
	public static function error( string $code, array $data = array() ): \WP_Error {
		$code = 0 === strpos( $code, 'bbai_' ) ? substr( $code, 5 ) : $code;
		$pair = self::ERROR_MAP[ $code ] ?? array( 'internal', 500 );
		$rest = $pair[0];
		$out  = array( 'status' => $pair[1] );
		foreach ( self::ERROR_DATA_KEYS as $k ) {
			if ( array_key_exists( $k, $data ) ) {
				$out[ $k ] = $data[ $k ];
			}
		}
		if ( isset( $out['holder'] ) ) {
			$out['user'] = is_scalar( $out['holder'] ) ? sanitize_text_field( (string) $out['holder'] ) : '';
			unset( $out['holder'] );
		}
		if ( isset( $out['compare_url'] ) ) {
			$out['revisions_link'] = esc_url_raw( (string) $out['compare_url'] );
			unset( $out['compare_url'] );
		}
		if ( 500 === $pair[1] ) {
			$out['log_id'] = null; // No per-line log id exists yet (WP-17a limitation); the log row carries the suggestion id.
		}
		$entry = ErrorCatalogue::get( ErrorCatalogue::for_code( $rest ) );
		return new \WP_Error( 'bbai_' . $rest, (string) $entry['admin_message'], $out );
	}

	/**
	 * Maps a service WP_Error to its REST error (one table: ERROR_MAP).
	 *
	 * @param \WP_Error $e Service error.
	 * @return \WP_Error
	 */
	public static function from_service( \WP_Error $e ): \WP_Error {
		$data = $e->get_error_data();
		return self::error( (string) $e->get_error_code(), is_array( $data ) ? $data : array() );
	}

	/**
	 * List arguments for register_rest_route (JOB-302).
	 *
	 * @param string[] $orderby Allowed orderby values (first = default).
	 * @return array
	 */
	public static function list_args( array $orderby ): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 20,
				'minimum' => 1,
				'maximum' => self::PER_PAGE_MAX,
			),
			'orderby'  => array(
				'type'    => 'string',
				'default' => $orderby[0],
				'enum'    => array_values( $orderby ),
			),
			'order'    => array(
				'type'    => 'string',
				'default' => 'desc',
				'enum'    => array( 'asc', 'desc' ),
			),
			'search'   => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Normalised list request values.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string[]         $orderby Allowed orderby values.
	 * @return array{page:int,per_page:int,orderby:string,order:string,offset:int}
	 */
	public static function page( $request, array $orderby ): array {
		$page     = max( 1, (int) $request['page'] );
		$per_page = min( self::PER_PAGE_MAX, max( 1, (int) ( $request['per_page'] ? $request['per_page'] : 20 ) ) );
		$by       = in_array( (string) $request['orderby'], $orderby, true ) ? (string) $request['orderby'] : $orderby[0];
		return array(
			'page'     => $page,
			'per_page' => $per_page,
			'orderby'  => $by,
			'order'    => 'asc' === strtolower( (string) $request['order'] ) ? 'ASC' : 'DESC',
			'offset'   => ( $page - 1 ) * $per_page,
		);
	}

	/**
	 * List response with X-WP-Total / X-WP-TotalPages.
	 *
	 * @param array $items    Items.
	 * @param int   $total    Total rows.
	 * @param int   $per_page Page size.
	 * @return \WP_REST_Response
	 */
	public static function paged( array $items, int $total, int $per_page ): \WP_REST_Response {
		$response = rest_ensure_response( array_values( $items ) );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, $per_page ) ) );
		return $response;
	}

	/**
	 * Body size cap (JOB-304): 413 bbai_file_too_large.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int              $bytes   Max body bytes.
	 * @return \WP_Error|null
	 */
	public static function body_cap( $request, int $bytes ): ?\WP_Error {
		return strlen( (string) $request->get_body() ) > $bytes ? self::error( 'file_too_large' ) : null;
	}

	/**
	 * JSON (or form) body as an array; unknown keys refused (NFR-004).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string[]         $allowed Allowed keys.
	 * @return array|\WP_Error
	 */
	public static function body( $request, array $allowed ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		$params = is_array( $params ) ? $params : array();
		foreach ( array_keys( $params ) as $key ) {
			if ( ! in_array( (string) $key, $allowed, true ) ) {
				return self::invalid( (string) $key );
			}
		}
		return $params;
	}

	/**
	 * `confirm: true` helper (JOB-412): 428 bbai_confirm_required unless the body has a literal true.
	 *
	 * @param array $body Body.
	 * @return \WP_Error|null
	 */
	public static function confirm( array $body ): ?\WP_Error {
		return isset( $body['confirm'] ) && true === $body['confirm'] ? null : self::error( 'confirm_required' );
	}

	/**
	 * Invalid-param error naming the field.
	 *
	 * @param string $param Field.
	 * @return \WP_Error
	 */
	public static function invalid( string $param ): \WP_Error {
		return self::error( 'invalid_param', array( 'field' => sanitize_key( $param ) ) );
	}

	/**
	 * 401/403 before 400 (WP-17a): core validates declared args before the permission callback
	 * (class-wp-rest-server.php, respond_to_request). For bbai/v1 routes a pending param error is
	 * replaced by the permission result when the permission callback refuses.
	 * WP-17d (JOB-305): every bbai/v1 route, including those whose permission callback does not
	 * use guard(), answers 503 bbai_module_disabled once the kill switch is on after boot.
	 * Hooked to rest_request_before_callbacks (runs before the permission callback).
	 *
	 * @param mixed            $response Pending response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function permission_first( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || 0 !== strpos( (string) $request->get_route(), '/' . self::NAMESPACE_V1 . '/' ) ) {
			return $response;
		}
		if ( ! Loader::is_enabled() ) {
			return self::error( 'module_disabled' );
		}
		if ( ! $response instanceof \WP_Error ) {
			return $response;
		}
		if ( ! in_array( $response->get_error_code(), array( 'rest_invalid_param', 'rest_missing_callback_param' ), true ) || empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
			return $response;
		}
		$permission = call_user_func( $handler['permission_callback'], $request );
		if ( $permission instanceof \WP_Error ) {
			return $permission;
		}
		if ( ! $permission ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return $response;
	}
}
