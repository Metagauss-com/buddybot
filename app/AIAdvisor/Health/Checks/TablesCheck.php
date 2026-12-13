<?php
/**
 * Health check: module tables and schema version.
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DPWAP\AIAdvisor\Health\Check;
use DPWAP\AIAdvisor\Health\Result;
use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Schema;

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
