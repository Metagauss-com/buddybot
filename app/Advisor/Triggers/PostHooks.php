<?php
/**
 * Post lifecycle hooks that mark digests dirty (SRS 08 JOB-030..033, JOB-040).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Triggers;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\JobQueue;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cheap callbacks: at most one primary-key upsert on digests and one schedule check per save.
 * No hashing, no parse_blocks, no HTTP. Registered in every context.
 */
final class PostHooks {

	/**
	 * Set while the module applies its own edit (A-12-11; WP-15 sets it).
	 *
	 * @var bool
	 */
	public static bool $applying = false;

	/**
	 * Test seam: digests repository.
	 *
	 * @var DigestRepository|null
	 */
	private static ?DigestRepository $repo = null;

	/**
	 * Test seam: queue.
	 *
	 * @var JobQueue|null
	 */
	private static ?JobQueue $queue = null;

	/**
	 * Hooks (JOB-030).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'on_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_delete' ), 10, 1 );
		add_action( 'trashed_post', array( self::class, 'on_trashed' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'on_untrashed' ), 10, 1 );
	}

	/**
	 * Removes the hooks.
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'transition_post_status', array( self::class, 'on_transition' ), 10 );
		remove_action( 'post_updated', array( self::class, 'on_updated' ), 10 );
		remove_action( 'before_delete_post', array( self::class, 'on_delete' ), 10 );
		remove_action( 'trashed_post', array( self::class, 'on_trashed' ), 10 );
		remove_action( 'untrashed_post', array( self::class, 'on_untrashed' ), 10 );
	}

	/**
	 * Test seam.
	 *
	 * @param DigestRepository|null $repo  Repository.
	 * @param JobQueue|null         $queue Queue.
	 * @return void
	 */
	public static function set_services( ?DigestRepository $repo, ?JobQueue $queue ): void {
		self::$repo  = $repo;
		self::$queue = $queue;
	}

	/**
	 * Any change into or out of publish.
	 *
	 * @param string   $new_status New.
	 * @param string   $old_status Old.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		if ( $new_status === $old_status || ( 'publish' !== $new_status && 'publish' !== $old_status ) || ! self::eligible( $post ) ) {
			return;
		}
		if ( 'publish' !== $new_status ) {
			self::repo()->set_excluded( (int) $post->ID );
			return;
		}
		self::mark( (int) $post->ID, 'new' === $old_status || 'auto-draft' === $old_status || 'draft' === $old_status || 'future' === $old_status || 'pending' === $old_status ? 'new' : 'status_change' );
	}

	/**
	 * Content, slug, title or parent change of a published post.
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
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'publish' !== $after->post_status || 'publish' !== $before->post_status || ! self::eligible( $after ) ) {
			return;
		}
		if ( $after->post_name !== $before->post_name ) {
			self::mark( (int) $post_id, 'slug_change' );
			return;
		}
		if ( $after->post_content !== $before->post_content || $after->post_title !== $before->post_title || (int) $after->post_parent !== (int) $before->post_parent ) {
			self::mark( (int) $post_id, 'updated' );
		}
	}

	/**
	 * Deleted: the digest row goes.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_delete( $post_id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || self::ignored( $post ) || ! self::supported( $post ) ) {
			return;
		}
		self::repo()->delete( (int) $post_id );
	}

	/**
	 * Trashed: excluded.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_trashed( $post_id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || self::ignored( $post ) || ! self::supported( $post ) ) {
			return;
		}
		self::repo()->set_excluded( (int) $post_id );
	}

	/**
	 * Untrashed: back in play once published (transition hook marks it).
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_untrashed( $post_id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		unset( $post_id ); // The status transition that follows marks the post.
	}

	/**
	 * Supported post types (DAT-036), filter bbai_supported_post_types.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$t = apply_filters( 'bbai_supported_post_types', array( 'post', 'page' ) );
		return is_array( $t ) ? array_map( 'strval', $t ) : array( 'post', 'page' );
	}

	/**
	 * Marks dirty and schedules the debounced processor.
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  Reason.
	 * @return void
	 */
	private static function mark( int $post_id, string $reason ): void {
		$reason = self::$applying ? 'automator_apply' : $reason;
		self::repo()->mark_dirty( $post_id, $reason );
		do_action( 'bbai_post_marked_dirty', $post_id, $reason );
		if ( ! self::$applying ) {
			self::queue()->schedule_dirty( CronQueue::debounce() );
		}
	}

	/**
	 * Whether the save counts (JOB-032; eligibility filter per D-093).
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	private static function eligible( $post ): bool {
		if ( ! $post instanceof \WP_Post || self::ignored( $post ) || ! self::supported( $post ) ) {
			return false;
		}
		return (bool) apply_filters( 'bbai_post_eligible', true, $post );
	}

	/**
	 * Autosave, revision, import.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function ignored( \WP_Post $post ): bool {
		if ( ! Migrator::is_installed() ) {
			return true; // Nothing to mark before the module tables exist.
		}
		return ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || defined( 'WP_IMPORTING' ) || false !== wp_is_post_autosave( $post ) || false !== wp_is_post_revision( $post );
	}

	/**
	 * Supported type.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function supported( \WP_Post $post ): bool {
		return in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * Repository.
	 *
	 * @return DigestRepository
	 */
	private static function repo(): DigestRepository {
		if ( null !== self::$repo ) {
			return self::$repo;
		}
		$c = Bootstrap::container();
		return null !== $c ? $c->get( 'repo.digests' ) : new DigestRepository();
	}

	/**
	 * Queue.
	 *
	 * @return JobQueue
	 */
	private static function queue(): JobQueue {
		if ( null !== self::$queue ) {
			return self::$queue;
		}
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'jobs.queue' ) ? $c->get( 'jobs.queue' ) : new CronQueue();
	}
}
