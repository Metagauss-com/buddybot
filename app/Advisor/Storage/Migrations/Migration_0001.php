<?php
/**
 * Schema version 1 data step (SRS 03 DAT-102).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Version 1 needs no data step besides dbDelta (tables come from Schema::install()).
 * Seeds nothing; kept so the migration loop has the same shape for version 2+.
 */
final class Migration_0001 {

	public const VERSION = 1;

	/**
	 * Runs the data step. Idempotent.
	 *
	 * @return void
	 */
	public static function up(): void {
		// Intentionally empty: version 1 is created entirely by dbDelta.
	}
}
