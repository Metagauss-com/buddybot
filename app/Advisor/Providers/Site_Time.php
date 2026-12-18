<?php
/**
 * Site-timezone dates for budget periods and ledger usage_date (AIP-110, A-06-12).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the timezone_string / gmt_offset options directly (no wp_timezone(), which needs WP 5.3;
 * Plugin Check requires-WP rule, as in WP-05's bundle builder).
 */
final class Site_Time {

	/**
	 * Site timezone.
	 *
	 * @return \DateTimeZone
	 */
	public static function timezone(): \DateTimeZone {
		$name = get_option( 'timezone_string', '' );
		if ( is_string( $name ) && '' !== $name ) {
			try {
				return new \DateTimeZone( $name );
			} catch ( \Exception $e ) {
				unset( $e ); // Fall back to the offset.
			}
		}
		$offset  = (float) get_option( 'gmt_offset', 0 );
		$seconds = (int) round( $offset * 3600 );
		$sign    = $seconds < 0 ? '-' : '+';
		$abs     = abs( $seconds );
		return new \DateTimeZone( sprintf( '%s%02d:%02d', $sign, intdiv( $abs, 3600 ), intdiv( $abs % 3600, 60 ) ) );
	}

	/**
	 * Formats a unix time in the site timezone.
	 *
	 * @param string $format Format.
	 * @param int    $ts     Unix time.
	 * @return string
	 */
	public static function format( string $format, int $ts ): string {
		$d = new \DateTimeImmutable( '@' . $ts );
		return $d->setTimezone( self::timezone() )->format( $format );
	}

	/**
	 * Site-timezone date Y-m-d.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function date( int $ts ): string {
		return self::format( 'Y-m-d', $ts );
	}

	/**
	 * Day and calendar-month ranges in the site timezone.
	 *
	 * @param int $ts Unix time.
	 * @return array{day:array{0:string,1:string},month:array{0:string,1:string}}
	 */
	public static function periods( int $ts ): array {
		$day = self::date( $ts );
		return array(
			'day'   => array( $day, $day ),
			'month' => array( self::format( 'Y-m-01', $ts ), self::format( 'Y-m-t', $ts ) ),
		);
	}
}
