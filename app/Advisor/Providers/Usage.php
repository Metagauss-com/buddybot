<?php
/**
 * Token usage (SRS 05 section 1, 11).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Usage of one call. `input` is uncached input: adapters subtract provider-reported cached tokens before building it (A-06-8).
 */
final class Usage {

	/**
	 * Uncached input tokens billed at full price.
	 *
	 * @var int
	 */
	public int $input = 0;

	/**
	 * Cached input tokens read.
	 *
	 * @var int
	 */
	public int $cached_read = 0;

	/**
	 * Cache write tokens.
	 *
	 * @var int
	 */
	public int $cache_write = 0;

	/**
	 * Output tokens, including reported reasoning tokens.
	 *
	 * @var int
	 */
	public int $output = 0;

	/**
	 * Informational reasoning subset of output.
	 *
	 * @var int
	 */
	public int $reasoning = 0;

	/**
	 * Builds from an array (missing keys = 0, negatives clamped to 0).
	 *
	 * @param array $a Values.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		$u = new self();
		foreach ( array( 'input', 'cached_read', 'cache_write', 'output', 'reasoning' ) as $k ) {
			$u->$k = max( 0, (int) ( $a[ $k ] ?? 0 ) );
		}
		return $u;
	}

	/**
	 * Total prompt tokens (input + cached read + cache write).
	 *
	 * @return int
	 */
	public function prompt_tokens(): int {
		return $this->input + $this->cached_read + $this->cache_write;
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
