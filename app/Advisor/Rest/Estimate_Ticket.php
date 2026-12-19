<?php
/**
 * Estimate tickets: the proof of a cost estimate that POST /runs requires (SRS 08 JOB-051, H-01).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Issued by POST /estimate and by POST /runs with mode dry_run; valid for 60 minutes for the user who
 * asked for it. Stored as a transient holding only ids, numbers and a timestamp (no text, no secrets).
 */
final class Estimate_Ticket {

	public const TTL    = 3600;
	public const PREFIX = 'bbai_est_';

	/**
	 * Stores a ticket for the current user.
	 *
	 * @param array $levels Quality => max_micros.
	 * @param int   $posts  Post count the estimate covered.
	 * @return string Ticket id.
	 */
	public static function issue( array $levels, int $posts ): string {
		try {
			$id = 'est_' . bin2hex( random_bytes( 12 ) );
		} catch ( \Throwable $e ) {
			$id = 'est_' . substr( md5( uniqid( '', true ) ), 0, 24 );
		}
		set_transient(
			self::PREFIX . $id,
			array(
				'user'    => get_current_user_id(),
				'created' => Clock::now(),
				'levels'  => $levels,
				'posts'   => $posts,
			),
			self::TTL
		);
		return $id;
	}

	/**
	 * Reads a ticket; null when unknown, expired or issued to another user.
	 *
	 * @param string $id Ticket id.
	 * @return array|null
	 */
	public static function find( string $id ): ?array {
		if ( 1 !== preg_match( '/^est_[a-f0-9]{24}$/', $id ) ) {
			return null;
		}
		$row = get_transient( self::PREFIX . $id );
		if ( ! is_array( $row ) || (int) ( $row['user'] ?? 0 ) !== get_current_user_id() || get_current_user_id() < 1 ) {
			return null;
		}
		if ( Clock::now() - (int) ( $row['created'] ?? 0 ) > self::TTL ) {
			return null;
		}
		return $row;
	}

	/**
	 * Uses a ticket up (one run per estimate).
	 *
	 * @param string $id Ticket id.
	 * @return void
	 */
	public static function consume( string $id ): void {
		delete_transient( self::PREFIX . $id );
	}
}
