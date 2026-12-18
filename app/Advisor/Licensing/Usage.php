<?php
/**
 * Meter usage in a window (SRS 11 LIC-062, LIC-066; immutable, A-11-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used vs limit; -1 limit = unlimited.
 */
final class Usage {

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
	 * Builds a usage value.
	 *
	 * @param string $meter            Meter.
	 * @param int    $used             Units used.
	 * @param int    $limit            Limit (-1 unlimited).
	 * @param string $window_start_gmt Window start.
	 * @param string $window_end_gmt   Window end (exclusive).
	 * @return self
	 */
	public static function make( string $meter, int $used, int $limit, string $window_start_gmt, string $window_end_gmt ): self {
		return new self(
			array(
				'meter'            => $meter,
				'used'             => max( 0, $used ),
				'limit'            => $limit < 0 ? -1 : $limit,
				'window_start_gmt' => $window_start_gmt,
				'window_end_gmt'   => $window_end_gmt,
			)
		);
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
	 * Units used.
	 *
	 * @return int
	 */
	public function used(): int {
		return $this->v['used'];
	}

	/**
	 * Limit (-1 unlimited).
	 *
	 * @return int
	 */
	public function limit(): int {
		return $this->v['limit'];
	}

	/**
	 * Remaining units; -1 when unlimited.
	 *
	 * @return int
	 */
	public function remaining(): int {
		return $this->v['limit'] < 0 ? -1 : max( 0, $this->v['limit'] - $this->v['used'] );
	}

	/**
	 * Percent used (0 when unlimited, 100 when the limit is 0).
	 *
	 * @return int
	 */
	public function percent(): int {
		if ( $this->v['limit'] < 0 ) {
			return 0;
		}
		if ( 0 === $this->v['limit'] ) {
			return 100;
		}
		return (int) min( 100, floor( $this->v['used'] * 100 / $this->v['limit'] ) );
	}

	/**
	 * Whether 80 % of a limited meter is used (LIC-066; the notice is WP-17).
	 *
	 * @return bool
	 */
	public function crossed_80(): bool {
		return $this->v['limit'] > 0 && $this->v['used'] * 100 >= 80 * $this->v['limit'];
	}

	/**
	 * Window start (GMT).
	 *
	 * @return string
	 */
	public function window_start_gmt(): string {
		return $this->v['window_start_gmt'];
	}

	/**
	 * Window end (GMT, exclusive).
	 *
	 * @return string
	 */
	public function window_end_gmt(): string {
		return $this->v['window_end_gmt'];
	}

	/**
	 * Plain array.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->v + array(
			'remaining'  => $this->remaining(),
			'percent'    => $this->percent(),
			'crossed_80' => $this->crossed_80(),
		);
	}
}
