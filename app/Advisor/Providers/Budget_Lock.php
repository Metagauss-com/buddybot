<?php
/**
 * Per-run budget lock (AIP-112, JOB-131; A-06-14 closed by WP-12).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Jobs\Lock_Handle;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lock around budget check + reserve. Public API frozen since WP-06; the internals delegate to
 * Jobs\Lock (true compare-and-delete), name `budget_<run>`. The stored value is the JOB-130 JSON
 * string; an old WP-06 array value counts as expired and is removed by compare-and-delete.
 */
final class Budget_Lock {

	public const TTL     = 30;
	public const GRACE   = 10;
	public const WAIT_MS = 3000;
	public const STEP_MS = 50;
	private const PREFIX = 'budget_';

	/**
	 * Lock helper.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Handles held by this object: owner => handle.
	 *
	 * @var array<string,Lock_Handle>
	 */
	private array $held = array();

	/**
	 * Constructor.
	 *
	 * @param callable|null $sleeper Receives microseconds; default usleep.
	 * @param callable|null $now     Unix time; default Clock::now().
	 * @param Lock|null     $lock    Lock helper (default built over a new LockRepository).
	 */
	public function __construct( ?callable $sleeper = null, ?callable $now = null, ?Lock $lock = null ) {
		$this->lock = null === $lock ? new Lock( new LockRepository(), $now, $sleeper ) : $lock;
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
		return $this->keep( $this->lock->acquire( self::PREFIX . max( 0, $run_id ), self::TTL, self::WAIT_MS, self::STEP_MS ) );
	}

	/**
	 * One attempt.
	 *
	 * @param int $run_id Run id.
	 * @return string|null
	 */
	public function try_acquire( int $run_id ): ?string {
		return $this->keep( $this->lock->try_acquire( self::PREFIX . max( 0, $run_id ), self::TTL ) );
	}

	/**
	 * Releases the lock when still owned (compare-and-delete on the exact value).
	 *
	 * @param int    $run_id Run id.
	 * @param string $owner  Owner token.
	 * @return void
	 */
	public function release( int $run_id, string $owner ): void {
		$name = self::PREFIX . max( 0, $run_id );
		if ( isset( $this->held[ $owner ] ) && $this->held[ $owner ]->name() === $name ) {
			$this->lock->release( $this->held[ $owner ] );
			unset( $this->held[ $owner ] );
			return;
		}
		// Handle made by another object: rebuild it from the stored value when the owner matches.
		$repo = new LockRepository();
		$raw  = $repo->read_fresh( self::name( $run_id ) );
		if ( null !== $raw && '' !== $owner && hash_equals( Lock::owner_of( $raw ), $owner ) ) {
			$repo->compare_and_delete( self::name( $run_id ), $raw );
		}
	}

	/**
	 * Remembers a handle and returns its owner.
	 *
	 * @param Lock_Handle|null $h Handle.
	 * @return string|null
	 */
	private function keep( ?Lock_Handle $h ): ?string {
		if ( null === $h ) {
			return null;
		}
		$this->held[ $h->owner() ] = $h;
		return $h->owner();
	}
}
