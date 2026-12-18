<?php
/**
 * Plan usage counted from stored rows (SRS 11 LIC-063..065; a service, A-11-7).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts come from `dpwap_ai_suggestions` / `dpwap_ai_runs` rows, never from counters, so clock or
 * timezone changes cannot create units. Every later writer must set type, status and created_gmt.
 */
class UsageRepository {

	/**
	 * Run modes that count for the interval rule (A-11-8); analysis and dry_run never count.
	 */
	public const GENERATING_MODES = array( 'refresh', 'post' );

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $suggestions;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $suggestions Suggestions.
	 * @param RunRepository        $runs        Runs.
	 */
	public function __construct( SuggestionRepository $suggestions, RunRepository $runs ) {
		$this->suggestions = $suggestions;
		$this->runs        = $runs;
	}

	/**
	 * Quota-bearing suggestions in [from, to).
	 *
	 * @param string $from_gmt Start.
	 * @param string $to_gmt   End (exclusive).
	 * @return int
	 */
	public function suggestions_between( string $from_gmt, string $to_gmt ): int {
		return $this->suggestions->count_quota_bearing( $from_gmt, $to_gmt );
	}

	/**
	 * Quota-bearing new-post suggestions in [from, to).
	 *
	 * @param string $from_gmt Start.
	 * @param string $to_gmt   End (exclusive).
	 * @return int
	 */
	public function new_posts_between( string $from_gmt, string $to_gmt ): int {
		return $this->suggestions->count_quota_bearing( $from_gmt, $to_gmt, 'new_post' );
	}

	/**
	 * Start of the latest generating run.
	 *
	 * @param string|null $before_gmt Only runs started before this time.
	 * @return string|null
	 */
	public function last_generating_run_started_gmt( ?string $before_gmt = null ): ?string {
		return $this->runs->last_started_gmt( self::GENERATING_MODES, $before_gmt );
	}
}
