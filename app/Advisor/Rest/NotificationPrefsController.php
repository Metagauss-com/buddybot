<?php
/**
 * Email preference and test-email routes of bbai/v1 (SRS 10 NTF-101, NTF-102; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Notifications\Email\Recipients;
use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET|PUT `/notifications/prefs` (bbai_review; own user only, a `user_id` naming anyone else is
 * refused) and POST `/notifications/test-email` (bbai_manage, cookie + nonce, 1 per minute per user).
 */
final class NotificationPrefsController {

	/**
	 * Route config: key => [method, path, cookie, [max, window], callback, cap].
	 */
	public const ROUTES = array(
		'prefs_get'  => array( 'GET', '/notifications/prefs', false, array( 120, 60 ), 'get_prefs', Capabilities::REVIEW ),
		'prefs_put'  => array( 'PUT', '/notifications/prefs', true, array( 30, 60 ), 'put_prefs', Capabilities::REVIEW ),
		'test_email' => array( 'POST', '/notifications/test-email', true, array( 1, 60 ), 'test_email', Capabilities::MANAGE ),
	);

	/**
	 * Registers the routes and the EmailPrefs schema (rest_api_init).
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
				'args'                => 'test_email' === $key ? array() : array(
					'user_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$handlers['schema'] = static function () {
				return Schema::get( 'EmailPrefs' );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Permission: route cap, cookie + nonce on writes, own user only, body cap.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$guard = BaseController::guard( $request, self::ROUTES[ $key ][5], self::ROUTES[ $key ][2] );
		if ( true !== $guard ) {
			return $guard;
		}
		$uid = $request->get_param( 'user_id' );
		if ( null !== $uid && get_current_user_id() !== (int) $uid ) {
			return BaseController::error( 'forbidden' );
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DEFAULT );
		return null === $cap ? true : $cap;
	}

	/**
	 * Limiter, body check, then the callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		$lim = BaseController::limit( 'email_' . $key, get_current_user_id(), $r[3][0], $r[3][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$body = array();
		if ( 'GET' !== $r[0] ) {
			$body = BaseController::body( $request, 'prefs_put' === $key ? array( 'digest', 'critical', 'hour', 'user_id' ) : array() );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
		}
		$out = call_user_func( array( self::class, $r[4] ), $body );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET -> EmailPrefs of the current user.
	 *
	 * @return array
	 */
	public static function get_prefs() {
		return self::shape( get_current_user_id() );
	}

	/**
	 * PUT `{digest?: off|daily|weekly, critical?: bool, hour?: 0..23|null}` -> EmailPrefs.
	 *
	 * @param array $body Body.
	 * @return array|\WP_Error
	 */
	public static function put_prefs( array $body ) {
		unset( $body['user_id'] );
		if ( isset( $body['digest'] ) && ! in_array( $body['digest'], Recipients::FREQUENCIES, true ) ) {
			return BaseController::invalid( 'digest' );
		}
		if ( isset( $body['critical'] ) && ! is_bool( $body['critical'] ) ) {
			return BaseController::invalid( 'critical' );
		}
		if ( array_key_exists( 'hour', $body ) && null !== $body['hour'] && ( ! is_int( $body['hour'] ) || $body['hour'] < 0 || $body['hour'] > 23 ) ) {
			return BaseController::invalid( 'hour' );
		}
		self::recipients()->save_prefs( get_current_user_id(), $body );
		return self::shape( get_current_user_id() );
	}

	/**
	 * POST -> `{ sent: bool }`; mail goes to the current user only.
	 *
	 * @return array
	 */
	public static function test_email() {
		$user                   = wp_get_current_user();
		$c                      = Bootstrap::container();
		list( $subject, $body ) = Mailer::render( 'test', Mailer::base_tokens( $user ) + array( 'time' => wp_date( 'Y-m-d H:i', Clock::now() ) ) );
		return array(
			'sent'    => $c->get( 'email.mailer' )->send( $user, 'test', $subject, $body, true ),
			'enabled' => Mailer::enabled(),
		);
	}

	/**
	 * EmailPrefs payload.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	private static function shape( int $user_id ): array {
		$r = self::recipients();
		$p = $r->effective( $user_id );
		return array(
			'digest'           => $p['digest'],
			'effective_digest' => $p['effective_digest'],
			'clamped'          => $p['clamped'],
			'critical'         => $p['critical'],
			'hour'             => $p['hour'],
			'recipient'        => in_array( $user_id, $r->ids(), true ),
			'muted'            => Mailer::muted(),
			'enabled'          => Mailer::enabled(),
		);
	}

	/**
	 * EmailPrefs schema.
	 *
	 * @return void
	 */
	private static function schema(): void {
		$bool = array( 'type' => 'boolean' );
		$freq = array(
			'type' => 'string',
			'enum' => Recipients::FREQUENCIES,
		);
		Schema::add(
			'EmailPrefs',
			array(
				'digest'           => $freq,
				'effective_digest' => $freq,
				'clamped'          => $bool,
				'critical'         => $bool,
				'hour'             => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 23,
				),
				'recipient'        => $bool,
				'muted'            => $bool,
				'enabled'          => $bool,
			)
		);
	}

	/**
	 * Recipients service.
	 *
	 * @return Recipients
	 */
	private static function recipients(): Recipients {
		return Bootstrap::container()->get( 'email.recipients' );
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
