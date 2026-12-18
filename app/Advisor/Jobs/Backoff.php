<?php
/**
 * Retry delays (SRS 08 JOB-140..142).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retry-After (seconds or HTTP date) wins; else min( 3600, 30 x 2^(attempt-1) ) +/- 20 % jitter.
 * A delay above 6 hours pauses the run `rate_limited`. Filter dpwap_ai_backoff_delay.
 */
final class Backoff {

	public const BASE             = 30;
	public const CAP              = 3600;
	public const PAUSE_OVER       = 21600;
	public const JITTER           = 0.2;
	public const ATTEMPTS         = array(
		'digest' => 3,
		'plan'   => 3,
	);
	public const DEFAULT_ATTEMPTS = 4;

	/**
	 * Jitter: fn(): float in [-0.2, 0.2].
	 *
	 * @var callable
	 */
	private $rand;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $rand Jitter source; default wp_rand based.
	 * @param callable|null $now  Unix time.
	 */
	public function __construct( ?callable $rand = null, ?callable $now = null ) {
		$this->rand = null === $rand ? array( self::class, 'jitter' ) : $rand;
		$this->now  = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Default jitter.
	 *
	 * @return float
	 */
	public static function jitter(): float {
		return ( wp_rand( 0, 4000 ) - 2000 ) / 10000;
	}

	/**
	 * Delay before the next attempt.
	 *
	 * @param int         $attempt     Attempt that just failed (1-based).
	 * @param string|null $retry_after Retry-After header value (seconds or HTTP date).
	 * @param array       $job         Job row.
	 * @param array       $response    Response facts.
	 * @return int Seconds (>= 1).
	 */
	public function delay( int $attempt, ?string $retry_after, array $job, array $response = array() ): int {
		$ra = self::parse_retry_after( $retry_after, (int) call_user_func( $this->now ) );
		if ( null !== $ra ) {
			$d = $ra;
		} else {
			$exp = (int) min( self::CAP, self::BASE * ( 2 ** max( 0, min( 20, $attempt - 1 ) ) ) );
			$j   = max( -self::JITTER, min( self::JITTER, (float) call_user_func( $this->rand ) ) );
			$d   = (int) round( $exp * ( 1 + $j ) );
		}
		$f = apply_filters( 'dpwap_ai_backoff_delay', $d, $job, $response );
		return max( 1, is_numeric( $f ) ? (int) $f : $d );
	}

	/**
	 * Max attempts per stage.
	 *
	 * @param string $stage Stage.
	 * @return int
	 */
	public function max_attempts( string $stage ): int {
		return self::ATTEMPTS[ $stage ] ?? self::DEFAULT_ATTEMPTS;
	}

	/**
	 * Whether a delay pauses the run (> 6 h).
	 *
	 * @param int $delay Seconds.
	 * @return bool
	 */
	public function pauses_run( int $delay ): bool {
		return $delay > self::PAUSE_OVER;
	}

	/**
	 * Parses Retry-After.
	 *
	 * @param string|null $v   Value.
	 * @param int         $now Unix time.
	 * @return int|null Seconds, or null when absent/unparseable.
	 */
	public static function parse_retry_after( ?string $v, int $now ): ?int {
		if ( null === $v ) {
			return null;
		}
		$v = trim( $v );
		if ( '' === $v ) {
			return null;
		}
		if ( ctype_digit( $v ) ) {
			return max( 0, (int) $v );
		}
		$ts = strtotime( $v );
		return false === $ts ? null : max( 0, $ts - $now );
	}
}
