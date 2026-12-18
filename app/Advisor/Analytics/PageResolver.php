<?php
/**
 * URL to post resolution algorithm (SRS 03 DAT-082..088, SRS 04 GOO-100; A-10-3).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\UrlNormalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves one normalised URL. No cache here (Google\Page_Mapper owns the page_map cache).
 * Third-party plugins are reached only behind function_exists / has_filter guards and the SRS filters.
 */
final class PageResolver {

	public const MAX_HOPS        = 3;
	public const DEFAULT_SUFFIX  = array( 'amp', 'feed', 'embed' );
	public const SEO_CANONICAL   = array( '_yoast_wpseo_canonical', 'rank_math_canonical_url' );
	public const LANG_TAXONOMIES = array( 'language', 'post_translations' );

	/**
	 * Normaliser.
	 *
	 * @var UrlNormalizer
	 */
	private UrlNormalizer $normalizer;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param UrlNormalizer|null $normalizer Normaliser (default from WordPress).
	 * @param Logger|null        $logger     Logger (debug, channel storage; never a URL).
	 */
	public function __construct( ?UrlNormalizer $normalizer = null, ?Logger $logger = null ) {
		$this->normalizer = null === $normalizer ? UrlNormalizer::from_wp() : $normalizer;
		$this->logger     = $logger;
	}

	/**
	 * Resolves a UrlNormalizer result.
	 *
	 * @param array $normalised {status, url, hash}.
	 * @return array{post_id:int,status:string,resolver:string,redirect_hops:int,canonical_hash:?string,lang:string,translation_group:string,candidates:int[]}
	 */
	public function resolve( array $normalised ): array {
		$status = (string) ( $normalised['status'] ?? 'invalid' );
		if ( 'foreign' === $status ) {
			return self::result( 'foreign', '' );
		}
		if ( 'ok' !== $status || '' === (string) ( $normalised['url'] ?? '' ) ) {
			return self::result( 'unmapped', '' );
		}
		return $this->resolve_url( (string) $normalised['url'], 0, array() );
	}

	/**
	 * Empty result.
	 *
	 * @param string $status   Status.
	 * @param string $resolver Resolver.
	 * @param int    $post_id  Post id.
	 * @return array
	 */
	public static function result( string $status, string $resolver, int $post_id = 0 ): array {
		return array(
			'post_id'           => $post_id,
			'status'            => $status,
			'resolver'          => $resolver,
			'redirect_hops'     => 0,
			'canonical_hash'    => null,
			'lang'              => '',
			'translation_group' => '',
			'candidates'        => array(),
		);
	}

	/**
	 * Public post types without attachments.
	 *
	 * @return string[]
	 */
	public static function public_types(): array {
		$types = array_values( array_diff( (array) get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		return array() === $types ? array( 'post', 'page' ) : $types;
	}

	/**
	 * Resolution with hop count and loop guard.
	 *
	 * @param string $url  Normalised URL.
	 * @param int    $hops Redirect hops so far.
	 * @param array  $seen URLs seen in this chain.
	 * @return array
	 */
	private function resolve_url( string $url, int $hops, array $seen ): array {
		$seen[ $url ] = true;
		$parts        = (array) wp_parse_url( $url );
		$path         = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query        = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$origin       = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$slash        = '/' === substr( $path, -1 ) ? '/' : '';

		// DAT-084: /amp/, /feed/, /embed/ suffixes are aliases of the post.
		$suffixes = (array) apply_filters( 'dpwap_ai_mapping_strip_suffixes', self::DEFAULT_SUFFIX );
		foreach ( $suffixes as $sfx ) {
			$sfx = trim( (string) $sfx, '/' );
			if ( '' !== $sfx && 1 === preg_match( '#^(.+)/' . preg_quote( $sfx, '#' ) . '/?$#', $path, $m ) ) {
				$path = $m[1] . $slash;
				break;
			}
		}

		// DAT-088: a language directory resolves through the language plugin before step 1.
		$lang_hint = '';
		if ( function_exists( 'pll_languages_list' ) ) {
			$slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
			if ( 1 === preg_match( '#^/([^/]+)(/.*)$#', $path, $m ) && in_array( $m[1], $slugs, true ) ) {
				$lang_hint = $m[1];
				$path      = $m[2];
			}
		}

		// DAT-084: trailing page number of a paginated single post.
		$page_n = 0;
		$base   = $path;
		if ( 1 === preg_match( '#^(/.+?)/(\d+)/?$#', $path, $m ) ) {
			$page_n = (int) $m[2];
			$base   = $m[1] . $slash;
		}
		$lookup = $origin . $path . $query;
		$slug   = basename( untrailingslashit( $path ) );

		// DAT-085: two public posts sharing a single-segment path.
		if ( '' === $query && '' !== $slug && 0 === $page_n && false === strpos( trim( $path, '/' ), '/' ) ) {
			$ids = get_posts(
				array(
					'name'        => $slug,
					'post_type'   => self::public_types(),
					'post_status' => 'publish',
					'fields'      => 'ids',
					'numberposts' => 5,
					'orderby'     => 'ID',
					'order'       => 'ASC',
				)
			);
			if ( count( $ids ) > 1 ) {
				$this->debug( 'ambiguous' );
				$r               = self::result( 'ambiguous', 'path' );
				$r['candidates'] = array_map( 'intval', $ids );
				return $r;
			}
		}

		// Step 1.
		$id       = (int) url_to_postid( $lookup );
		$resolver = 'url_to_postid';
		if ( $id > 0 && $page_n > 0 ) {
			$p = get_post( $id );
			if ( $p instanceof \WP_Post && untrailingslashit( (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ) ) !== untrailingslashit( $path ) ) {
				$pages = substr_count( (string) $p->post_content, '<!--nextpage-->' ) + 1;
				if ( $page_n > $pages ) {
					$this->debug( 'bad_page_number' );
					return self::result( 'unmapped', 'url_to_postid' );
				}
				$lookup = $origin . $base . $query;
			}
		}
		// Step 2.
		if ( 0 === $id && '' === $query && '/' !== $path ) {
			$page = get_page_by_path( trim( $path, '/' ), OBJECT, self::public_types() );
			if ( $page instanceof \WP_Post ) {
				$id       = (int) $page->ID;
				$resolver = 'path';
			}
		}
		// DAT-087 filter between steps 2 and 3.
		if ( 0 === $id ) {
			$f = apply_filters( 'dpwap_ai_resolve_url', null, $url );
			if ( is_numeric( $f ) && (int) $f > 0 ) {
				$id       = (int) $f;
				$resolver = 'filter';
			}
		}
		if ( $id > 0 ) {
			return $this->finish_post( $id, $lookup, $resolver, 'mapped', $lang_hint, $hops );
		}

		// Step 3: front page and posts page.
		if ( '/' === $path && '' === $query ) {
			$front = (int) get_option( 'page_on_front' );
			if ( 'page' === get_option( 'show_on_front' ) && $front > 0 ) {
				return $this->finish_post( $front, $lookup, 'front_page', 'mapped', $lang_hint, $hops );
			}
			$this->debug( 'home_archive' );
			return self::result( 'archive', 'front_page' );
		}

		// Step 4: old slug (core old-slug redirect source).
		if ( '' !== $slug && '' === $query ) {
			$ids = get_posts(
				array(
					'post_type'   => self::public_types(),
					'post_status' => 'publish',
					'fields'      => 'ids',
					'numberposts' => 2,
					'meta_key'    => '_wp_old_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- DAT-082 step 4 is defined on this postmeta; bounded to 2 rows
					'meta_value'  => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- DAT-082 step 4 is defined on this postmeta; bounded to 2 rows
				)
			);
			if ( 1 === count( $ids ) ) {
				return $this->finish_post( (int) $ids[0], $lookup, 'old_slug', 'redirect', $lang_hint, $hops );
			}
		}

		// Step 5: redirect plugins through the filter.
		$target = apply_filters( 'dpwap_ai_resolve_redirect', null, $url );
		if ( is_string( $target ) && '' !== $target ) {
			$n = $this->normalizer->normalise( $target );
			if ( 'ok' !== $n['status'] ) {
				$this->debug( 'redirect_offsite' );
				return self::result( 'unmapped', 'redirect_plugin' );
			}
			if ( isset( $seen[ $n['url'] ] ) || $hops + 1 > self::MAX_HOPS ) {
				$this->debug( 'redirect_loop' );
				$r                  = self::result( 'ambiguous', 'redirect_plugin' );
				$r['redirect_hops'] = min( 255, $hops + 1 );
				return $r;
			}
			$r = $this->resolve_url( $n['url'], $hops + 1, $seen );
			if ( $r['post_id'] > 0 && in_array( $r['status'], array( 'mapped', 'redirect' ), true ) ) {
				$r['status']        = 'redirect';
				$r['resolver']      = 'redirect_plugin';
				$r['redirect_hops'] = max( $hops + 1, (int) $r['redirect_hops'] );
			}
			return $r;
		}

		// Step 6: archives.
		if ( $this->is_archive_path( $path ) ) {
			$this->debug( 'archive' );
			return self::result( 'archive', '' );
		}
		$this->debug( 'unmapped' );
		return self::result( 'unmapped', '' );
	}

	/**
	 * Post found: status checks, canonical rules (DAT-083) and languages (DAT-088).
	 *
	 * @param int    $id        Post id.
	 * @param string $lookup    URL compared with the permalink.
	 * @param string $resolver  Resolver.
	 * @param string $status    mapped|redirect.
	 * @param string $lang_hint Language from the URL directory.
	 * @param int    $hops      Hops.
	 * @return array
	 */
	private function finish_post( int $id, string $lookup, string $resolver, string $status, string $lang_hint, int $hops ): array {
		$p = get_post( $id );
		if ( ! $p instanceof \WP_Post || 'publish' !== $p->post_status ) {
			$this->debug( 'not_published' );
			return self::result( 'unmapped', $resolver );
		}
		if ( 'attachment' === $p->post_type ) {
			$r               = self::result( 'unmapped', $resolver );
			$r['candidates'] = array( $id );
			return $r;
		}
		if ( (int) get_option( 'page_for_posts' ) === $id ) {
			return self::result( 'archive', 'front_page' );
		}
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $id ) {
			$resolver = 'front_page';
		}
		// Language directory: follow the translation in that language.
		if ( '' !== $lang_hint && function_exists( 'pll_get_post_language' ) && (string) pll_get_post_language( $id ) !== $lang_hint && function_exists( 'pll_get_post_translations' ) ) {
			$tr = (array) pll_get_post_translations( $id );
			if ( isset( $tr[ $lang_hint ] ) && (int) $tr[ $lang_hint ] > 0 ) {
				$id = (int) $tr[ $lang_hint ];
			}
		}
		$perma     = $this->normalizer->normalise( (string) get_permalink( $id ) );
		$canonical = 'ok' === $perma['status'] ? $perma['url'] : '';
		foreach ( self::SEO_CANONICAL as $key ) {
			$meta = trim( (string) get_post_meta( $id, $key, true ) );
			if ( '' === $meta ) {
				continue;
			}
			$cn = $this->normalizer->normalise( $meta );
			if ( 'foreign' === $cn['status'] ) {
				$r                   = self::result( 'external_canonical', 'canonical', $id );
				$r['canonical_hash'] = Hasher::url_hash( strtolower( $meta ) );
				return $this->with_lang( $r );
			}
			if ( 'ok' === $cn['status'] && $cn['url'] !== $canonical ) {
				$cid = (int) url_to_postid( $cn['url'] );
				if ( $cid > 0 && $cid !== $id ) {
					$id        = $cid;
					$status    = 'redirect';
					$resolver  = 'canonical';
					$canonical = $cn['url'];
				}
			}
			break;
		}
		$req = $this->normalizer->normalise( $lookup );
		if ( 'mapped' === $status && '' !== $canonical && 'ok' === $req['status'] && $req['url'] !== $canonical && '' === $lang_hint ) {
			$status = 'redirect';
		}
		$r                   = self::result( $status, $resolver, $id );
		$r['redirect_hops']  = $hops;
		$r['canonical_hash'] = '' === $canonical ? null : Hasher::url_hash( $canonical );
		$this->debug( $status );
		return $this->with_lang( $r );
	}

	/**
	 * Adds lang and translation_group (Polylang, WPML; VERIFY names on current releases).
	 *
	 * @param array $r Result.
	 * @return array
	 */
	private function with_lang( array $r ): array {
		$id = (int) $r['post_id'];
		if ( $id <= 0 ) {
			return $r;
		}
		if ( function_exists( 'pll_get_post_language' ) ) {
			$r['lang'] = substr( (string) pll_get_post_language( $id ), 0, 20 );
			if ( function_exists( 'pll_get_post_translations' ) ) {
				$ids = array_map( 'intval', array_values( (array) pll_get_post_translations( $id ) ) );
				sort( $ids );
				$r['translation_group'] = array() === $ids ? '' : Hasher::sha1( implode( ',', $ids ) );
			}
			return $r;
		}
		if ( has_filter( 'wpml_post_language_details' ) ) {
			$d         = apply_filters( 'wpml_post_language_details', null, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public filter (DAT-088), read only
			$r['lang'] = is_array( $d ) ? substr( (string) ( $d['language_code'] ?? '' ), 0, 20 ) : '';
			$trid      = apply_filters( 'wpml_element_trid', null, $id, 'post_' . get_post_type( $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public filter (DAT-088), read only
			if ( is_numeric( $trid ) ) {
				$r['translation_group'] = (string) (int) $trid;
			}
		}
		return $r;
	}

	/**
	 * Term, author, date, search and paged archive paths.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private function is_archive_path( string $path ): bool {
		$cat    = trim( (string) get_option( 'category_base' ), '/' );
		$tag    = trim( (string) get_option( 'tag_base' ), '/' );
		$bases  = array( '' === $cat ? 'category' : $cat, '' === $tag ? 'tag' : $tag, 'author', 'search', 'page' );
		$quoted = implode( '|', array_map( 'preg_quote', $bases ) );
		if ( 1 === preg_match( '#^/(?:' . $quoted . ')(/|$)#', $path ) ) {
			return true;
		}
		if ( 1 === preg_match( '#^/\d{4}(/\d{2}){0,2}(/page/\d+)?/?$#', $path ) ) {
			return true;
		}
		return 1 === preg_match( '#/page/\d+/?$#', $path );
	}

	/**
	 * Debug line (step outcome only; never the URL or its query string).
	 *
	 * @param string $what Outcome.
	 * @return void
	 */
	private function debug( string $what ): void {
		if ( null !== $this->logger ) {
			$this->logger->debug(
				'Page resolution: {what}.',
				array(
					'channel' => 'storage',
					'what'    => $what,
				)
			);
		}
	}
}
