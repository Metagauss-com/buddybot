<?php
/**
 * POST_BLOCKS rendering for the edit stage (SRS 06b 2.1, PIP-211..214; A-14-2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Support\Tokenizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lines `[n|hash|name] text`, n = position in the Block_Index leaf list (the schema's integer
 * block_index; PHP maps n -> {path, hash}). Up to 2,500 words every leaf is in full. Above that the
 * post is cut into sections (a heading starts a section); the top 5 sections by BM25 against the
 * opportunity queries (the one Tokenizer) are in full and every other leaf is a stub
 * `[n|hash|name] first 80 chars...`. Read-only leaves show `(not editable)` and their KEEP token.
 * Above 15,000 words, or at payload level titles_urls_metrics, no body ops are allowed (meta,
 * link and alt only, PIP-214 / NFR-040).
 */
final class Post_Blocks {

	public const FULL_WORDS = 2500;
	public const META_WORDS = 15000;
	public const TOP        = 5;
	public const STUB       = 80;

	/**
	 * Renders a post.
	 *
	 * @param \WP_Post $post    Post.
	 * @param string[] $queries Opportunity queries.
	 * @param string   $level   Consent payload level.
	 * @param int[]    $only    Section numbers to send in full (split jobs); [] = top 5.
	 * @return array{text:string,leaf_map:array,words:int,mode:string,body_ops:bool,sections:int[],all_sections:int[]}
	 */
	public static function render( \WP_Post $post, array $queries, string $level = 'excerpts', array $only = array() ): array {
		$leaves = Block_Index::build( $post );
		$words  = count( Text_Extractor::words( Text_Extractor::post_text( $post ) ) );
		$mode   = 'full';
		if ( 'titles_urls_metrics' === $level ) {
			$mode = 'withheld';
		} elseif ( $words > self::META_WORDS ) {
			$mode = 'meta_only';
		} elseif ( $words > self::FULL_WORDS ) {
			$mode = 'sections';
		}
		$sec   = self::sections( $leaves );
		$top   = 'sections' === $mode || 'meta_only' === $mode ? self::top_sections( $leaves, $sec, $queries ) : array();
		$full  = array() !== $only ? $only : ( 'sections' === $mode ? $top : array() );
		$lines = array();
		$map   = array();
		foreach ( $leaves as $n => $leaf ) {
			$head = '[' . $n . '|' . $leaf['hash'] . '|' . $leaf['name'] . ']';
			$stub = false;
			if ( empty( $leaf['editable'] ) ) {
				$line = $head . ' (not editable)' . ( '' === $leaf['keep'] ? '' : ' ' . $leaf['keep'] );
			} elseif ( 'withheld' === $mode ) {
				$line = $head . ' (text not shared)';
				$stub = true;
			} elseif ( 'full' === $mode || in_array( $sec[ $n ], $full, true ) ) {
				$line = $head . ' ' . str_replace( "\n", ' ', (string) $leaf['text'] );
			} else {
				$stub = true;
				$line = $head . ' ' . mb_substr( str_replace( "\n", ' ', (string) $leaf['text'] ), 0, self::STUB ) . '...';
			}
			$lines[]   = $line;
			$map[ $n ] = $leaf + array(
				'stub'    => $stub,
				'section' => $sec[ $n ],
			);
		}
		$note = '';
		if ( 'sections' === $mode ) {
			$note = "Lines ending in ... are stubs: only stub headings may be targeted.\n";
		}
		return array(
			'text'         => $note . implode( "\n", $lines ),
			'leaf_map'     => $map,
			'words'        => $words,
			'mode'         => $mode,
			'body_ops'     => in_array( $mode, array( 'full', 'sections' ), true ),
			'sections'     => $full,
			'all_sections' => $top,
		);
	}

	/**
	 * Section number of every leaf (0 = before the first heading).
	 *
	 * @param array $leaves Leaves.
	 * @return int[]
	 */
	public static function sections( array $leaves ): array {
		$out = array();
		$s   = 0;
		foreach ( $leaves as $n => $leaf ) {
			if ( (int) ( $leaf['level'] ?? 0 ) >= 2 && (int) $leaf['level'] <= 3 ) {
				++$s;
			}
			$out[ $n ] = $s;
		}
		return $out;
	}

	/**
	 * Top sections by BM25 over the section texts (k1 1.2, b 0.75; presence-based tf from the one Tokenizer, as Related_Finder).
	 *
	 * @param array    $leaves  Leaves.
	 * @param int[]    $sec     Section of each leaf.
	 * @param string[] $queries Queries.
	 * @return int[] Section numbers, best first.
	 */
	public static function top_sections( array $leaves, array $sec, array $queries ): array {
		$docs = array();
		foreach ( $leaves as $n => $leaf ) {
			$docs[ $sec[ $n ] ] = ( $docs[ $sec[ $n ] ] ?? '' ) . ' ' . (string) $leaf['text'];
		}
		$q     = Tokenizer::tokens( implode( ' ', $queries ) );
		$tf    = array();
		$df    = array();
		$total = 0;
		foreach ( $docs as $s => $text ) {
			$toks     = Tokenizer::tokens( $text );
			$tf[ $s ] = array_fill_keys( $toks, 1 );
			$total   += count( $toks );
			foreach ( array_keys( $tf[ $s ] ) as $t ) {
				$df[ $t ] = ( $df[ $t ] ?? 0 ) + 1;
			}
		}
		$n     = max( 1, count( $docs ) );
		$avg   = $total / $n;
		$score = array();
		foreach ( $tf as $s => $counts ) {
			$len = array_sum( $counts );
			$sc  = 0.0;
			foreach ( $q as $t ) {
				$f = (float) ( $counts[ $t ] ?? 0 );
				if ( $f <= 0 ) {
					continue;
				}
				$idf = log( ( $n - $df[ $t ] + 0.5 ) / ( $df[ $t ] + 0.5 ) + 1 );
				$sc += $idf * ( $f * 2.2 ) / ( $f + 1.2 * ( 0.25 + 0.75 * ( $avg > 0 ? $len / $avg : 1 ) ) );
			}
			$score[ $s ] = $sc;
		}
		uksort(
			$score,
			static function ( $a, $b ) use ( $score ) {
				$c = $score[ $b ] <=> $score[ $a ];
				return 0 !== $c ? $c : $a <=> $b;
			}
		);
		return array_slice( array_map( 'intval', array_keys( $score ) ), 0, self::TOP );
	}
}
