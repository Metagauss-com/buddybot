<?php
/**
 * Author for approved new posts (SRS 07 SUG-120..122; WP-16a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Authoring;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Settings;
use BuddyBot\Advisor\Suggestions\Suggestion;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks an existing user who can write posts. Never creates a user. Edits to existing posts never
 * use this class (post_author is not touched there).
 */
final class AuthorResolver {

	public const MODES = array( 'approver', 'single', 'round_robin', 'per_category' );

	/**
	 * Logger or null.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger|null $logger Logger.
	 */
	public function __construct( ?Logger $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Sanitised authorship setting; unknown mode becomes approver, ids are ints.
	 *
	 * @param mixed $raw Raw value.
	 * @return array{mode:string,user_ids:int[],category_map:array<int,int>,fallback_user_id:int,rr_cursor:int}
	 */
	public static function sanitize( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$mode = isset( $raw['mode'] ) && is_string( $raw['mode'] ) && in_array( $raw['mode'], self::MODES, true ) ? $raw['mode'] : 'approver';
		$ids  = array();
		foreach ( (array) ( $raw['user_ids'] ?? array() ) as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}
		$map = array();
		foreach ( (array) ( $raw['category_map'] ?? array() ) as $term => $user ) {
			if ( is_numeric( $term ) && is_numeric( $user ) && (int) $term > 0 && (int) $user > 0 ) {
				$map[ (int) $term ] = (int) $user;
			}
		}
		return array(
			'mode'             => $mode,
			'user_ids'         => array_values( array_unique( $ids ) ),
			'category_map'     => $map,
			'fallback_user_id' => max( 0, (int) ( is_numeric( $raw['fallback_user_id'] ?? null ) ? $raw['fallback_user_id'] : 0 ) ),
			'rr_cursor'        => max( 0, (int) ( is_numeric( $raw['rr_cursor'] ?? null ) ? $raw['rr_cursor'] : 0 ) ),
		);
	}

	/**
	 * Current setting.
	 *
	 * @return array
	 */
	public static function setting(): array {
		return self::sanitize( Settings::get( Options::SET_AUTHORSHIP, array() ) );
	}

	/**
	 * Whether a user can be the author.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function valid( int $user_id ): bool {
		return $user_id > 0 && false !== get_userdata( $user_id ) && user_can( $user_id, 'edit_posts' );
	}

	/**
	 * Resolves the author.
	 *
	 * @param Suggestion $s           Suggestion.
	 * @param int        $approver_id Approving user.
	 * @return array{user_id:int,warnings:string[]}
	 */
	public function resolve( Suggestion $s, int $approver_id ): array {
		$set      = self::setting();
		$warnings = array();
		$pick     = 0;
		switch ( $set['mode'] ) {
			case 'single':
				$pick = $this->first_valid( array_slice( $set['user_ids'], 0, 1 ), $warnings );
				break;
			case 'round_robin':
				$ids = $set['user_ids'];
				$n   = count( $ids );
				if ( $n > 0 ) {
					$ordered = array_merge( array_slice( $ids, $set['rr_cursor'] % $n ), array_slice( $ids, 0, $set['rr_cursor'] % $n ) );
					$pick    = $this->first_valid( $ordered, $warnings );
				}
				break;
			case 'per_category':
				$post = (array) ( $s->payload()['post'] ?? array() );
				$ids  = array();
				foreach ( (array) ( $post['category_term_ids'] ?? array() ) as $term ) {
					if ( isset( $set['category_map'][ (int) $term ] ) ) {
						$ids[] = $set['category_map'][ (int) $term ];
						break;
					}
				}
				if ( $set['fallback_user_id'] > 0 ) {
					$ids[] = $set['fallback_user_id'];
				}
				$pick = $this->first_valid( $ids, $warnings );
				break;
			default:
				break;
		}
		return array(
			'user_id'  => $pick > 0 ? $pick : $approver_id,
			'warnings' => $warnings,
		);
	}

	/**
	 * Moves the round-robin cursor by one (called only after a successful insert).
	 *
	 * @return void
	 */
	public function advance(): void {
		$set = self::setting();
		if ( 'round_robin' !== $set['mode'] || array() === $set['user_ids'] ) {
			return;
		}
		$all = get_option( Options::SETTINGS, array() );
		$all = is_array( $all ) ? $all : array();

		$set['rr_cursor']               = ( $set['rr_cursor'] + 1 ) % count( $set['user_ids'] );
		$all[ Options::SET_AUTHORSHIP ] = $set;
		update_option( Options::SETTINGS, $all );
	}

	/**
	 * First valid id; skipped ids add AI-SET-003 (ids only).
	 *
	 * @param int[]    $ids      Candidates.
	 * @param string[] $warnings Warnings (by reference).
	 * @return int
	 */
	private function first_valid( array $ids, array &$warnings ): int {
		foreach ( $ids as $id ) {
			if ( self::valid( (int) $id ) ) {
				return (int) $id;
			}
			$warnings[] = 'author_skipped';
			if ( null !== $this->logger ) {
				$this->logger->warning(
					'A selected author no longer exists or cannot write posts.',
					array(
						'channel' => 'apply',
						'code'    => 'AI-SET-003',
						'user_id' => (int) $id,
					)
				);
			}
		}
		return 0;
	}
}
