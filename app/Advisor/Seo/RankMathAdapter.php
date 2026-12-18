<?php
/**
 * Rank Math adapter (SRS 07 SUG-112; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rank Math post meta keys (V-R5-4: owner live check pending). The focus keyword is a comma list:
 * get() returns the first entry and set() replaces only the first, keeping the rest (A-16b-3).
 */
final class RankMathAdapter extends MetaAdapter {

	private const FOCUS = 'rank_math_focus_keyword';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'rankmath';
	}

	/**
	 * Keys.
	 *
	 * @return array<string,string>
	 */
	protected function keys(): array {
		return array(
			'seo_title'        => 'rank_math_title',
			'meta_description' => 'rank_math_description',
			'focus_keyphrase'  => self::FOCUS,
		);
	}

	/**
	 * Detection.
	 *
	 * @return bool
	 */
	protected function detected(): bool {
		return class_exists( 'RankMath' );
	}

	/**
	 * First focus keyword, other fields raw.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return string
	 */
	public function get( int $post_id, string $field ): string {
		$v = parent::get( $post_id, $field );
		if ( 'focus_keyphrase' !== $field ) {
			return $v;
		}
		return trim( explode( ',', $v )[0] );
	}

	/**
	 * Focus keyword: replaces the first comma entry only.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @param string $value   Value.
	 * @return bool
	 */
	public function set( int $post_id, string $field, string $value ): bool {
		if ( 'focus_keyphrase' !== $field || $post_id <= 0 ) {
			return parent::set( $post_id, $field, $value );
		}
		try {
			$raw   = get_post_meta( $post_id, self::FOCUS, true );
			$list  = array_map( 'trim', explode( ',', is_scalar( $raw ) ? (string) $raw : '' ) );
			$first = trim( str_replace( ',', ' ', self::clean( $value ) ) );
			$rest  = array_values( array_filter( array_slice( $list, 1 ), 'strlen' ) );
			$all   = '' === $first ? $rest : array_merge( array( $first ), $rest );
			$new   = implode( ',', $all );
			if ( '' === $new ) {
				delete_post_meta( $post_id, self::FOCUS );
				return '' === (string) get_post_meta( $post_id, self::FOCUS, true );
			}
			update_post_meta( $post_id, self::FOCUS, wp_slash( $new ) );
			return (string) get_post_meta( $post_id, self::FOCUS, true ) === $new;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
