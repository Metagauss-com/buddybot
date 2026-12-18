<?php
/**
 * Named option lock (WP-10; same add_option technique as Providers\Budget_Lock, which is run-bound).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The lock row is an add_option INSERT on a unique option_name, so only one process wins. An expired lock is taken
 * over. Never waits or sleeps. Same known gap as Budget_Lock (A-06-14): takeover and owner-checked
 * release are read-then-delete through the options API; WP-12's lock helper replaces the internals.
 */
final class Lock {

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
	 * Option name.
	 *
	 * @param string $name Lock name ([a-z0-9_]).
	 * @return string
	 */
	public static function option( string $name ): string {
		return Options::LOCK_PREFIX . (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $name ) );
	}

	/**
	 * One attempt.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds.
	 * @return string|null Owner token, or null when held.
	 */
	public function acquire( string $name, int $ttl ): ?string {
		$opt   = self::option( $name );
		$owner = bin2hex( random_bytes( 8 ) );
		$now   = (int) call_user_func( $this->now );
		$value = array(
			'owner'   => $owner,
			'expires' => $now + max( 1, $ttl ),
		);
		if ( add_option( $opt, $value, '', 'no' ) ) {
			return $owner;
		}
		wp_cache_delete( $opt, 'options' );
		$cur = get_option( $opt, null );
		if ( ! is_array( $cur ) || (int) ( $cur['expires'] ?? 0 ) < $now ) {
			delete_option( $opt );
			if ( add_option( $opt, $value, '', 'no' ) ) {
				return $owner;
			}
		}
		return null;
	}

	/**
	 * Releases when still owned.
	 *
	 * @param string $name  Lock name.
	 * @param string $owner Token.
	 * @return void
	 */
	public function release( string $name, string $owner ): void {
		$opt = self::option( $name );
		wp_cache_delete( $opt, 'options' );
		$cur = get_option( $opt, null );
		if ( is_array( $cur ) && hash_equals( (string) ( $cur['owner'] ?? '' ), $owner ) ) {
			delete_option( $opt );
		}
	}

	/**
	 * Removes the lock whoever holds it (CLI reset only).
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	public function force_release( string $name ): void {
		delete_option( self::option( $name ) );
	}
}
