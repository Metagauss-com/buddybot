<?php
/**
 * Per-provider circuit breaker (SRS 05 AIP-061; A-06-4).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Providers;

use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Five consecutive retryable failures within 10 minutes open the circuit for 30 minutes.
 * State: transient Options::CIRCUIT_PREFIX . provider = { failures, first_gmt, open_until, pauses }.
 * Notices are intents only (should_notify(), A-06-15).
 */
final class Circuit_Breaker {

	public const THRESHOLD = 5;
	public const WINDOW    = 600;
	public const OPEN_FOR  = Options::TRANSIENT_CIRCUIT_TTL;
	public const KEEP      = 86400;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $now Unix time; default Clock::now().
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Whether the circuit is open.
	 *
	 * @param string $provider Provider id.
	 * @return bool
	 */
	public function is_open( string $provider ): bool {
		return $this->retry_in( $provider ) > 0;
	}

	/**
	 * Seconds until the circuit closes (0 when closed).
	 *
	 * @param string $provider Provider id.
	 * @return int
	 */
	public function retry_in( string $provider ): int {
		$s = $this->state( $provider );
		return max( 0, $s['open_until'] - $this->now() );
	}

	/**
	 * Records a retryable failure. Returns true when this failure opened the circuit.
	 *
	 * @param string $provider Provider id.
	 * @return bool
	 */
	public function failure( string $provider ): bool {
		$now = $this->now();
		$s   = $this->state( $provider );
		if ( $s['open_until'] > $now ) {
			return false;
		}
		if ( 0 === $s['failures'] || $now - $s['first_gmt'] > self::WINDOW ) {
			$s['failures']  = 0;
			$s['first_gmt'] = $now;
		}
		++$s['failures'];
		$opened = false;
		if ( $s['failures'] >= self::THRESHOLD ) {
			$s['open_until'] = $now + self::OPEN_FOR;
			$s['failures']   = 0;
			++$s['pauses'];
			$opened = true;
		}
		$this->save( $provider, $s );
		return $opened;
	}

	/**
	 * Records a success: failures and the consecutive-pause counter reset.
	 *
	 * @param string $provider Provider id.
	 * @return void
	 */
	public function success( string $provider ): void {
		$s = $this->state( $provider );
		if ( 0 === $s['failures'] && 0 === $s['pauses'] && 0 === $s['open_until'] ) {
			return;
		}
		delete_transient( self::key( $provider ) );
	}

	/**
	 * True from the second consecutive pause on (WP-17 creates the notice).
	 *
	 * @param string $provider Provider id.
	 * @return bool
	 */
	public function should_notify( string $provider ): bool {
		return $this->state( $provider )['pauses'] >= 2;
	}

	/**
	 * Current state with defaults.
	 *
	 * @param string $provider Provider id.
	 * @return array{failures:int,first_gmt:int,open_until:int,pauses:int}
	 */
	public function state( string $provider ): array {
		$raw = get_transient( self::key( $provider ) );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'failures'   => max( 0, (int) ( $raw['failures'] ?? 0 ) ),
			'first_gmt'  => max( 0, (int) ( $raw['first_gmt'] ?? 0 ) ),
			'open_until' => max( 0, (int) ( $raw['open_until'] ?? 0 ) ),
			'pauses'     => max( 0, (int) ( $raw['pauses'] ?? 0 ) ),
		);
	}

	/**
	 * Transient name.
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function key( string $provider ): string {
		return Options::CIRCUIT_PREFIX . preg_replace( '/[^a-z0-9_]/', '', strtolower( $provider ) );
	}

	/**
	 * Saves state. Kept a day so the consecutive-pause counter survives the 30-minute pause.
	 *
	 * @param string $provider Provider id.
	 * @param array  $s        State.
	 * @return void
	 */
	private function save( string $provider, array $s ): void {
		set_transient( self::key( $provider ), $s, self::KEEP );
	}

	/**
	 * Now.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}
}
