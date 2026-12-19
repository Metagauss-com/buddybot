<?php
/**
 * Page mapper facade with the page_map cache (SRS 04 GOO-100/101, SRS 03 DAT-082..089; A-10-3, A-10-8).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Analytics\PageResolver;
use BuddyBot\Advisor\Analytics\Redirects\Redirect_Adapter;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\UrlNormalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache row not due for recheck -> used as is (resolver `cache`); otherwise resolved and upserted.
 */
final class Page_Mapper {

	public const RECHECK_DAYS      = 7;
	public const MATERIAL_WEEKLY   = 100;
	public const EDITABLE_STATUSES = array( 'mapped', 'redirect' );

	/**
	 * Repository.
	 *
	 * @var PageMapRepository
	 */
	private PageMapRepository $repo;

	/**
	 * Resolver (lazy).
	 *
	 * @var PageResolver|null
	 */
	private ?PageResolver $resolver;

	/**
	 * Normaliser (lazy).
	 *
	 * @var UrlNormalizer|null
	 */
	private ?UrlNormalizer $normalizer;

	/**
	 * Per-request results by input URL.
	 *
	 * @var array<string,array>
	 */
	private array $memo = array();

	/**
	 * Whether built-in redirect adapters were offered their hook.
	 *
	 * @var bool
	 */
	private static bool $adapters = false;

	/**
	 * Constructor.
	 *
	 * @param PageMapRepository  $repo       Repository.
	 * @param PageResolver|null  $resolver   Resolver.
	 * @param UrlNormalizer|null $normalizer Normaliser.
	 */
	public function __construct( PageMapRepository $repo, ?PageResolver $resolver = null, ?UrlNormalizer $normalizer = null ) {
		$this->repo       = $repo;
		$this->resolver   = $resolver;
		$this->normalizer = $normalizer;
	}

	/**
	 * Resolves one URL.
	 *
	 * @param string $url Raw URL.
	 * @return array{page_id:int,post_id:int,status:string,resolver:string}
	 */
	public function resolve( string $url ): array {
		if ( isset( $this->memo[ $url ] ) ) {
			return $this->memo[ $url ];
		}
		$n = $this->normalizer()->normalise( $url );
		if ( 'invalid' === $n['status'] ) {
			$this->memo[ $url ] = array(
				'page_id'  => 0,
				'post_id'  => 0,
				'status'   => 'unmapped',
				'resolver' => '',
			);
			return $this->memo[ $url ];
		}
		if ( 'foreign' === $n['status'] ) {
			$parts = (array) wp_parse_url( strtolower( trim( $url ) ) );
			$key   = ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '/' );
			$n     = array(
				'status' => 'foreign',
				'url'    => substr( $key, 0, 2048 ),
				'hash'   => Hasher::url_hash( $key ),
			);
		}
		$row = $this->repo->find_by_hash( $n['hash'] );
		$now = Clock::now_gmt();
		if ( is_array( $row ) && 'pending' !== $row['status'] && ( null === $row['recheck_after_gmt'] || '' === (string) $row['recheck_after_gmt'] || (string) $row['recheck_after_gmt'] > $now || in_array( $row['status'], array( 'gone', 'foreign' ), true ) ) ) {
			$this->repo->upsert(
				array(
					'url_hash' => $n['hash'],
					'url'      => (string) $row['url'],
				)
			);
			$this->memo[ $url ] = array(
				'page_id'  => (int) $row['id'],
				'post_id'  => (int) $row['post_id'],
				'status'   => (string) $row['status'],
				'resolver' => 'cache',
			);
			return $this->memo[ $url ];
		}
		$r                  = 'foreign' === $n['status'] ? PageResolver::result( 'foreign', '' ) : $this->resolver()->resolve( $n );
		$id                 = $this->repo->upsert(
			array(
				'url_hash'          => $n['hash'],
				'url'               => $n['url'],
				'post_id'           => (int) $r['post_id'],
				'status'            => $r['status'],
				'resolver'          => $r['resolver'],
				'redirect_hops'     => min( 255, (int) $r['redirect_hops'] ),
				'canonical_hash'    => $r['canonical_hash'],
				'lang'              => (string) $r['lang'],
				'translation_group' => (string) $r['translation_group'],
				'resolved_gmt'      => $now,
				'recheck_after_gmt' => Clock::now_gmt( self::RECHECK_DAYS * DAY_IN_SECONDS ),
			)
		);
		$this->memo[ $url ] = array(
			'page_id'  => $id,
			'post_id'  => (int) $r['post_id'],
			'status'   => (string) $r['status'],
			'resolver' => (string) $r['resolver'],
		);
		return $this->memo[ $url ];
	}

	/**
	 * Resolves many URLs (one find_by_hash per unique hash, memoised per request).
	 *
	 * @param string[] $urls Raw URLs.
	 * @return array<string,array> Keyed by input URL.
	 */
	public function resolve_many( array $urls ): array {
		$out = array();
		foreach ( array_unique( array_map( 'strval', $urls ) ) as $u ) {
			$out[ $u ] = $this->resolve( $u );
		}
		return $out;
	}

	/**
	 * Re-resolves rows that are pending or due (CLI `map recheck`).
	 *
	 * @param int $limit Max rows (1..200).
	 * @return int Rows re-resolved.
	 */
	public function recheck( int $limit = 200 ): int {
		$n = 0;
		foreach ( $this->repo->due_for_recheck( $limit ) as $row ) {
			if ( '' === (string) $row['url'] ) {
				continue;
			}
			unset( $this->memo[ (string) $row['url'] ] );
			$this->resolve( (string) $row['url'] );
			++$n;
		}
		return $n;
	}

	/**
	 * Whether a map row may become an edit candidate (GOO-101).
	 *
	 * @param array $map_row Row or resolve() result with `status`.
	 * @return bool
	 */
	public static function eligible_for_edit( array $map_row ): bool {
		return in_array( (string) ( $map_row['status'] ?? '' ), self::EDITABLE_STATUSES, true );
	}

	/**
	 * Unmapped page with material weekly impressions (DAT-089).
	 *
	 * @param array $map_row     Row with `status`.
	 * @param int   $impressions Weekly impressions.
	 * @return bool
	 */
	public static function unmapped_material( array $map_row, int $impressions ): bool {
		return 'unmapped' === (string) ( $map_row['status'] ?? '' ) && $impressions >= self::MATERIAL_WEEKLY;
	}

	/**
	 * Invalidation hooks (DAT-086). Called from Bootstrap in admin, cron, REST and CLI contexts only
	 * (A-10-8). Static and lazy: nothing is constructed until a hook fires.
	 *
	 * @return void
	 */
	public static function register_invalidation_hooks(): void {
		if ( false !== has_action( 'post_updated', array( self::class, 'on_post_updated' ) ) ) {
			return;
		}
		add_action( 'post_updated', array( self::class, 'on_post_updated' ), 10, 3 );
		add_action( 'delete_post', array( self::class, 'on_delete_post' ), 10, 1 );
		add_action( 'wp_trash_post', array( self::class, 'on_recheck' ), 10, 1 );
		add_action( 'set_object_terms', array( self::class, 'on_set_object_terms' ), 10, 4 );
		if ( ! self::$adapters ) {
			self::$adapters = true;
			foreach ( Redirect_Adapter::all() as $a ) {
				$a->register();
			}
		}
	}

	/**
	 * Unhooks (tests).
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function unregister_invalidation_hooks(): void {
		remove_action( 'post_updated', array( self::class, 'on_post_updated' ), 10 );
		remove_action( 'delete_post', array( self::class, 'on_delete_post' ), 10 );
		remove_action( 'wp_trash_post', array( self::class, 'on_recheck' ), 10 );
		remove_action( 'set_object_terms', array( self::class, 'on_set_object_terms' ), 10 );
	}

	/**
	 * Slug, parent, status or type changed -> recheck.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $after   After.
	 * @param \WP_Post $before  Before.
	 * @return void
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		foreach ( array( 'post_name', 'post_parent', 'post_status', 'post_type' ) as $f ) {
			if ( (string) $after->$f !== (string) $before->$f ) {
				self::on_recheck( (int) $post_id );
				return;
			}
		}
	}

	/**
	 * Deleted post -> gone.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_delete_post( $post_id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( PageMapRepository $r ) use ( $post_id ) {
				$r->mark_gone( (int) $post_id );
			}
		);
	}

	/**
	 * Recheck rows of a post.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_recheck( $post_id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( PageMapRepository $r ) use ( $post_id ) {
				$r->mark_recheck_for_post( (int) $post_id );
			}
		);
	}

	/**
	 * Language taxonomy terms changed -> recheck.
	 *
	 * @param int    $object_id Object id.
	 * @param array  $terms     Terms.
	 * @param array  $tt_ids    Term taxonomy ids.
	 * @param string $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		unset( $terms, $tt_ids );
		if ( in_array( (string) $taxonomy, PageResolver::LANG_TAXONOMIES, true ) ) {
			self::on_recheck( (int) $object_id );
		}
	}

	/**
	 * Runs a repository write only when the module tables exist.
	 *
	 * @param callable $work Work.
	 * @return void
	 */
	private static function guarded( callable $work ): void {
		if ( ! get_option( 'bbai_db_version' ) ) {
			return;
		}
		try {
			$work( new PageMapRepository() );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolver.
	 *
	 * @return PageResolver
	 */
	private function resolver(): PageResolver {
		if ( null === $this->resolver ) {
			$this->resolver = new PageResolver( $this->normalizer() );
		}
		return $this->resolver;
	}

	/**
	 * Normaliser.
	 *
	 * @return UrlNormalizer
	 */
	private function normalizer(): UrlNormalizer {
		if ( null === $this->normalizer ) {
			$this->normalizer = UrlNormalizer::from_wp();
		}
		return $this->normalizer;
	}
}
