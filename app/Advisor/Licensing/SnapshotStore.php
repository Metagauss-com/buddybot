<?php
/**
 * Licence snapshot option (SRS 11 LIC-043, LIC-051).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option `dpwap_ai_plan_snapshot` (autoload no). Holds a licence hash only, never an id or key.
 * TTL 12 h before a soft refresh is due; the last good snapshot is honoured for 7 days.
 */
final class SnapshotStore {

	public const TTL_SECONDS   = 43200;
	public const GRACE_SECONDS = 604800;
	public const SOURCES       = array( 'freemius', 'default' );

	/**
	 * Default shape (LIC-043; `bridge` kept always empty, D-088).
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'plan'            => 'free',
			'source'          => 'default',
			'is_trial'        => false,
			'trial_ends_gmt'  => null,
			'license_hash'    => '',
			'sites_allowed'   => null,
			'resolved_gmt'    => null,
			'grace_until_gmt' => null,
			'bridge'          => array(),
		);
	}

	/**
	 * Stored snapshot merged on defaults (known keys only).
	 *
	 * @return array
	 */
	public function get(): array {
		$stored = get_option( Options::PLAN_SNAPSHOT, array() );
		return self::clean( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Stores a snapshot (known keys only, sanitised, autoload no).
	 *
	 * @param array $s Snapshot.
	 * @return void
	 */
	public function put( array $s ): void {
		update_option( Options::PLAN_SNAPSHOT, self::clean( $s ), false );
	}

	/**
	 * Whether the snapshot is younger than the TTL.
	 *
	 * @param int|null $now Unix time (default Clock::now()).
	 * @return bool
	 */
	public function is_fresh( ?int $now = null ): bool {
		$ts = self::ts( $this->get()['resolved_gmt'] );
		return null !== $ts && ( null === $now ? Clock::now() : $now ) - $ts < self::TTL_SECONDS;
	}

	/**
	 * Whether the snapshot is still honoured (before grace_until_gmt).
	 *
	 * @param int|null $now Unix time (default Clock::now()).
	 * @return bool
	 */
	public function in_grace( ?int $now = null ): bool {
		$ts = self::ts( $this->get()['grace_until_gmt'] );
		return null !== $ts && ( null === $now ? Clock::now() : $now ) < $ts;
	}

	/**
	 * Deletes the snapshot (CLI, tests).
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( Options::PLAN_SNAPSHOT );
	}

	/**
	 * GMT datetime to unix time.
	 *
	 * @param mixed $gmt Datetime.
	 * @return int|null
	 */
	public static function ts( $gmt ): ?int {
		if ( ! is_string( $gmt ) || '' === $gmt ) {
			return null;
		}
		$ts = strtotime( $gmt . ' UTC' );
		return false === $ts ? null : $ts;
	}

	/**
	 * Keeps known keys with safe types.
	 *
	 * @param array $s Raw.
	 * @return array
	 */
	private static function clean( array $s ): array {
		$d   = self::defaults();
		$out = array(
			'plan'            => isset( $s['plan'] ) && is_string( $s['plan'] ) && 1 === preg_match( '/^[a-z]{1,20}$/', $s['plan'] ) ? $s['plan'] : $d['plan'],
			'source'          => isset( $s['source'] ) && in_array( $s['source'], self::SOURCES, true ) ? $s['source'] : $d['source'],
			'is_trial'        => ! empty( $s['is_trial'] ),
			'trial_ends_gmt'  => self::gmt_or_null( $s['trial_ends_gmt'] ?? null ),
			'license_hash'    => isset( $s['license_hash'] ) && is_string( $s['license_hash'] ) && 1 === preg_match( '/^[a-f0-9]{40}$/', $s['license_hash'] ) ? $s['license_hash'] : '',
			'sites_allowed'   => isset( $s['sites_allowed'] ) && is_numeric( $s['sites_allowed'] ) ? (int) $s['sites_allowed'] : null,
			'resolved_gmt'    => self::gmt_or_null( $s['resolved_gmt'] ?? null ),
			'grace_until_gmt' => self::gmt_or_null( $s['grace_until_gmt'] ?? null ),
			'bridge'          => array(),
		);
		return $out;
	}

	/**
	 * A 'Y-m-d H:i:s' string or null.
	 *
	 * @param mixed $v Value.
	 * @return string|null
	 */
	private static function gmt_or_null( $v ): ?string {
		return is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) ? $v : null;
	}
}
