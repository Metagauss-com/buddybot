<?php
namespace BuddyBot\Advisor\Tests\Doubles;

/**
 * Stringable that counts how often it is cast (proves disabled levels do no work).
 */
final class CountingString {

	/** @var int */
	public $casts = 0;

	/** @var string */
	private $s;

	public function __construct( $s ) {
		$this->s = $s;
	}

	public function __toString() {
		++$this->casts;
		return $this->s;
	}
}
