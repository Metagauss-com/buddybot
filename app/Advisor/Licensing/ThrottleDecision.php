<?php
/**
 * Throttle decision (SRS 11 LIC-063; immutable, A-11-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Providers\Site_Time;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Units granted for one run, the binding limit and when more is allowed.
 */
final class ThrottleDecision {

	public const FACTORS = array( 'per_run', 'weekly_pace', 'monthly', 'interval', 'new_posts_run', 'new_posts_month', 'none' );

	/**
	 * Values.
	 *
	 * @var array
	 */
	private array $v;

	/**
	 * Use make().
	 *
	 * @param array $v Values.
	 */
	private function __construct( array $v ) {
		$this->v = $v;
	}

	/**
	 * Builds a decision; granted is clamped to 0..requested.
	 *
	 * @param int         $requested          Units asked for.
	 * @param int         $granted            Units allowed now.
	 * @param string      $limiting_factor    One of FACTORS.
	 * @param string|null $deferred_until_gmt When more is allowed.
	 * @param string      $reason_code        '' or a catalogue code.
	 * @param string      $meter              Meter.
	 * @param string      $reservation_id     Reservation id.
	 * @param array       $trimmed            e.g. array( 'new_posts' => 1 ).
	 * @return self
	 */
	public static function make( int $requested, int $granted, string $limiting_factor, ?string $deferred_until_gmt, string $reason_code, string $meter, string $reservation_id, array $trimmed = array() ): self {
		$requested = max( 0, $requested );
		return new self(
			array(
				'requested'          => $requested,
				'granted'            => max( 0, min( $requested, $granted ) ),
				'limiting_factor'    => in_array( $limiting_factor, self::FACTORS, true ) ? $limiting_factor : 'none',
				'deferred_until_gmt' => $deferred_until_gmt,
				'reason_code'        => $reason_code,
				'meter'              => $meter,
				'reservation_id'     => $reservation_id,
				'trimmed'            => $trimmed,
			)
		);
	}

	/**
	 * Units granted.
	 *
	 * @return int
	 */
	public function granted(): int {
		return $this->v['granted'];
	}

	/**
	 * Units requested.
	 *
	 * @return int
	 */
	public function requested(): int {
		return $this->v['requested'];
	}

	/**
	 * Catalogue code or ''.
	 *
	 * @return string
	 */
	public function reason_code(): string {
		return $this->v['reason_code'];
	}

	/**
	 * When more is allowed (GMT) or null.
	 *
	 * @return string|null
	 */
	public function deferred_until_gmt(): ?string {
		return $this->v['deferred_until_gmt'];
	}

	/**
	 * Binding limit.
	 *
	 * @return string
	 */
	public function limiting_factor(): string {
		return $this->v['limiting_factor'];
	}

	/**
	 * Meter.
	 *
	 * @return string
	 */
	public function meter(): string {
		return $this->v['meter'];
	}

	/**
	 * Reservation id.
	 *
	 * @return string
	 */
	public function reservation_id(): string {
		return $this->v['reservation_id'];
	}

	/**
	 * Trimmed units per kind.
	 *
	 * @return array
	 */
	public function trimmed(): array {
		return $this->v['trimmed'];
	}

	/**
	 * Admin message from the catalogue with {date} in the site format; '' when nothing was throttled.
	 *
	 * @return string
	 */
	public function message(): string {
		if ( '' === $this->v['reason_code'] ) {
			return '';
		}
		$entry = ErrorCatalogue::get( $this->v['reason_code'] );
		$date  = '';
		if ( null !== $this->v['deferred_until_gmt'] ) {
			$ts     = strtotime( $this->v['deferred_until_gmt'] . ' UTC' );
			$format = (string) get_option( 'date_format', 'Y-m-d' );
			$date   = false === $ts ? '' : Site_Time::format( '' === $format ? 'Y-m-d' : $format, $ts );
		}
		return str_replace( '{date}', $date, (string) $entry['admin_message'] );
	}

	/**
	 * Plain array (UI props, logs, CLI).
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->v + array( 'message' => $this->message() );
	}
}
