<?php
/**
 * Database log sink (LOG-020).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Logging;

use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Repository\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One multi-row insert per flush; silent drop before install or in read-only/safe mode.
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
	 * Writes the batch.
	 *
	 * @param array[] $records Records.
	 * @return void
	 */
	public function write( array $records ): void {
		if ( array() === $records || ! Migrator::is_installed() || Migrator::is_read_only() ) {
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
