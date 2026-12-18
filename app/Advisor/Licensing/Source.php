<?php
/**
 * Entitlement source contract (SRS 11 LIC-055).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A place a plan can come from. resolve() reads stored data only (no remote call).
 */
interface Source {

	/**
	 * Source id.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Current answer.
	 *
	 * @return array{source:string,plan:string,valid:bool,detail:string}
	 */
	public function resolve(): array;
}
