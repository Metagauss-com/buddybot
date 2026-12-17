<?php
/**
 * Internal WordPress signals (SRS 04 7.2, GOO-076; A-09-9: computed on demand, stored nowhere).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Google;

use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Zero network. Excludes drafts, private, password-protected, excluded and unsupported posts.
 */
final class Internal_Signals {

	public const BATCH      = 200;
	public const TIME_BOX   = 5.0;
	public const POST_TYPES = array( 'post', 'page' );

	/**
	 * Time box in seconds for the inbound-link scan.
	 *
	 * @var float
	 */
	private float $time_box;

	/**
	 * Constructor.
	 *
	 * @param float $time_box Seconds.
	 */
	public function __construct( float $time_box = self::TIME_BOX ) {
		$this->time_box = $time_box;
	}

	/**
	 * Whether a post is eligible.
	 *
	 * @param \WP_Post $p Post.
	 * @return bool
	 */
	public static function eligible( \WP_Post $p ): bool {
		$types = apply_filters( 'dpwap_ai_supported_post_types', self::POST_TYPES );
		if ( 'publish' !== $p->post_status || '' !== (string) $p->post_password || ! in_array( $p->post_type, (array) $types, true ) ) {
			return false;
		}
		if ( '' !== (string) get_post_meta( $p->ID, Options::POST_META_EXCLUDE, true ) ) {
			return false;
		}
		return ! (bool) apply_filters( 'dpwap_ai_exclude_post', false, (int) $p->ID );
	}

	/**
	 * Signals per eligible post id; key `_partial` true when the inbound scan ran out of time.
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array
	 */
	public function collect( array $post_ids ): array {
		$out  = array();
		$urls = array();
		$now  = Clock::now();
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $id ) {
			$p = get_post( $id );
			if ( ! $p instanceof \WP_Post || ! self::eligible( $p ) ) {
				continue;
			}
			$content = (string) $p->post_content;
			$text    = wp_strip_all_tags( $content );
			$home    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$links   = preg_match_all( '#<a\s[^>]*href=["\']([^"\']+)#i', $content, $m ) ? $m[1] : array();
			$outb    = 0;
			foreach ( $links as $l ) {
				$h = (string) wp_parse_url( $l, PHP_URL_HOST );
				if ( '' !== $h && strtolower( $h ) !== strtolower( $home ) ) {
					++$outb;
				}
			}
			$last        = get_comments(
				array(
					'post_id' => $id,
					'status'  => 'approve',
					'number'  => 1,
					'orderby' => 'comment_date_gmt',
					'order'   => 'DESC',
				)
			);
			$terms       = wp_get_post_terms( $id, get_object_taxonomies( $p->post_type ), array( 'fields' => 'names' ) );
			$out[ $id ]  = array(
				'age_days'         => (int) floor( ( $now - (int) strtotime( $p->post_date_gmt . ' UTC' ) ) / DAY_IN_SECONDS ),
				'modified_days'    => (int) floor( ( $now - (int) strtotime( $p->post_modified_gmt . ' UTC' ) ) / DAY_IN_SECONDS ),
				'words'            => str_word_count( $text ),
				'headings'         => (int) preg_match_all( '#<h[2-6][\s>]#i', $content ),
				'images'           => (int) preg_match_all( '#<img\s#i', $content ),
				'inbound_links'    => 0,
				'outbound_links'   => $outb,
				'comments'         => (int) $p->comment_count,
				'last_comment_gmt' => isset( $last[0] ) ? (string) $last[0]->comment_date_gmt : '',
				'terms'            => is_array( $terms ) ? array_values( $terms ) : array(),
			);
			$urls[ $id ] = untrailingslashit( (string) get_permalink( $id ) );
		}
		if ( array() === $out ) {
			return $out;
		}
		$out['_partial'] = ! $this->count_inbound( $out, $urls );
		return $out;
	}

	/**
	 * One bounded scan of published content for links to the given posts.
	 *
	 * @param array $out  Signals (by reference).
	 * @param array $urls id => permalink.
	 * @return bool True when the scan finished.
	 */
	private function count_inbound( array &$out, array $urls ): bool {
		$start = microtime( true );
		$paged = 1;
		$types = (array) apply_filters( 'dpwap_ai_supported_post_types', self::POST_TYPES );
		while ( true ) {
			if ( microtime( true ) - $start > $this->time_box ) {
				return false;
			}
			$posts = get_posts(
				array(
					'post_type'        => $types,
					'post_status'      => 'publish',
					'posts_per_page'   => self::BATCH,
					'paged'            => $paged,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true,
					'no_found_rows'    => true,
				)
			);
			if ( array() === $posts ) {
				return true;
			}
			foreach ( $posts as $src ) {
				foreach ( $urls as $id => $url ) {
					if ( (int) $src->ID !== (int) $id && '' !== $url && ( false !== strpos( $src->post_content, $url . '/' ) || false !== strpos( $src->post_content, $url . '"' ) || false !== strpos( $src->post_content, $url . "'" ) ) ) {
						++$out[ $id ]['inbound_links'];
					}
				}
			}
			if ( count( $posts ) < self::BATCH ) {
				return true;
			}
			++$paged;
		}
	}
}
