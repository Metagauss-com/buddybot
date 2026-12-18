<?php
/**
 * Aggregate outcome lines for the plan prompt and the calibration ratio (SRS 07 SUG-171, SUG-176;
 * 06 PIP-201). Read only; no AI call.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Outcomes;

use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts measured outcomes per change kind ("add_faq: 6 measured, 4 improved"). Soft guidance only.
 */
final class OutcomeSummary {

	public const MIN_OUTCOMES    = 3;
	public const MAX_LINES       = 10;
	public const MIN_CALIBRATION = 10;
	public const RATIO_MIN       = 0.3;
	public const RATIO_MAX       = 1.5;

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo Suggestions.
	 */
	public function __construct( SuggestionRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * At most 10 lines, only when >= 3 measured outcomes exist (insufficient_data is not counted).
	 *
	 * @return string[]
	 */
	public function lines(): array {
		$by = array();
		$n  = 0;
		foreach ( $this->outcomes() as $o ) {
			if ( 'insufficient_data' === $o['verdict'] ) {
				continue;
			}
			++$n;
			$k = $o['change_kind'];
			if ( ! isset( $by[ $k ] ) ) {
				$by[ $k ] = array(
					'measured' => 0,
					'improved' => 0,
				);
			}
			++$by[ $k ]['measured'];
			$by[ $k ]['improved'] += 'improved' === $o['verdict'] ? 1 : 0;
		}
		if ( $n < self::MIN_OUTCOMES ) {
			return array();
		}
		uksort(
			$by,
			static function ( $a, $b ) use ( $by ) {
				return array( $by[ $b ]['measured'], $a ) <=> array( $by[ $a ]['measured'], $b );
			}
		);
		$out = array();
		foreach ( array_slice( $by, 0, self::MAX_LINES, true ) as $k => $c ) {
			$out[] = sprintf( '%s: %d measured, %d improved', $k, $c['measured'], $c['improved'] );
		}
		return $out;
	}

	/**
	 * Median realised/estimated click gain over >= 10 outcomes with an estimate, clamped to
	 * [0.3, 1.5]; null below that. Estimate = midpoint of impact_estimate low/high (clicks).
	 *
	 * @return float|null
	 */
	public function calibration_ratio(): ?float {
		$r = array();
		foreach ( $this->outcomes() as $o ) {
			if ( 'insufficient_data' === $o['verdict'] || $o['estimate'] <= 0.0 ) {
				continue;
			}
			$r[] = $o['gain'] / $o['estimate'];
		}
		if ( count( $r ) < self::MIN_CALIBRATION ) {
			return null;
		}
		sort( $r );
		$m   = count( $r );
		$mid = intdiv( $m, 2 );
		$med = 0 === $m % 2 ? ( $r[ $mid - 1 ] + $r[ $mid ] ) / 2 : $r[ $mid ];
		return round( max( self::RATIO_MIN, min( self::RATIO_MAX, $med ) ), 4 );
	}

	/**
	 * Normalised outcomes.
	 *
	 * @return array[] {change_kind, verdict, gain, estimate}
	 */
	private function outcomes(): array {
		$out = array();
		foreach ( $this->repo->measured_outcomes() as $row ) {
			$o = is_array( $row['outcome_json'] ) ? $row['outcome_json'] : array();
			if ( ! isset( $o['verdict'] ) ) {
				continue;
			}
			$e     = is_array( $row['impact_estimate'] ?? null ) ? $row['impact_estimate'] : array();
			$low   = (float) ( $e['low'] ?? 0 );
			$high  = (float) ( $e['high'] ?? $low );
			$kind  = sanitize_key( (string) ( $o['change_kind'] ?? $row['type'] ) );
			$out[] = array(
				'change_kind' => '' === $kind ? 'other' : $kind,
				'verdict'     => (string) $o['verdict'],
				'gain'        => (float) ( $o['after']['clicks'] ?? 0 ) - (float) ( $o['before']['clicks'] ?? 0 ),
				'estimate'    => ( $low + $high ) / 2,
			);
		}
		return $out;
	}
}
