<?php
/**
 * Stale watcher (SRS 07 SUG-071, WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * On post_updated (priority 20): when the module tables are installed and the content, title or
 * excerpt changed, one indexed UPDATE (post_status index) sets needs_recheck = 1 on the post's open
 * suggestions. No AI call, no status change; 15b re-checks hashes when the admin opens the row.
 */
final class Stale_Watcher {

	public const PRIORITY = 20;

	/**
	 * Test seam.
	 *
	 * @var SuggestionRepository|null
	 */
	private static ?SuggestionRepository $repo = null;

	/**
	 * Adds the hook (cheap: no query).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'post_updated', array( self::class, 'on_updated' ), self::PRIORITY, 3 );
	}

	/**
	 * Removes the hook.
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'post_updated', array( self::class, 'on_updated' ), self::PRIORITY );
	}

	/**
	 * Test seam.
	 *
	 * @param SuggestionRepository|null $repo Repository.
	 * @return void
	 */
	public static function set_repository( ?SuggestionRepository $repo ): void {
		self::$repo = $repo;
	}

	/**
	 * Hook callback.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $after   After.
	 * @param \WP_Post $before  Before.
	 * @return void
	 */
	public static function on_updated( $post_id, $after, $before ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'revision' === $after->post_type || ! Migrator::is_installed() ) {
			return;
		}
		if ( $after->post_content === $before->post_content && $after->post_title === $before->post_title && $after->post_excerpt === $before->post_excerpt ) {
			return;
		}
		$repo = self::$repo;
		if ( null === $repo ) {
			$c = Bootstrap::container();
			if ( null === $c ) {
				return;
			}
			$repo = $c->get( 'repo.suggestions' );
		}
		$repo->flag_recheck( (int) $post_id );
	}
}
