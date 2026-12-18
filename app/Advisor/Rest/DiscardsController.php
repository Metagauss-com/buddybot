<?php
/**
 * Discard and quarantine routes of bbai/v1: GET /discards, DELETE /discards/{id},
 * POST /posts/{id}/clear-quarantine (SRS 08 5.2, 07 SUG-104/105, 06 PIP-013; WP-17c).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Services: DiscardService::list_active() / restore(), Suggestions\QuarantineService::clear().
 */
final class DiscardsController {

	public const SCOPES = array( 'idea', 'permanent' );

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback].
	 */
	public const ROUTES = array(
		'list'       => array( 'GET', '/discards', Capabilities::MANAGE, false, array( 120, 60 ), 'list_discards' ),
		'restore'    => array( 'DELETE', '/discards/(?P<id>\d+)', Capabilities::MANAGE, true, array( 30, 60 ), 'restore' ),
		'quarantine' => array( 'POST', '/posts/(?P<id>\d+)/clear-quarantine', Capabilities::REVIEW, true, array( 30, 60 ), 'clear_quarantine' ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		foreach ( self::ROUTES as $key => $r ) {
			$args = array();
			if ( 'list' === $key ) {
				$args            = BaseController::list_args( array( 'id' ) );
				$args['scope']   = array(
					'type' => 'string',
					'enum' => self::SCOPES,
				);
				$args['post_id'] = array(
					'type'    => 'integer',
					'minimum' => 1,
				);
				$args['type']    = array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				);
			}
			register_rest_route(
				BaseController::NAMESPACE_V1,
				$r[1],
				array(
					array(
						'methods'             => $r[0],
						'callback'            => array( self::class, 'dispatch' ),
						'permission_callback' => array( self::class, 'permission' ),
						'args'                => $args,
						'bbai_route'          => $key,
					),
				)
			);
		}
	}

	/**
	 * Capability per route; the quarantine route also needs edit_post on the path post.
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
		if ( null !== $cap ) {
			return $cap;
		}
		if ( 'quarantine' === $key ) {
			$pid = (int) $request['id'];
			if ( ! get_post( $pid ) instanceof \WP_Post ) {
				return BaseController::error( 'not_found', array( 'id' => $pid ) );
			}
			if ( ! Capabilities::can( Capabilities::REVIEW, $pid ) ) {
				return BaseController::error( 'forbidden_post', array( 'id' => $pid ) );
			}
		}
		return true;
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
		$lim = BaseController::limit( 'discards_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /discards: active idea/permanent discards. X-WP-Total is a lower bound (A-17c-4: the
	 * service has no count; one extra row is read to know whether another page exists).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_discards( $request ) {
		$p       = BaseController::page( $request, array( 'id' ) );
		$filters = array();
		if ( in_array( (string) $request['scope'], self::SCOPES, true ) ) {
			$filters['scope'] = (string) $request['scope'];
		}
		if ( (int) $request['post_id'] > 0 ) {
			$filters['post_id'] = (int) $request['post_id'];
		}
		if ( '' !== (string) $request['type'] ) {
			$filters['type'] = (string) $request['type'];
		}
		$rows  = Bootstrap::container()->get( 'discards' )->list_active( $filters, $p['per_page'] + 1, $p['offset'] );
		$more  = count( $rows ) > $p['per_page'];
		$rows  = array_slice( $rows, 0, $p['per_page'] );
		$items = array();
		foreach ( $rows as $d ) {
			$items[] = array(
				'id'            => (int) $d['id'],
				'scope'         => (string) $d['scope'],
				'post_id'       => (int) $d['post_id'],
				'type'          => (string) $d['type'],
				'title'         => (string) $d['title'],
				'reason_code'   => (string) $d['reason_code'],
				'reason_note'   => (string) $d['reason_note'],
				'suggestion_id' => (int) $d['suggestion_id'],
				'created_by'    => (int) $d['created_by'],
				'created_gmt'   => (string) $d['created_gmt'],
				'expires_gmt'   => null === $d['expires_gmt'] ? null : (string) $d['expires_gmt'],
				'edit_link'     => (int) $d['post_id'] > 0 ? PostRef::for( (int) $d['post_id'] )['edit_link'] : null,
			);
		}
		return BaseController::paged( $items, $p['offset'] + count( $items ) + ( $more ? 1 : 0 ), $p['per_page'] );
	}

	/**
	 * DELETE /discards/{id}: `{ confirm:true }` -> `{ restored:true, suggestion_id }`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function restore( $request ) {
		$body = BaseController::body( $request, array( 'confirm' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$confirm = BaseController::confirm( $body );
		if ( null !== $confirm ) {
			return $confirm;
		}
		$res = Bootstrap::container()->get( 'discards' )->restore( (int) $request['id'], get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			return BaseController::from_service( $res );
		}
		return array(
			'restored'      => true,
			'suggestion_id' => is_array( $res['suggestion'] ) ? (int) $res['suggestion']['id'] : null,
		);
	}

	/**
	 * POST /posts/{id}/clear-quarantine: `{ confirm:true }` -> `{ cleared }`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function clear_quarantine( $request ) {
		$body = BaseController::body( $request, array( 'confirm' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$confirm = BaseController::confirm( $body );
		if ( null !== $confirm ) {
			return $confirm;
		}
		return array( 'cleared' => Bootstrap::container()->get( 'quarantine' )->clear( (int) $request['id'], get_current_user_id() ) );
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
