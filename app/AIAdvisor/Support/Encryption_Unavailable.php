<?php
/**
 * Thrown when no encryption method is available (AIP-073).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No sodium, no AES-256-GCM, no AES-256-CBC: secrets cannot be stored.
 */
final class Encryption_Unavailable extends \RuntimeException {
}
