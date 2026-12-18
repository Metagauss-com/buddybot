<?php
/**
 * Health check `budget` (SRS 05 AIP-111 rule 4; 10 LOG-080).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers\Health;

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Warn AI-RUN-001 when day or month spend reaches warn_pct of its cap; data = remaining amounts.
 */
final class Budget_Check implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'budget';
	}

	/**
	 * Runs (read only).
	 *
	 * @return Result
	 */
	public function run(): Result {
		if ( ! Migrator::is_installed() || in_array( 'ledger', Schema::missing_tables(), true ) ) {
			return new Result( 'budget', 'skip' );
		}
		$s     = Budget_Guard::settings();
		$spent = ( new Budget_Guard( new LedgerRepository(), new Catalogue() ) )->spent( 0, 'usd_micros' );
		$data  = array( 'run' => $s['run_cap_micros'] );
		$warn  = false;
		foreach ( array( 'day', 'month' ) as $cap ) {
			$limit        = $s[ $cap . '_cap_micros' ];
			$data[ $cap ] = max( 0, $limit - $spent[ $cap ] );
			if ( $limit <= 0 || $spent[ $cap ] * 100 >= $limit * $s['warn_pct'] ) {
				$warn = true;
			}
		}
		return new Result( 'budget', $warn ? 'warn' : 'ok', $warn ? 'AI-RUN-001' : '', $data );
	}
}
