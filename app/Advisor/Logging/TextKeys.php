<?php
/**
 * Deny-list of text-bearing log context keys (D-120).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prompts, system text, messages and post content never reach a log row or a diagnostics
 * bundle. Applied on write (Logger) and again when reading out (BundleBuilder, log viewer).
 * Ids, codes and counts are kept.
 */
final class TextKeys {

	public const PATTERN = '/^(prompt|prompt_text|system|system_prompt|messages|instructions|post_content|content|body|html|new_html|old_html)$/i';

	/**
	 * Drops text-bearing keys from a context array, recursively.
	 *
	 * @param mixed $ctx Context.
	 * @return mixed
	 */
	public static function strip( $ctx ) {
		if ( ! is_array( $ctx ) ) {
			return $ctx;
		}
		foreach ( $ctx as $k => $v ) {
			if ( is_string( $k ) && preg_match( self::PATTERN, $k ) ) {
				unset( $ctx[ $k ] );
			} elseif ( is_array( $v ) ) {
				$ctx[ $k ] = self::strip( $v );
			}
		}
		return $ctx;
	}
}
