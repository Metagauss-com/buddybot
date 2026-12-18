<?php
/**
 * Thrown when no encryption method is available (AIP-073).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No sodium, no AES-256-GCM, no AES-256-CBC: secrets cannot be stored.
 */
final class Encryption_Unavailable extends \RuntimeException {
}
