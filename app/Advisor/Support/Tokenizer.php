<?php
/**
 * Shared tokeniser for signals and fingerprints (SRS 03 DAT-063, SRS 04 GOO-093; A-10-9).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic: lower-case, NFKC (when ext-intl exists), punctuation stripped, English stopwords
 * removed and light English suffix stemming; other languages are not stemmed in v1.
 * WP-13's Fingerprinter must reuse this class (one tokeniser).
 */
final class Tokenizer {

	public const STOPWORDS = array( 'a', 'about', 'above', 'after', 'again', 'against', 'all', 'am', 'an', 'and', 'any', 'are', 'as', 'at', 'be', 'because', 'been', 'before', 'being', 'below', 'between', 'both', 'but', 'by', 'can', 'did', 'do', 'does', 'doing', 'down', 'during', 'each', 'few', 'for', 'from', 'further', 'had', 'has', 'have', 'having', 'he', 'her', 'here', 'hers', 'him', 'his', 'how', 'i', 'if', 'in', 'into', 'is', 'it', 'its', 'itself', 'just', 'me', 'more', 'most', 'my', 'no', 'nor', 'not', 'now', 'of', 'off', 'on', 'once', 'only', 'or', 'other', 'our', 'ours', 'out', 'over', 'own', 'same', 'she', 'should', 'so', 'some', 'such', 'than', 'that', 'the', 'their', 'theirs', 'them', 'then', 'there', 'these', 'they', 'this', 'those', 'through', 'to', 'too', 'under', 'until', 'up', 'very', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'while', 'who', 'whom', 'why', 'will', 'with', 'you', 'your', 'yours' );

	/**
	 * Unique tokens in first-seen order.
	 *
	 * @param string $s    Text.
	 * @param string $lang Language code ('' or 'en' => English rules).
	 * @return string[]
	 */
	public static function tokens( string $s, string $lang = 'en' ): array {
		if ( class_exists( '\Normalizer' ) ) {
			$n = \Normalizer::normalize( $s, \Normalizer::FORM_KC );
			$s = is_string( $n ) ? $n : $s;
		}
		$s       = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s       = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		$english = '' === $lang || 0 === strpos( strtolower( $lang ), 'en' );
		$out     = array();
		foreach ( preg_split( '/\s+/', trim( $s ) ) as $t ) {
			if ( '' === $t ) {
				continue;
			}
			if ( $english ) {
				if ( in_array( $t, self::STOPWORDS, true ) ) {
					continue;
				}
				$t = self::stem( $t );
			}
			$out[ $t ] = true;
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Light English suffix stemming (Snowball-like, a few rules only).
	 *
	 * @param string $t Lower-case token.
	 * @return string
	 */
	public static function stem( string $t ): string {
		$len = strlen( $t );
		if ( $len <= 3 || preg_match( '/\d/', $t ) ) {
			return $t;
		}
		if ( 'sses' === substr( $t, -4 ) ) {
			return substr( $t, 0, -2 );
		}
		if ( 'ies' === substr( $t, -3 ) && $len > 4 ) {
			return substr( $t, 0, -3 ) . 'y';
		}
		if ( 'ing' === substr( $t, -3 ) && $len > 5 ) {
			return substr( $t, 0, -3 );
		}
		if ( 'ed' === substr( $t, -2 ) && $len > 4 ) {
			return substr( $t, 0, -2 );
		}
		if ( 's' === substr( $t, -1 ) && 'ss' !== substr( $t, -2 ) && 'us' !== substr( $t, -2 ) ) {
			return substr( $t, 0, -1 );
		}
		return $t;
	}

	/**
	 * Share of $a's tokens that also appear in $b (0..1; 0 when $a is empty).
	 *
	 * @param string[] $a Tokens.
	 * @param string[] $b Tokens.
	 * @return float
	 */
	public static function overlap( array $a, array $b ): float {
		if ( array() === $a ) {
			return 0.0;
		}
		return count( array_intersect( $a, $b ) ) / count( $a );
	}

	/**
	 * Jaccard similarity of two token sets (0..1).
	 *
	 * @param string[] $a Tokens.
	 * @param string[] $b Tokens.
	 * @return float
	 */
	public static function jaccard( array $a, array $b ): float {
		$union = count( array_unique( array_merge( $a, $b ) ) );
		return 0 === $union ? 0.0 : count( array_intersect( $a, $b ) ) / $union;
	}
}
