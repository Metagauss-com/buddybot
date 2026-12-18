<?php
/**
 * Page-cache purge after apply and undo (SRS 07 SUG-172). Never fails an apply or undo.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cache;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listens on `bbai_purge_post_cache( $post_id, $url )`. Each purger is `fn( int $post_id, string $url ): ?bool`
 * where null means "not present on this site". Built-ins are guarded by function_exists/has_action
 * (all VERIFY on current releases); WP-Optimize and SiteGround Optimizer are omitted (no documented
 * function found in a local copy, owner check). Filter `bbai_cache_purgers` (id => callable).
 */
final class CachePurger {

	/**
	 * Post state keys already purged in this request (post id | content hash => purger ids).
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static array $done = array();

	/**
	 * Post id => whether a purger was present at the last purge.
	 *
	 * @var array<int,bool>
	 */
	private static array $matched = array();

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Action callback (registered in Bootstrap); resolves the service lazily.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $url     Permalink.
	 * @return void
	 */
	public static function on_purge( $post_id, $url = '' ): void {
		$c = Bootstrap::container();
		if ( null !== $c ) {
			$c->get( 'cache.purger' )->purge( (int) $post_id, (string) $url );
		}
	}

	/**
	 * Built-in purgers.
	 *
	 * @return array<string,callable>
	 */
	public static function builtins(): array {
		return array(
			'wp_rocket'      => static function ( int $id ) {
				return function_exists( 'rocket_clean_post' ) ? false !== rocket_clean_post( $id ) : null;
			},
			'litespeed'      => static function ( int $id ) {
				if ( ! has_action( 'litespeed_purge_post' ) ) {
					return null;
				}
				do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook (SUG-172).
				return true;
			},
			'w3_total_cache' => static function ( int $id ) {
				return function_exists( 'w3tc_flush_post' ) ? false !== w3tc_flush_post( $id ) : null;
			},
			'wp_super_cache' => static function ( int $id ) {
				return function_exists( 'wpsc_delete_post_cache' ) ? false !== wpsc_delete_post_cache( $id ) : null;
			},
		);
	}

	/**
	 * Filtered purger list.
	 *
	 * @return array<string,callable>
	 */
	public static function purgers(): array {
		$p = apply_filters( 'bbai_cache_purgers', self::builtins() );
		return is_array( $p ) ? array_filter( $p, 'is_callable' ) : self::builtins();
	}

	/**
	 * Runs each purger at most once per post state per request; failures are warnings only.
	 *
	 * @param int    $post_id Post.
	 * @param string $url     Permalink.
	 * @return array{ran:string[], failed:string[]}
	 */
	public function purge( int $post_id, string $url = '' ): array {
		$out = array(
			'ran'    => array(),
			'failed' => array(),
		);
		if ( $post_id <= 0 ) {
			return $out;
		}
		$key     = $post_id . '|' . md5( (string) get_post_field( 'post_content', $post_id ) . '|' . (string) get_post_field( 'post_title', $post_id ) . '|' . (string) get_post_field( 'post_modified_gmt', $post_id ) );
		$matched = false;
		foreach ( self::purgers() as $id => $purger ) {
			$id = (string) $id;
			if ( isset( self::$done[ $key ][ $id ] ) ) {
				$matched = true;
				continue;
			}
			try {
				$res = call_user_func( $purger, $post_id, $url );
			} catch ( \Throwable $e ) {
				$res = false;
			}
			if ( null === $res ) {
				continue;
			}
			$matched                   = true;
			self::$done[ $key ][ $id ] = true;
			if ( false === $res ) {
				$out['failed'][] = $id;
				$this->logger->warning(
					'The page cache could not be cleared for a changed post.',
					array(
						'channel' => 'apply',
						'code'    => 'cache_purge_failed',
						'purger'  => $id,
						'post_id' => $post_id,
					)
				);
				continue;
			}
			$out['ran'][] = $id;
		}
		self::$matched[ $post_id ] = $matched;
		return $out;
	}

	/**
	 * Whether a purger was present at the last purge of the post (false when none ran).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function matched( int $post_id ): bool {
		return ! empty( self::$matched[ $post_id ] );
	}

	/**
	 * User-facing cache note for an apply/undo result: '' when a purger matched, else AI-APL-027.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function note( int $post_id ): string {
		return self::matched( $post_id ) ? '' : (string) ErrorCatalogue::get( 'AI-APL-027' )['admin_message'];
	}

	/**
	 * Test seam: forget this request's purge records.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$done    = array();
		self::$matched = array();
	}
}
