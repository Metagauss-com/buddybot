<?php
/**
 * Active SEO adapter (SRS 07 SUG-111, SUG-114, SUG-115; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Contracts\SeoAdapter;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks one adapter per request: setting `seo_adapter` (auto | yoast | rankmath | aioseo | seopress |
 * none or a third-party id) wins when that plugin is active; auto takes the first active of Yoast,
 * Rank Math, AIOSEO, SEOPress, then third-party adapters from filter bbai_seo_adapters; else
 * NullAdapter. Objects that do not implement the contract are ignored with a log row.
 */
final class SeoRegistry {

	public const SETTING = 'seo_adapter';

	public const FIELDS = array( 'seo_title', 'meta_description', 'focus_keyphrase' );

	/**
	 * Request cache.
	 *
	 * @var SeoAdapter|null
	 */
	private static $active = null;

	/**
	 * Logger (optional).
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger|null $logger Logger.
	 */
	public function __construct( ?Logger $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Active adapter, cached per request.
	 *
	 * @return SeoAdapter
	 */
	public static function active(): SeoAdapter {
		if ( null === self::$active ) {
			$c            = Bootstrap::container();
			$reg          = null !== $c && $c->has( 'seo.registry' ) ? $c->get( 'seo.registry' ) : null;
			self::$active = ( $reg instanceof self ? $reg : new self() )->resolve();
		}
		return self::$active;
	}

	/**
	 * Clears the request cache (settings change, tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$active = null;
	}

	/**
	 * SEO fields the active adapter can write (SUG-115).
	 *
	 * @return string[]
	 */
	public static function writable_fields(): array {
		$a = self::active();
		return array_values(
			array_filter(
				self::FIELDS,
				static function ( $f ) use ( $a ) {
					return $a->supports( $f );
				}
			)
		);
	}

	/**
	 * Whether Yoast SEO, Rank Math, SEOPress or AIOSEO marks a post noindex (D-109 link targets; moved
	 * from ApplyService in WP-16b, read only, independent of the active adapter). SEOPress stores
	 * `_seopress_robots_index = 'yes'`; AIOSEO is read through its model API only (WP-16b2 M4, M5).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function noindex( int $post_id ): bool {
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			return true;
		}
		$rm = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) {
			return true;
		}
		if ( 'yes' === (string) get_post_meta( $post_id, '_seopress_robots_index', true ) ) {
			return true;
		}
		return self::aioseo_noindex( $post_id );
	}

	/**
	 * AIOSEO noindex via Models\Post::getPost(): robots_default off and robots_noindex on.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function aioseo_noindex( int $post_id ): bool {
		$model = ltrim( AioseoAdapter::MODEL, '\\' );
		if ( $post_id <= 0 || ! class_exists( $model ) || ! method_exists( $model, 'getPost' ) ) {
			return false;
		}
		try {
			$m = call_user_func( array( $model, 'getPost' ), $post_id );
			return is_object( $m ) && empty( $m->robots_default ) && ! empty( $m->robots_noindex );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Resolves the adapter without the cache.
	 *
	 * @return SeoAdapter
	 */
	public function resolve(): SeoAdapter {
		$all  = $this->adapters();
		$want = Settings::get( self::SETTING, 'auto' );
		$want = is_string( $want ) && '' !== $want ? $want : 'auto';
		if ( 'none' === $want ) {
			return new NullAdapter();
		}
		if ( 'auto' !== $want ) {
			return isset( $all[ $want ] ) && $all[ $want ]->is_active() ? $all[ $want ] : new NullAdapter();
		}
		foreach ( $all as $a ) {
			if ( $a->is_active() ) {
				return $a;
			}
		}
		return new NullAdapter();
	}

	/**
	 * Built-in adapters plus filtered ones, id => adapter, in auto order.
	 *
	 * @return array<string,SeoAdapter>
	 */
	public function adapters(): array {
		$base = array(
			'yoast'    => new YoastAdapter(),
			'rankmath' => new RankMathAdapter(),
			'aioseo'   => new AioseoAdapter(),
			'seopress' => new SeopressAdapter(),
		);
		$list = apply_filters( 'bbai_seo_adapters', $base );
		$out  = array();
		foreach ( is_array( $list ) ? $list : $base as $a ) {
			if ( ! $a instanceof SeoAdapter ) {
				$this->ignored( is_object( $a ) ? get_class( $a ) : gettype( $a ) );
				continue;
			}
			$id = $a->id();
			if ( '' !== $id && 'none' !== $id && ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $a;
			}
		}
		return $out;
	}

	/**
	 * Log row for an ignored adapter (class or type name only).
	 *
	 * @param string $what Class or type.
	 * @return void
	 */
	private function ignored( string $what ): void {
		if ( null !== $this->logger ) {
			$this->logger->warning(
				'A filtered SEO adapter was ignored.',
				array(
					'channel' => 'apply',
					'code'    => 'AI-APL-026',
					'adapter' => substr( $what, 0, 100 ),
				)
			);
		}
	}
}
