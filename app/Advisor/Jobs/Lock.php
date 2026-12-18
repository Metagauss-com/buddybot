<?php
/**
 * Named option locks with lease, heartbeat and reaper (SRS 08 JOB-130..133; closes A-06-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value: JSON string {owner: 32 hex, expires, pid, host}. Acquire = insert-if-absent; on conflict
 * the row is read fresh and, when expired past GRACE, removed by compare-and-delete on its exact
 * value before one more insert. Release and heartbeat compare on the exact value, so a process can
 * never delete or extend a lock another process took over. A value that is not this JSON shape (the
 * WP-06 array format) counts as expired. Never uses transients.
 */
final class Lock {

	public const GRACE   = 10;
	public const NAME_RE = '/^[a-z0-9_]{1,40}$/';

	/**
	 * Repository.
	 *
	 * @var LockRepository
	 */
	private LockRepository $repo;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Sleeper: receives microseconds.
	 *
	 * @var callable
	 */
	private $sleeper;

	/**
	 * Constructor.
	 *
	 * @param LockRepository $repo    Repository.
	 * @param callable|null  $now     Unix time; default Clock::now().
	 * @param callable|null  $sleeper Receives microseconds; default 'usleep'.
	 */
	public function __construct( LockRepository $repo, ?callable $now = null, ?callable $sleeper = null ) {
		$this->repo    = $repo;
		$this->now     = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->sleeper = null === $sleeper ? 'usleep' : $sleeper;
	}

	/**
	 * Option name of a lock.
	 *
	 * @param string $name Lock name.
	 * @return string
	 */
	public static function option( string $name ): string {
		return Options::LOCK_PREFIX . $name;
	}

	/**
	 * Whether a lock name is valid.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function valid_name( string $name ): bool {
		return 1 === preg_match( self::NAME_RE, $name );
	}

	/**
	 * Acquires, waiting up to $wait_ms through the injected sleeper.
	 *
	 * @param string $name    Lock name.
	 * @param int    $ttl     Lease seconds.
	 * @param int    $wait_ms Max wait.
	 * @param int    $step_ms Poll step.
	 * @return Lock_Handle|null
	 */
	public function acquire( string $name, int $ttl, int $wait_ms = 0, int $step_ms = 50 ): ?Lock_Handle {
		$waited = 0;
		$step   = max( 1, $step_ms );
		while ( true ) {
			$h = $this->try_acquire( $name, $ttl );
			if ( null !== $h || $waited >= $wait_ms ) {
				return $h;
			}
			call_user_func( $this->sleeper, $step * 1000 );
			$waited += $step;
		}
	}

	/**
	 * One attempt.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Lease seconds.
	 * @return Lock_Handle|null
	 */
	public function try_acquire( string $name, int $ttl ): ?Lock_Handle {
		if ( ! self::valid_name( $name ) ) {
			return null;
		}
		$opt   = self::option( $name );
		$owner = bin2hex( random_bytes( 16 ) );
		$exp   = $this->now() + max( 1, $ttl );
		$value = self::encode( $owner, $exp );
		if ( $this->repo->insert( $opt, $value ) ) {
			return new Lock_Handle( $name, $owner, $value, $exp );
		}
		$cur = $this->repo->read_fresh( $opt );
		if ( null !== $cur && ! $this->is_expired( $cur ) ) {
			return null;
		}
		if ( null !== $cur && ! $this->repo->compare_and_delete( $opt, $cur ) ) {
			return null; // Someone else took it over or released it first.
		}
		return $this->repo->insert( $opt, $value ) ? new Lock_Handle( $name, $owner, $value, $exp ) : null;
	}

	/**
	 * Extends the lease. False when the lock is no longer ours (the caller stops work).
	 *
	 * @param Lock_Handle $h   Handle (updated through the return of extend()).
	 * @param int         $ttl Lease seconds from now.
	 * @return bool
	 */
	public function heartbeat( Lock_Handle $h, int $ttl ): bool {
		return null !== $this->extend( $h, $ttl );
	}

	/**
	 * Extends the lease and returns the new handle (null when lost).
	 *
	 * @param Lock_Handle $h   Handle.
	 * @param int         $ttl Lease seconds from now.
	 * @return Lock_Handle|null
	 */
	public function extend( Lock_Handle $h, int $ttl ): ?Lock_Handle {
		$exp   = $this->now() + max( 1, $ttl );
		$value = self::encode( $h->owner(), $exp );
		if ( $value === $h->value() ) {
			return $this->repo->read_fresh( self::option( $h->name() ) ) === $value ? $h : null;
		}
		return $this->repo->compare_and_swap( self::option( $h->name() ), $h->value(), $value ) ? $h->with_expires( $exp, $value ) : null;
	}

	/**
	 * Releases the lock only when it still holds this handle's exact value.
	 *
	 * @param Lock_Handle $h Handle.
	 * @return bool
	 */
	public function release( Lock_Handle $h ): bool {
		return $this->repo->compare_and_delete( self::option( $h->name() ), $h->value() );
	}

	/**
	 * Decoded holder for status displays, or null.
	 *
	 * @param string $name Lock name.
	 * @return array|null {owner, expires, pid, host, expired}
	 */
	public function holder( string $name ): ?array {
		$cur = $this->repo->read_fresh( self::option( $name ) );
		if ( null === $cur ) {
			return null;
		}
		$d = self::decode( $cur );
		return null === $d ? array(
			'owner'   => '',
			'expires' => 0,
			'pid'     => 0,
			'host'    => '',
			'expired' => true,
		) : $d + array( 'expired' => $this->is_expired( $cur ) );
	}

	/**
	 * Removes a lock that is past GRACE (compare-and-delete).
	 *
	 * @param string $name Lock name.
	 * @return bool True when a stale row was removed.
	 */
	public function reap( string $name ): bool {
		$opt = self::option( $name );
		$cur = $this->repo->read_fresh( $opt );
		return null !== $cur && $this->is_expired( $cur ) && $this->repo->compare_and_delete( $opt, $cur );
	}

	/**
	 * Owner of a raw stored value ('' when not this format).
	 *
	 * @param string $raw Raw value.
	 * @return string
	 */
	public static function owner_of( string $raw ): string {
		$d = self::decode( $raw );
		return null === $d ? '' : $d['owner'];
	}

	/**
	 * Whether a raw value is expired past GRACE (unknown format = expired).
	 *
	 * @param string $raw Raw value.
	 * @return bool
	 */
	public function is_expired( string $raw ): bool {
		$d = self::decode( $raw );
		return null === $d || $d['expires'] < $this->now() - self::GRACE;
	}

	/**
	 * JSON value.
	 *
	 * @param string $owner   Owner.
	 * @param int    $expires Expiry.
	 * @return string
	 */
	private static function encode( string $owner, int $expires ): string {
		$host = function_exists( 'gethostname' ) ? (string) gethostname() : '';
		return (string) wp_json_encode(
			array(
				'owner'   => $owner,
				'expires' => $expires,
				'pid'     => (int) getmypid(),
				'host'    => substr( preg_replace( '/[^A-Za-z0-9._-]/', '', $host ), 0, 64 ),
			)
		);
	}

	/**
	 * Decodes a stored value; null when not the JOB-130 shape.
	 *
	 * @param string $raw Raw value.
	 * @return array|null
	 */
	private static function decode( string $raw ): ?array {
		$d = json_decode( $raw, true );
		if ( ! is_array( $d ) || ! is_string( $d['owner'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{32}$/', $d['owner'] ) || ! is_int( $d['expires'] ?? null ) ) {
			return null;
		}
		return array(
			'owner'   => $d['owner'],
			'expires' => $d['expires'],
			'pid'     => (int) ( $d['pid'] ?? 0 ),
			'host'    => (string) ( $d['host'] ?? '' ),
		);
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
