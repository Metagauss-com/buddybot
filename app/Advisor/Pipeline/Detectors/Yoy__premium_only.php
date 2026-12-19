<?php
/**
 * Year-over-year detector (SRS 04 8.4, D-088; premium, WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Page whose clicks in the last 28 days (W0) are below 70% of the same 28 days a year ago (WY), with
 * at least 30 clicks a year ago. Nothing runs without a year-ago window (skipped:no_year_ago_data).
 */
final class Yoy implements Detector {

	public const DEFAULTS = array(
		'ratio'     => 0.7,
		'min_prior' => 30,
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'yoy';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'page_totals' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		if ( ! $ctx->windows->has_search_data() ) {
			return Detector_Context::skip( 'no_data' );
		}
		$year = $ctx->windows->page_totals( 'WY' );
		if ( array() === $year ) {
			return Detector_Context::skip( 'no_year_ago_data' );
		}
		$t       = $ctx->thresholds->get( $this->id() ) + self::DEFAULTS;
		$now     = $ctx->windows->page_totals( 'W0' );
		$allowed = array_flip( $ctx->allowed( array_keys( $year ) ) );
		$out     = array();
		foreach ( $year as $post_id => $before ) {
			if ( ! isset( $allowed[ $post_id ] ) || $before['clicks'] < (float) $t['min_prior'] ) {
				continue;
			}
			$clicks = isset( $now[ $post_id ] ) ? (float) $now[ $post_id ]['clicks'] : 0.0;
			if ( $clicks >= (float) $t['ratio'] * $before['clicks'] ) {
				continue;
			}
			$w0    = $now[ $post_id ] ?? array(
				'source'      => $before['source'],
				'impressions' => 0,
				'ctr'         => 0.0,
				'position'    => 0.0,
			);
			$out[] = new Signal(
				$this->id(),
				(int) $post_id,
				'',
				array(
					'clicks_w0'      => $clicks,
					'clicks_wy'      => (float) $before['clicks'],
					'impressions'    => (float) $w0['impressions'],
					'impressions_w0' => (float) $w0['impressions'],
					'position'       => (float) $w0['position'],
					'ctr'            => (float) $w0['ctr'],
					'gap'            => max( 0.0, 1.0 - $clicks / (float) $before['clicks'] ),
					'effort_inverse' => 0.6,
				),
				array( Signal::ref( $w0['source'], 'W0', (int) $post_id ), Signal::ref( $before['source'], 'WY', (int) $post_id ) )
			);
		}
		return $out;
	}
}
