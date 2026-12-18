<?php
/**
 * Post title and edit link for REST rows that name a post (H-21, WP-19d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per request and per user: never store the result in a cache shared by users.
 * Title only with `read_post`, edit link only with `edit_post` (A-19d-1).
 */
final class PostRef {

	/**
	 * Title and edit link of one post for the current user.
	 *
	 * @param int $id Post id (0 = none).
	 * @return array{post_title: string, edit_link: string|null}
	 */
	public static function for( int $id ): array {
		$out = array(
			'post_title' => '',
			'edit_link'  => null,
		);
		if ( $id <= 0 || ! get_post( $id ) instanceof \WP_Post ) {
			return $out;
		}
		if ( current_user_can( 'read_post', $id ) ) {
			$out['post_title'] = wp_strip_all_tags( (string) get_the_title( $id ) );
		}
		if ( current_user_can( 'edit_post', $id ) ) {
			$link             = get_edit_post_link( $id, 'raw' );
			$out['edit_link'] = is_string( $link ) && '' !== $link ? $link : null;
		}
		return $out;
	}

	/**
	 * Adds `post_title` and `edit_link` to a row (and `related_post_title`/`related_edit_link`
	 * for a second id in `post_ids`).
	 *
	 * @param array $row Row with `post_id` or `post_ids`.
	 * @return array
	 */
	public static function decorate( array $row ): array {
		$ids = isset( $row['post_ids'] ) && is_array( $row['post_ids'] ) ? array_values( array_map( 'intval', $row['post_ids'] ) ) : array( (int) ( $row['post_id'] ?? 0 ) );
		$row = array_merge( $row, self::for( (int) ( $ids[0] ?? 0 ) ) );
		if ( isset( $row['post_ids'] ) ) {
			$rel                       = self::for( (int) ( $ids[1] ?? 0 ) );
			$row['related_post_title'] = $rel['post_title'];
			$row['related_edit_link']  = $rel['edit_link'];
		}
		return $row;
	}
}
