<?php
/**
 * Image alt text op (SRS 07 2.2 update_image_alt, SUG-052 step 11; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Images;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes `_wp_attachment_image_alt` of an image attachment that the target post's content uses,
 * only inside an approved apply, its rollback or undo. Op shape: {op: update_image_alt,
 * attachment_id, new_value}. Value: plain text, at most 125 characters. No file or media changes.
 */
final class AltTextOp {

	public const KEY = '_wp_attachment_image_alt';

	public const MAX = 125;

	/**
	 * Attachment id of an op (0 = none).
	 *
	 * @param array $op Op.
	 * @return int
	 */
	public static function attachment( array $op ): int {
		$id = $op['attachment_id'] ?? 0;
		return is_numeric( $id ) ? max( 0, (int) $id ) : 0;
	}

	/**
	 * Clean value or null when empty or too long.
	 *
	 * @param string $value Value.
	 * @return string|null
	 */
	public static function value( string $value ): ?string {
		$v = sanitize_text_field( wp_strip_all_tags( $value ) );
		if ( '' === $v || ( function_exists( 'mb_strlen' ) ? mb_strlen( $v ) : strlen( $v ) ) > self::MAX ) {
			return null;
		}
		return $v;
	}

	/**
	 * '' when the op may run, else `alt_not_allowed`.
	 *
	 * @param array    $op   Op.
	 * @param \WP_Post $post Target post (fresh).
	 * @return string
	 */
	public static function check( array $op, \WP_Post $post ): string {
		$att = self::attachment( $op );
		if ( $att <= 0 || 'attachment' !== get_post_type( $att ) || ! wp_attachment_is_image( $att ) ) {
			return 'alt_not_allowed';
		}
		if ( ! current_user_can( 'edit_post', $att ) || null === self::value( (string) ( $op['new_value'] ?? '' ) ) ) {
			return 'alt_not_allowed';
		}
		return self::used_in( $att, (string) $post->post_content ) ? '' : 'alt_not_allowed';
	}

	/**
	 * Whether the content references the attachment (block id, wp-image class or its URL).
	 *
	 * @param int    $att     Attachment.
	 * @param string $content Content.
	 * @return bool
	 */
	public static function used_in( int $att, string $content ): bool {
		if ( 1 === preg_match( '/wp-image-' . $att . '\b|"id":' . $att . '\b/', $content ) ) {
			return true;
		}
		$url = (string) wp_get_attachment_url( $att );
		return '' !== $url && false !== strpos( $content, $url );
	}

	/**
	 * Current alt.
	 *
	 * @param int $att Attachment.
	 * @return string
	 */
	public static function get( int $att ): string {
		$v = get_post_meta( $att, self::KEY, true );
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Writes the alt ('' deletes it, for undo of an empty alt).
	 *
	 * @param int    $att   Attachment.
	 * @param string $value Clean value.
	 * @return bool
	 */
	public static function set( int $att, string $value ): bool {
		if ( $att <= 0 || 'attachment' !== get_post_type( $att ) ) {
			return false;
		}
		try {
			if ( '' === $value ) {
				delete_post_meta( $att, self::KEY );
				return '' === self::get( $att );
			}
			$clean = sanitize_text_field( wp_strip_all_tags( $value ) );
			update_post_meta( $att, self::KEY, wp_slash( $clean ) );
			return self::get( $att ) === $clean;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
