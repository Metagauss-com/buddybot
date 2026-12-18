<?php
/**
 * Tiers, stage-to-tier map and quality profiles (SRS 05 AIP-006, 10.1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Callers ask for a tier, never a model id.
 */
final class Tiers {

	public const TRIAGE   = 'triage';
	public const ANALYSIS = 'analysis';
	public const DRAFT    = 'draft';
	public const ALL      = array( self::TRIAGE, self::ANALYSIS, self::DRAFT );

	public const STAGE_TIER = array(
		'digest'   => self::TRIAGE,
		'voice'    => self::ANALYSIS,
		'plan'     => self::ANALYSIS,
		'verify'   => self::ANALYSIS,
		'outline'  => self::ANALYSIS,
		'generate' => self::DRAFT,
		'section'  => self::DRAFT,
		'refine'   => self::DRAFT,
	);

	public const PROFILES        = array( 'balanced', 'economy', 'premium' );
	public const DEFAULT_PROFILE = 'balanced';

	// Model tier hints, cheapest first.
	public const HINTS        = array( 'cheap', 'low', 'mid', 'strong', 'premium' );
	public const MID_OR_ABOVE = array( 'mid', 'strong', 'premium' );

	/**
	 * Tier of a pipeline stage; unknown stages get ANALYSIS.
	 *
	 * @param string $stage Stage.
	 * @return string
	 */
	public static function for_stage( string $stage ): string {
		return self::STAGE_TIER[ $stage ] ?? self::ANALYSIS;
	}

	/**
	 * Rank of a tier hint (0 = cheap); unknown hints rank as mid.
	 *
	 * @param string $hint Hint.
	 * @return int
	 */
	public static function hint_rank( string $hint ): int {
		$i = array_search( $hint, self::HINTS, true );
		return false === $i ? 2 : (int) $i;
	}

	/**
	 * Valid profile or the default.
	 *
	 * @param string $profile Profile.
	 * @return string
	 */
	public static function profile( string $profile ): string {
		return in_array( $profile, self::PROFILES, true ) ? $profile : self::DEFAULT_PROFILE;
	}
}
