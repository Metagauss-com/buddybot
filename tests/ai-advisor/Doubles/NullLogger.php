<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\Logger;

/**
 * Logger that records lines in memory (tests).
 */
final class NullLogger implements Logger {

	/** @var array */
	public $lines = array();

	public function error( $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	public function warning( $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	public function info( $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	public function debug( $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	public function log( $level, $message, array $context = array() ): void {
		$this->lines[] = array( $level, $message, $context );
	}

	public function is_enabled( string $level ): bool {
		unset( $level );
		return true;
	}
}
