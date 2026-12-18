<?php
/**
 * Deterministic digest fields computed in PHP (SRS 06 PIP-041; 06b PIP-215, PIP-216).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No tokens: word_count, heading_list, internal_links_out (same-host links through url_to_postid,
 * no HTTP), images, dates, reading_stats (Flesch-style score for en* only), first/last 100 words,
 * thin (< 300 words; a flag only).
 */
final class Digest_Facts {

	public const THIN = 300;

	/**
	 * Facts of a post.
	 *
	 * @param \WP_Post $p     Post.
	 * @param array    $index Block_Index leaves.
	 * @param string   $lang  Language (BCP-47).
	 * @return array
	 */
	public static function compute( \WP_Post $p, array $index, string $lang = 'en' ): array {
		$paras = array();
		foreach ( $index as $leaf ) {
			if ( '' !== $leaf['text'] && 0 === (int) ( $leaf['level'] ?? 0 ) && 0 !== strpos( $leaf['text'], '[[block:' ) ) {
				$paras[] = $leaf['text'];
			}
		}
		$text  = implode( "\n\n", $paras );
		$words = Text_Extractor::words( $text );
		$links = self::internal_links( (string) $p->post_content, (int) $p->ID );
		return array(
			'word_count'         => count( $words ),
			'heading_list'       => array_column( Block_Index::headings( $index ), 'text' ),
			'internal_links_out' => array(
				'count'    => $links['count'],
				'post_ids' => $links['post_ids'],
			),
			'images'             => (int) preg_match_all( '/<img\b/i', (string) $p->post_content ),
			'published_gmt'      => (string) $p->post_date_gmt,
			'modified_gmt'       => (string) $p->post_modified_gmt,
			'reading_stats'      => self::reading_stats( $paras, $lang ),
			'first_100_words'    => implode( ' ', array_slice( $words, 0, 100 ) ),
			'last_100_words'     => implode( ' ', array_slice( $words, -100 ) ),
			'thin'               => count( $words ) < self::THIN,
		);
	}

	/**
	 * Average sentence length (words), paragraph length (sentences and words), Flesch (en only).
	 *
	 * @param string[] $paras Paragraph texts.
	 * @param string   $lang  Language.
	 * @return array
	 */
	public static function reading_stats( array $paras, string $lang ): array {
		$sentences = 0;
		$words     = 0;
		$syll      = 0;
		foreach ( $paras as $para ) {
			$s          = self::sentences( $para );
			$sentences += count( $s );
			foreach ( $s as $sentence ) {
				$w      = Text_Extractor::words( $sentence );
				$words += count( $w );
				foreach ( $w as $word ) {
					$syll += self::syllables( $word );
				}
			}
		}
		$avg_s = $sentences > 0 ? round( $words / $sentences, 2 ) : 0.0;
		$en    = 'en' === Language::primary( $lang );
		return array(
			'avg_sentence_words'      => $avg_s,
			'avg_paragraph_sentences' => count( $paras ) > 0 ? round( $sentences / count( $paras ), 2 ) : 0.0,
			'avg_paragraph_words'     => count( $paras ) > 0 ? round( $words / count( $paras ), 2 ) : 0.0,
			'flesch'                  => $en && $words > 0 && $sentences > 0 ? round( 206.835 - 1.015 * $avg_s - 84.6 * ( $syll / $words ), 1 ) : null,
		);
	}

	/**
	 * Sentences of a text.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function sentences( string $text ): array {
		$parts = preg_split( '/(?<=[.!?。！？])\s+|(?<=[。！？])/u', trim( $text ) );
		return array_values( array_filter( array_map( 'trim', (array) $parts ), 'strlen' ) );
	}

	/**
	 * English syllable estimate (vowel groups).
	 *
	 * @param string $word Word.
	 * @return int
	 */
	public static function syllables( string $word ): int {
		$w = strtolower( (string) preg_replace( '/[^a-z]/i', '', $word ) );
		if ( '' === $w ) {
			return 0;
		}
		$n = (int) preg_match_all( '/[aeiouy]+/', $w );
		if ( strlen( $w ) > 2 && 'e' === substr( $w, -1 ) && $n > 1 ) {
			--$n;
		}
		return max( 1, $n );
	}

	/**
	 * Same-host links in saved content and their post ids (url_to_postid; no HTTP).
	 *
	 * @param string $content Content.
	 * @param int    $own     Own post id.
	 * @return array{count:int,post_ids:int[]}
	 */
	public static function internal_links( string $content, int $own ): array {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$ids  = array();
		$n    = 0;
		if ( preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\']/i', $content, $m ) ) {
			foreach ( $m[1] as $url ) {
				$h = (string) wp_parse_url( $url, PHP_URL_HOST );
				if ( '' !== $h && strtolower( $h ) !== strtolower( $host ) ) {
					continue;
				}
				++$n;
				$id = url_to_postid( $url );
				if ( $id > 0 && $id !== $own ) {
					$ids[] = $id;
				}
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return array(
			'count'    => $n,
			'post_ids' => $ids,
		);
	}
}
