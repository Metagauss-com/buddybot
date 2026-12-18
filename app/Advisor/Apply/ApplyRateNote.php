<?php
/**
 * Apply-rate note for the accept dialog (SRS 07 SUG-177; WP-16d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read only and never blocks. Counts site-wide applies in the last 24 hours (A-16d-3): more than
 * `bbai_apply_soft_cap` (default 25) edits, or 5 or more new drafts, returns the catalogue
 * sentence AI-APL-029; else null.
 */
final class ApplyRateNote {

	public const SOFT_CAP   = 25;
	public const DRAFTS_CAP = 5;

	/**
	 * Repository.
	 *
	 * @var SuggestionRepository
	 */
	private $repo;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo Suggestions.
	 */
	public function __construct( SuggestionRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * The note, or null.
	 *
	 * @param int $user_id Acting user (unused: the count is site-wide).
	 * @return string|null
	 */
	public function note( int $user_id ): ?string {
		unset( $user_id );
		$since  = gmdate( 'Y-m-d H:i:s', strtotime( Clock::now_gmt() . ' UTC' ) - DAY_IN_SECONDS );
		$cap    = (int) apply_filters( 'bbai_apply_soft_cap', self::SOFT_CAP );
		$cap    = $cap > 0 ? $cap : self::SOFT_CAP;
		$edits  = $this->repo->count_applied_since( array( 'edit_existing', 'merge_redirect', 'media_alt' ), $since );
		$drafts = $this->repo->count_applied_since( array( 'new_post' ), $since );
		if ( $edits > $cap || $drafts >= self::DRAFTS_CAP ) {
			return (string) ErrorCatalogue::get( 'AI-APL-029' )['admin_message'];
		}
		return null;
	}
}
