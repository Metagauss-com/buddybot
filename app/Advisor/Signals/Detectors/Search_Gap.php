<?php
/**
 * Internal-search gap detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\Tokenizer;

defined( 'ABSPATH' ) || exit;

/**
 * Site search term seen >= 5 times in W0 with no post token overlap >= 0.4 ("no result clicks" is not tracked, A-10-13).
 */
final class Search_Gap implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'search_gap';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'wp_search' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		if ( ! $ctx->windows->has_search_log() ) {
			return Detector_Context::skip( 'no_search_log' );
		}
		$t       = $ctx->thresholds->get( $this->id() );
		$allowed = $ctx->allowed( $ctx->index->post_ids() );
		$out     = array();
		foreach ( $ctx->windows->search_terms( 'W0', (int) $t['min_count'] ) as $term => $count ) {
			$term = (string) $term;
			$tok  = Tokenizer::tokens( $term, '' === $ctx->lang ? 'en' : $ctx->lang );
			if ( array() === $tok || $ctx->index->best_overlap( $tok, $allowed ) >= (float) $t['max_overlap'] ) {
				continue;
			}
			$out[] = new Signal(
				$this->id(),
				0,
				$term,
				array(
					'impressions'    => $count,
					'searches'       => $count,
					'effort_inverse' => 0.3,
				),
				array( Signal::ref( 'wp', 'W0', 0, Hasher::sha1( '_search:' . $term ) ) )
			);
		}
		return $out;
	}
}
