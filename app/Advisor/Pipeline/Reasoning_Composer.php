<?php
/**
 * Reasoning note of a suggestion (SRS 06b 5, PIP-160..163, SUG-005, SUG-007; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Five parts. The evidence lines are the PHP text of the cited records only (never model text),
 * so every number shown to the admin comes from stored data.
 */
final class Reasoning_Composer {

	public const RUNG_B = 'Search data was not available for this suggestion; it is based on the post itself.';

	/**
	 * Composes the note.
	 *
	 * @param array $model    Model reasoning {why_this_post, what_changes|what_it_adds, expected_benefit, evidence_refs, risks}.
	 * @param array $evidence Evidence records {key, text}.
	 * @param array $item     Plan item.
	 * @param bool  $rung_b   The run had no search data.
	 * @return array|null {why_this_post, what_changes, expected_benefit, evidence, risks}; null = missing (AI-SUG-001).
	 */
	public static function compose( array $model, array $evidence, array $item, bool $rung_b ): ?array {
		$why  = trim( (string) ( $model['why_this_post'] ?? '' ) );
		$what = trim( (string) ( $model['what_changes'] ?? ( $model['what_it_adds'] ?? '' ) ) );
		if ( '' === $why || '' === $what ) {
			return null;
		}
		$by   = array_column( $evidence, null, 'key' );
		$refs = array_values( array_unique( array_map( 'strval', (array) ( $model['evidence_refs'] ?? array() ) ) ) );
		$ev   = array();
		foreach ( $refs as $k ) {
			if ( isset( $by[ $k ] ) ) {
				$ev[] = array(
					'key'  => $k,
					'text' => (string) $by[ $k ]['text'],
				);
			}
		}
		if ( $rung_b ) {
			$ev[] = array(
				'key'  => 'B',
				'text' => self::RUNG_B,
			);
		}
		if ( array() === $ev ) {
			return null;
		}
		$out  = array(
			'why_this_post'    => self::strip_refs( $why ),
			'what_changes'     => $what,
			'expected_benefit' => trim( (string) ( $model['expected_benefit'] ?? '' ) ),
			'evidence'         => $ev,
			'risks'            => trim( (string) ( $model['risks'] ?? '' ) ),
		);
		$data = require __DIR__ . '/Data/banned-phrases.php';
		$all  = strtolower( implode( ' ', array( $out['why_this_post'], $out['what_changes'], $out['expected_benefit'] ) ) );
		foreach ( (array) $data['reasoning'] as $ph ) {
			if ( false !== strpos( $all, $ph ) ) {
				return null;
			}
		}
		unset( $item );
		return $out;
	}

	/**
	 * Removes [E1]-style markers (the evidence list carries them).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function strip_refs( string $s ): string {
		return trim( (string) preg_replace( '/\s*\[E\d+\]/', '', $s ) );
	}
}
