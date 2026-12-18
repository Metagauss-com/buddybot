<?php
/**
 * Fact provenance for generated text (SRS 06b PIP-115, PIP-217, TST-174).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds numbers, years, dates, prices, percentages, version strings, quotations and (English only,
 * A-14-7) capitalised multi-word names in new text that do not occur in the sources (original post
 * text, evidence numbers and texts, outline, site facts, neighbour summaries). Numbers match by value
 * (locale separators) or verbatim; 0..10 are always allowed; everything else matches verbatim,
 * case-insensitively. `[[INPUT:id]]`, `[E#]` and `L#` ids are ignored.
 */
final class Number_Guard {

	public const REPAIR_ABOVE = 5;

	public const MONTHS = 'January|February|March|April|May|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec';

	/**
	 * Unknown items.
	 *
	 * @param string $new_text New text (HTML allowed; tags are stripped).
	 * @param array  $sources  Strings and/or numbers.
	 * @param string $lang     Language (proper nouns only for en).
	 * @return array[] {text, kind} kind statistic|date|quote|product_fact|name.
	 */
	public static function unknown( string $new_text, array $sources, string $lang = 'en' ): array {
		$text    = self::plain( $new_text );
		$src_txt = '';
		$values  = array();
		foreach ( $sources as $s ) {
			if ( is_int( $s ) || is_float( $s ) ) {
				$values[] = (float) $s;
				continue;
			}
			if ( is_string( $s ) ) {
				$src_txt .= ' ' . self::plain( $s );
			}
		}
		$src_low = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', $src_txt ) );
		$seps    = Evidence::separators();
		foreach ( self::numbers_in( $src_txt ) as $tok ) {
			$v = Evidence::parse_number( $tok, $seps );
			if ( null !== $v ) {
				$values[] = $v;
			}
		}
		$out   = array();
		$rules = array(
			array( '/[\x{201C}"]([^\x{201D}"]{12,300})[\x{201D}"]/u', 'quote' ),
			array( '/\bv?\d+\.\d+\.\d+(?:\.\d+)*\b|\bv\d+(?:\.\d+)?\b/i', 'product_fact' ),
			array( '/(?:[$\x{20AC}\x{00A3}\x{00A5}]\s?\d[\d.,]*)|(?:\b\d[\d.,]*\s?(?:USD|EUR|GBP|dollars|euros|pounds)\b)/u', 'statistic' ),
			array( '/\b\d+(?:[.,]\d+)?\s?(?:%|percent\b)/u', 'statistic' ),
			array( '/\b(?:' . self::MONTHS . ')\.?\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?\b|\b\d{1,2}\s+(?:' . self::MONTHS . ')(?:\s+\d{4})?\b/u', 'date' ),
			array( '/\b(?:1[89]\d{2}|20\d{2})\b/', 'date' ),
			array( '/\d+(?:[.,\x{00A0}\x{202F}]\d+)*/u', 'statistic' ),
		);
		foreach ( $rules as $rule ) {
			if ( ! preg_match_all( $rule[0], $text, $m ) ) {
				continue;
			}
			foreach ( $m[0] as $hit ) {
				$text = self::blank( $text, $hit );
				if ( ! self::covered( $hit, $rule[1], $src_low, $values, $seps ) ) {
					$out[ $rule[1] . '|' . $hit ] = array(
						'text' => trim( $hit ),
						'kind' => $rule[1],
					);
				}
			}
		}
		if ( 'en' === Fingerprinter::lang( $lang ) ) {
			foreach ( self::names( $text ) as $name ) {
				if ( false === strpos( $src_low, mb_strtolower( $name ) ) ) {
					$out[ 'name|' . $name ] = array(
						'text' => $name,
						'kind' => 'name',
					);
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Plain text without placeholders.
	 *
	 * @param string $s Text or HTML.
	 * @return string
	 */
	public static function plain( string $s ): string {
		$s = (string) preg_replace( '/\[\[(INPUT|KEEP):[^\]]*\]\]|\[E\d+\]|\bL\d{1,2}\b/', ' ', $s );
		$s = (string) preg_replace( '#</(p|li|h[1-6]|tr|td|th|blockquote)>#i', '$0 ', $s );
		return html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Number tokens of a text.
	 *
	 * @param string $s Text.
	 * @return string[]
	 */
	private static function numbers_in( string $s ): array {
		return preg_match_all( '/\d+(?:[.,\x{00A0}\x{202F}]\d+)*/u', $s, $m ) ? $m[0] : array();
	}

	/**
	 * Whether a hit is backed by the sources.
	 *
	 * @param string  $hit    Hit.
	 * @param string  $kind   Kind.
	 * @param string  $src    Lower-cased source text.
	 * @param float[] $values Source numbers.
	 * @param array   $seps   Separators.
	 * @return bool
	 */
	private static function covered( string $hit, string $kind, string $src, array $values, array $seps ): bool {
		$low = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $hit ) ) );
		if ( '' !== $low && false !== strpos( $src, $low ) ) {
			return true;
		}
		if ( in_array( $kind, array( 'quote', 'product_fact', 'date' ), true ) && ! preg_match( '/^\d{4}$/', trim( $hit ) ) ) {
			return false;
		}
		$nums = self::numbers_in( $hit );
		if ( array() === $nums ) {
			return true;
		}
		foreach ( $nums as $tok ) {
			$v = Evidence::parse_number( $tok, $seps );
			if ( null === $v ) {
				continue;
			}
			if ( 'statistic' === $kind && $v >= 0 && $v <= 10 && false === strpos( $hit, '%' ) && 1 === count( $nums ) && ! preg_match( '/[$\x{20AC}\x{00A3}\x{00A5}]/u', $hit ) ) {
				return true;
			}
			$ok = false;
			foreach ( $values as $a ) {
				if ( abs( $a - $v ) < 0.0001 ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Capitalised multi-word names (English heuristic); a sentence-initial first word is dropped.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function names( string $text ): array {
		$out = array();
		if ( ! preg_match_all( '/(^|[.!?:]\s+|\s)([A-Z][a-z]+(?:\s+[A-Z][a-z]+)+)/u', $text, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		foreach ( $m as $hit ) {
			$words = preg_split( '/\s+/', trim( $hit[2] ) );
			if ( '' === $hit[1] || 1 === preg_match( '/[.!?:]/', $hit[1] ) ) {
				array_shift( $words );
			}
			if ( count( $words ) >= 2 ) {
				$out[] = implode( ' ', $words );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Removes the first occurrence of a hit so later rules do not count it again.
	 *
	 * @param string $text Text.
	 * @param string $hit  Hit.
	 * @return string
	 */
	private static function blank( string $text, string $hit ): string {
		$pos = strpos( $text, $hit );
		return false === $pos ? $text : substr( $text, 0, $pos ) . str_repeat( ' ', strlen( $hit ) ) . substr( $text, $pos + strlen( $hit ) );
	}
}
