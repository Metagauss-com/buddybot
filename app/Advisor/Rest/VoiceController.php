<?php
/**
 * Voice profile REST routes (SRS 08 5.2 `/voice`, `/voice/redetect`; JOB-300..304; WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET /voice, PUT /voice, POST /voice/redetect. Services resolve lazily inside the callbacks.
 */
final class VoiceController {

	public const LANG_RE  = '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$|^default$/';
	public const MAX_BODY = 1048576;
	public const LIMITS   = array(
		'voice_get'      => array( 60, 60 ),
		'voice_put'      => array( 30, 60 ),
		'voice_redetect' => array( 6, 3600 ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$lang = array(
			'type'              => 'string',
			'required'          => false,
			'default'           => 'default',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => array( self::class, 'valid_lang' ),
		);
		register_rest_route(
			ConsentController::NAMESPACE_V1,
			'/voice',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => array( self::class, 'permission_read' ),
					'args'                => array( 'lang' => $lang ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( self::class, 'put' ),
					'permission_callback' => array( self::class, 'permission_write' ),
					'args'                => array(
						'lang'          => $lang,
						'fields'        => array(
							'type'     => 'object',
							'required' => false,
							'default'  => array(),
						),
						'locked_fields' => array(
							'type'     => 'array',
							'required' => false,
							'default'  => array(),
							'items'    => array( 'type' => 'string' ),
						),
					),
				),
				'schema' => array( self::class, 'schema' ),
			)
		);
		register_rest_route(
			ConsentController::NAMESPACE_V1,
			'/voice/redetect',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'redetect' ),
					'permission_callback' => array( self::class, 'permission_write' ),
					'args'                => array( 'lang' => $lang ),
				),
				'schema' => array( self::class, 'run_schema' ),
			)
		);
	}

	/**
	 * Language validator.
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	public static function valid_lang( $v ): bool {
		return is_string( $v ) && 1 === preg_match( self::LANG_RE, $v );
	}

	/**
	 * Read permission: bbai_manage.
	 *
	 * @return bool
	 */
	public static function permission_read(): bool {
		return Capabilities::can( Capabilities::MANAGE );
	}

	/**
	 * Write permission: bbai_manage + cookie nonce (as ConsentController).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function permission_write( $request ) {
		if ( ! Capabilities::can( Capabilities::MANAGE ) ) {
			return false;
		}
		if ( (bool) apply_filters( 'bbai_allow_external_clients', false ) ) {
			return true;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( ConsentController::app_password_used() || '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'bbai_cookie_required', __( 'This action needs a logged-in browser session.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * GET /voice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get( $request ) {
		$limited = self::limit( 'voice_get' );
		if ( null !== $limited ) {
			return $limited;
		}
		$rec = Bootstrap::container()->get( 'pipeline.voice' )->get( (string) $request->get_param( 'lang' ) );
		return rest_ensure_response( null === $rec ? array( 'exists' => false ) : array( 'exists' => true ) + self::public_record( $rec ) );
	}

	/**
	 * PUT /voice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function put( $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'bbai_invalid_param', __( 'The request is too large.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 413 ) );
		}
		$limited = self::limit( 'voice_put' );
		if ( null !== $limited ) {
			return $limited;
		}
		$fields = $request->get_param( 'fields' );
		$locked = $request->get_param( 'locked_fields' );
		if ( ! is_array( $fields ) || array() === $fields ) {
			return new \WP_Error(
				'bbai_invalid_param',
				__( 'The voice profile fields are not valid.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				array(
					'status' => 400,
					'param'  => 'fields',
				)
			);
		}
		$rec = Bootstrap::container()->get( 'pipeline.voice' )->update_fields( (string) $request->get_param( 'lang' ), is_array( $fields ) ? $fields : array(), is_array( $locked ) ? $locked : array(), get_current_user_id() );
		if ( is_wp_error( $rec ) ) {
			return new \WP_Error(
				'bbai_invalid_param',
				__( 'The voice profile fields are not valid.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				array(
					'status' => 400,
					'param'  => 'fields',
				)
			);
		}
		return rest_ensure_response( array( 'exists' => true ) + self::public_record( $rec ) );
	}

	/**
	 * POST /voice/redetect: marks the profile for refresh, then a profile-only analysis run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function redetect( $request ) {
		$limited = self::limit( 'voice_redetect' );
		if ( null !== $limited ) {
			return $limited;
		}
		$c = Bootstrap::container();
		if ( null === $c->get( 'router' )->for_tier( Tiers::ANALYSIS ) ) {
			return new \WP_Error( 'bbai_no_provider', __( 'Connect an AI provider first.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 409 ) );
		}
		$lang = (string) $request->get_param( 'lang' );
		$run  = $c->get( 'runs.factory' )->create(
			'manual',
			'analysis',
			array(
				'stages'     => array( 'profile' ),
				'voice_lang' => $lang,
			)
		);
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$c->get( 'pipeline.voice' )->request_redetect( $lang );
		return rest_ensure_response(
			array(
				'id'     => (int) $run['id'],
				'status' => (string) $run['status'],
				'stage'  => (string) ( $run['stage'] ?? '' ),
			)
		);
	}

	/**
	 * Record without sample post content beyond the stored anchors.
	 *
	 * @param array $rec Record.
	 * @return array
	 */
	private static function public_record( array $rec ): array {
		return array(
			'language'      => (string) ( $rec['language'] ?? '' ),
			'source'        => (string) ( $rec['source'] ?? '' ),
			'version'       => (int) ( $rec['version'] ?? 0 ),
			'model'         => (array) ( $rec['model'] ?? array() ),
			'locked_fields' => (array) ( $rec['locked_fields'] ?? array() ),
			'anchors'       => (array) ( $rec['anchors'] ?? array() ),
		);
	}

	/**
	 * Shared limiter (ConsentController::limit), per user.
	 *
	 * @param string $bucket Bucket.
	 * @return mixed
	 */
	private static function limit( string $bucket ) {
		return ConsentController::limit( $bucket, get_current_user_id(), self::LIMITS[ $bucket ][0], self::LIMITS[ $bucket ][1] );
	}

	/**
	 * Response schema for /voice.
	 *
	 * @return array
	 */
	public static function schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'bbai_voice',
			'type'       => 'object',
			'properties' => array(
				'exists'        => array( 'type' => 'boolean' ),
				'language'      => array( 'type' => 'string' ),
				'source'        => array( 'type' => 'string' ),
				'version'       => array( 'type' => 'integer' ),
				'model'         => array( 'type' => 'object' ),
				'locked_fields' => array( 'type' => 'array' ),
				'anchors'       => array( 'type' => 'array' ),
			),
		);
	}

	/**
	 * Response schema for /voice/redetect.
	 *
	 * @return array
	 */
	public static function run_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'bbai_run',
			'type'       => 'object',
			'properties' => array(
				'id'     => array( 'type' => 'integer' ),
				'status' => array( 'type' => 'string' ),
				'stage'  => array( 'type' => 'string' ),
			),
		);
	}
}
