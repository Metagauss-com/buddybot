<?php
/**
 * Structure archetype per new post (SRS 06b 6, PIP-171; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters the eight archetypes by search intent, excludes those of the last five new-post
 * suggestions, and picks deterministically from the fingerprint topic.
 */
final class Archetype_Picker {

	public const ALL = array( 'answer_first_then_depth', 'problem_solution_steps', 'comparison_with_table', 'checklist_led', 'myth_vs_fact', 'question_series', 'case_walkthrough', 'decision_guide' );

	public const BY_INTENT = array(
		'informational' => array( 'problem_solution_steps', 'checklist_led', 'question_series', 'answer_first_then_depth', 'myth_vs_fact', 'case_walkthrough' ),
		'commercial'    => array( 'comparison_with_table', 'decision_guide' ),
		'transactional' => array( 'answer_first_then_depth' ),
	);

	public const RECENT = 5;

	/**
	 * Picks an archetype.
	 *
	 * @param string   $intent   Search intent.
	 * @param string[] $recent   Archetypes of recent new posts, newest first.
	 * @param string   $fp_topic Topic fingerprint (tie-break).
	 * @return string
	 */
	public static function pick( string $intent, array $recent, string $fp_topic = '' ): string {
		$pool = self::BY_INTENT[ $intent ] ?? self::ALL;
		$left = array_values( array_diff( $pool, array_slice( $recent, 0, self::RECENT ) ) );
		if ( array() === $left ) {
			$left = array_values( $pool );
		}
		$n = (int) hexdec( substr( sha1( $fp_topic ), 0, 6 ) );
		return $left[ $n % count( $left ) ];
	}
}
