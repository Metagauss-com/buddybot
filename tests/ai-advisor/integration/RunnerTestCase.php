<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/RunnerKit.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Tests\Doubles\FakeStepHandler;
use BuddyBot\Advisor\Tests\Doubles\RunnerKit;

/**
 * Base for runner tests: real tables, fake clock, fake handlers, spy queue (dev only).
 */
abstract class RunnerTestCase extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
	}

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_time_budget' );
		remove_all_filters( 'dpwap_ai_slice_max_items' );
		remove_all_filters( 'dpwap_ai_host_profile' );
		parent::tear_down();
	}

	/**
	 * Kit with fake handlers for the given stages.
	 *
	 * @param array $stages stage => items.
	 * @return RunnerKit
	 */
	protected function kit( array $stages ) {
		$kit = new RunnerKit();
		foreach ( $stages as $stage => $items ) {
			$kit->handlers->register( new FakeStepHandler( $stage, $items, $kit->clock ) );
		}
		return $kit;
	}

	protected function items( $prefix, $n ) {
		$out = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$out[] = array( 'item_key' => $prefix . $i );
		}
		return $out;
	}
}
