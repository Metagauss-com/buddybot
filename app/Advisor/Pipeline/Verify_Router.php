<?php
/**
 * Verify routing (SRS 06b 4.2, PIP-152..154; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure decision: create | regenerate | drop, with the flags to merge into the suggestion.
 */
final class Verify_Router {

	/**
	 * Routes a verdict.
	 *
	 * @param array  $checks  Programmatic checks.
	 * @param array  $verdict Validated verify answer ([] when the checks already failed).
	 * @param string $action  new_post | edit (edit, meta_only, merge).
	 * @param int    $round   Cycle (1 = first draft, 2 = regenerated).
	 * @return array{decision:string,status:string,reason:string,flags:array,feedback:string[]}
	 */
	public static function route( array $checks, array $verdict, string $action, int $round = 1 ): array {
		$new      = 'new_post' === $action;
		$feedback = array();
		foreach ( $checks as $c ) {
			if ( 'fail' === ( $c['status'] ?? '' ) ) {
				$feedback[] = 'Check ' . $c['id'] . ' failed' . ( '' !== (string) ( $c['detail'] ?? '' ) ? ': ' . $c['detail'] : '' );
			}
		}
		if ( ! empty( $verdict['injection_suspected'] ) ) {
			return self::out( 'drop', 'injection_suspected', array(), array() );
		}
		if ( array() !== $feedback ) {
			return $round < 2 ? self::out( 'regenerate', 'checks_failed', array(), $feedback ) : self::out( 'drop', 'checks_failed', array(), array() );
		}
		$v = (string) ( $verdict['verdict'] ?? 'reject' );
		if ( 'high' === ( $verdict['scaled_content_risk'] ?? '' ) ) {
			$v = $new ? 'reject' : 'revise';
		}
		$flags = array();
		if ( 'high_overlap' === ( $verdict['duplicate_risk'] ?? '' ) || 'likely' === ( $verdict['cannibalisation_risk'] ?? '' ) ) {
			if ( $new ) {
				$v = 'reject';
			} else {
				$flags[] = 'overlap';
			}
		}
		if ( 'weak' === ( $verdict['reasoning_quality'] ?? '' ) && in_array( $v, array( 'pass', 'pass_with_flags' ), true ) ) {
			$v = 'revise';
		}
		if ( 'reject' === $v ) {
			return self::out( 'drop', 'rejected_by_verify', $flags, array() );
		}
		if ( 'revise' === $v ) {
			if ( $round >= 2 ) {
				return self::out( 'drop', 'rejected_by_verify', $flags, array() );
			}
			$fb = trim( (string) ( $verdict['revision_instructions'] ?? '' ) );
			return self::out( 'regenerate', 'revise', $flags, array( '' !== $fb ? $fb : 'Make the reasoning specific and tie it to the evidence.' ) );
		}
		$extra = array(
			'fact_flags'          => array_values(
				array_filter(
					(array) ( $verdict['fact_flags'] ?? array() ),
					static function ( $f ) {
						return in_array( $f['severity'] ?? '', array( 'high', 'medium' ), true );
					}
				)
			),
			'unsupported_numbers' => array_values( (array) ( $verdict['unsupported_numbers'] ?? array() ) ),
			'eeat_gaps'           => array_values( (array) ( $verdict['eeat_gaps'] ?? array() ) ),
			'tone_match'          => (string) ( $verdict['tone_match'] ?? '' ),
		);
		if ( 'pass' === $v ) {
			$extra['eeat_gaps']           = array();
			$extra['unsupported_numbers'] = array();
		}
		return self::out( 'create', $v, array_merge( $flags, array( $extra ) ), array() );
	}

	/**
	 * Result row.
	 *
	 * @param string $decision Decision.
	 * @param string $reason   Reason.
	 * @param array  $flags    Flags.
	 * @param array  $feedback Feedback lines.
	 * @return array
	 */
	private static function out( string $decision, string $reason, array $flags, array $feedback ): array {
		return array(
			'decision' => $decision,
			'status'   => 'proposed',
			'reason'   => $reason,
			'flags'    => $flags,
			'feedback' => $feedback,
		);
	}
}
