<?php
/**
 * SeoAdapter contract (SRS 07 SUG-110; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One SEO plugin. Fields: seo_title, meta_description, focus_keyphrase. Writes happen only inside an
 * approved apply, its rollback, undo or a new-post apply. Never throws.
 */
interface SeoAdapter {

	/**
	 * Adapter id (yoast, rankmath, aioseo, seopress, none or a third-party id).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Whether the SEO plugin is active on this request.
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * Whether the adapter can write a field.
	 *
	 * @param string $field seo_title|meta_description|focus_keyphrase.
	 * @return bool
	 */
	public function supports( string $field ): bool;

	/**
	 * Stored value, raw (template variables kept); '' when unset or unsupported.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return string
	 */
	public function get( int $post_id, string $field ): string;

	/**
	 * Writes a field. '' clears it (used by undo when the field was empty).
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @param string $value   Plain text.
	 * @return bool
	 */
	public function set( int $post_id, string $field, string $value ): bool;
}
