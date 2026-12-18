<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/PipelineStack.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Provider_Log;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineStack;
use BuddyBot\Advisor\Tests\Doubles\RunnerKit;

/**
 * Base for pipeline tests: real tables, fake clock, FakeProvider, consent `excerpts` (dev only).
 */
abstract class PipelineTestCase extends RunnerTestCase {

	public function set_up() {
		parent::set_up();
		PipelineKit::wipe_posts();
		Block_Index::reset();
		Catalogue::reset_cache();
		Provider_Log::reset();
		update_option( 'timezone_string', 'UTC' );
		$this->consent( 'excerpts' );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		PipelineKit::wipe_posts();
		remove_all_filters( 'dpwap_ai_post_quarantined' );
		parent::tear_down();
	}

	protected function consent( $level ) {
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), $level );
	}

	/**
	 * Stack with a FakeProvider queue.
	 */
	protected function stack( array $queue = array(), $provider = null, $with_voice = true ) {
		$kit = new RunnerKit();
		return new PipelineStack( $kit, null === $provider ? new FakeProvider( $queue ) : $provider, $with_voice );
	}

	protected function ok( array $over = array() ) {
		return array(
			'json'  => PipelineKit::digest( $over ),
			'usage' => array( 'input' => 100, 'output' => 50 ),
		);
	}

	protected function ledger( $run_id ) {
		global $wpdb;
		$t = ( new LedgerRepository() )->table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d ORDER BY id", $run_id ), ARRAY_A );
	}

	protected function job( $st, $run_id, $key ) {
		foreach ( $st->kit->job_rows( $run_id ) as $row ) {
			if ( $key === $row['item_key'] ) {
				return $row;
			}
		}
		return null;
	}

	protected function labels( $request ) {
		return array_map(
			function ( $b ) {
				return $b['label'];
			},
			$request->user_blocks
		);
	}
}
