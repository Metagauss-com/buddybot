<?php
/**
 * Schema version 2 data step (SRS 03 DAT-102).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Migrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Version 2 widens ledger.unit to varchar(16) (D-068); dbDelta in Schema::install() alters the column.
 * No data change: existing values fit.
 */
final class Migration_0002 {

	public const VERSION = 2;

	/**
	 * Runs the data step. Idempotent.
	 *
	 * @return void
	 */
	public static function up(): void {
		// Intentionally empty: the column widening is done by dbDelta.
	}
}
