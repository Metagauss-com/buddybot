<?php
/**
 * Measured style statistics (SRS 06 PIP-051).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PHP only, no tokens: sentence and paragraph length, heading density (per 1,000 words), question
 * and exclamation rates, second-person rate (en only). aggregate() takes medians.
 */
final class Style_Stats {

	public const NUMERIC = array( 'avg_sentence_words', 'avg_paragraph_words', 'avg_paragraph_sentences', 'heading_density', 'question_rate', 'exclamation_rate', 'second_person_rate', 'word_count' );

	/**
	 * Stats of one text.
	 *
	 * @param string $text     Paragraphs separated by blank lines.
	 * @param string $lang     Language.
	 * @param array  $headings Headings (strings or {level, text}).
	 * @return array
	 */
	public static function of_text( string $text, string $lang, array $headings ): array {
		$paras     = array_values( array_filter( array_map( 'trim', (array) preg_split( '/\n\s*\n/', $text ) ), 'strlen' ) );
		$reading   = Digest_Facts::reading_stats( $paras, $lang );
		$words     = Text_Extractor::words( implode( ' ', $paras ) );
		$n         = count( $words );
		$sentences = Digest_Facts::sentences( implode( ' ', $paras ) );
		$s         = max( 1, count( $sentences ) );
		$q         = 0;
		$e         = 0;
		foreach ( $sentences as $one ) {
			$end = mb_substr( $one, -1 );
			$q  += in_array( $end, array( '?', '？' ), true ) ? 1 : 0;
			$e  += in_array( $end, array( '!', '！' ), true ) ? 1 : 0;
		}
		$you = 0;
		if ( 'en' === Language::primary( $lang ) ) {
			foreach ( $words as $w ) {
				$you += in_array( strtolower( trim( $w, '.,;:!?"\'()' ) ), array( 'you', 'your', 'yours', "you're" ), true ) ? 1 : 0;
			}
		}
		return array(
			'avg_sentence_words'      => (float) $reading['avg_sentence_words'],
			'avg_paragraph_words'     => (float) $reading['avg_paragraph_words'],
			'avg_paragraph_sentences' => (float) $reading['avg_paragraph_sentences'],
			'heading_density'         => $n > 0 ? round( count( $headings ) * 1000 / $n, 2 ) : 0.0,
			'question_rate'           => round( $q / $s, 3 ),
			'exclamation_rate'        => round( $e / $s, 3 ),
			'second_person_rate'      => $n > 0 ? round( $you / $n, 4 ) : 0.0,
			'word_count'              => $n,
		);
	}

	/**
	 * Medians of per-post stats.
	 *
	 * @param array[] $per_post Stats rows.
	 * @return array
	 */
	public static function aggregate( array $per_post ): array {
		$out = array( 'posts' => count( $per_post ) );
		foreach ( self::NUMERIC as $k ) {
			$out[ $k ] = self::median( array_column( $per_post, $k ) );
		}
		return $out;
	}

	/**
	 * Median of numbers (0 for none).
	 *
	 * @param array $v Values.
	 * @return float
	 */
	public static function median( array $v ): float {
		$v = array_map( 'floatval', $v );
		if ( array() === $v ) {
			return 0.0;
		}
		sort( $v );
		$n = count( $v );
		$m = intdiv( $n, 2 );
		return round( 0 === $n % 2 ? ( $v[ $m - 1 ] + $v[ $m ] ) / 2 : $v[ $m ], 4 );
	}
}
