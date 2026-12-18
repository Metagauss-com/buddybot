<?php
/**
 * Token index of published posts: title + H2/H3 (SRS 04 8.4 new-query cluster, search gap).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

use BuddyBot\Advisor\Google\Internal_Signals;
use BuddyBot\Advisor\Support\Tokenizer;

defined( 'ABSPATH' ) || exit;

/**
 * Built lazily in batches of 200 posts, capped at MAX_POSTS; an inverted index answers
 * "best token overlap of these query tokens with any post" without a full scan.
 */
final class Post_Index {

	public const BATCH     = 200;
	public const MAX_POSTS = 20000;
	public const PAGE      = 100;

	/**
	 * Post id => tokens.
	 *
	 * @var array|null
	 */
	private ?array $tokens = null;

	/**
	 * Token => post ids.
	 *
	 * @var array
	 */
	private array $inverted = array();

	/**
	 * Post ids to index (null = all eligible).
	 *
	 * @var int[]|null
	 */
	private ?array $ids;

	/**
	 * Constructor.
	 *
	 * @param int[]|null $ids Post ids (null = all published post types of Internal_Signals).
	 */
	public function __construct( ?array $ids = null ) {
		$this->ids = $ids;
	}

	/**
	 * Indexed post ids.
	 *
	 * @return int[]
	 */
	public function post_ids(): array {
		$this->build();
		return array_keys( (array) $this->tokens );
	}

	/**
	 * Tokens of a post.
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	public function tokens_of( int $post_id ): array {
		$this->build();
		return $this->tokens[ $post_id ] ?? array();
	}

	/**
	 * Best overlap (share of $tokens found) with any allowed post.
	 *
	 * @param string[]   $tokens  Query tokens.
	 * @param int[]|null $allowed Allowed post ids (null = any).
	 * @return float
	 */
	public function best_overlap( array $tokens, ?array $allowed = null ): float {
		$this->build();
		$cand = array();
		foreach ( $tokens as $t ) {
			foreach ( $this->inverted[ $t ] ?? array() as $id ) {
				$cand[ $id ] = true;
			}
		}
		$allow = null === $allowed ? null : array_flip( $allowed );
		$best  = 0.0;
		foreach ( array_keys( $cand ) as $id ) {
			if ( null !== $allow && ! isset( $allow[ $id ] ) ) {
				continue;
			}
			$best = max( $best, Tokenizer::overlap( $tokens, $this->tokens[ $id ] ) );
		}
		return $best;
	}

	/**
	 * Builds the index once.
	 *
	 * @return void
	 */
	private function build(): void {
		if ( null !== $this->tokens ) {
			return;
		}
		$this->tokens = array();
		$ids          = null !== $this->ids ? $this->ids : $this->all_ids();
		foreach ( array_chunk( array_map( 'intval', $ids ), self::BATCH ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			foreach ( $chunk as $id ) {
				$p = get_post( $id );
				if ( ! $p instanceof \WP_Post || ! Internal_Signals::eligible( $p ) ) {
					continue;
				}
				$text = (string) $p->post_title;
				if ( preg_match_all( '#<h[23][^>]*>(.*?)</h[23]>#is', (string) $p->post_content, $m ) ) {
					$text .= ' ' . implode( ' ', $m[1] );
				}
				$tok                 = Tokenizer::tokens( wp_strip_all_tags( $text ) );
				$this->tokens[ $id ] = $tok;
				foreach ( $tok as $t ) {
					$this->inverted[ $t ][] = $id;
				}
			}
		}
	}

	/**
	 * Published post ids of the supported types, newest first, capped.
	 *
	 * @return int[]
	 */
	private function all_ids(): array {
		$types = (array) apply_filters( 'dpwap_ai_supported_post_types', Internal_Signals::POST_TYPES );
		$out   = array();
		$page  = 1;
		do {
			$q    = new \WP_Query(
				array(
					'post_type'              => $types,
					'post_status'            => 'publish',
					'fields'                 => 'ids',
					'posts_per_page'         => self::PAGE,
					'paged'                  => $page,
					'orderby'                => 'ID',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$got  = array_map( 'intval', (array) $q->posts );
			$out  = array_merge( $out, $got );
			$more = count( $got ) === self::PAGE && count( $out ) < self::MAX_POSTS;
			++$page;
		} while ( $more );
		return array_slice( $out, 0, self::MAX_POSTS );
	}
}
