<?php
/**
 * Reasoning gate (SRS 07 SUG-005, WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Pipeline\Reasoning_Composer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks the Reasoning_Composer shape: five parts present, `why_this_post` and `what_changes`
 * non-empty, at least one evidence line, every evidence line PHP text (key E<n> or B; when the row's
 * evidence records are given, each line must equal the stored record of the same key).
 */
final class ReasoningSchema {

	public const PARTS    = array( 'why_this_post', 'what_changes', 'expected_benefit', 'evidence', 'risks' );
	public const REQUIRED = array( 'why_this_post', 'what_changes' );

	/**
	 * Whether the note passes.
	 *
	 * @param mixed      $reasoning JSON string or decoded array.
	 * @param array|null $evidence  Stored evidence records ({key, text}) or null.
	 * @return bool
	 */
	public static function valid( $reasoning, ?array $evidence = null ): bool {
		return array() === self::errors( $reasoning, $evidence );
	}

	/**
	 * Error codes (empty when valid).
	 *
	 * @param mixed      $reasoning JSON string or decoded array.
	 * @param array|null $evidence  Stored evidence records or null.
	 * @return string[]
	 */
	public static function errors( $reasoning, ?array $evidence = null ): array {
		$note = $reasoning;
		if ( is_string( $note ) ) {
			$note = json_decode( $note, true );
		}
		if ( ! is_array( $note ) ) {
			return array( 'not_json' );
		}
		$out = array();
		foreach ( self::PARTS as $part ) {
			if ( ! array_key_exists( $part, $note ) ) {
				$out[] = 'missing:' . $part;
			}
		}
		foreach ( self::REQUIRED as $part ) {
			if ( ! is_string( $note[ $part ] ?? null ) || '' === trim( $note[ $part ] ) ) {
				$out[] = 'empty:' . $part;
			}
		}
		foreach ( array( 'expected_benefit', 'risks' ) as $part ) {
			if ( isset( $note[ $part ] ) && ! is_string( $note[ $part ] ) ) {
				$out[] = 'type:' . $part;
			}
		}
		$lines = $note['evidence'] ?? null;
		if ( ! is_array( $lines ) || array() === $lines ) {
			$out[] = 'empty:evidence';
			return $out;
		}
		$known = null;
		if ( null !== $evidence ) {
			$known = array();
			foreach ( $evidence as $rec ) {
				if ( is_array( $rec ) && isset( $rec['key'] ) ) {
					$known[ (string) $rec['key'] ] = (string) ( $rec['text'] ?? '' );
				}
			}
		}
		foreach ( array_values( $lines ) as $i => $line ) {
			$key  = is_array( $line ) ? (string) ( $line['key'] ?? '' ) : '';
			$text = is_array( $line ) && is_string( $line['text'] ?? null ) ? $line['text'] : '';
			if ( 1 !== preg_match( '/^(E\d{1,3}|B)$/', $key ) || '' === trim( $text ) ) {
				$out[] = 'evidence:' . $i;
				continue;
			}
			if ( 'B' === $key ) {
				if ( Reasoning_Composer::RUNG_B !== $text ) {
					$out[] = 'evidence_text:' . $i;
				}
				continue;
			}
			if ( null !== $known && ( ! isset( $known[ $key ] ) || ! hash_equals( $known[ $key ], $text ) ) ) {
				$out[] = 'evidence_text:' . $i;
			}
		}
		return $out;
	}
}
