<?php
/**
 * Dry-run cost estimator (SRS 05 AIP-130..134; 08 JOB-003).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No AI call, no network call, no write. Token defaults filterable through `dpwap_ai_estimator_tokens`.
 */
final class Estimator {

	/**
	 * Per-call token defaults (AIP-131). plan: in = base + per_n * N, out = out_per_n * N.
	 */
	public const STAGE_TOKENS = array(
		'digest'   => array(
			'in'  => 1500,
			'out' => 300,
		),
		'voice'    => array(
			'in'  => 12000,
			'out' => 1000,
		),
		'plan'     => array(
			'in'        => 6000,
			'in_per_n'  => 450,
			'out'       => 0,
			'out_per_n' => 220,
		),
		'generate' => array(
			'in'  => 4500,
			'out' => 2500,
		),
		'outline'  => array(
			'in'  => 3000,
			'out' => 1200,
		),
		'section'  => array(
			'in'  => 3500,
			'out' => 1200,
		),
		'verify'   => array(
			'in'  => 6000,
			'out' => 800,
		),
	);

	public const CALIBRATION_RUNS = 20;
	public const CALIBRATION_MIN  = 0.5;
	public const CALIBRATION_MAX  = 2.0;

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Guard (caps and spent; read only).
	 *
	 * @var Budget_Guard
	 */
	private Budget_Guard $guard;

	/**
	 * Runs (calibration).
	 *
	 * @var RunRepository|null
	 */
	private ?RunRepository $runs;

	/**
	 * Constructor.
	 *
	 * @param Catalogue          $catalogue Catalogue.
	 * @param Budget_Guard       $guard     Guard.
	 * @param RunRepository|null $runs      Runs (null = no calibration).
	 */
	public function __construct( Catalogue $catalogue, Budget_Guard $guard, ?RunRepository $runs = null ) {
		$this->catalogue = $catalogue;
		$this->guard     = $guard;
		$this->runs      = $runs;
	}

	/**
	 * Estimates a run.
	 *
	 * @param Run_Plan $plan Plan.
	 * @return Run_Estimate
	 */
	public function run( Run_Plan $plan ): Run_Estimate {
		$provider = '' !== $plan->provider ? $plan->provider : $this->active_provider();
		$profile  = Tiers::profile( $plan->profile );
		$tokens   = $this->tokens();
		$calib    = $this->calibration();
		$retry    = 1.0 + max( 0.0, $plan->retry_allowance );
		$e        = new Run_Estimate();

		$e->price_version = $this->catalogue->version();
		$n                = max( 0, $plan->candidates );
		$posts            = max( 0, $plan->new_posts );
		$edits            = max( 0, $plan->edits );
		$digest_in        = Cost_Calculator::tokens_from_chars( max( 0, $plan->avg_digest_chars ) );
		$stages           = array(
			'digest'   => array( max( 0, $plan->n_digest ), $digest_in > 0 ? $digest_in : $tokens['digest']['in'], $tokens['digest']['out'] ),
			'voice'    => array( $plan->voice_needed ? 1 : 0, $tokens['voice']['in'], $tokens['voice']['out'] ),
			'plan'     => array( $n > 0 ? 1 : 0, $tokens['plan']['in'] + $tokens['plan']['in_per_n'] * $n, $tokens['plan']['out'] + $tokens['plan']['out_per_n'] * $n ),
			'generate' => array( $edits, $tokens['generate']['in'], $tokens['generate']['out'] ),
			'outline'  => array( $posts, $tokens['outline']['in'], $tokens['outline']['out'] ),
			'section'  => array( $posts * max( 0, $plan->sections ), $tokens['section']['in'], $tokens['section']['out'] ),
			'verify'   => array( $plan->verify ? $edits + $posts : 0, $tokens['verify']['in'], $tokens['verify']['out'] ),
		);

		$known      = true;
		$expected   = 0;
		$uncal      = 0;
		$unit       = 'usd_micros';
		$has_lower  = false;
		$batch_used = false;
		foreach ( $stages as $stage => $s ) {
			list( $calls, $in, $out ) = $s;
			$tier                     = Tiers::for_stage( $stage );
			$m                        = '' === $provider ? null : $this->catalogue->resolve( $provider, $tier, $profile );
			if ( null !== $m ) {
				$e->models[ $tier ] = $m->id;
				$unit               = $m->unit;
				if ( null !== $this->catalogue->cheaper_in_tier( $provider, $tier, $m->id ) ) {
					$has_lower = true;
				}
			}
			if ( 0 === $calls ) {
				continue;
			}
			if ( null !== $m && Provider_Ids::ANTHROPIC === $m->provider && 'digest' === $stage ) {
				$in = Cost_Calculator::anthropic_heuristic( $in );
			}
			if ( null !== $m && $m->reasoning ) {
				$out = intdiv( $out * 3 + 1, 2 );
			}
			$factor     = ( $calib[ $stage ] ?? 1.0 ) * $retry;
			$tin        = (int) ceil( $in * $calls * $factor );
			$tout       = (int) ceil( $out * $calls * $factor );
			$batch      = 'digest' === $stage && $plan->economy && null !== $m && ! Cost_Calculator::batch_fallback( $m );
			$batch_used = $batch_used || $batch;
			$cost       = null === $m ? null : Cost_Calculator::estimate( $m, $tin, $tout, 0, $batch );
			$base       = null === $m ? null : Cost_Calculator::estimate( $m, (int) ceil( $in * $calls * $retry ), (int) ceil( $out * $calls * $retry ), 0, $batch );
			if ( null === $cost || null === $base ) {
				$known = false;
			} else {
				$expected += $cost;
				$uncal    += $base;
			}
			$e->tokens_in          += $tin;
			$e->tokens_out         += $tout;
			$e->per_stage[ $stage ] = array(
				'calls'           => $calls,
				'tokens_in'       => $tin,
				'tokens_out'      => $tout,
				'model'           => null === $m ? '' : $m->id,
				'batch'           => $batch,
				'calibration'     => $calib[ $stage ] ?? 1.0,
				'expected_micros' => null === $cost ? 0 : $cost,
			);
		}

		$e->unit        = $unit;
		$e->price_known = $known && '' !== $provider;
		if ( $e->price_known ) {
			$e->expected_micros = $expected;
			$e->low_micros      = intdiv( $expected * 7, 10 );
			$e->max_micros      = intdiv( $expected * 3 + 1, 2 );
			$e->calibration     = $uncal > 0 ? round( $expected / $uncal, 3 ) : 1.0;
		}
		// Invariant max >= expected >= low (AIP-132).
		$e->max_micros = max( $e->max_micros, $e->expected_micros );
		$e->low_micros = min( $e->low_micros, $e->expected_micros );

		$e->caps        = $this->caps( $unit, $e->price_known );
		$e->assumptions = $this->assumptions( $plan, $e, $batch_used );
		if ( $e->price_known ) {
			$tightest = min( array_column( $e->caps, 'remaining' ) );
			if ( $e->max_micros > $tightest ) {
				$e->banner = $has_lower
					? __( 'This run may cost more than your remaining AI provider budget, so it will switch to a cheaper model when it gets close and pause if the limit is still reached.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
					: __( 'This run may cost more than your remaining AI provider budget, so it will pause when the limit is reached.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			}
		}
		return $e;
	}

	/**
	 * Token defaults after the `dpwap_ai_estimator_tokens` filter (invalid values fall back).
	 *
	 * @return array
	 */
	private function tokens(): array {
		$out      = self::STAGE_TOKENS;
		$filtered = apply_filters( 'dpwap_ai_estimator_tokens', self::STAGE_TOKENS );
		if ( ! is_array( $filtered ) ) {
			return $out;
		}
		foreach ( $out as $stage => $keys ) {
			foreach ( array_keys( $keys ) as $k ) {
				if ( isset( $filtered[ $stage ][ $k ] ) && is_numeric( $filtered[ $stage ][ $k ] ) ) {
					$out[ $stage ][ $k ] = max( 0, (int) $filtered[ $stage ][ $k ] );
				}
			}
		}
		return $out;
	}

	/**
	 * Per-stage median of runs.stats_json.estimate_ratio over the last 20 completed runs, clamped (AIP-133).
	 *
	 * @return array<string,float>
	 */
	private function calibration(): array {
		if ( null === $this->runs ) {
			return array();
		}
		$ratios = array();
		foreach ( $this->runs->recent_stats( self::CALIBRATION_RUNS ) as $stats ) {
			$r = $stats['estimate_ratio'] ?? null;
			if ( ! is_array( $r ) ) {
				continue;
			}
			foreach ( $r as $stage => $v ) {
				if ( is_numeric( $v ) && $v > 0 ) {
					$ratios[ (string) $stage ][] = (float) $v;
				}
			}
		}
		$out = array();
		foreach ( $ratios as $stage => $list ) {
			sort( $list );
			$c             = count( $list );
			$mid           = intdiv( $c, 2 );
			$median        = 0 === $c % 2 ? ( $list[ $mid - 1 ] + $list[ $mid ] ) / 2 : $list[ $mid ];
			$out[ $stage ] = max( self::CALIBRATION_MIN, min( self::CALIBRATION_MAX, $median ) );
		}
		return $out;
	}

	/**
	 * Caps with remaining amounts (a new run has its full run cap).
	 *
	 * @param string $unit  Unit.
	 * @param bool   $known Prices known (else tokens mode, run cap only).
	 * @return array
	 */
	private function caps( string $unit, bool $known ): array {
		$s = Budget_Guard::settings();
		if ( ! $known ) {
			return array(
				'run' => array(
					'cap'       => $s['run_cap_tokens'],
					'remaining' => $s['run_cap_tokens'],
					'unit'      => 'tokens',
				),
			);
		}
		$spent = $this->guard->spent( 0, $unit );
		$out   = array();
		foreach ( array( 'run', 'day', 'month' ) as $cap ) {
			$limit       = $s[ $cap . '_cap_micros' ];
			$out[ $cap ] = array(
				'cap'       => $limit,
				'remaining' => max( 0, $limit - ( 'run' === $cap ? 0 : $spent[ $cap ] ) ),
				'unit'      => $unit,
			);
		}
		return $out;
	}

	/**
	 * Plain assumption data keyed to 09b strings where they exist (AIP-134).
	 *
	 * @param Run_Plan     $plan  Plan.
	 * @param Run_Estimate $e     Estimate.
	 * @param bool         $batch Batch prices used.
	 * @return array
	 */
	private function assumptions( Run_Plan $plan, Run_Estimate $e, bool $batch ): array {
		$out = array(
			array(
				'key'    => 's.t3.estimate_note',
				'values' => array( max( 0, $plan->n_digest ), max( 0, $plan->edits ) + max( 0, $plan->new_posts ) ),
			),
			array(
				'key'    => 'models',
				'values' => $e->models,
			),
			array(
				'key'    => 'caching',
				'values' => array( 'low_assumes_cache_hits' => true ),
			),
			array(
				'key'    => 'economy',
				'values' => array(
					'on'           => $plan->economy,
					'batch_digest' => $batch,
				),
			),
			array(
				'key'    => 'heuristic',
				'values' => array(
					'chars_per_token'  => 4,
					'anthropic_factor' => 1.3,
					'max_factor'       => 1.5,
					'low_factor'       => 0.7,
				),
			),
		);
		if ( ! $e->price_known ) {
			$out[] = array(
				'key'    => 'cost_unknown',
				'values' => array(),
			);
		}
		return $out;
	}

	/**
	 * Active provider id from provider settings.
	 *
	 * @return string
	 */
	private function active_provider(): string {
		$s = get_option( Options::PROVIDER_SETTINGS, array() );
		return is_array( $s ) && isset( $s['active'] ) && is_string( $s['active'] ) ? $s['active'] : '';
	}
}
