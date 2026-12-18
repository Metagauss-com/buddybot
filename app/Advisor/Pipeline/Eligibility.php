<?php
/**
 * Eligible posts for every AI stage (SRS 06 PIP-030, PIP-013; SRS 03 DAT-036; A-13a-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Google\Internal_Signals;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Published, supported type (settings `post_types` first, then filter dpwap_ai_supported_post_types),
 * no password, no `_dpwap_ai_exclude`, not dpwap_ai_exclude_post, not quarantined, language selected
 * (settings `languages`, empty = all). Hooked on dpwap_ai_post_eligible (AND) so the renderer's gate
 * and the post hooks use the same rule. No memo: post and meta reads hit the WP object cache.
 */
final class Eligibility {

	/**
	 * Whether a post may be sent to an AI provider.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function allowed( int $post_id ): bool {
		return '' === self::reason( $post_id );
	}

	/**
	 * Why a post is not eligible ('' = eligible).
	 *
	 * @param int $post_id Post id.
	 * @return string '', missing, status, type, password, excluded, filtered, quarantined, language.
	 */
	public static function reason( int $post_id ): string {
		$p = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $p instanceof \WP_Post ) {
			return 'missing';
		}
		return self::reason_for( $p, true );
	}

	/**
	 * Why a post object is not eligible ('' = eligible).
	 *
	 * @param \WP_Post $p            Post.
	 * @param bool     $check_status Check the publish status.
	 * @return string
	 */
	private static function reason_for( \WP_Post $p, bool $check_status ): string {
		if ( $check_status && 'publish' !== $p->post_status ) {
			return 'status';
		}
		if ( ! in_array( $p->post_type, self::post_types(), true ) ) {
			return 'type';
		}
		if ( '' !== (string) $p->post_password ) {
			return 'password';
		}
		if ( '' !== (string) get_post_meta( $p->ID, Options::POST_META_EXCLUDE, true ) ) {
			return 'excluded';
		}
		if ( (bool) apply_filters( 'dpwap_ai_exclude_post', false, (int) $p->ID ) ) {
			return 'filtered';
		}
		if ( self::quarantined( (int) $p->ID ) ) {
			return 'quarantined';
		}
		$langs = Settings::get( 'languages', array() );
		if ( is_array( $langs ) && array() !== $langs ) {
			$lang = Language::primary( Language::of_post( (int) $p->ID ) );
			$ok   = array_map( array( Language::class, 'primary' ), array_map( 'strval', $langs ) );
			if ( ! in_array( $lang, $ok, true ) ) {
				return 'language';
			}
		}
		return '';
	}

	/**
	 * Whether the post carries the quarantine meta (PIP-013).
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function quarantined( int $post_id ): bool {
		return '' !== get_post_meta( $post_id, Options::POST_META_QUARANTINE, true );
	}

	/**
	 * Supported post types (settings first, then the shared filter and default).
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$set   = Settings::get( 'post_types', array() );
		$base  = is_array( $set ) && array() !== $set ? array_values( array_map( 'strval', $set ) ) : Internal_Signals::POST_TYPES;
		$types = apply_filters( 'dpwap_ai_supported_post_types', $base );
		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : $base;
	}

	/**
	 * Filter callback for dpwap_ai_post_eligible (AND with the incoming value). A WP_Post comes from
	 * Triggers\PostHooks, which handles status transitions itself (leaving publish -> excluded), so
	 * the status rule is skipped for it; a post id (Prompt_Renderer) gets the full rule.
	 *
	 * @param mixed $ok   Incoming value.
	 * @param mixed $post Post id or WP_Post.
	 * @return bool
	 */
	public static function filter( $ok, $post = 0 ): bool {
		if ( ! (bool) $ok ) {
			return false;
		}
		return $post instanceof \WP_Post ? '' === self::reason_for( $post, false ) : self::allowed( (int) $post );
	}
}
