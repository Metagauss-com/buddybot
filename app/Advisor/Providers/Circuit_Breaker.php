<?php
/**
 * Circuit breaker per provider and for `google` (SRS 05 AIP-061; 08 JOB-150..152; A-06-4, A-12-4).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consecutive retryable failures (default 5) open the circuit for an escalating interval
 * (900 / 3600 / 21600 s, filter dpwap_ai_circuit_thresholds). After the interval exactly one
 * half-open probe is admitted (allow_probe()); success closes, failure re-opens at the next step.
 * Auth or billing failures open it with kind `auth`, which never closes on its own (close() only:
 * successful connection test or CLI reset).
 * State: option Options::CIRCUIT_PREFIX . id (autoload no; was a transient until WP-12) =
 * { state: closed|open|half_open, failures, opened, until, step, kind: timed|auth, probe_owner, probe_at, pauses }.
 * Actions dpwap_ai_circuit_opened( id, state ) and dpwap_ai_circuit_closed( id ).
 */
final class Circuit_Breaker {

	public const THRESHOLD = 5;
	public const WINDOW    = 600; // Unused since WP-12 ("consecutive" replaces the window); kept for API stability.
	public const OPEN_FOR  = Options::TRANSIENT_CIRCUIT_TTL; // Unused since WP-12; the first step is 900 s.
	public const KEEP      = 86400;
	public const STEPS     = array( 900, 3600, 21600 );
	public const PROBE_TTL = 300; // A probe that never reports back frees the slot after this.
	public const AUTH_WAIT = 21600; // retry_in() shown for an auth-open circuit.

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
	 * Thresholds after the filter.
	 *
	 * @return array{failures:int,steps:int[]}
	 */
	public function thresholds(): array {
		$def = array(
			'failures' => self::THRESHOLD,
			'steps'    => self::STEPS,
		);
		$t   = apply_filters( 'dpwap_ai_circuit_thresholds', $def );
		$t   = is_array( $t ) ? $t : $def;
		$f   = max( 1, min( 100, (int) ( $t['failures'] ?? self::THRESHOLD ) ) );
		$s   = array();
		foreach ( (array) ( $t['steps'] ?? array() ) as $v ) {
			if ( is_numeric( $v ) && (int) $v > 0 ) {
				$s[] = min( 604800, (int) $v );
			}
		}
		return array(
			'failures' => $f,
			'steps'    => array() === $s ? self::STEPS : $s,
		);
	}

	/**
	 * Whether calls are refused now. A half-open circuit admits calls (the runner sends one probe).
	 *
	 * @param string $id Provider id or `google`.
	 * @return bool
	 */
	public function is_open( string $id ): bool {
		$s = $this->state( $id );
		if ( 'open' !== $s['state'] ) {
			return false;
		}
		return 'auth' === $s['kind'] || $this->now() < $s['until'];
	}

	/**
	 * Seconds until the circuit may be probed (0 when calls are admitted).
	 *
	 * @param string $id Id.
	 * @return int
	 */
	public function retry_in( string $id ): int {
		$s = $this->state( $id );
		if ( 'open' !== $s['state'] ) {
			return 0;
		}
		return 'auth' === $s['kind'] ? self::AUTH_WAIT : max( 0, $s['until'] - $this->now() );
	}

	/**
	 * Records a retryable failure (validation failures of model output are never passed here).
	 * Returns true when this failure opened the circuit.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public function failure( string $id ): bool {
		$s = $this->state( $id );
		if ( 'half_open' === $s['state'] ) {
			$this->open_timed( $id, $s );
			return true;
		}
		if ( 'open' === $s['state'] && ( 'auth' === $s['kind'] || $this->now() < $s['until'] ) ) {
			return false;
		}
		if ( 'open' === $s['state'] ) {
			// Interval over but no probe was taken: this failure is the probe result.
			$this->open_timed( $id, $s );
			return true;
		}
		++$s['failures'];
		if ( $s['failures'] >= $this->thresholds()['failures'] ) {
			$this->open_timed( $id, $s );
			return true;
		}
		$this->save( $id, $s );
		return false;
	}

	/**
	 * Records a success: closes a timed circuit and resets failures, step and pauses. An auth-open
	 * circuit is left alone (it closes only through close()).
	 *
	 * @param string $id Id.
	 * @return void
	 */
	public function success( string $id ): void {
		$s = $this->state( $id );
		if ( 'open' === $s['state'] && 'auth' === $s['kind'] ) {
			return;
		}
		if ( 'closed' === $s['state'] && 0 === $s['failures'] && 0 === $s['pauses'] && 0 === $s['step'] && ! $this->stored( $id ) ) {
			return;
		}
		$this->close( $id );
	}

	/**
	 * Opens at once on an auth/permission or billing hard limit (never auto-closes).
	 *
	 * @param string $id     Id.
	 * @param string $reason Short code (auth|spend_cap|...); stored as kind detail only.
	 * @return void
	 */
	public function open_auth( string $id, string $reason ): void {
		$s                = $this->state( $id );
		$was_open         = 'open' === $s['state'] && 'auth' === $s['kind'];
		$s['state']       = 'open';
		$s['kind']        = 'auth';
		$s['reason']      = substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $reason ) ), 0, 40 );
		$s['opened']      = $this->now();
		$s['until']       = 0;
		$s['probe_owner'] = '';
		if ( ! $was_open ) {
			++$s['pauses'];
		}
		$this->save( $id, $s );
		if ( ! $was_open ) {
			do_action( 'dpwap_ai_circuit_opened', self::safe_id( $id ), $this->public_state( $s ) );
		}
	}

	/**
	 * Admits exactly one probe after a timed interval ended. True for the one caller.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public function allow_probe( string $id ): bool {
		$s   = $this->state( $id );
		$now = $this->now();
		if ( 'closed' === $s['state'] ) {
			return true;
		}
		if ( 'auth' === $s['kind'] ) {
			return false;
		}
		if ( 'open' === $s['state'] && $now < $s['until'] ) {
			return false;
		}
		if ( 'half_open' === $s['state'] && '' !== $s['probe_owner'] && $now - $s['probe_at'] < self::PROBE_TTL ) {
			return false;
		}
		$s['state']       = 'half_open';
		$s['probe_owner'] = bin2hex( random_bytes( 8 ) );
		$s['probe_at']    = $now;
		$this->save( $id, $s );
		return true;
	}

	/**
	 * Result of the half-open probe.
	 *
	 * @param string $id Id.
	 * @param bool   $ok Probe succeeded.
	 * @return void
	 */
	public function probe_result( string $id, bool $ok ): void {
		if ( $ok ) {
			$this->close( $id );
			return;
		}
		$this->open_timed( $id, $this->state( $id ) );
	}

	/**
	 * Closes the circuit (successful connection test, CLI reset, probe success).
	 *
	 * @param string $id Id.
	 * @return void
	 */
	public function close( string $id ): void {
		$s   = $this->state( $id );
		$was = 'closed' !== $s['state'];
		delete_option( self::key( $id ) );
		delete_transient( self::key( $id ) );
		if ( $was ) {
			do_action( 'dpwap_ai_circuit_closed', self::safe_id( $id ) );
		}
	}

	/**
	 * True from the second consecutive pause on (WP-17 creates the notice).
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public function should_notify( string $id ): bool {
		return $this->state( $id )['pauses'] >= 2;
	}

	/**
	 * Current state with defaults; migrates a leftover WP-06 transient once.
	 * Keeps the WP-06 keys `first_gmt` and `open_until` for callers of that shape.
	 *
	 * @param string $id Id.
	 * @return array
	 */
	public function state( string $id ): array {
		$raw = get_option( self::key( $id ), null );
		if ( ! is_array( $raw ) ) {
			$old = get_transient( self::key( $id ) );
			$raw = array();
			if ( is_array( $old ) ) {
				$until = max( 0, (int) ( $old['open_until'] ?? 0 ) );
				$raw   = array(
					'state'    => $until > $this->now() ? 'open' : 'closed',
					'failures' => max( 0, (int) ( $old['failures'] ?? 0 ) ),
					'opened'   => $until > 0 ? $until - self::OPEN_FOR : 0,
					'until'    => $until,
					'step'     => $until > 0 ? 1 : 0,
					'kind'     => 'timed',
					'pauses'   => max( 0, (int) ( $old['pauses'] ?? 0 ) ),
				);
				delete_transient( self::key( $id ) );
				$this->save( $id, $raw );
			}
		}
		$state = in_array( $raw['state'] ?? '', array( 'closed', 'open', 'half_open' ), true ) ? $raw['state'] : 'closed';
		$until = max( 0, (int) ( $raw['until'] ?? 0 ) );
		return array(
			'state'       => $state,
			'failures'    => max( 0, (int) ( $raw['failures'] ?? 0 ) ),
			'opened'      => max( 0, (int) ( $raw['opened'] ?? 0 ) ),
			'until'       => $until,
			'step'        => max( 0, (int) ( $raw['step'] ?? 0 ) ),
			'kind'        => 'auth' === ( $raw['kind'] ?? '' ) ? 'auth' : 'timed',
			'reason'      => (string) ( $raw['reason'] ?? '' ),
			'probe_owner' => (string) ( $raw['probe_owner'] ?? '' ),
			'probe_at'    => max( 0, (int) ( $raw['probe_at'] ?? 0 ) ),
			'pauses'      => max( 0, (int) ( $raw['pauses'] ?? 0 ) ),
			'first_gmt'   => max( 0, (int) ( $raw['opened'] ?? 0 ) ),
			'open_until'  => 'open' === $state ? $until : 0,
		);
	}

	/**
	 * Option name (same name the WP-06 transient used).
	 *
	 * @param string $id Id.
	 * @return string
	 */
	public static function key( string $id ): string {
		return Options::CIRCUIT_PREFIX . self::safe_id( $id );
	}

	/**
	 * Sanitised id.
	 *
	 * @param string $id Id.
	 * @return string
	 */
	private static function safe_id( string $id ): string {
		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $id ) );
	}

	/**
	 * Opens with the next escalation step.
	 *
	 * @param string $id Id.
	 * @param array  $s  State.
	 * @return void
	 */
	private function open_timed( string $id, array $s ): void {
		$steps            = $this->thresholds()['steps'];
		$idx              = min( $s['step'], count( $steps ) - 1 );
		$now              = $this->now();
		$s['state']       = 'open';
		$s['kind']        = 'timed';
		$s['opened']      = $now;
		$s['until']       = $now + $steps[ $idx ];
		$s['step']        = $s['step'] + 1;
		$s['failures']    = 0;
		$s['probe_owner'] = '';
		$s['probe_at']    = 0;
		++$s['pauses'];
		$this->save( $id, $s );
		do_action( 'dpwap_ai_circuit_opened', self::safe_id( $id ), $this->public_state( $s ) );
	}

	/**
	 * State for actions and CLI (no probe token).
	 *
	 * @param array $s State.
	 * @return array
	 */
	private function public_state( array $s ): array {
		return array(
			'state'  => $s['state'],
			'kind'   => $s['kind'],
			'opened' => $s['opened'],
			'until'  => $s['until'],
			'step'   => $s['step'],
			'pauses' => $s['pauses'],
		);
	}

	/**
	 * Whether a row is stored.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	private function stored( string $id ): bool {
		return is_array( get_option( self::key( $id ), null ) );
	}

	/**
	 * Saves state (autoload no).
	 *
	 * @param string $id Id.
	 * @param array  $s  State.
	 * @return void
	 */
	private function save( string $id, array $s ): void {
		$keep = array( 'state', 'failures', 'opened', 'until', 'step', 'kind', 'reason', 'probe_owner', 'probe_at', 'pauses' );
		update_option( self::key( $id ), array_intersect_key( $s, array_flip( $keep ) ), false );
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
