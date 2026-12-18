<?php
/**
 * Post edit lock check before apply (SRS 07 SUG-051 step 7, WP-15b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the core edit lock (wp_check_post_lock). There is no force override.
 */
final class PostLockGuard {

	/**
	 * Id of another user holding the edit lock, or null.
	 *
	 * @param int $post_id Post id.
	 * @return int|null
	 */
	public static function holder( int $post_id ): ?int {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user = wp_check_post_lock( $post_id );
		return is_numeric( $user ) && (int) $user > 0 ? (int) $user : null;
	}

	/**
	 * Display name of the holder ('' when unknown).
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public static function name( int $user_id ): string {
		$u = get_userdata( $user_id );
		return $u instanceof \WP_User ? (string) $u->display_name : '';
	}
}
