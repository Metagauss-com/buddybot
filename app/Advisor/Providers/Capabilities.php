<?php
/**
 * Provider capabilities (SRS 05 section 1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability flags of an adapter.
 */
final class Capabilities {

	/**
	 * Native schema-constrained output.
	 *
	 * @var bool
	 */
	public bool $json_schema = false;

	/**
	 * Forced tool call fallback possible.
	 *
	 * @var bool
	 */
	public bool $tool_schema = false;

	/**
	 * Prompt caching.
	 *
	 * @var bool
	 */
	public bool $prompt_cache = false;

	/**
	 * Batch API.
	 *
	 * @var bool
	 */
	public bool $batch = false;

	/**
	 * Token count endpoint.
	 *
	 * @var bool
	 */
	public bool $token_count_endpoint = false;

	/**
	 * Max context tokens.
	 *
	 * @var int
	 */
	public int $max_context = 0;

	/**
	 * Max output tokens.
	 *
	 * @var int
	 */
	public int $max_output = 0;

	/**
	 * Pins the model (false for wp_client).
	 *
	 * @var bool
	 */
	public bool $pins_model = true;

	/**
	 * Builds from an array.
	 *
	 * @param array $a Values.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		$c = new self();
		foreach ( get_object_vars( $c ) as $k => $v ) {
			if ( array_key_exists( $k, $a ) ) {
				$c->$k = is_int( $v ) ? (int) $a[ $k ] : (bool) $a[ $k ];
			}
		}
		return $c;
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
