<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Batch_Status;
use BuddyBot\Advisor\Providers\Capabilities;

require_once __DIR__ . '/FakeProvider.php';

/**
 * FakeProvider that also takes batches (dev only; no transport).
 */
class BatchFakeProvider extends FakeProvider {

	public $submitted = array();
	public $state     = 'in_progress';
	public $results   = array();

	public function capabilities(): Capabilities {
		return Capabilities::from_array( array( 'json_schema' => true, 'batch' => true ) );
	}

	public function submit_batch( array $requests ) {
		$this->submitted[] = $requests;
		$h                 = new Batch_Handle();
		$h->provider       = 'anthropic';
		$h->id             = 'msgbatch_' . count( $this->submitted );
		$h->submitted_gmt  = '2026-12-17 00:00:00';
		foreach ( $requests as $r ) {
			$h->custom_ids[ $r->custom_id ] = array( 0, 'm' );
		}
		return $h;
	}

	public function poll_batch( Batch_Handle $h ) {
		$s        = new Batch_Status();
		$s->state = $this->state;
		return $s;
	}

	public function fetch_batch_results( Batch_Handle $h ) {
		return $this->results;
	}
}
