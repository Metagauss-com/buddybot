<?php
/**
 * Provider ids (one spelling, A-06-2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored provider ids: ledger `provider`, consent service, secret id, circuit key, catalogue `provider`.
 */
final class Provider_Ids {

	public const ANTHROPIC = 'anthropic';
	public const OPENAI    = 'openai';
	public const GEMINI    = 'gemini';
	public const COMPAT    = 'compat';
	public const WP_CLIENT = 'wp_client';
	public const HOSTED    = 'hosted';
	public const ALL       = array( self::ANTHROPIC, self::OPENAI, self::GEMINI, self::COMPAT, self::WP_CLIENT, self::HOSTED );
}
