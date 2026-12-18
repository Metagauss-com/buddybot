<?php
/**
 * Logger contract (SRS 10 LOG-001).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PSR-3-compatible method set without a psr/log dependency.
 */
interface Logger {

	/**
	 * Logs an error.
	 *
	 * @param string|\Stringable $message Message with {placeholders}.
	 * @param array              $context Context.
	 * @return void
	 */
	public function error( $message, array $context = array() ): void;

	/**
	 * Logs a warning.
	 *
	 * @param string|\Stringable $message Message with {placeholders}.
	 * @param array              $context Context.
	 * @return void
	 */
	public function warning( $message, array $context = array() ): void;

	/**
	 * Logs an info line.
	 *
	 * @param string|\Stringable $message Message with {placeholders}.
	 * @param array              $context Context.
	 * @return void
	 */
	public function info( $message, array $context = array() ): void;

	/**
	 * Logs a debug line.
	 *
	 * @param string|\Stringable $message Message with {placeholders}.
	 * @param array              $context Context.
	 * @return void
	 */
	public function debug( $message, array $context = array() ): void;

	/**
	 * Logs at any PSR-3 level (emergency|alert|critical -> error, notice -> info).
	 *
	 * @param string             $level   Level.
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function log( $level, $message, array $context = array() ): void;

	/**
	 * Whether a level is written in this request (checked before any work).
	 *
	 * @param string $level Level.
	 * @return bool
	 */
	public function is_enabled( string $level ): bool;
}
