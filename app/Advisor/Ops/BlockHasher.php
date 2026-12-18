<?php
/**
 * Block hash (A-15-4; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Ops;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exactly the Pipeline\Block_Index hash: 12 hex of sha1( serialize_block( $block ) ) for a parsed
 * block, 12 hex of sha1( $chunk ) for a classic pseudo-paragraph or more/nextpage marker. The
 * SUG-025 normalised sha1 is not used, so op hashes issued at generation stay comparable.
 */
final class BlockHasher {

	/**
	 * Hash of a parsed block.
	 *
	 * @param array $block parse_blocks() item.
	 * @return string
	 */
	public static function hash( array $block ): string {
		return substr( sha1( serialize_block( $block ) ), 0, 12 );
	}

	/**
	 * Hash of a classic pseudo-paragraph (as Block_Index splits it).
	 *
	 * @param string $chunk Chunk text.
	 * @return string
	 */
	public static function classic( string $chunk ): string {
		return substr( sha1( $chunk ), 0, 12 );
	}
}
