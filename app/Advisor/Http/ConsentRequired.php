<?php
/**
 * Thrown when an outbound call lacks a valid consent record (SRS 12 NFR-020..023, TST-020).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST maps it to dpwap_ai_consent_required (HTTP 412, SRS 08 section 5.4).
 */
final class ConsentRequired extends \RuntimeException {

	public const REST_CODE = 'dpwap_ai_consent_required';

	/**
	 * Reason: module_disabled | missing | stale_version | provider_not_consented | scope_not_consented | payload_level_exceeded.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason Reason.
	 */
	public function __construct( string $reason ) {
		$this->reason = $reason;
		parent::__construct( 'Consent required: ' . $reason, 412 );
	}
}
