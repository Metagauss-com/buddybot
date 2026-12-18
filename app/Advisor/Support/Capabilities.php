<?php
/**
 * Module meta capabilities through map_meta_cap (D-035, SRS 08 JOB-400..403, SRS 12 NFR-001).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Three meta caps; no role is ever written. dpwap_ai_secrets is not filterable.
 */
final class Capabilities {

	public const MANAGE   = 'dpwap_ai_manage';
	public const REVIEW   = 'dpwap_ai_review';
	public const SECRETS  = 'dpwap_ai_secrets';
	public const FALLBACK = 'manage_options';

	/**
	 * Hooks map_meta_cap (every context; REST runs in 'front').
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map' ), 10, 4 );
	}

	/**
	 * Callback for map_meta_cap.
	 *
	 * @param array  $caps    Primitive caps.
	 * @param string $cap     Requested cap.
	 * @param int    $user_id User id.
	 * @param array  $args    Extra args.
	 * @return array
	 */
	public static function map( array $caps, string $cap, int $user_id, array $args ): array {
		unset( $user_id, $args ); // Part of the map_meta_cap signature; the module caps do not depend on them.
		if ( 0 !== strpos( $cap, 'dpwap_ai_' ) ) {
			return $caps;
		}
		switch ( $cap ) {
			case self::SECRETS:
				return array( self::FALLBACK );
			case self::MANAGE:
				return array( self::resolve( 'manage', self::FALLBACK ) );
			case self::REVIEW:
				return array( self::resolve( 'review', self::resolve( 'manage', self::FALLBACK ) ) );
		}
		return $caps;
	}

	/**
	 * JOB-402 helper (SRS calls it Security::can, A-04-7): the cap, plus edit_post / read_post when a post id is given.
	 *
	 * @param string   $cap         Capability.
	 * @param int|null $post_id     Post id.
	 * @param string   $post_action 'edit' or 'read'.
	 * @return bool
	 */
	public static function can( string $cap, ?int $post_id = null, string $post_action = 'edit' ): bool {
		if ( ! current_user_can( $cap ) ) {
			return false;
		}
		if ( null === $post_id ) {
			return true;
		}
		if ( $post_id <= 0 ) {
			return false;
		}
		return current_user_can( 'read' === $post_action ? 'read_post' : 'edit_post', $post_id );
	}

	/**
	 * The cap plus the create_posts cap of a post type (JOB-402 new_post case).
	 *
	 * @param string $cap       Capability.
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function can_create( string $cap, string $post_type ): bool {
		if ( ! current_user_can( $cap ) ) {
			return false;
		}
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
		if ( ! $object || ! isset( $object->cap->create_posts ) ) {
			return false;
		}
		return current_user_can( $object->cap->create_posts );
	}

	/**
	 * Filtered primitive cap, validated; invalid values fall back to manage_options.
	 *
	 * @param string $context  'manage' or 'review'.
	 * @param string $fallback Default.
	 * @return string
	 */
	private static function resolve( string $context, string $fallback ): string {
		$value = apply_filters( 'dpwap_ai_capability', $fallback, $context );
		if ( ! is_string( $value ) || ! preg_match( '/^[a-z0-9_]+$/', $value ) || 0 === strpos( $value, 'dpwap_ai_' ) ) {
			do_action( 'dpwap_ai_security_event', 'capability_filter_invalid', array( 'context' => $context ) );
			return self::FALLBACK;
		}
		return $value;
	}
}
