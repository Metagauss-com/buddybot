<?php
/**
 * POST /dpwap-ai/v1/consent (SRS 08 section 5, JOB-400..416; SRS 12 NFR-001..005, NFR-020..023).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal consent route with its own cookie/nonce check and rate limit until WP-17's
 * BaseController absorbs them (A-04-10). Never makes an outbound call (TST-052).
 */
final class ConsentController {

	public const NAMESPACE_V1 = 'dpwap-ai/v1';
	public const RATE_LIMIT   = 12;
	public const RATE_WINDOW  = 3600;
	public const ARGS         = array( 'version', 'granted', 'payload_level', 'providers', 'scopes' );

	/**
	 * Registers the route (rest_api_init, every context).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/consent',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
	}

	/**
	 * Capability, then cookie + nonce (Application Passwords refused unless allowed, JOB-410).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function permission( $request ) {
		if ( ! Capabilities::can( Capabilities::SECRETS ) ) {
			return false;
		}
		$external = (bool) apply_filters( 'dpwap_ai_allow_external_clients', false );
		if ( $external ) {
			return true;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( self::app_password_used() || '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'dpwap_ai_cookie_required', __( 'This action needs a logged-in browser session.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Saves or revokes consent.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( $request ) {
		$limited = self::rate_limit( get_current_user_id() );
		if ( null !== $limited ) {
			return $limited;
		}
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		$params = is_array( $params ) ? $params : array();
		$valid  = self::validate( $params );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$user_id = get_current_user_id();
		if ( ! $valid['granted'] ) {
			ConsentGate::revoke( $user_id );
			return rest_ensure_response( array( 'granted' => false ) );
		}
		if ( ! Migrator::ensure() ) {
			return new \WP_Error( 'dpwap_ai_safe_mode', __( 'The AI Content Automator could not prepare its database tables. Check Tools > Site Health or run wp dpwap-ai status.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 409 ) );
		}
		$previous = ConsentGate::record();
		$record   = ConsentGate::save( $user_id, $valid['providers'], $valid['scopes'], $valid['payload_level'] );
		return rest_ensure_response(
			array(
				'version'       => $record['version'],
				'granted_gmt'   => $record['granted_gmt'],
				'providers'     => $record['providers'],
				'scopes'        => $record['scopes'],
				'payload_level' => $record['payload_level'],
				'reprompt'      => null !== $previous && ConsentGate::needs_reprompt( $previous, $record ),
			)
		);
	}

	/**
	 * Default scopes for a payload level.
	 *
	 * @param string $level Payload level.
	 * @return string[]
	 */
	public static function default_scopes( string $level ): array {
		$scopes = array( 'titles', 'urls' );
		if ( 'excerpts' === $level || 'full_content' === $level ) {
			$scopes[] = 'excerpts';
		}
		if ( 'full_content' === $level ) {
			$scopes[] = 'bodies';
		}
		return $scopes;
	}

	/**
	 * Whether the request was authenticated with an Application Password.
	 *
	 * Verified on WP 7.2 (wp-includes/rest-api.php, default-filters.php): on success core fires
	 * application_password_did_authenticate and rest_application_password_collect_status() stores the
	 * WP_User in $GLOBALS['wp_rest_application_password_status'] (a WP_Error on failure). Either signal counts.
	 *
	 * @return bool
	 */
	public static function app_password_used(): bool {
		if ( isset( $GLOBALS['wp_rest_application_password_status'] ) && $GLOBALS['wp_rest_application_password_status'] instanceof \WP_User ) {
			return true;
		}
		return function_exists( 'did_action' ) && did_action( 'application_password_did_authenticate' ) > 0;
	}

	/**
	 * Validates the body (unknown keys rejected, NFR-004).
	 *
	 * @param array $params Params.
	 * @return array|\WP_Error
	 */
	private static function validate( array $params ) {
		foreach ( array_keys( $params ) as $key ) {
			if ( ! in_array( $key, self::ARGS, true ) ) {
				return self::invalid( (string) $key );
			}
		}
		if ( ! isset( $params['version'] ) || ! is_int( $params['version'] ) || ConsentGate::VERSION !== $params['version'] ) {
			return self::invalid( 'version' );
		}
		if ( ! isset( $params['granted'] ) || ! is_bool( $params['granted'] ) ) {
			return self::invalid( 'granted' );
		}
		$out = array(
			'granted'       => $params['granted'],
			'payload_level' => '',
			'providers'     => array(),
			'scopes'        => array(),
		);
		if ( ! $params['granted'] ) {
			return $out;
		}
		if ( ! isset( $params['payload_level'] ) || ! in_array( $params['payload_level'], Options::PAYLOAD_LEVELS, true ) ) {
			return self::invalid( 'payload_level' );
		}
		$out['payload_level'] = $params['payload_level'];
		foreach ( array(
			'providers' => ConsentGate::PROVIDERS,
			'scopes'    => ConsentGate::SCOPES,
		) as $key => $enum ) {
			if ( ! isset( $params[ $key ] ) ) {
				continue;
			}
			if ( ! is_array( $params[ $key ] ) ) {
				return self::invalid( $key );
			}
			foreach ( $params[ $key ] as $item ) {
				if ( ! is_string( $item ) || ! in_array( $item, $enum, true ) ) {
					return self::invalid( $key );
				}
			}
			$out[ $key ] = array_values( array_unique( $params[ $key ] ) );
		}
		if ( ! isset( $params['scopes'] ) ) {
			$out['scopes'] = self::default_scopes( $out['payload_level'] );
		}
		return $out;
	}

	/**
	 * Invalid-param error.
	 *
	 * @param string $param Param name.
	 * @return \WP_Error
	 */
	private static function invalid( string $param ): \WP_Error {
		return new \WP_Error(
			'dpwap_ai_invalid_param',
			/* translators: %s: request field name. */
			sprintf( __( 'Invalid or unexpected field: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), sanitize_key( $param ) ),
			array(
				'status' => 400,
				'param'  => sanitize_key( $param ),
			)
		);
	}

	/**
	 * Fixed-window limit (JOB-303 naming): 12 per hour per user.
	 *
	 * @param int $user_id User id.
	 * @return \WP_REST_Response|null Error response, or null when allowed.
	 */
	private static function rate_limit( int $user_id ) {
		return self::limit( 'consent', $user_id, self::RATE_LIMIT, self::RATE_WINDOW );
	}

	/**
	 * Shared fixed-window limiter for the module's REST routes (transient dpwap_ai_rl_<bucket>_<user>).
	 * Counted only after the permission callback passed, so refused requests never use another user's budget.
	 *
	 * @param string $bucket  Bucket name (a-z, _).
	 * @param int    $user_id User id.
	 * @param int    $max     Requests per window.
	 * @param int    $window  Window seconds.
	 * @return \WP_REST_Response|null Error response, or null when allowed.
	 */
	public static function limit( string $bucket, int $user_id, int $max, int $window ) {
		$key   = 'dpwap_ai_rl_' . $bucket . '_' . $user_id;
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
					'code'    => 'dpwap_ai_rate_limited',
					'message' => __( 'Too many requests. Please wait and try again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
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
}
