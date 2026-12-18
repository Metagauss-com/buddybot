<?php
/**
 * Op target location (SRS 07 SUG-052 step 6, PIP-211..213; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Ops;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds an op's target among the current Block_Index leaves (block and classic posts alike; the
 * leaves carry the BlockHasher hashes): (a) the leaf at `path` with the same hash -> ok; (b) else the
 * one leaf anywhere with that hash -> relocated (info AI-APL-010); (c) none or several -> conflict.
 * Ops without a target (update_meta, insert at the top) are ok.
 */
final class BlockLocator {

	/**
	 * Locates an op.
	 *
	 * @param array $blocks Block_Index::build() leaves of the current post.
	 * @param array $op     Op with path and hash.
	 * @return array{status:string,path:string}
	 */
	public static function locate( array $blocks, array $op ): array {
		$path = (string) ( $op['path'] ?? '' );
		$hash = (string) ( $op['hash'] ?? '' );
		if ( 'update_meta' === (string) ( $op['op'] ?? '' ) || ( '' === $path && '' === $hash ) ) {
			return array(
				'status' => 'ok',
				'path'   => '',
			);
		}
		$hits = array();
		foreach ( $blocks as $leaf ) {
			if ( ! is_array( $leaf ) || '' === $hash || ! hash_equals( (string) ( $leaf['hash'] ?? '' ), $hash ) ) {
				continue;
			}
			if ( (string) $leaf['path'] === $path ) {
				return array(
					'status' => 'ok',
					'path'   => $path,
				);
			}
			$hits[] = (string) $leaf['path'];
		}
		if ( 1 === count( $hits ) ) {
			return array(
				'status' => 'relocated',
				'path'   => $hits[0],
			);
		}
		return array(
			'status' => 'conflict',
			'path'   => $path,
		);
	}
}
