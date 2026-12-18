<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Logging\Sink;

/**
 * Records every batch; optionally throws or emits a PHP warning.
 */
final class SpySink implements Sink {

	/** @var array[] Batches. */
	public $batches = array();

	/** @var bool */
	public $throw = false;

	public function write( array $records ): void {
		$this->batches[] = $records;
		if ( $this->throw ) {
			throw new \RuntimeException( 'sink down' );
		}
	}

	public function records() {
		return array() === $this->batches ? array() : array_merge( ...$this->batches );
	}
}
