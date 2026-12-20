<?php
/**
 * Email recipients, per-user preferences and send history (SRS 10 NTF-101, NTF-104, NTF-120; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications\Email;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recipients = setting `email_recipients` (user ids), else the user who granted consent; never
 * the site admin address. Every id must hold `bbai_review` (also after the `bbai_email_recipients` filter).
 * Prefs in user meta `bbai_email_prefs` `{digest: off|daily|weekly, critical: bool, hour: 0..23}`;
 * site default weekly. The digest frequency is the user's own choice on every plan (owner decision F-01).
 * Send history in user meta `bbai_email_state`.
 */
final class Recipients {

	public const FREQUENCIES  = array( 'off', 'daily', 'weekly' );
	public const DEFAULT_FREQ = 'weekly';
	public const DEFAULT_HOUR = 9;
	public const HISTORY_DAYS = 7;

	/**
	 * Recipient user ids (validated).
	 *
	 * @return int[]
	 */
	public function ids(): array {
		$set = Settings::get( Options::SET_EMAIL_RECIPIENTS, null );
		if ( is_array( $set ) && array() !== $set ) {
			$ids = array_map( 'intval', $set );
		} else {
			$consent = get_option( Options::CONSENT, array() );
			$ids     = is_array( $consent ) && ! empty( $consent['granted_by'] ) ? array( (int) $consent['granted_by'] ) : array();
		}
		$ids = apply_filters( 'bbai_email_recipients', $ids );
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $out, true ) && self::eligible( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * User exists and holds bbai_review.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function eligible( int $user_id ): bool {
		$u = get_userdata( $user_id );
		return $u instanceof \WP_User && '' !== (string) $u->user_email && user_can( $u, Capabilities::REVIEW );
	}

	/**
	 * Stored preferences with defaults.
	 *
	 * @param int $user_id User.
	 * @return array{digest:string,critical:bool,hour:int}
	 */
	public function prefs( int $user_id ): array {
		$raw  = get_user_meta( $user_id, Options::USER_META_EMAIL_PREFS, true );
		$raw  = is_array( $raw ) ? $raw : array();
		$hour = (int) Settings::get( Options::SET_EMAIL_HOUR, self::DEFAULT_HOUR );
		return array(
			'digest'   => in_array( $raw['digest'] ?? null, self::FREQUENCIES, true ) ? (string) $raw['digest'] : self::DEFAULT_FREQ,
			'critical' => isset( $raw['critical'] ) ? (bool) $raw['critical'] : true,
			'hour'     => isset( $raw['hour'] ) && is_numeric( $raw['hour'] ) ? max( 0, min( 23, (int) $raw['hour'] ) ) : max( 0, min( 23, $hour ) ),
		);
	}

	/**
	 * Saves validated preferences (unknown keys dropped); returns the effective prefs.
	 *
	 * @param int   $user_id User.
	 * @param array $in      digest, critical, hour (null hour = site default).
	 * @return array
	 */
	public function save_prefs( int $user_id, array $in ): array {
		$raw = get_user_meta( $user_id, Options::USER_META_EMAIL_PREFS, true );
		$raw = is_array( $raw ) ? $raw : array();
		if ( isset( $in['digest'] ) && in_array( $in['digest'], self::FREQUENCIES, true ) ) {
			$raw['digest'] = (string) $in['digest'];
		}
		if ( array_key_exists( 'critical', $in ) ) {
			$raw['critical'] = (bool) $in['critical'];
		}
		if ( array_key_exists( 'hour', $in ) ) {
			if ( null === $in['hour'] ) {
				unset( $raw['hour'] );
			} else {
				$raw['hour'] = max( 0, min( 23, (int) $in['hour'] ) );
			}
		}
		update_user_meta( $user_id, Options::USER_META_EMAIL_PREFS, $raw );
		return $this->prefs( $user_id );
	}

	/**
	 * Digest period in days for the user (0 = off).
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public function period_days( int $user_id ): int {
		$freq = $this->prefs( $user_id )['digest'];
		if ( 'off' === $freq ) {
			return 0;
		}
		return 'daily' === $freq ? 1 : 7;
	}

	/**
	 * Send state: last_digest (unix), retry (bool), sent (non-critical times), crit (critical
	 * times), keys (dedupe key => time), folded (critical mails held back for the next digest).
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function state( int $user_id ): array {
		$s = get_user_meta( $user_id, Options::USER_META_EMAIL_STATE, true );
		$s = is_array( $s ) ? $s : array();
		return array(
			'last_digest' => (int) ( $s['last_digest'] ?? 0 ),
			'retry'       => ! empty( $s['retry'] ),
			'sent'        => array_map( 'intval', (array) ( $s['sent'] ?? array() ) ),
			'crit'        => array_map( 'intval', (array) ( $s['crit'] ?? array() ) ),
			'keys'        => array_map( 'intval', (array) ( $s['keys'] ?? array() ) ),
			'folded'      => (int) ( $s['folded'] ?? 0 ),
			'fold_logged' => (int) ( $s['fold_logged'] ?? 0 ),
		);
	}

	/**
	 * Saves state (history older than 7 days dropped).
	 *
	 * @param int   $user_id User.
	 * @param array $s       State.
	 * @return void
	 */
	public function save_state( int $user_id, array $s ): void {
		$cut       = Clock::now() - self::HISTORY_DAYS * DAY_IN_SECONDS;
		$keep      = static function ( $t ) use ( $cut ) {
			return (int) $t > $cut;
		};
		$s['sent'] = array_values( array_filter( (array) ( $s['sent'] ?? array() ), $keep ) );
		$s['crit'] = array_values( array_filter( (array) ( $s['crit'] ?? array() ), $keep ) );
		$s['keys'] = array_filter( (array) ( $s['keys'] ?? array() ), $keep );
		update_user_meta( $user_id, Options::USER_META_EMAIL_STATE, $s );
	}

	/**
	 * Times in a list newer than a window.
	 *
	 * @param int[] $times  Unix times.
	 * @param int   $window Seconds.
	 * @return int
	 */
	public static function within( array $times, int $window ): int {
		$cut = Clock::now() - $window;
		return count(
			array_filter(
				$times,
				static function ( $t ) use ( $cut ) {
					return (int) $t > $cut;
				}
			)
		);
	}
}
