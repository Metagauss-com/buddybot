<?php
/**
 * Database log sink (LOG-020).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Logging;

use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Repository\LogRepository;
use DPWAP\AIAdvisor\Storage\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One multi-row insert per flush; silent drop before install, on a newer schema, or when the table is missing.
 */
final class DbSink implements Sink {

	/**
	 * Repository.
	 *
	 * @var LogRepository
	 */
	private LogRepository $repo;

	/**
	 * Constructor.
	 *
	 * @param LogRepository $repo Log repository.
	 */
	public function __construct( LogRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Installed, not a newer schema (DAT-104), and in safe mode only when the log table exists,
	 * so a failed migration can still be logged.
	 *
	 * @return bool
	 */
	private static function writable(): bool {
		if ( ! Migrator::is_installed() || Migrator::installed_version() > Schema::VERSION ) {
			return false;
		}
		return ! Migrator::is_safe_mode() || ! in_array( 'log', Schema::missing_tables(), true );
	}

	/**
	 * Writes the batch.
	 *
	 * @param array[] $records Records.
	 * @return void
	 */
	public function write( array $records ): void {
		if ( array() === $records || ! self::writable() ) {
			return;
		}
		try {
			$n = $this->repo->insert_many( $records );
		} catch ( \Throwable $e ) {
			$n = 0;
		}
		if ( $n < 1 ) {
			Failures::record( 'db' );
		}
	}
}
