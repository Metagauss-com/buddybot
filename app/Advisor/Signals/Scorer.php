<?php
/**
 * Priority score (SRS 04 GOO-094).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

defined( 'ABSPATH' ) || exit;

/**
 * Score = w1*impression_potential + w2*position_gap + w3*decay_or_ctr_gap + w4*business_boost
 * + w5*effort_inverse, each term min-max normalised over the set (all-equal positive = 1, zero = 0);
 * weights filterable (`dpwap_ai_signal_weights`) and renormalised to sum 1. Deterministic order.
 */
final class Scorer {

	public const WEIGHTS = array(
		'impressions'    => 0.40,
		'position_gap'   => 0.25,
		'gap'            => 0.20,
		'business_boost' => 0.10,
		'effort_inverse' => 0.05,
	);

	/**
	 * Weights after the filter, summing to 1.
	 *
	 * @return array
	 */
	public static function weights(): array {
		$w   = apply_filters( 'dpwap_ai_signal_weights', self::WEIGHTS );
		$w   = is_array( $w ) ? $w : self::WEIGHTS;
		$out = array();
		foreach ( self::WEIGHTS as $k => $default ) {
			$out[ $k ] = isset( $w[ $k ] ) && is_numeric( $w[ $k ] ) ? max( 0.0, (float) $w[ $k ] ) : $default;
		}
		$sum = array_sum( $out );
		if ( $sum <= 0 ) {
			return self::WEIGHTS;
		}
		foreach ( $out as $k => $v ) {
			$out[ $k ] = $v / $sum;
		}
		return $out;
	}

	/**
	 * Scores and sorts (score desc, then post_id, query, type asc).
	 *
	 * @param Signal[] $signals Signals.
	 * @return Signal[]
	 */
	public function score( array $signals ): array {
		$w     = self::weights();
		$range = array();
		foreach ( array_keys( $w ) as $k ) {
			$vals        = array_map(
				static function ( Signal $s ) use ( $k ) {
					return self::term( $s, $k );
				},
				$signals
			);
			$range[ $k ] = array() === $vals ? array( 0.0, 0.0 ) : array( min( $vals ), max( $vals ) );
		}
		foreach ( $signals as $s ) {
			$score = 0.0;
			foreach ( $w as $k => $weight ) {
				list( $lo, $hi ) = $range[ $k ];
				$v               = self::term( $s, $k );
				if ( $hi > $lo ) {
					$n = ( $v - $lo ) / ( $hi - $lo );
				} else {
					$n = $v > 0 ? 1.0 : 0.0;
				}
				$score += $weight * $n;
			}
			$s->score = round( $score, 6 );
		}
		usort(
			$signals,
			static function ( Signal $a, Signal $b ) {
				return array( $b->score, $a->post_id, $a->query, $a->type ) <=> array( $a->score, $b->post_id, $b->query, $b->type );
			}
		);
		return $signals;
	}

	/**
	 * One raw term.
	 *
	 * @param Signal $s Signal.
	 * @param string $k Term.
	 * @return float
	 */
	private static function term( Signal $s, string $k ): float {
		$v = $s->metrics[ $k ] ?? 0;
		return is_numeric( $v ) ? max( 0.0, (float) $v ) : 0.0;
	}
}
