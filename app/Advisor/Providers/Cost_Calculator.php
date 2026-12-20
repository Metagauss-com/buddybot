<?php
/**
 * Integer cost calculation (SRS 05 9.3, AIP-114, AIP-121, AIP-152).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Money is integers only. Result = sum( tokens x price per 1M ) / 1,000,000, rounded up.
 *
 * Overflow: tokens stay below 2^31 and prices below 2^31, so each product and the sum fit
 * in a 64-bit PHP int (the module requires 64-bit PHP 8.2+).
 *
 * Usage::$input is already uncached: adapters subtract provider-reported cached tokens before
 * building Usage (A-06-8); this class does not subtract again. The unit is the model's unit
 * (usd_micros or credit_micros); it never converts between units.
 */
final class Cost_Calculator {

	public const PER = 1000000;

	/**
	 * Cost of a usage, or null when a needed price is unknown.
	 *
	 * @param Model_Info $m     Model.
	 * @param Usage      $u     Usage.
	 * @param bool       $batch Batch prices (falls back to standard prices when null; caller flags cost_estimated).
	 * @return int|null
	 */
	public static function micros( Model_Info $m, Usage $u, bool $batch = false ): ?int {
		if ( ! $m->price_known ) {
			return null;
		}
		$in  = $m->price_in_micros;
		$out = $m->price_out_micros;
		foreach ( $m->price_steps as $step ) {
			if ( $u->prompt_tokens() > $step['over_tokens'] ) {
				$in  = $step['price_in'];
				$out = $step['price_out'];
			}
		}
		if ( $batch && null !== $m->price_batch_in_micros && null !== $m->price_batch_out_micros ) {
			$in  = $m->price_batch_in_micros;
			$out = $m->price_batch_out_micros;
		}
		$parts = array(
			array( $u->input, $in ),
			array( $u->cached_read, $m->price_cached_micros ),
			array( $u->cache_write, $m->price_cache_write_micros ),
			array( $u->output, $out ),
		);
		$sum   = 0;
		foreach ( $parts as $part ) {
			if ( $part[0] <= 0 ) {
				continue;
			}
			if ( null === $part[1] ) {
				return null;
			}
			$sum += $part[0] * $part[1];
		}
		return intdiv( $sum + self::PER - 1, self::PER );
	}

	/**
	 * Estimate from token counts.
	 *
	 * @param Model_Info $m           Model.
	 * @param int        $tokens_in   Uncached input tokens.
	 * @param int        $tokens_out  Output tokens.
	 * @param int        $cached_read Cached read tokens.
	 * @param bool       $batch       Batch prices.
	 * @return int|null
	 */
	public static function estimate( Model_Info $m, int $tokens_in, int $tokens_out, int $cached_read = 0, bool $batch = false ): ?int {
		return self::micros(
			$m,
			Usage::from_array(
				array(
					'input'       => $tokens_in,
					'output'      => $tokens_out,
					'cached_read' => $cached_read,
				)
			),
			$batch
		);
	}

	/**
	 * Heuristic tokens: ceil( chars / 4 ) (AIP-121).
	 *
	 * @param int $chars Characters.
	 * @return int
	 */
	public static function tokens_from_chars( int $chars ): int {
		return $chars <= 0 ? 0 : intdiv( $chars + 3, 4 );
	}

	/**
	 * Anthropic heuristic factor x1.3, rounded up (AIP-132).
	 *
	 * @param int $tokens Tokens.
	 * @return int
	 */
	public static function anthropic_heuristic( int $tokens ): int {
		return $tokens <= 0 ? 0 : intdiv( $tokens * 13 + 9, 10 );
	}

	/**
	 * Whether batch pricing falls back to standard prices for this model.
	 *
	 * @param Model_Info $m Model.
	 * @return bool
	 */
	public static function batch_fallback( Model_Info $m ): bool {
		return null === $m->price_batch_in_micros || null === $m->price_batch_out_micros;
	}
}
