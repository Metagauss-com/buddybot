<?php
/**
 * Internal link allow-list by L# ids (SRS 06b 7, PIP-190..194).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\DigestRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Up to 12 targets: (1) the 8 BM25 neighbours, (2) up to 2 hubs (most clicks plus inbound links in
 * the target's first category), (3) up to 2 low-inbound relevant posts from the rest of the pool.
 * Only published, eligible posts of the same language, never the post itself. The model sees only
 * `L#` ids and text fields; post ids and permalinks stay in PHP. resolve() re-checks publish status,
 * eligibility and filter bbai_link_target_ok before returning a permalink.
 */
final class Link_Target_Builder {

	public const MAX        = 12;
	public const NEIGHBOURS = 8;
	public const HUBS       = 2;
	public const LOW        = 2;
	public const SUMMARY    = 120;

	/**
	 * Digests.
	 *
	 * @var DigestRepository|null
	 */
	private ?DigestRepository $digests;

	/**
	 * L# => post id.
	 *
	 * @var array<string,int>
	 */
	private array $map = array();

	/**
	 * Constructor.
	 *
	 * @param DigestRepository|null $digests Digests (titles, keywords, summaries).
	 */
	public function __construct( ?DigestRepository $digests = null ) {
		$this->digests = $digests;
	}

	/**
	 * Builds the targets for a plan item.
	 *
	 * @param array $item       Plan item (target_post_id, language in `lang`).
	 * @param array $neighbours Ranked pool rows {post_id, search_intent?, inbound_links?, clicks_w0?, category?}; first 8 are the BM25 neighbours.
	 * @return array[] {id, post_id, title, primary_keyword, summary, search_intent, inbound_links, clicks_w0}
	 */
	public function for( array $item, array $neighbours ): array {
		$self = (int) ( $item['target_post_id'] ?? 0 );
		$lang = (string) ( $item['lang'] ?? '' );
		$pool = array();
		foreach ( $neighbours as $row ) {
			$row = is_array( $row ) ? $row : array( 'post_id' => (int) $row );
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( $pid <= 0 || $pid === $self || isset( $pool[ $pid ] ) || ! self::usable( $pid, $lang ) ) {
				continue;
			}
			$pool[ $pid ] = $row;
		}
		$picked = array_slice( array_keys( $pool ), 0, self::NEIGHBOURS );
		$rest   = array_diff_key( $pool, array_flip( $picked ) );
		$cat    = $self > 0 ? self::first_category( $self ) : ( array() === $picked ? 0 : self::first_category( $picked[0] ) );
		$hubs   = array();
		foreach ( $rest as $pid => $row ) {
			if ( $cat > 0 && self::first_category( $pid ) === $cat ) {
				$hubs[ $pid ] = (int) ( $row['clicks_w0'] ?? 0 ) + (int) ( $row['inbound_links'] ?? 0 );
			}
		}
		arsort( $hubs );
		$picked = array_merge( $picked, array_slice( array_keys( $hubs ), 0, self::HUBS ) );
		$rest   = array_diff_key( $pool, array_flip( $picked ) );
		uasort(
			$rest,
			static function ( $a, $b ) {
				return (int) ( $a['inbound_links'] ?? 0 ) <=> (int) ( $b['inbound_links'] ?? 0 );
			}
		);
		$picked    = array_slice( array_merge( $picked, array_slice( array_keys( $rest ), 0, self::LOW ) ), 0, self::MAX );
		$out       = array();
		$this->map = array();
		foreach ( $picked as $i => $pid ) {
			$row              = $pool[ $pid ];
			$d                = null === $this->digests ? null : $this->digests->find( (int) $pid );
			$llm              = is_array( $d['digest_json']['llm'] ?? null ) ? $d['digest_json']['llm'] : array();
			$id               = 'L' . ( $i + 1 );
			$this->map[ $id ] = (int) $pid;
			$out[]            = array(
				'id'              => $id,
				'post_id'         => (int) $pid,
				'title'           => (string) get_the_title( (int) $pid ),
				'primary_keyword' => (string) ( $llm['primary_keyword'] ?? '' ),
				'summary'         => mb_substr( (string) ( $llm['summary'] ?? '' ), 0, self::SUMMARY ),
				'search_intent'   => (string) ( $row['search_intent'] ?? ( $llm['search_intent'] ?? '' ) ),
				'inbound_links'   => (int) ( $row['inbound_links'] ?? 0 ),
				'clicks_w0'       => (int) ( $row['clicks_w0'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Targets as sent to the model (no post ids, no URLs).
	 *
	 * @param array $targets Targets.
	 * @return array[]
	 */
	public static function for_prompt( array $targets ): array {
		$out = array();
		foreach ( $targets as $t ) {
			unset( $t['post_id'] );
			$out[] = $t;
		}
		return $out;
	}

	/**
	 * Restores the id map (job rows carry it between steps).
	 *
	 * @param array $map L# => post id.
	 * @return self
	 */
	public function load( array $map ): self {
		$this->map = array();
		foreach ( $map as $k => $v ) {
			if ( 1 === preg_match( '/^L\d{1,2}$/', (string) $k ) ) {
				$this->map[ (string) $k ] = (int) $v;
			}
		}
		return $this;
	}

	/**
	 * Map L# => post id.
	 *
	 * @return array<string,int>
	 */
	public function map(): array {
		return $this->map;
	}

	/**
	 * Known ids.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->map );
	}

	/**
	 * Post id of an L# id (0 = unknown).
	 *
	 * @param string $lid Id.
	 * @return int
	 */
	public function post_id( string $lid ): int {
		return (int) ( $this->map[ $lid ] ?? 0 );
	}

	/**
	 * Permalink of an L# id after the publish / eligibility / filter re-check (PIP-114, PIP-191).
	 *
	 * @param string $lid Id.
	 * @return string|null
	 */
	public function resolve( string $lid ): ?string {
		$pid = $this->post_id( $lid );
		if ( $pid <= 0 || 'publish' !== get_post_status( $pid ) || ! Eligibility::allowed( $pid ) ) {
			return null;
		}
		if ( ! apply_filters( 'bbai_link_target_ok', true, $pid ) ) {
			return null;
		}
		$url = get_permalink( $pid );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * Writes PHP-resolved hrefs next to data-link ids; unresolvable links lose the anchor element.
	 *
	 * @param string $html HTML or block markup with a[data-link].
	 * @return array{html:string,unresolved:string[]}
	 */
	public function resolve_html( string $html ): array {
		$bad = array();
		$out = preg_replace_callback(
			'/<a data-link="(L\d{1,2})">(.*?)<\/a>/s',
			function ( $m ) use ( &$bad ) {
				$url = $this->resolve( $m[1] );
				if ( null === $url ) {
					$bad[] = $m[1];
					return $m[2];
				}
				return '<a href="' . esc_url( $url ) . '" data-link="' . $m[1] . '">' . $m[2] . '</a>';
			},
			$html
		);
		return array(
			'html'       => is_string( $out ) ? $out : $html,
			'unresolved' => $bad,
		);
	}

	/**
	 * Published, eligible, same language.
	 *
	 * @param int    $pid  Post id.
	 * @param string $lang Language ('' = any).
	 * @return bool
	 */
	private static function usable( int $pid, string $lang ): bool {
		if ( 'publish' !== get_post_status( $pid ) || ! Eligibility::allowed( $pid ) ) {
			return false;
		}
		return '' === $lang || Language::key( Language::of_post( $pid ) ) === Language::key( $lang );
	}

	/**
	 * First category id of a post (0 = none).
	 *
	 * @param int $pid Post id.
	 * @return int
	 */
	private static function first_category( int $pid ): int {
		$cats = wp_get_post_categories( $pid );
		return is_array( $cats ) && array() !== $cats ? (int) min( $cats ) : 0;
	}
}
