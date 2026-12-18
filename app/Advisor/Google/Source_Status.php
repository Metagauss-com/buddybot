<?php
/**
 * Source status value object (SRS 04 GOO-011).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * State of one source.
 */
final class Source_Status {

	public const STATES = array( 'not_installed', 'installed_inactive', 'not_connected', 'connected_no_gsc', 'connected', 'permission_denied', 'needs_reauth', 'incompatible', 'not_configured', 'error' );

	/** States after which the manager moves on to the next source (non-transient). */
	public const SKIP_STATES = array( 'needs_reauth', 'incompatible', 'permission_denied', 'not_configured', 'not_installed', 'installed_inactive', 'not_connected' );

	/**
	 * Source id.
	 *
	 * @var string
	 */
	public string $id;

	/**
	 * State.
	 *
	 * @var string
	 */
	public string $state;

	/**
	 * Families: gsc, ga4, wp booleans.
	 *
	 * @var array
	 */
	public array $families;

	/**
	 * Capabilities: query_page_pairs bool, granularity daily|aggregate.
	 *
	 * @var array
	 */
	public array $capabilities;

	/**
	 * Message code (internal code without prefix) or ''.
	 *
	 * @var string
	 */
	public string $message_code;

	/**
	 * Checked at (GMT).
	 *
	 * @var string
	 */
	public string $checked_gmt;

	/**
	 * Constructor.
	 *
	 * @param string $id           Id.
	 * @param string $state        State.
	 * @param array  $families     Families.
	 * @param array  $capabilities Capabilities.
	 * @param string $message_code Code.
	 */
	public function __construct( string $id, string $state, array $families = array(), array $capabilities = array(), string $message_code = '' ) {
		$this->id           = $id;
		$this->state        = in_array( $state, self::STATES, true ) ? $state : 'error';
		$this->families     = array(
			'gsc' => ! empty( $families['gsc'] ),
			'ga4' => ! empty( $families['ga4'] ),
			'wp'  => ! empty( $families['wp'] ),
		);
		$this->capabilities = array(
			'query_page_pairs' => ! empty( $capabilities['query_page_pairs'] ),
			'granularity'      => 'daily' === ( $capabilities['granularity'] ?? '' ) ? 'daily' : 'aggregate',
		);
		$this->message_code = $message_code;
		$this->checked_gmt  = Clock::now_gmt();
	}

	/**
	 * Array form (no secrets ever live here).
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'state'        => $this->state,
			'families'     => $this->families,
			'capabilities' => $this->capabilities,
			'message_code' => $this->message_code,
			'checked_gmt'  => $this->checked_gmt,
		);
	}
}
