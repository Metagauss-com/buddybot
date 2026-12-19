<?php
/**
 * Settings routes of bbai/v1: GET|POST /settings, GET /settings/schema (SRS 08 5.2, JOB-416; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Partial merge writes through Settings_Schema; unknown keys and bad types answer 400 naming the
 * key. No secret is part of the settings (keys and credentials have their own encrypted options).
 */
final class SettingsController {

	/**
	 * Route config: key => [method, path, cookie, [max, window], callback, schema].
	 */
	public const ROUTES = array(
		'get'    => array( 'GET', '/settings', false, array( 120, 60 ), 'get_settings', 'Settings' ),
		'post'   => array( 'POST', '/settings', true, array( 30, 60 ), 'post_settings', 'Settings' ),
		'schema' => array( 'GET', '/settings/schema', false, array( 60, 60 ), 'schema', 'SettingsSchema' ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$props = array();
		foreach ( Settings_Schema::keys() as $k => $def ) {
			$props[ $k ] = array(
				'type'     => $def['type'],
				'readonly' => $def['readonly'],
			);
		}
		Schema::add( 'Settings', $props );
		$by_path = array();
		foreach ( self::ROUTES as $key => $r ) {
			$by_path[ $r[1] ][] = array(
				'methods'             => $r[0],
				'callback'            => array( self::class, 'dispatch' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => 'get' === $key ? array(
					'fields' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				) : array(),
				'bbai_route'          => $key,
			);
		}
		foreach ( $by_path as $path => $handlers ) {
			$schema             = self::ROUTES[ $handlers[0]['bbai_route'] ][5];
			$handlers['schema'] = static function () use ( $schema ) {
				return Schema::get( $schema );
			};
			register_rest_route( BaseController::NAMESPACE_V1, $path, $handlers );
		}
	}

	/**
	 * Capability bbai_manage; cookie + nonce for the write.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$guard = BaseController::guard( $request, Capabilities::MANAGE, self::ROUTES[ $key ][2] );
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
		$lim = BaseController::limit( 'settings_' . $key, get_current_user_id(), $r[3][0], $r[3][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[4] ), $request );
		return $out instanceof \WP_Error ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function get_settings( $request ) {
		$fields = $request['fields'];
		if ( is_string( $fields ) && '' !== $fields ) {
			$fields = array_map( 'trim', explode( ',', $fields ) );
		}
		return Settings_Schema::read( is_array( $fields ) && array() !== $fields ? array_map( 'strval', $fields ) : null );
	}

	/**
	 * POST /settings: partial merge; returns all settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function post_settings( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_body_params();
		}
		$clean = Settings_Schema::validate( is_array( $body ) ? $body : array() );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$keys = Settings_Schema::keys();
		foreach ( array_keys( $clean ) as $k ) {
			if ( ! empty( $keys[ $k ]['secret'] ) && ! current_user_can( Capabilities::SECRETS ) ) {
				return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
			}
		}
		$refused = Settings_Schema::preflight_secrets( $clean );
		if ( null !== $refused ) {
			return $refused;
		}
		$before  = Settings_Schema::read( array_values( array_intersect( array_keys( $clean ), Settings_Schema::WIDENING ) ) );
		$changed = Settings_Schema::write( $clean );
		foreach ( array_intersect( $changed, Settings_Schema::WIDENING ) as $k ) {
			$detail = self::widening( $k, is_array( $before ) ? ( $before[ $k ] ?? null ) : null, $clean[ $k ] );
			if ( null !== $detail ) {
				self::log_widening( $k, $detail );
			}
		}
		return Settings_Schema::read();
	}

	/**
	 * GET /settings/schema.
	 *
	 * @return array
	 */
	public static function schema() {
		return array( 'keys' => Settings_Schema::public_list() );
	}

	/**
	 * Whether a changed value widens access or logging (H-04); the returned context holds no secret and
	 * no address, only a level name or a count.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $old   Stored value before the save.
	 * @param mixed  $value Value just saved.
	 * @return array|null Context to log, or null when the change does not widen anything.
	 */
	private static function widening( string $key, $old, $value ): ?array {
		switch ( $key ) {
			case 'allow_external_clients':
				return true === $value ? array( 'change' => 'on' ) : null;
			case 'delete_data_on_uninstall':
				return true === $value ? array( 'change' => 'on' ) : null;
			case 'log_level':
				$rank = array_flip( Settings_Schema::LOG_LEVEL ); // Error, warning, info: later is more verbose.
				return isset( $rank[ $value ] ) && $rank[ $value ] > ( $rank[ $old ] ?? -1 ) ? array(
					'change' => 'raised',
					'level'  => (string) $value,
				) : null;
			case Options::SET_EMAIL_RECIPIENTS:
				$added = array_diff( array_map( 'intval', (array) $value ), array_map( 'intval', (array) $old ) );
				return array() !== $added ? array(
					'change' => 'added',
					'count'  => count( $added ),
				) : null;
			case 'notify.webhook_url':
				return is_string( $value ) && '' !== $value ? array( 'change' => is_string( $old ) && '' !== $old ? 'changed' : 'set' ) : null;
		}
		return null;
	}

	/**
	 * One info row with the acting user id (JOB-416), written whatever the log level: the row is an
	 * audit line, like the debug window lines. Never carries a value, address or secret.
	 *
	 * @param string $key    Setting key.
	 * @param array  $detail Context from widening().
	 * @return void
	 */
	private static function log_widening( string $key, array $detail ): void {
		$c = Bootstrap::container();
		if ( null === $c || ! $c->has( 'logger' ) ) {
			return;
		}
		$logger = $c->get( 'logger' );
		if ( ! $logger instanceof \BuddyBot\Advisor\Logging\Logger ) {
			return;
		}
		$logger->audit(
			'delete_data_on_uninstall' === $key ? 'Delete all BuddyBot data on uninstall was switched on.' : 'A setting that widens access or logging was changed.',
			array(
				'channel' => 'security',
				'setting' => $key,
				'user_id' => get_current_user_id(),
			) + $detail
		);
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
