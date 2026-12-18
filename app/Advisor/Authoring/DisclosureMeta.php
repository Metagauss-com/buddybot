<?php
/**
 * AI-assistance record on posts (SRS 07 SUG-130, SUG-132, SUG-175; WP-16a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Authoring;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `_bbai_assisted` = JSON {v:1, history:[...]} with ids, names and dates only. No post text, no
 * prompt text, no input values.
 */
final class DisclosureMeta {

	public const MAX_HISTORY = 20;
	public const OPEN_CAP    = 200;

	/**
	 * Registers both module post meta keys (hidden from REST). Hooked on init; no query.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( Options::POST_META_ASSISTED, Options::POST_META_IMAGE_BRIEFS ) as $key ) {
			register_post_meta(
				'',
				$key,
				array(
					'single'        => true,
					'type'          => 'string',
					'show_in_rest'  => false,
					'auth_callback' => array( self::class, 'can_edit' ),
				)
			);
		}
	}

	/**
	 * Meta auth callback: the user can edit the post.
	 *
	 * @param bool   $allowed  Incoming.
	 * @param string $meta_key Key.
	 * @param int    $post_id  Post.
	 * @param int    $user_id  User.
	 * @return bool
	 */
	public static function can_edit( $allowed, $meta_key = '', $post_id = 0, $user_id = 0 ): bool {
		unset( $allowed, $meta_key );
		return user_can( (int) $user_id, 'edit_post', (int) $post_id );
	}

	/**
	 * Appends an entry; keeps the newest 20.
	 *
	 * @param int   $post_id Post.
	 * @param array $entry   Entry (unknown keys dropped).
	 * @return bool
	 */
	public static function record( int $post_id, array $entry ): bool {
		$clean             = array(
			'type'           => 'new_post' === ( $entry['type'] ?? '' ) ? 'new_post' : 'edit_existing',
			'suggestion_id'  => (int) ( $entry['suggestion_id'] ?? 0 ),
			'run_id'         => (int) ( $entry['run_id'] ?? 0 ),
			'provider'       => sanitize_key( (string) ( $entry['provider'] ?? '' ) ),
			'model'          => mb_substr( sanitize_text_field( (string) ( $entry['model'] ?? '' ) ), 0, 100 ),
			'prompt_version' => mb_substr( sanitize_text_field( (string) ( $entry['prompt_version'] ?? '' ) ), 0, 40 ),
			'approved_by'    => (int) ( $entry['approved_by'] ?? 0 ),
			'approved_gmt'   => mb_substr( sanitize_text_field( (string) ( $entry['approved_gmt'] ?? '' ) ), 0, 19 ),
			'scope'          => 'partial' === ( $entry['scope'] ?? '' ) ? 'partial' : 'full',
			'ops_applied'    => (int) ( $entry['ops_applied'] ?? 0 ),
		);
		$data              = self::read( $post_id );
		$data['history'][] = $clean;
		$data['history']   = array_slice( $data['history'], -self::MAX_HISTORY );
		return false !== update_post_meta( $post_id, Options::POST_META_ASSISTED, wp_slash( (string) wp_json_encode( $data ) ) );
	}

	/**
	 * Decoded meta ({v, history}).
	 *
	 * @param int $post_id Post.
	 * @return array{v:int,history:array[]}
	 */
	public static function read( int $post_id ): array {
		$raw = get_post_meta( $post_id, Options::POST_META_ASSISTED, true );
		$dec = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return array(
			'v'       => 1,
			'history' => is_array( $dec ) && is_array( $dec['history'] ?? null ) ? array_values( array_filter( $dec['history'], 'is_array' ) ) : array(),
		);
	}

	/**
	 * Whether the history has an entry of one of the types.
	 *
	 * @param int      $post_id Post.
	 * @param string[] $types   Types.
	 * @return bool
	 */
	public static function has( int $post_id, array $types ): bool {
		foreach ( self::read( $post_id )['history'] as $h ) {
			if ( in_array( (string) ( $h['type'] ?? '' ), $types, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Open AI drafts: posts created from new_post suggestions still in draft/pending (SUG-061).
	 *
	 * @return int
	 */
	public static function open_ai_drafts(): int {
		$q = new \WP_Query(
			array(
				'post_type'              => 'any',
				'post_status'            => array( 'draft', 'pending' ),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'posts_per_page'         => self::OPEN_CAP,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- capped id-only count of module drafts, admin/pipeline only (SUG-061)
					array(
						'key'     => Options::POST_META_ASSISTED,
						'value'   => '"type":"new_post"',
						'compare' => 'LIKE',
					),
				),
			)
		);
		return count( $q->posts );
	}

	/**
	 * Posts whose AI-assistance record names the user as approver (privacy exporter; capped).
	 *
	 * @param int $user_id User.
	 * @return int[]
	 */
	public static function approved_by( int $user_id ): array {
		$q   = new \WP_Query(
			array(
				'post_type'              => 'any',
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'posts_per_page'         => self::OPEN_CAP,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- capped id-only lookup for the privacy exporter
					array(
						'key'     => Options::POST_META_ASSISTED,
						'value'   => '"approved_by":' . $user_id . ',',
						'compare' => 'LIKE',
					),
				),
			)
		);
		$out = array();
		foreach ( $q->posts as $pid ) {
			foreach ( self::read( (int) $pid )['history'] as $h ) {
				if ( (int) ( $h['approved_by'] ?? 0 ) === $user_id ) {
					$out[] = (int) $pid;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Admin post state "AI draft" (SUG-062).
	 *
	 * @param array    $states States.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public static function post_states( $states, $post ) {
		$states = is_array( $states ) ? $states : array();
		if ( is_admin() && $post instanceof \WP_Post && 'draft' === $post->post_status && self::has( (int) $post->ID, array( 'new_post' ) ) ) {
			$states['bbai_ai_draft'] = __( 'AI draft', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		return $states;
	}
}
