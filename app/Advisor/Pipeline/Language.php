<?php
/**
 * Post language, mismatch rule and per-script token factor (SRS 06 PIP-014, PIP-203, PIP-216).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order: WPML (`wpml_post_language_details` filter) / Polylang (`pll_get_post_language`), both
 * VERIFY; then the stored digest language; then get_locale() as BCP-47.
 */
final class Language {

	/**
	 * Language plugin language of a post ('' when no language plugin answers).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function plugin_language( int $post_id ): string {
		$wpml = apply_filters( 'wpml_post_language_details', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public API filter (VERIFY)
		if ( is_array( $wpml ) ) {
			$code = (string) ( $wpml['locale'] ?? $wpml['language_code'] ?? '' );
			if ( '' !== $code ) {
				return self::bcp47( $code );
			}
		}
		if ( function_exists( 'pll_get_post_language' ) ) {
			$code = pll_get_post_language( $post_id, 'locale' );
			if ( is_string( $code ) && '' !== $code ) {
				return self::bcp47( $code );
			}
		}
		return '';
	}

	/**
	 * Whether a language plugin is active.
	 *
	 * @return bool
	 */
	public static function plugin_active(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'pll_get_post_language' );
	}

	/**
	 * Language of a post (BCP-47).
	 *
	 * @param int                   $post_id Post id.
	 * @param DigestRepository|null $digests Digests (null = none read).
	 * @return string
	 */
	public static function of_post( int $post_id, ?DigestRepository $digests = null ): string {
		$lang = self::plugin_language( $post_id );
		if ( '' !== $lang ) {
			return $lang;
		}
		if ( null !== $digests ) {
			$row  = $digests->find( $post_id );
			$lang = is_array( $row['digest_json'] ?? null ) ? (string) ( $row['digest_json']['language'] ?? '' ) : '';
			if ( '' !== $lang ) {
				return $lang;
			}
		}
		return self::bcp47( (string) get_locale() );
	}

	/**
	 * A post whose digest language differs from its language-plugin language is skipped.
	 *
	 * @param int    $post_id     Post id.
	 * @param string $digest_lang Digest language.
	 * @return bool
	 */
	public static function mismatch( int $post_id, string $digest_lang ): bool {
		$assigned = self::plugin_language( $post_id );
		return '' !== $assigned && '' !== $digest_lang && self::primary( $assigned ) !== self::primary( $digest_lang );
	}

	/**
	 * Token factor by dominant script (CJK/Thai 1.6, Cyrillic/Greek/Arabic/Hebrew 1.3, else 1.0).
	 *
	 * @param string $text Text.
	 * @return float
	 */
	public static function token_factor( string $text ): float {
		$letters = (int) preg_match_all( '/\p{L}/u', $text );
		if ( 0 === $letters ) {
			return 1.0;
		}
		$cjk = (int) preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]/u', $text );
		if ( $cjk / $letters >= 0.3 ) {
			return 1.6;
		}
		$other = (int) preg_match_all( '/[\p{Cyrillic}\p{Greek}\p{Arabic}\p{Hebrew}]/u', $text );
		return $other / $letters >= 0.3 ? 1.3 : 1.0;
	}

	/**
	 * Voice profile key for a language: lower-case BCP-47 (`en`, `en-gb`), `default` when empty.
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function key( string $lang ): string {
		$k = strtolower( (string) preg_replace( '/[^A-Za-z0-9-]/', '', str_replace( '_', '-', $lang ) ) );
		return '' === $k ? 'default' : substr( $k, 0, 20 );
	}

	/**
	 * Option name `dpwap_ai_voice_<key>`.
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function option_key( string $lang ): string {
		return Options::VOICE_PREFIX . self::key( $lang );
	}

	/**
	 * Voice language of a post: `default` without a language plugin (A-13a-13).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function voice_lang( int $post_id ): string {
		$l = self::plugin_language( $post_id );
		return '' === $l ? 'default' : self::key( $l );
	}

	/**
	 * Primary subtag, lower-case.
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function primary( string $lang ): string {
		$parts = explode( '-', str_replace( '_', '-', strtolower( trim( $lang ) ) ) );
		return $parts[0];
	}

	/**
	 * WordPress locale or code to BCP-47 (`en_US` -> `en-US`).
	 *
	 * @param string $code Locale.
	 * @return string
	 */
	public static function bcp47( string $code ): string {
		$parts = explode( '-', str_replace( '_', '-', trim( $code ) ) );
		$out   = strtolower( $parts[0] );
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			$out .= '-' . ( 2 === strlen( $parts[1] ) ? strtoupper( $parts[1] ) : $parts[1] );
		}
		return 1 === preg_match( '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $out ) ? $out : 'en';
	}
}
