<?php
/**
 * Image briefs for approved new posts (SRS 07 SUG-140, SUG-141, SUG-143; WP-16a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Images;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validated briefs stored in post meta only. Never writes into content, never fetches, never uploads.
 */
final class ImageBrief {

	public const MAX     = 5;
	public const FORMATS = array( 'photo', 'screenshot', 'diagram', 'chart' );

	/**
	 * Keeps at most 5 valid entries with known fields only.
	 *
	 * @param array $briefs Raw briefs (a single brief object is accepted too).
	 * @return array[]
	 */
	public static function sanitize( array $briefs ): array {
		if ( isset( $briefs['purpose'] ) || isset( $briefs['alt_text'] ) || isset( $briefs['description'] ) ) {
			$briefs = array( $briefs );
		}
		$out = array();
		foreach ( $briefs as $b ) {
			if ( ! is_array( $b ) || count( $out ) >= self::MAX ) {
				continue;
			}
			$path = array();
			foreach ( (array) ( $b['placement']['after_block_path'] ?? array() ) as $p ) {
				if ( is_numeric( $p ) ) {
					$path[] = max( 0, (int) $p );
				}
			}
			$terms = array();
			foreach ( array_slice( (array) ( $b['search_terms'] ?? array() ), 0, 5 ) as $t ) {
				if ( is_scalar( $t ) && '' !== sanitize_text_field( (string) $t ) ) {
					$terms[] = sanitize_text_field( (string) $t );
				}
			}
			$format = is_string( $b['format_hint'] ?? null ) && in_array( $b['format_hint'], self::FORMATS, true ) ? $b['format_hint'] : 'photo';
			$entry  = array(
				'placement'    => array( 'after_block_path' => $path ),
				'purpose'      => self::text( $b['purpose'] ?? '', 300 ),
				'alt_text'     => self::text( $b['alt_text'] ?? '', 125 ),
				'caption'      => self::text( $b['caption'] ?? '', 300 ),
				'description'  => self::text( $b['description'] ?? '', 600 ),
				'format_hint'  => $format,
				'search_terms' => $terms,
				'license_note' => self::text( $b['license_note'] ?? '', 300 ),
			);
			if ( '' === $entry['purpose'] && '' === $entry['description'] && '' === $entry['alt_text'] ) {
				continue;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Stores the briefs as JSON in `_bbai_image_briefs` (nothing when empty).
	 *
	 * @param int   $post_id Post.
	 * @param array $briefs  Raw briefs.
	 * @return bool True when stored or nothing to store.
	 */
	public static function store( int $post_id, array $briefs ): bool {
		$clean = self::sanitize( $briefs );
		if ( array() === $clean ) {
			return true;
		}
		return false !== update_post_meta( $post_id, Options::POST_META_IMAGE_BRIEFS, wp_slash( (string) wp_json_encode( $clean ) ) );
	}

	/**
	 * Sanitised, length-capped text.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Max chars.
	 * @return string
	 */
	private static function text( $v, int $max ): string {
		return is_scalar( $v ) ? mb_substr( sanitize_text_field( (string) $v ), 0, $max ) : '';
	}
}
