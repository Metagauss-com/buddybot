<?php
/**
 * Search-query PII scrubbing before storage (SRS 12 NFR-041, SRS 03 DAT-025).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Drops queries that look like personal data, and rows under the impression threshold.
 * Dropped text is never stored, returned or logged; only counts per reason (A-04-6).
 */
final class PiiFilter {

	public const MIN_IMPRESSIONS  = 5;
	public const MAX_QUERY_LENGTH = 255;

	/**
	 * Why a query is dropped, or '' when it is allowed.
	 *
	 * @param string $query Query text.
	 * @return string '' | email | long_digits | phone | handle | long_token | too_long
	 */
	public static function reason( string $query ): string {
		if ( preg_match( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $query ) ) {
			return 'email';
		}
		if ( preg_match( '/\d{7,}/', $query ) ) {
			return 'long_digits';
		}
		if ( preg_match_all( '/\+?\d[\d\s().-]{5,}\d/', $query, $m ) ) {
			foreach ( $m[0] as $candidate ) {
				if ( strlen( (string) preg_replace( '/\D/', '', $candidate ) ) >= 7 ) {
					return 'phone';
				}
			}
		}
		if ( preg_match( '/(^|\s)@[A-Za-z0-9_.]{2,}/', $query ) ) {
			return 'handle';
		}
		if ( preg_match_all( '/[A-Za-z0-9_-]{25,}/', $query, $m ) ) {
			foreach ( $m[0] as $run ) {
				if ( preg_match( '/[A-Za-z]/', $run ) && preg_match( '/\d/', $run ) ) {
					return 'long_token';
				}
			}
		}
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $query, 'UTF-8' ) : strlen( $query );
		if ( $len > self::MAX_QUERY_LENGTH ) {
			return 'too_long';
		}
		return '';
	}

	/**
	 * Filters GSC rows (each with 'query' and 'impressions').
	 *
	 * @param array    $rows            Rows.
	 * @param int|null $min_impressions Threshold, or null for the filtered default.
	 * @return array{rows:array,dropped:array<string,int>}
	 */
	public static function filter_rows( array $rows, ?int $min_impressions = null ): array {
		if ( null === $min_impressions ) {
			$min_impressions = (int) apply_filters( 'dpwap_ai_min_impressions', self::MIN_IMPRESSIONS );
		}
		$kept    = array();
		$dropped = array();
		foreach ( $rows as $row ) {
			$query  = is_array( $row ) && isset( $row['query'] ) ? (string) $row['query'] : '';
			$reason = self::reason( $query );
			if ( '' === $reason && (int) ( $row['impressions'] ?? 0 ) < $min_impressions ) {
				$reason = 'below_threshold';
			}
			if ( '' !== $reason ) {
				$dropped[ $reason ] = ( $dropped[ $reason ] ?? 0 ) + 1;
				continue;
			}
			$kept[] = $row;
		}
		return array(
			'rows'    => $kept,
			'dropped' => $dropped,
		);
	}
}
