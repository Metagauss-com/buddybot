<?php
/**
 * Safety revision before apply (SRS 07 SUG-052 step 5, TST-030; WP-15b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes sure a core revision of the current content exists before a write. When revisions are
 * disabled the module's own undo snapshot is the only copy (warning revisions_disabled, AI-APL-011).
 */
final class RevisionGuard {

	/**
	 * Revision of the current content.
	 *
	 * @param \WP_Post $p    Post (fresh).
	 * @param callable $save fn( int $post_id ): mixed, the core revision save, passed in by
	 *                       ApplyService (the only files that write posts are the two services).
	 * @return array{revision_id:int,warning:string}
	 */
	public static function before( \WP_Post $p, callable $save ): array {
		if ( 0 === (int) wp_revisions_to_keep( $p ) ) {
			return array(
				'revision_id' => 0,
				'warning'     => 'revisions_disabled',
			);
		}
		$rid = call_user_func( $save, $p->ID );
		if ( is_int( $rid ) && $rid > 0 ) {
			return array(
				'revision_id' => $rid,
				'warning'     => '',
			);
		}
		return array(
			'revision_id' => self::matching( $p ),
			'warning'     => '',
		);
	}

	/**
	 * Newest revision id (0 = none).
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	public static function newest( int $post_id ): int {
		$revs  = wp_get_post_revisions(
			$post_id,
			array(
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$first = is_array( $revs ) ? reset( $revs ) : false;
		if ( $first instanceof \WP_Post ) {
			return (int) $first->ID;
		}
		return false === $first ? 0 : (int) $first;
	}

	/**
	 * Newest revision whose content equals the post's content (0 = none).
	 *
	 * @param \WP_Post $p Post.
	 * @return int
	 */
	private static function matching( \WP_Post $p ): int {
		foreach ( (array) wp_get_post_revisions( $p->ID, array( 'posts_per_page' => 20 ) ) as $rev ) {
			if ( $rev instanceof \WP_Post && $rev->post_content === $p->post_content && $rev->post_title === $p->post_title ) {
				return (int) $rev->ID;
			}
		}
		return 0;
	}
}
