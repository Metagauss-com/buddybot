<?php
/**
 * Date window value object (SRS 04 8.2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inclusive Y-m-d window.
 */
final class Window {

	public const LABELS = array( 'W0', 'W1', 'W90', 'WY', 'custom' );

	/**
	 * Start (Y-m-d).
	 *
	 * @var string
	 */
	public string $start;

	/**
	 * End (Y-m-d).
	 *
	 * @var string
	 */
	public string $end;

	/**
	 * Label.
	 *
	 * @var string
	 */
	public string $label;

	/**
	 * Constructor.
	 *
	 * @param string $start Start.
	 * @param string $end   End.
	 * @param string $label Label.
	 * @throws \InvalidArgumentException On bad dates or label.
	 */
	public function __construct( string $start, string $end, string $label = 'custom' ) {
		if ( ! self::valid_date( $start ) || ! self::valid_date( $end ) || $start > $end || ! in_array( $label, self::LABELS, true ) ) {
			throw new \InvalidArgumentException( 'Invalid window.' );
		}
		$this->start = $start;
		$this->end   = $end;
		$this->label = $label;
	}

	/**
	 * Builds a window or returns null on invalid input.
	 *
	 * @param string $start Start.
	 * @param string $end   End.
	 * @return self|null
	 */
	public static function try_make( string $start, string $end ): ?self {
		try {
			return new self( $start, $end );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Whether a string is a real Y-m-d date.
	 *
	 * @param string $d Date.
	 * @return bool
	 */
	public static function valid_date( string $d ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Days in the window (inclusive).
	 *
	 * @return int
	 */
	public function days(): int {
		return (int) ( ( strtotime( $this->end . ' 00:00:00 UTC' ) - strtotime( $this->start . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'start' => $this->start,
			'end'   => $this->end,
			'label' => $this->label,
		);
	}
}
