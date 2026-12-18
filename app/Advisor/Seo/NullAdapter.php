<?php
/**
 * No SEO plugin (SRS 07 SUG-113; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

use BuddyBot\Advisor\Contracts\SeoAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supports nothing and writes nothing: SEO ops stay copy items (never invented meta keys).
 */
final class NullAdapter implements SeoAdapter {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'none';
	}

	/**
	 * Always active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return true;
	}

	/**
	 * Nothing supported.
	 *
	 * @param string $field Field.
	 * @return bool
	 */
	public function supports( string $field ): bool {
		unset( $field );
		return false;
	}

	/**
	 * Nothing stored.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return string
	 */
	public function get( int $post_id, string $field ): string {
		unset( $post_id, $field );
		return '';
	}

	/**
	 * Never writes.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @param string $value   Value.
	 * @return bool
	 */
	public function set( int $post_id, string $field, string $value ): bool {
		unset( $post_id, $field, $value );
		return false;
	}
}
