<?php
/**
 * Usage windows in the site timezone (SRS 11 LIC-062).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Providers\Site_Time;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calendar month and ISO week (Monday start) in the site timezone, as GMT bounds [start, end).
 * Site_Time::periods() gives local dates only, so this helper converts them (reuses Site_Time::timezone()).
 */
final class Windows {

	/**
	 * Calendar month containing $ts.
	 *
	 * @param int $ts Unix time.
	 * @return array{0:string,1:string} GMT start, GMT end (exclusive).
	 */
	public static function month( int $ts ): array {
		$local = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( Site_Time::timezone() );
		$start = new \DateTimeImmutable( $local->format( 'Y-m-01 00:00:00' ), Site_Time::timezone() );
		return array( self::gmt( $start ), self::gmt( $start->modify( '+1 month' ) ) );
	}

	/**
	 * ISO week (Monday 00:00 local) containing $ts.
	 *
	 * @param int $ts Unix time.
	 * @return array{0:string,1:string} GMT start, GMT end (exclusive).
	 */
	public static function week( int $ts ): array {
		$local = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( Site_Time::timezone() );
		$days  = (int) $local->format( 'N' ) - 1;
		$start = new \DateTimeImmutable( $local->format( 'Y-m-d 00:00:00' ), Site_Time::timezone() );
		$start = $start->modify( '-' . $days . ' days' );
		return array( self::gmt( $start ), self::gmt( $start->modify( '+7 days' ) ) );
	}

	/**
	 * GMT datetime string.
	 *
	 * @param \DateTimeImmutable $d Date.
	 * @return string
	 */
	private static function gmt( \DateTimeImmutable $d ): string {
		return gmdate( 'Y-m-d H:i:s', $d->getTimestamp() );
	}
}
