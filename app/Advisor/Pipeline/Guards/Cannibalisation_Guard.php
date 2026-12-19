<?php
/**
 * Same-query guard against a second post competing for a query (SRS 06b PIP-219).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Guards;

use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Support\Tokenizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * New posts that an existing ranking post already serves become edits; near-duplicate titles and
 * duplicate primary queries in one run are ignored.
 */
final class Cannibalisation_Guard {

	public const MIN_IMPRESSIONS = 20;
	public const MAX_POSITION    = 30.0;
	public const TITLE_JACCARD   = 0.7;

	/**
	 * W90 pairs reader: () => rows {query, post_id, impressions, position}.
	 *
	 * @var callable|null
	 */
	private $pairs;

	/**
	 * Published titles reader: () => [post_id => title].
	 *
	 * @var callable|null
	 */
	private $titles;

	/**
	 * Memo.
	 *
	 * @var array|null
	 */
	private ?array $by_query = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $pairs  Pairs reader.
	 * @param callable|null $titles Titles reader.
	 */
	public function __construct( ?callable $pairs = null, ?callable $titles = null ) {
		$this->pairs  = $pairs;
		$this->titles = $titles;
	}

	/**
	 * Normalised query key.
	 *
	 * @param string $q    Query.
	 * @param string $lang Language.
	 * @return string
	 */
	public static function key( string $q, string $lang = 'en' ): string {
		$t = Tokenizer::tokens( $q, Fingerprinter::lang( $lang ) );
		sort( $t, SORT_STRING );
		return implode( ' ', $t );
	}

	/**
	 * Best existing post holding the query (>= 20 impressions, weighted position <= 30), or 0.
	 *
	 * @param string $query Query.
	 * @param string $lang  Language.
	 * @return int
	 */
	public function holder( string $query, string $lang = 'en' ): int {
		if ( null === $this->by_query ) {
			$this->by_query = array();
			foreach ( null === $this->pairs ? array() : (array) call_user_func( $this->pairs ) as $r ) {
				$k   = self::key( (string) ( $r['query'] ?? '' ), $lang );
				$pid = (int) ( $r['post_id'] ?? 0 );
				if ( '' === $k || $pid <= 0 ) {
					continue;
				}
				$cur                          = $this->by_query[ $k ][ $pid ] ?? array( 0.0, 0.0 );
				$imp                          = (float) ( $r['impressions'] ?? 0 );
				$this->by_query[ $k ][ $pid ] = array( $cur[0] + $imp, $cur[1] + $imp * (float) ( $r['position'] ?? 0 ) );
			}
		}
		$best = 0;
		$top  = 0.0;
		foreach ( $this->by_query[ self::key( $query, $lang ) ] ?? array() as $pid => $agg ) {
			if ( $agg[0] < self::MIN_IMPRESSIONS || $agg[1] / $agg[0] > self::MAX_POSITION ) {
				continue;
			}
			if ( $agg[0] > $top || ( $agg[0] === $top && $pid < $best ) ) {
				$best = (int) $pid;
				$top  = $agg[0];
			}
		}
		return $best;
	}

	/**
	 * Applies PIP-219 to plan items (or provisional candidate items).
	 *
	 * @param array $items Items (action, target_post_id, primary_query, working_title, priority).
	 * @param array $ctx   {lang}.
	 * @return array{items: array, flags: array}
	 */
	public function apply( array $items, array $ctx ): array {
		$lang   = (string) ( $ctx['lang'] ?? 'en' );
		$flags  = array(
			'converted'       => 0,
			'title_too_close' => 0,
			'duplicate_query' => 0,
		);
		$titles = null === $this->titles ? array() : (array) call_user_func( $this->titles );
		foreach ( $items as $k => $it ) {
			if ( 'new_post' !== ( $it['action'] ?? '' ) ) {
				continue;
			}
			$holder = $this->holder( (string) ( $it['primary_query'] ?? '' ), $lang );
			if ( $holder > 0 ) {
				$items[ $k ]['action']         = 'edit';
				$items[ $k ]['target_post_id'] = $holder;
				$items[ $k ]['guard_flags'][]  = 'cannibal_existing_ranks';
				++$flags['converted'];
				continue;
			}
			$mine = Tokenizer::tokens( (string) ( $it['working_title'] ?? '' ), Fingerprinter::lang( $lang ) );
			foreach ( $titles as $title ) {
				if ( array() !== $mine && Tokenizer::jaccard( $mine, Tokenizer::tokens( (string) $title, Fingerprinter::lang( $lang ) ) ) >= self::TITLE_JACCARD ) {
					$items[ $k ]['action']        = 'ignore';
					$items[ $k ]['skip_reason']   = 'title too close to an existing post';
					$items[ $k ]['guard_flags'][] = 'title_too_close';
					++$flags['title_too_close'];
					break;
				}
			}
		}
		$seen  = array();
		$order = array_keys( $items );
		usort(
			$order,
			static function ( $a, $b ) use ( $items ) {
				return (int) ( $items[ $a ]['priority'] ?? 999 ) <=> (int) ( $items[ $b ]['priority'] ?? 999 );
			}
		);
		foreach ( $order as $k ) {
			if ( 'ignore' === ( $items[ $k ]['action'] ?? '' ) ) {
				continue;
			}
			$q = self::key( (string) ( $items[ $k ]['primary_query'] ?? '' ), $lang );
			if ( '' === $q ) {
				continue;
			}
			if ( isset( $seen[ $q ] ) ) {
				$items[ $k ]['action']        = 'ignore';
				$items[ $k ]['skip_reason']   = 'duplicate query in this run';
				$items[ $k ]['guard_flags'][] = 'duplicate_query';
				++$flags['duplicate_query'];
				continue;
			}
			$seen[ $q ] = true;
		}
		return array(
			'items' => $items,
			'flags' => $flags,
		);
	}
}
