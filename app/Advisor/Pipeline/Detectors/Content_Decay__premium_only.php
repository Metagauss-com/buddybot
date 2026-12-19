<?php
/**
 * Content decay detector (SRS 04 8.4, GOO-093; premium, WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Page with clicks in the last 28 days (W0) below 70% of the 28 days before (W1), at least 30 clicks
 * in W1, a post older than 180 days, and, when the year-ago window holds clicks for the page, a drop
 * against that window too (a dip that also happened a year ago is seasonal and is left alone).
 */
final class Content_Decay implements Detector {

	public const DEFAULTS = array(
		'ratio'          => 0.7,
		'min_prior'      => 30,
		'min_age_days'   => 180,
		'seasonal_ratio' => 0.85,
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'content_decay';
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
		$prior = $ctx->windows->page_totals( 'W1' );
		if ( array() === $prior ) {
			return Detector_Context::skip( 'no_prior_window' );
		}
		$t       = $ctx->thresholds->get( $this->id() ) + self::DEFAULTS;
		$now     = $ctx->windows->page_totals( 'W0' );
		$year    = $ctx->windows->page_totals( 'WY' );
		$allowed = array_flip( $ctx->allowed( array_keys( $prior ) ) );
		$oldest  = Clock::now() - (int) $t['min_age_days'] * DAY_IN_SECONDS;
		$out     = array();
		foreach ( $prior as $post_id => $before ) {
			if ( ! isset( $allowed[ $post_id ] ) || $before['clicks'] < (float) $t['min_prior'] ) {
				continue;
			}
			$clicks = isset( $now[ $post_id ] ) ? (float) $now[ $post_id ]['clicks'] : 0.0;
			if ( $clicks >= (float) $t['ratio'] * $before['clicks'] ) {
				continue;
			}
			if ( isset( $year[ $post_id ] ) && $year[ $post_id ]['clicks'] > 0 && $clicks >= (float) $t['seasonal_ratio'] * $year[ $post_id ]['clicks'] ) {
				continue; // Seasonal: the same period a year ago was just as low.
			}
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || (int) strtotime( (string) $post->post_date_gmt . ' UTC' ) > $oldest ) {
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
					'clicks_w1'      => (float) $before['clicks'],
					'impressions'    => (float) $w0['impressions'],
					'impressions_w0' => (float) $w0['impressions'],
					'position'       => (float) $w0['position'],
					'ctr'            => (float) $w0['ctr'],
					'gap'            => max( 0.0, 1.0 - $clicks / (float) $before['clicks'] ),
					'effort_inverse' => 0.6,
				),
				array( Signal::ref( $w0['source'], 'W0', (int) $post_id ), Signal::ref( $before['source'], 'W1', (int) $post_id ) )
			);
		}
		return $out;
	}
}
