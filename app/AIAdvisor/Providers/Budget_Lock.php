<?php
/**
 * Per-run budget lock (AIP-112, JOB-131; A-06-14).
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
 * add_option-based lock around budget check + reserve. add_option is an INSERT on a unique
 * option_name, so only one process wins. Known gap (A-06-14): the takeover of an expired lock and
 * the owner-checked release are read-then-delete through the options API, not a true
 * compare-and-delete (`DELETE ... WHERE option_value = %s` needs $wpdb); WP-12's lock helper
 * replaces the internals behind the same method names.
 */
final class Budget_Lock {

	public const TTL      = 30;
	public const GRACE    = 10;
	public const WAIT_MS  = 3000;
	public const STEP_MS  = 50;
	private const PREFIX  = 'budget_';

	/**
	 * Sleeper: receives microseconds.
	 *
	 * @var callable
	 */
	private $sleeper;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $sleeper Receives microseconds; default usleep.
	 * @param callable|null $now     Unix time; default Clock::now().
	 */
	public function __construct( ?callable $sleeper = null, ?callable $now = null ) {
		$this->sleeper = null === $sleeper ? 'usleep' : $sleeper;
		$this->now     = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Option name of a run's lock.
	 *
	 * @param int $run_id Run id.
	 * @return string
	 */
	public static function name( int $run_id ): string {
		return Options::LOCK_PREFIX . self::PREFIX . max( 0, $run_id );
	}

	/**
	 * Acquires the lock, waiting up to WAIT_MS.
	 *
	 * @param int $run_id Run id.
	 * @return string|null Owner token, or null when still held by another process.
	 */
	public function acquire( int $run_id ): ?string {
		$waited = 0;
		do {
			$owner = $this->try_acquire( $run_id );
			if ( null !== $owner ) {
				return $owner;
			}
			call_user_func( $this->sleeper, self::STEP_MS * 1000 );
			$waited += self::STEP_MS;
		} while ( $waited < self::WAIT_MS );
		return null;
	}

	/**
	 * One attempt.
	 *
	 * @param int $run_id Run id.
	 * @return string|null
	 */
	public function try_acquire( int $run_id ): ?string {
		$name  = self::name( $run_id );
		$owner = bin2hex( random_bytes( 8 ) );
		$now   = (int) call_user_func( $this->now );
		$value = array(
			'owner'   => $owner,
			'expires' => $now + self::TTL,
		);
		if ( add_option( $name, $value, '', 'no' ) ) {
			return $owner;
		}
		wp_cache_delete( $name, 'options' );
		$cur = get_option( $name, null );
		if ( ! is_array( $cur ) || (int) ( $cur['expires'] ?? 0 ) < $now - self::GRACE ) {
			delete_option( $name );
			if ( add_option( $name, $value, '', 'no' ) ) {
				return $owner;
			}
		}
		return null;
	}

	/**
	 * Releases the lock when still owned.
	 *
	 * @param int    $run_id Run id.
	 * @param string $owner  Owner token.
	 * @return void
	 */
	public function release( int $run_id, string $owner ): void {
		$name = self::name( $run_id );
		wp_cache_delete( $name, 'options' );
		$cur = get_option( $name, null );
		if ( is_array( $cur ) && hash_equals( (string) ( $cur['owner'] ?? '' ), $owner ) ) {
			delete_option( $name );
		}
	}
}
