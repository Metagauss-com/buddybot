<?php
/**
 * Hash helpers (SRS 03 DAT-016, DAT-030).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fixed-width hex hashes and content normalisation.
 */
final class Hasher {

	/**
	 * SHA-1 hex (40 chars), used for identity/lookup keys.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function sha1( string $s ): string {
		return sha1( $s );
	}

	/**
	 * SHA-256 hex (64 chars), used for content hashes.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function sha256( string $s ): string {
		return hash( 'sha256', $s );
	}

	/**
	 * DAT-030 normalisation: CRLF/CR to LF, trailing whitespace per line removed,
	 * runs of 3+ newlines collapsed to 2, outer whitespace trimmed.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function normalise_content( string $s ): string {
		$s     = str_replace( array( "\r\n", "\r" ), "\n", $s );
		$lines = explode( "\n", $s );
		foreach ( $lines as $i => $line ) {
			$lines[ $i ] = rtrim( $line );
		}
		$s = implode( "\n", $lines );
		$s = (string) preg_replace( "/\n{3,}/", "\n\n", $s );
		return trim( $s );
	}

	/**
	 * Content hash of a post (DAT-030).
	 *
	 * @param string $title   Post title.
	 * @param string $content Post content (stored markup, shortcodes not expanded).
	 * @return string 64 hex chars.
	 */
	public static function content_hash( string $title, string $content ): string {
		$input = $title . "\n" . $content;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the text hashed for a post's content hash (DAT-030).
			 *
			 * @param string $input   Title, newline, content.
			 * @param string $title   Post title.
			 * @param string $content Post content.
			 */
			$input = (string) apply_filters( 'dpwap_ai_content_hash_input', $input, $title, $content );
		}
		return self::sha256( self::normalise_content( $input ) );
	}

	/**
	 * URL hash of an already normalised URL (DAT-080 step 8).
	 *
	 * @param string $normalised_url Output of UrlNormalizer::normalise().
	 * @return string 40 hex chars.
	 */
	public static function url_hash( string $normalised_url ): string {
		return self::sha1( $normalised_url );
	}

	/**
	 * Random UUID v4.
	 *
	 * @return string
	 */
	public static function uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return (string) wp_generate_uuid4();
		}
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		$hex  = bin2hex( $b );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}
}
