<?php
/**
 * Health check: module tables and schema version.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Schema;

/**
 * Skip before install; fail AI-SYS-010 in safe mode, AI-SYS-003 on missing tables or version mismatch.
 */
final class TablesCheck implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'tables';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		if ( ! Migrator::is_installed() ) {
			return new Result( 'tables', 'skip' );
		}
		if ( Migrator::is_safe_mode() ) {
			return new Result( 'tables', 'fail', 'AI-SYS-010' );
		}
		$missing = Schema::missing_tables();
		$version = Migrator::installed_version();
		$data    = array(
			'missing'    => $missing,
			'db_version' => $version,
			'expected'   => (int) DPWAP_AI_SCHEMA_VERSION,
		);
		if ( array() !== $missing || (int) DPWAP_AI_SCHEMA_VERSION !== $version ) {
			return new Result( 'tables', 'fail', 'AI-SYS-003', $data );
		}
		return new Result( 'tables', 'ok', '', $data );
	}
}
