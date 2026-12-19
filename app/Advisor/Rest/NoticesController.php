<?php
/**
 * Notice routes of bbai/v1 (SRS 08 5.2 Notices block, 10 NTF-050/051; WP-17e).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every route needs `bbai_review`; writes need cookie + nonce. Read and dismiss state of broadcast
 * notices is per user (NTF-011); a manual task's done state is global (one task, one result).
 */
final class NoticesController {

	public const PER_PAGE = 50;
	public const HEADER   = 'X-BBAI-Unread';

	/**
	 * Route config: key => [method, path, cookie, [max, window], callback].
	 */
	public const ROUTES = array(
		'list'     => array( 'GET', '/notices', false, array( 300, 60 ), 'list_notices' ),
		'count'    => array( 'GET', '/notices/unread-count', false, array( 300, 60 ), 'count' ),
		'read'     => array( 'POST', '/notices/(?P<id>\d+)/read', true, array( 120, 60 ), 'read' ),
		'unread'   => array( 'POST', '/notices/(?P<id>\d+)/unread', true, array( 120, 60 ), 'unread' ),
		'complete' => array( 'POST', '/notices/(?P<id>\d+)/complete', true, array( 60, 60 ), 'complete' ),
		'read_all' => array( 'POST', '/notices/read-all', true, array( 30, 60 ), 'read_all' ),
		'dismiss'  => array( 'DELETE', '/notices/(?P<id>\d+)', true, array( 120, 60 ), 'dismiss' ),
	);

	/**
	 * Registers the routes and the Notice schema (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		self::schema();
		$by_path = array();
		foreach ( self::ROUTES as $key => $r ) {
			$by_path[ $r[1] ][] = array(
				'methods'             => $r[0],
				'callback'            => array( self::class, 'dispatch' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => 'list' === $key ? self::list_args() : array(),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$handlers['schema'] = static function () {
				return Schema::get( 'Notice' );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Permission: bbai_review, cookie + nonce on writes, body cap.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$guard = BaseController::guard( $request, Capabilities::REVIEW, self::ROUTES[ $key ][2] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DEFAULT );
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
		$lim = BaseController::limit( 'notices_' . $key, get_current_user_id(), $r[3][0], $r[3][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		if ( 'GET' !== $r[0] ) {
			$body = BaseController::body( $request, array() );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
		}
		$out = call_user_func( array( self::class, $r[4] ), $request );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /notices: `unread_only`, `group`, `before` (cursor) or `page`; 50 per page;
	 * headers X-WP-Total, X-WP-TotalPages, X-BBAI-Unread, X-BBAI-Next-Cursor.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_notices( $request ) {
		$user     = get_current_user_id();
		$per_page = max( 1, min( self::PER_PAGE, (int) ( $request['per_page'] ? $request['per_page'] : self::PER_PAGE ) ) );
		$res      = self::svc()->list(
			array(
				'group'       => in_array( (string) $request['group'], Types::GROUPS, true ) ? (string) $request['group'] : 'all',
				'unread_only' => rest_sanitize_boolean( $request['unread_only'] ),
				'before_id'   => (int) $request['before'],
				'page'        => max( 1, (int) $request['page'] ),
				'per_page'    => $per_page,
			),
			$user
		);
		$response = BaseController::paged( $res['items'], $res['total'], $per_page );
		$response->header( self::HEADER, (string) self::svc()->unread_count( $user ) );
		$last = end( $res['items'] );
		if ( count( $res['items'] ) === $per_page && is_array( $last ) ) {
			$response->header( 'X-BBAI-Next-Cursor', (string) $last['id'] );
		}
		return $response;
	}

	/**
	 * GET /notices/unread-count -> `{ count }`.
	 *
	 * @return array
	 */
	public static function count() {
		return array( 'count' => self::svc()->unread_count( get_current_user_id() ) );
	}

	/**
	 * POST /notices/{id}/read -> Notice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function read( $request ) {
		return self::flag( $request, true );
	}

	/**
	 * POST /notices/{id}/unread -> Notice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function unread( $request ) {
		return self::flag( $request, false );
	}

	/**
	 * POST /notices/{id}/complete -> Notice (manual task done; 409 for any other notice).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function complete( $request ) {
		$res = self::svc()->complete( (int) $request['id'], get_current_user_id() );
		return is_wp_error( $res ) ? BaseController::from_service( $res ) : $res;
	}

	/**
	 * POST /notices/read-all -> `{ updated }`.
	 *
	 * @return array
	 */
	public static function read_all() {
		return array( 'updated' => self::svc()->mark_all_read( get_current_user_id() ) );
	}

	/**
	 * DELETE /notices/{id} -> `{ dismissed: true }`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function dismiss( $request ) {
		$res = self::svc()->dismiss( (int) $request['id'], get_current_user_id() );
		return is_wp_error( $res ) ? BaseController::from_service( $res ) : array( 'dismissed' => true );
	}

	/**
	 * Read/unread for one notice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param bool             $read    Read.
	 * @return array|\WP_Error
	 */
	private static function flag( $request, bool $read ) {
		$id   = (int) $request['id'];
		$user = get_current_user_id();
		if ( null === self::svc()->get( $id, $user ) ) {
			return BaseController::error( 'not_found', array( 'id' => $id ) );
		}
		if ( $read ) {
			self::svc()->mark_read( array( $id ), $user );
		} else {
			self::svc()->mark_unread( array( $id ), $user );
		}
		return self::svc()->get( $id, $user );
	}

	/**
	 * List args.
	 *
	 * @return array
	 */
	private static function list_args(): array {
		return array(
			'unread_only' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'group'       => array(
				'type'    => 'string',
				'default' => 'all',
				'enum'    => Types::GROUPS,
			),
			'before'      => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'page'        => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page'    => array(
				'type'    => 'integer',
				'default' => self::PER_PAGE,
				'minimum' => 1,
				'maximum' => self::PER_PAGE,
			),
		);
	}

	/**
	 * Notice schema (SRS 10 NTF-010 as served).
	 *
	 * @return void
	 */
	private static function schema(): void {
		$int     = array( 'type' => 'integer' );
		$str     = array( 'type' => 'string' );
		$strnull = array( 'type' => array( 'string', 'null' ) );
		$bool    = array( 'type' => 'boolean' );
		$arr     = array(
			'type'  => 'array',
			'items' => $str,
		);
		Schema::add(
			'Notice',
			array(
				'id'            => $int,
				'type'          => array(
					'type' => 'string',
					'enum' => array_keys( Types::CATALOGUE ),
				),
				'level'         => $str,
				'category'      => array(
					'type' => 'string',
					'enum' => array( 'error', 'warning', 'info', 'success' ),
				),
				'group'         => array(
					'type' => 'string',
					'enum' => array( 'needs_you', 'fyi' ),
				),
				'title'         => $str,
				'body'          => $str,
				'link'          => $str,
				'actions'       => $arr,
				'occurrences'   => $int,
				'count'         => $int,
				'steps'         => $arr,
				'why'           => $str,
				'suggestion_id' => $int,
				'run_id'        => $int,
				'read'          => $bool,
				'done'          => $bool,
				'done_gmt'      => $strnull,
				'created_gmt'   => $str,
				'updated_gmt'   => $str,
			)
		);
	}

	/**
	 * Service.
	 *
	 * @return NoticeService
	 */
	private static function svc(): NoticeService {
		return Bootstrap::container()->get( 'notifications' );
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
