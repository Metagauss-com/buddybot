<?php
/**
 * AI connection routes (SRS 08 route table; 05 AIP-050, AIP-074, AIP-077..079; D-035).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Providers\Connection_Check;
use BuddyBot\Advisor\Providers\Connection_Tester;
use BuddyBot\Advisor\Providers\Gemini_Provider;
use BuddyBot\Advisor\Providers\OpenAI_Compatible_Provider;
use BuddyBot\Advisor\Providers\Provider_Ids;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST|DELETE /connections/ai/{provider} and POST /connections/ai/{provider}/test.
 * Keys only in the JSON/form body, never in the query string, never echoed (last4 and source only).
 * WP-17's ConnectionsController absorbs these routes later.
 */
final class AiConnectionsController {

	public const RATE_SAVE      = 12;
	public const RATE_TEST      = 10;
	public const RATE_WINDOW    = 600;
	public const MODEL_PATTERN  = '/^[A-Za-z0-9._:\/-]{1,128}$/';
	public const BODY_FIELDS    = array( 'api_key', 'models', 'make_active' );
	public const COMPAT_FIELDS  = array( 'base_url', 'local_server', 'schema_mode', 'label', 'terms_url', 'extra_headers', 'max_tokens_param', 'prices' );
	public const WP_FIELDS      = array( 'enabled', 'make_active' );
	public const TEST_FIELDS    = array( 'generate' );
	public const PROVIDERS      = array( Provider_Ids::ANTHROPIC, Provider_Ids::OPENAI, Provider_Ids::GEMINI, Provider_Ids::COMPAT, Provider_Ids::WP_CLIENT );
	public const PROVIDER_REGEX = '(?P<provider>anthropic|openai|gemini|compat|wp_client)';

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$base = '/connections/ai/' . self::PROVIDER_REGEX;
		register_rest_route(
			ConsentController::NAMESPACE_V1,
			$base,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save' ),
					'permission_callback' => array( ConsentController::class, 'permission' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete' ),
					'permission_callback' => array( ConsentController::class, 'permission' ),
				),
			)
		);
		register_rest_route(
			ConsentController::NAMESPACE_V1,
			$base . '/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'test' ),
				'permission_callback' => array( ConsentController::class, 'permission' ),
			)
		);
	}

	/**
	 * Saves key, tier models and active flag.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( $request ) {
		$limited = ConsentController::limit( 'ai_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$provider = (string) $request['provider'];
		$guard    = self::guard( $request, $provider );
		if ( null !== $guard ) {
			return $guard;
		}
		$params  = self::body( $request );
		$allowed = Provider_Ids::WP_CLIENT === $provider ? self::WP_FIELDS : ( Provider_Ids::COMPAT === $provider ? array_merge( self::BODY_FIELDS, self::COMPAT_FIELDS ) : self::BODY_FIELDS );
		foreach ( array_keys( $params ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				return self::invalid( (string) $key );
			}
		}
		$extra = self::provider_settings( $provider, $params );
		if ( $extra instanceof \WP_Error ) {
			return $extra;
		}
		$models = array();
		if ( array_key_exists( 'models', $params ) ) {
			if ( ! is_array( $params['models'] ) ) {
				return self::invalid( 'models' );
			}
			foreach ( $params['models'] as $tier => $id ) {
				if ( ! in_array( $tier, Tiers::ALL, true ) || ! is_string( $id ) || 1 !== preg_match( self::MODEL_PATTERN, $id ) ) {
					return self::invalid( 'models' );
				}
				$models[ $tier ] = $id;
			}
		}
		if ( array_key_exists( 'make_active', $params ) && ! is_bool( $params['make_active'] ) ) {
			return self::invalid( 'make_active' );
		}
		$secrets = self::secrets();
		$id      = 'provider:' . $provider;
		$warning = '';
		if ( array_key_exists( 'api_key', $params ) ) {
			if ( ! is_string( $params['api_key'] ) || strlen( trim( $params['api_key'] ) ) > Secret_Store::MAX_LENGTH || '' === trim( $params['api_key'] ) ) {
				return self::invalid( 'api_key' );
			}
			$key = trim( $params['api_key'] );
			$set = $secrets->set( $id, $key );
			if ( ! $set->ok ) {
				return new \WP_Error(
					'dpwap_ai_invalid_param',
					$set->message,
					array(
						'status' => 400,
						'param'  => 'api_key',
						'source' => $secrets->status( $id ),
						'reason' => $set->status,
					)
				);
			}
			$warning = $secrets->format_warning( $id, $key );
			unset( $key, $params['api_key'] );
			delete_transient( Options::CONN_TEST_PREFIX . $provider );
			do_action( 'dpwap_ai_security_event', 'ai_key_saved', array( 'provider' => $provider ) );
		}
		if ( null !== $extra ) {
			$settings              = get_option( Options::PROVIDER_SETTINGS, array() );
			$settings              = is_array( $settings ) ? $settings : array();
			$settings[ $provider ] = array_merge( is_array( $settings[ $provider ] ?? null ) ? $settings[ $provider ] : array(), $extra );
			update_option( Options::PROVIDER_SETTINGS, $settings, false );
			delete_transient( Options::CONN_TEST_PREFIX . $provider );
		}
		if ( array() !== $models ) {
			$all              = get_option( Options::TIER_MODELS, array() );
			$all              = is_array( $all ) ? $all : array();
			$all[ $provider ] = array_merge( is_array( $all[ $provider ] ?? null ) ? $all[ $provider ] : array(), $models );
			update_option( Options::TIER_MODELS, $all, false );
		}
		if ( true === ( $params['make_active'] ?? null ) ) {
			$p = self::registry()->get( $provider );
			if ( null !== $p && $p->is_configured() ) {
				$settings           = get_option( Options::PROVIDER_SETTINGS, array() );
				$settings           = is_array( $settings ) ? $settings : array();
				$settings['active'] = $provider;
				update_option( Options::PROVIDER_SETTINGS, $settings, false );
			}
		}
		$out = self::connection( $provider );
		if ( '' === $warning && Provider_Ids::GEMINI === $provider && array_key_exists( 'api_key', self::body( $request ) ) ) {
			// Static free-tier note (05 2.3, R2 6.3): no detection.
			$warning = Gemini_Provider::free_tier_warning();
		}
		if ( '' !== $warning ) {
			$out['warning'] = $warning;
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Deletes the stored key, tier models, cached test and active flag (AIP-077: nothing revoked at the provider).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete( $request ) {
		$limited = ConsentController::limit( 'ai_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$provider = (string) $request['provider'];
		$guard    = self::guard( $request, $provider );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( Provider_Ids::WP_CLIENT !== $provider ) {
			self::secrets()->delete( 'provider:' . $provider );
		}
		$all = get_option( Options::TIER_MODELS, array() );
		if ( is_array( $all ) && isset( $all[ $provider ] ) ) {
			unset( $all[ $provider ] );
			update_option( Options::TIER_MODELS, $all, false );
		}
		delete_transient( Options::CONN_TEST_PREFIX . $provider );
		$settings = get_option( Options::PROVIDER_SETTINGS, array() );
		if ( is_array( $settings ) && ( ( $settings['active'] ?? null ) === $provider || Provider_Ids::WP_CLIENT === $provider ) ) {
			if ( ( $settings['active'] ?? null ) === $provider ) {
				unset( $settings['active'] );
			}
			if ( Provider_Ids::WP_CLIENT === $provider ) {
				$settings['wp_client'] = array( 'enabled' => false );
			}
			update_option( Options::PROVIDER_SETTINGS, $settings, false );
		}
		if ( Provider_Ids::WP_CLIENT !== $provider ) {
			do_action( 'dpwap_ai_security_event', 'ai_key_deleted', array( 'provider' => $provider ) );
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Runs the connection test; HTTP 200 even when a check fails (ok=false).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function test( $request ) {
		$limited = ConsentController::limit( 'ai_conn_test', get_current_user_id(), self::RATE_TEST, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$provider = (string) $request['provider'];
		$guard    = self::guard( $request, $provider );
		if ( null !== $guard ) {
			return $guard;
		}
		$params = self::body( $request );
		foreach ( array_keys( $params ) as $key ) {
			if ( ! in_array( $key, self::TEST_FIELDS, true ) ) {
				return self::invalid( (string) $key );
			}
		}
		if ( array_key_exists( 'generate', $params ) && ! is_bool( $params['generate'] ) ) {
			return self::invalid( 'generate' );
		}
		$tester   = self::tester();
		$generate = isset( $params['generate'] ) && true === $params['generate'];
		$checks   = $tester->run( $provider, $generate );
		$sum      = Connection_Tester::summary( $checks );
		$auth     = null;
		foreach ( $checks as $c ) {
			if ( 'auth' === $c->id && 'fail' === $c->status ) {
				$auth = $c;
			}
		}
		$code = '';
		if ( ! $sum['ok'] ) {
			$code = null !== $auth && Connection_Tester::AUTH_FAIL_CODE === $auth->code ? 'dpwap_ai_provider_auth' : 'dpwap_ai_provider_error';
		}
		return rest_ensure_response(
			array(
				'ok'         => $sum['ok'],
				'code'       => $code,
				'latency_ms' => $sum['latency_ms'],
				'model'      => $sum['model'],
				'message'    => $sum['code'],
				'checks'     => array_map(
					static function ( Connection_Check $c ) {
						return $c->to_array();
					},
					$checks
				),
				'test_cost'  => $tester->test_cost( $provider ),
			)
		);
	}

	/**
	 * Connection payload (never the key).
	 *
	 * @param string $provider Provider.
	 * @return array
	 */
	public static function connection( string $provider ): array {
		$secrets  = self::secrets();
		$id       = 'provider:' . $provider;
		$source   = $secrets->status( $id );
		$settings = get_option( Options::PROVIDER_SETTINGS, array() );
		$models   = get_option( Options::TIER_MODELS, array() );
		$last4    = in_array( $source, array( 'constant', 'stored' ), true ) ? $secrets->masked( $id ) : '';
		$out      = array(
			'provider'   => $provider,
			'configured' => in_array( $source, array( 'constant', 'stored' ), true ),
			'source'     => in_array( $source, array( 'constant', 'stored', 'unreadable' ), true ) ? $source : 'missing',
			'last4'      => $last4,
			'active'     => is_array( $settings ) && ( $settings['active'] ?? null ) === $provider,
			'models'     => is_array( $models ) && is_array( $models[ $provider ] ?? null ) ? $models[ $provider ] : array(),
		);
		if ( in_array( $provider, array( Provider_Ids::COMPAT, Provider_Ids::WP_CLIENT ), true ) ) {
			$p                 = self::registry()->get( $provider );
			$out['configured'] = null !== $p && $p->is_configured();
		}
		if ( Provider_Ids::COMPAT === $provider ) {
			$c               = OpenAI_Compatible_Provider::settings();
			$headers         = OpenAI_Compatible_Provider::clean_headers( $c['extra_headers'] );
			$out['settings'] = array(
				'base_url'         => $c['base_url'],
				'local_server'     => $c['local_server'],
				'schema_mode'      => $c['schema_mode'],
				'label'            => $c['label'],
				'terms_url'        => $c['terms_url'],
				'extra_headers'    => is_array( $headers ) ? array_keys( $headers ) : array(),
				'max_tokens_param' => $c['max_tokens_param'],
			);
		}
		if ( Provider_Ids::WP_CLIENT === $provider ) {
			unset( $out['last4'] );
			$out['source']  = 'WordPress';
			$out['enabled'] = is_array( $settings ) && true === ( $settings['wp_client']['enabled'] ?? null );
		}
		return $out;
	}

	/**
	 * Refuses a key in the query string and unregistered providers.
	 *
	 * @param \WP_REST_Request $request  Request.
	 * @param string           $provider Provider.
	 * @return \WP_Error|null
	 */
	private static function guard( $request, string $provider ): ?\WP_Error {
		$query = $request->get_query_params();
		if ( is_array( $query ) && array_key_exists( 'api_key', $query ) ) {
			return self::invalid( 'api_key' );
		}
		if ( ! in_array( $provider, self::PROVIDERS, true ) || null === self::registry()->get( $provider ) ) {
			return new \WP_Error( 'dpwap_ai_no_provider', __( 'This AI service is not available.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 404 ) );
		}
		return null;
	}

	/**
	 * Validated provider_settings fields for compat / wp_client; null when none were sent.
	 *
	 * @param string $provider Provider.
	 * @param array  $params   Body.
	 * @return array|\WP_Error|null
	 */
	private static function provider_settings( string $provider, array $params ) {
		if ( Provider_Ids::WP_CLIENT === $provider ) {
			if ( ! array_key_exists( 'enabled', $params ) ) {
				return null;
			}
			return is_bool( $params['enabled'] ) ? array( 'enabled' => $params['enabled'] ) : self::invalid( 'enabled' );
		}
		if ( Provider_Ids::COMPAT !== $provider ) {
			return null;
		}
		$out = array();
		foreach ( self::COMPAT_FIELDS as $f ) {
			if ( ! array_key_exists( $f, $params ) ) {
				continue;
			}
			$v = $params[ $f ];
			switch ( $f ) {
				case 'local_server':
					if ( ! is_bool( $v ) ) {
						return self::invalid( $f );
					}
					break;
				case 'schema_mode':
					if ( ! in_array( $v, OpenAI_Compatible_Provider::MODES, true ) ) {
						return self::invalid( $f );
					}
					break;
				case 'max_tokens_param':
					if ( ! in_array( $v, OpenAI_Compatible_Provider::TOKEN_PARAMS, true ) ) {
						return self::invalid( $f );
					}
					break;
				case 'label':
					if ( ! is_string( $v ) || strlen( $v ) > 60 ) {
						return self::invalid( $f );
					}
					$v = sanitize_text_field( $v );
					break;
				case 'terms_url':
					if ( ! is_string( $v ) || ( '' !== $v && ( 0 !== strpos( $v, 'https://' ) || false === wp_http_validate_url( $v ) || strlen( $v ) > 300 ) ) ) {
						return self::invalid( $f );
					}
					break;
				case 'extra_headers':
					$v = OpenAI_Compatible_Provider::clean_headers( $v );
					if ( ! is_array( $v ) ) {
						return self::invalid( $f );
					}
					break;
				case 'prices':
					if ( ! is_array( $v ) || ! isset( $v['in'], $v['out'] ) || ! is_int( $v['in'] ) || ! is_int( $v['out'] ) || $v['in'] < 0 || $v['out'] < 0 || count( $v ) !== 2 ) {
						return self::invalid( $f );
					}
					break;
				default:
					if ( ! is_string( $v ) ) {
						return self::invalid( $f );
					}
					$v = trim( $v );
			}
			$out[ $f ] = $v;
		}
		if ( array() === $out ) {
			return null;
		}
		if ( array_key_exists( 'base_url', $out ) || array_key_exists( 'local_server', $out ) ) {
			$cur = OpenAI_Compatible_Provider::settings();
			$ok  = OpenAI_Compatible_Provider::validate_base_url( $out['base_url'] ?? $cur['base_url'], $out['local_server'] ?? $cur['local_server'] );
			if ( $ok instanceof \WP_Error ) {
				return self::invalid( 'base_url' );
			}
		}
		return $out;
	}

	/**
	 * Body parameters (JSON, else form body); never query args.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private static function body( $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) ) {
			return $json;
		}
		$form = $request->get_body_params();
		return is_array( $form ) ? $form : array();
	}

	/**
	 * Invalid-param error.
	 *
	 * @param string $param Param.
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
	 * Secret store from the container.
	 *
	 * @return Secret_Store
	 */
	private static function secrets(): Secret_Store {
		$c = Bootstrap::container();
		return null === $c ? new Secret_Store() : $c->get( 'secrets' );
	}

	/**
	 * Registry from the container.
	 *
	 * @return Provider_Registry
	 */
	private static function registry(): Provider_Registry {
		return Bootstrap::container()->get( 'providers' );
	}

	/**
	 * Tester from the container.
	 *
	 * @return Connection_Tester
	 */
	private static function tester(): Connection_Tester {
		return Bootstrap::container()->get( 'conn.tester' );
	}
}
