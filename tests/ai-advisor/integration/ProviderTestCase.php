<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeProvider.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Provider_Log;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Real tables, consent for every AI provider id (WP-08), UTC site time (provider-layer tests).
 */
abstract class ProviderTestCase extends RealTablesTestCase {

	/** @var LedgerRepository */
	protected $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LedgerRepository();
		Catalogue::reset_cache();
		Provider_Log::reset();
		update_option( 'timezone_string', 'UTC' );
		ConsentGate::save( 1, array( 'anthropic', 'openai', 'gemini', 'compat', 'wp_client', 'hosted' ), array( 'titles' ), 'titles_urls_metrics' );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		remove_all_filters( 'dpwap_ai_providers' );
		remove_all_filters( 'dpwap_ai_provider_router' );
		parent::tear_down();
	}

	/**
	 * Ledger rows of a run.
	 *
	 * @param int $run Run id.
	 * @return array
	 */
	protected function rows( $run ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->repo->table()} WHERE run_id = %d ORDER BY id", $run ), ARRAY_A );
	}
}
