<?php
/**
 * Page-builder detection (SRS 06 PIP-200; signals VERIFY on current releases).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Result cached in post meta `_dpwap_ai_builder` = {builder, modified_gmt}; recomputed when
 * post_modified_gmt changes. Builder posts are digested from safe text only (A-13a-9).
 */
final class Builder_Detector {

	public const BUILDERS = array( 'elementor', 'divi', 'wpbakery', 'beaver', 'bricks', 'oxygen' );

	/**
	 * Builder of a post ('' = none).
	 *
	 * @param \WP_Post $p Post.
	 * @return string
	 */
	public static function detect( \WP_Post $p ): string {
		$cached = get_post_meta( $p->ID, Options::POST_META_BUILDER, true );
		if ( is_array( $cached ) && (string) ( $cached['modified_gmt'] ?? '' ) === (string) $p->post_modified_gmt ) {
			return (string) ( $cached['builder'] ?? '' );
		}
		$b = self::signals( $p );
		$f = apply_filters( 'dpwap_ai_detect_builder', $b, $p );
		$b = is_string( $f ) ? sanitize_key( $f ) : $b;
		update_post_meta(
			$p->ID,
			Options::POST_META_BUILDER,
			array(
				'builder'      => $b,
				'modified_gmt' => (string) $p->post_modified_gmt,
			)
		);
		return $b;
	}

	/**
	 * Raw signals.
	 *
	 * @param \WP_Post $p Post.
	 * @return string
	 */
	private static function signals( \WP_Post $p ): string {
		$id      = (int) $p->ID;
		$content = (string) $p->post_content;
		if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			return 'elementor';
		}
		if ( 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) || false !== strpos( $content, '[et_pb_' ) ) {
			return 'divi';
		}
		if ( false !== strpos( $content, '[vc_row' ) ) {
			return 'wpbakery';
		}
		if ( (bool) get_post_meta( $id, '_fl_builder_enabled', true ) ) {
			return 'beaver';
		}
		if ( metadata_exists( 'post', $id, '_bricks_page_content_2' ) ) {
			return 'bricks';
		}
		if ( metadata_exists( 'post', $id, 'ct_builder_shortcodes' ) ) {
			return 'oxygen';
		}
		return '';
	}
}
