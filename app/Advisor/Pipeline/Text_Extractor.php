<?php
/**
 * Safe plain text and the digest body sample (06b PIP-210, PIP-214; SRS 06 PIP-040/041).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never renders blocks, shortcodes or embeds. Word rule (reported): whitespace-separated tokens,
 * except that every Han/Hiragana/Katakana/Thai character counts as one word.
 */
final class Text_Extractor {

	public const HEAD_WORDS      = 900;
	public const TAIL_WORDS      = 150;
	public const LONG_POST       = 3000;
	public const LONG_HEAD_WORDS = 400;
	public const SECTION_WORDS   = 60;
	public const MAX_SECTIONS    = 25;
	public const GAP             = '[...]';

	/**
	 * Plain text of saved HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( string $html ): string {
		return Block_Index::plain( $html );
	}

	/**
	 * Plain text of a post (block or classic) from its leaf index.
	 *
	 * @param \WP_Post $p Post.
	 * @return string
	 */
	public static function post_text( \WP_Post $p ): string {
		$parts = array();
		foreach ( Block_Index::build( $p ) as $leaf ) {
			if ( '' !== $leaf['text'] ) {
				$parts[] = $leaf['text'];
			}
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * Words (Unicode-aware; CJK/Thai per character).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function words( string $text ): array {
		preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]|[^\s\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]+/u', $text, $m );
		return $m[0];
	}

	/**
	 * Digest body: <= 3,000 words: first 900 + [...] + last 150; longer: first 400, then each H2
	 * heading with the first 60 words of its section (max 25), then [...] + last 150.
	 *
	 * @param string $text     Plain text.
	 * @param array  $headings [{level, text}].
	 * @return string
	 */
	public static function digest_body( string $text, array $headings ): string {
		$w = self::words( $text );
		$n = count( $w );
		if ( $n <= self::LONG_POST ) {
			if ( $n <= self::HEAD_WORDS + self::TAIL_WORDS ) {
				return implode( ' ', $w );
			}
			return implode( ' ', array_slice( $w, 0, self::HEAD_WORDS ) ) . ' ' . self::GAP . ' ' . implode( ' ', array_slice( $w, -self::TAIL_WORDS ) );
		}
		$out   = array( implode( ' ', array_slice( $w, 0, self::LONG_HEAD_WORDS ) ) );
		$pos   = 0;
		$count = 0;
		foreach ( $headings as $h ) {
			if ( 2 !== (int) ( $h['level'] ?? 0 ) || $count >= self::MAX_SECTIONS ) {
				continue;
			}
			$hw = self::words( (string) $h['text'] );
			$at = self::find( $w, $hw, $pos );
			if ( $at < 0 ) {
				continue;
			}
			$start = $at + count( $hw );
			$out[] = implode( ' ', $hw ) . "\n" . implode( ' ', array_slice( $w, $start, self::SECTION_WORDS ) );
			$pos   = $start;
			++$count;
		}
		$out[] = self::GAP . ' ' . implode( ' ', array_slice( $w, -self::TAIL_WORDS ) );
		return implode( "\n\n", $out );
	}

	/**
	 * First / last N words.
	 *
	 * @param string $text Text.
	 * @param int    $n    Words (negative = from the end).
	 * @return string
	 */
	public static function slice( string $text, int $n ): string {
		$w = self::words( $text );
		return implode( ' ', $n >= 0 ? array_slice( $w, 0, $n ) : array_slice( $w, $n ) );
	}

	/**
	 * Index of a word sequence at or after $from (-1 when absent).
	 *
	 * @param string[] $hay    Words.
	 * @param string[] $needle Words.
	 * @param int      $from   Start.
	 * @return int
	 */
	private static function find( array $hay, array $needle, int $from ): int {
		$k = count( $needle );
		if ( 0 === $k ) {
			return -1;
		}
		$n = count( $hay );
		for ( $i = $from; $i + $k <= $n; $i++ ) {
			if ( array_slice( $hay, $i, $k ) === $needle ) {
				return $i;
			}
		}
		return -1;
	}
}
