<?php
/**
 * Plan-item fingerprints (SRS 03 DAT-062..064, DAT-069; WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Support\Tokenizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Computes fp_exact, fp_topic, tokens ("<lang>|t1 t2 ...", the language travels with the tokens because the
 * discards table has no language column, DAT-069) and a 64-bit SimHash built nibble by nibble
 * (no integer above 15 is ever formed, so 32-bit and 64-bit PHP agree).
 */
final class Fingerprinter {

	public const MAX_TOPIC_TOKENS = 8;
	public const CHANGE_KINDS     = array( 'title_meta', 'add_section', 'rewrite_intro', 'add_faq', 'internal_links', 'refresh_stats', 'merge_into', 'new_article', 'expand', 'other' );

	/**
	 * Plan action => suggestion type.
	 */
	public const TYPE_OF = array(
		'edit'        => 'edit_existing',
		'meta_only'   => 'edit_existing',
		'merge'       => 'merge_redirect',
		'new_post'    => 'new_post',
		'manual_task' => 'manual_task',
	);

	/**
	 * Fingerprints of a plan item (or a provisional item built from a signal).
	 *
	 * @param array  $item Plan item (action, target_post_id, primary_query, working_title, rationale|summary, change_kind).
	 * @param string $lang Language.
	 * @return array{fp_exact: string, fp_topic: string, tokens: string, simhash: string, type: string}
	 */
	public static function for_item( array $item, string $lang ): array {
		$lang       = self::lang( $lang );
		$type       = self::type_for( $item );
		$query      = (string) ( $item['primary_query'] ?? '' );
		$target     = (int) ( $item['target_post_id'] ?? 0 );
		$qtok       = self::norm_tokens( $query, $lang );
		$target_key = $target > 0 ? 'post:' . $target : 'q:' . implode( ' ', $qtok );
		$anchor     = implode( ' ', $qtok );
		$topic      = $qtok;
		sort( $topic, SORT_STRING );
		$topic = array_slice( $topic, 0, self::MAX_TOPIC_TOKENS );
		$title = (string) ( $item['working_title'] ?? '' );
		$words = array_values( array_unique( array_merge( self::norm_tokens( $title, $lang ), $qtok ) ) );
		return array(
			'fp_exact' => sha1( $type . '|' . $target_key . '|' . self::change_kind_for( $item ) . '|' . $anchor ),
			'fp_topic' => array() === $topic ? '' : sha1( implode( ' ', $topic ) ),
			'tokens'   => self::pack_tokens( $lang, $words ),
			'simhash'  => self::simhash( $title . ' ' . (string) ( $item['summary'] ?? ( $item['rationale'] ?? '' ) ) ),
			'type'     => $type,
		);
	}

	/**
	 * Suggestion type of an item.
	 *
	 * @param array $item Item.
	 * @return string
	 */
	public static function type_for( array $item ): string {
		return self::TYPE_OF[ (string) ( $item['action'] ?? '' ) ] ?? (string) ( $item['type'] ?? 'edit_existing' );
	}

	/**
	 * DAT-062 change kind.
	 *
	 * @param array $item Item.
	 * @return string
	 */
	public static function change_kind_for( array $item ): string {
		switch ( (string) ( $item['action'] ?? '' ) ) {
			case 'meta_only':
				return 'title_meta';
			case 'merge':
				return 'merge_into';
			case 'new_post':
				return 'new_article';
			default:
				$k = (string) ( $item['change_kind'] ?? 'other' );
				return in_array( $k, self::CHANGE_KINDS, true ) ? $k : 'other';
		}
	}

	/**
	 * Normalised tokens (NFKC + lower + punctuation stripped; stop words and stem for en only).
	 *
	 * @param string $s    Text.
	 * @param string $lang Language.
	 * @return string[]
	 */
	public static function norm_tokens( string $s, string $lang ): array {
		return Tokenizer::tokens( $s, self::lang( $lang ) );
	}

	/**
	 * "<lang>|tokens" string (max 255 bytes, whole tokens only).
	 *
	 * @param string   $lang  Language.
	 * @param string[] $words Tokens.
	 * @return string
	 */
	public static function pack_tokens( string $lang, array $words ): string {
		$out = $lang . '|';
		foreach ( $words as $w ) {
			$next = $out . ( '|' === substr( $out, -1 ) ? '' : ' ' ) . $w;
			if ( strlen( $next ) > 255 ) {
				break;
			}
			$out = $next;
		}
		return $out;
	}

	/**
	 * Splits a packed tokens string.
	 *
	 * @param string $packed Packed.
	 * @return array{lang: string, tokens: string[]}
	 */
	public static function unpack_tokens( string $packed ): array {
		$parts = explode( '|', $packed, 2 );
		if ( 2 !== count( $parts ) ) {
			return array(
				'lang'   => '',
				'tokens' => array_values( array_filter( explode( ' ', $packed ) ) ),
			);
		}
		return array(
			'lang'   => $parts[0],
			'tokens' => array_values( array_filter( explode( ' ', $parts[1] ) ) ),
		);
	}

	/**
	 * 64-bit SimHash over character 3-grams of normalised text, 16 hex chars.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function simhash( string $text ): string {
		if ( class_exists( '\Normalizer' ) ) {
			$n    = \Normalizer::normalize( $text, \Normalizer::FORM_KC );
			$text = is_string( $n ) ? $n : $text;
		}
		$text  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$text  = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$chars = is_array( $chars ) ? $chars : array();
		$v     = array_fill( 0, 64, 0 );
		$n     = count( $chars );
		if ( 0 === $n ) {
			return str_repeat( '0', 16 );
		}
		$grams = max( 1, $n - 2 );
		for ( $i = 0; $i < $grams; $i++ ) {
			$h = substr( md5( implode( '', array_slice( $chars, $i, 3 ) ) ), 0, 16 );
			for ( $c = 0; $c < 16; $c++ ) {
				$nib = hexdec( $h[ $c ] );
				for ( $b = 0; $b < 4; $b++ ) {
					$v[ $c * 4 + $b ] += ( ( $nib >> ( 3 - $b ) ) & 1 ) ? 1 : -1;
				}
			}
		}
		$out = '';
		for ( $c = 0; $c < 16; $c++ ) {
			$nib = 0;
			for ( $b = 0; $b < 4; $b++ ) {
				$nib = ( $nib << 1 ) | ( $v[ $c * 4 + $b ] > 0 ? 1 : 0 );
			}
			$out .= dechex( $nib );
		}
		return $out;
	}

	/**
	 * Hamming distance of two 16-hex SimHashes (64 when malformed).
	 *
	 * @param string $a Hash.
	 * @param string $b Hash.
	 * @return int
	 */
	public static function hamming( string $a, string $b ): int {
		if ( 1 !== preg_match( '/^[0-9a-f]{16}$/', $a ) || 1 !== preg_match( '/^[0-9a-f]{16}$/', $b ) ) {
			return 64;
		}
		$d = 0;
		for ( $i = 0; $i < 16; $i++ ) {
			$x  = hexdec( $a[ $i ] ) ^ hexdec( $b[ $i ] );
			$d += ( $x & 1 ) + ( ( $x >> 1 ) & 1 ) + ( ( $x >> 2 ) & 1 ) + ( ( $x >> 3 ) & 1 );
		}
		return $d;
	}

	/**
	 * Normalised language key ('' and default => en).
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function lang( string $lang ): string {
		$lang = strtolower( trim( $lang ) );
		return '' === $lang || 'default' === $lang ? 'en' : $lang;
	}
}
