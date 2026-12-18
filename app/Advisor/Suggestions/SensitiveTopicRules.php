<?php
/**
 * Sensitive-topic safeguards (SRS 07 SUG-178, 06 PIP-202; WP-16d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When a post (or a new-post idea, by inheritance from its neighbours) has a digest
 * `sensitive_topic` other than `none`:
 * - a required reviewer input is added; its value stays in `input_values` only (published false,
 *   never used as a token value, never written into content or meta);
 * - every claim op gets `default_decision: reject` ("Check this fact"). A claim op is an op with a
 *   `claims_to_verify[].op_index` (WP-14 verify/normalise) or whose new text contains a digit;
 * - `new_post` ideas are dropped at plan time and refused at create unless the setting
 *   `allow_sensitive_new_posts` is on.
 */
final class SensitiveTopicRules {

	public const TOPICS       = array( 'none', 'health', 'finance', 'legal', 'safety' );
	public const REVIEWER_KEY = 'reviewer';

	/**
	 * Valid topic of a value ('none' when unknown).
	 *
	 * @param mixed $topic Value.
	 * @return string
	 */
	public static function topic( $topic ): string {
		$t = is_string( $topic ) ? strtolower( $topic ) : 'none';
		return in_array( $t, self::TOPICS, true ) ? $t : 'none';
	}

	/**
	 * Topic of a stored digest row.
	 *
	 * @param array|null $digest Digest row (digest_json.llm.sensitive_topic).
	 * @return string
	 */
	public static function of_digest( ?array $digest ): string {
		return self::topic( $digest['digest_json']['llm']['sensitive_topic'] ?? 'none' );
	}

	/**
	 * PIP-202: most common topic of the neighbours (a tie prefers a sensitive topic).
	 *
	 * @param string[] $topics Neighbour topics.
	 * @return string
	 */
	public static function inherit( array $topics ): string {
		$n = array();
		foreach ( $topics as $t ) {
			$t       = self::topic( $t );
			$n[ $t ] = ( $n[ $t ] ?? 0 ) + 1;
		}
		$best = 'none';
		$max  = 0;
		foreach ( $n as $t => $c ) {
			if ( $c > $max || ( $c === $max && 'none' === $best ) ) {
				$best = (string) $t;
				$max  = $c;
			}
		}
		return $best;
	}

	/**
	 * Whether a new post on this topic may be suggested or created.
	 *
	 * @param string $topic Topic.
	 * @return bool
	 */
	public static function new_post_allowed( string $topic ): bool {
		return 'none' === self::topic( $topic ) || true === (bool) Settings::get( Options::SET_ALLOW_SENSITIVE_NEW_POSTS, false );
	}

	/**
	 * Adds the safeguards to a generated row (edit or new post); other rows are returned as is.
	 *
	 * @param array  $row   Row (Finalize_Stage::row()).
	 * @param string $topic Topic.
	 * @return array
	 */
	public static function apply( array $row, string $topic ): array {
		$topic = self::topic( $topic );
		if ( 'none' === $topic || ! in_array( (string) ( $row['type'] ?? '' ), array( 'edit_existing', 'new_post', 'merge_redirect' ), true ) ) {
			return $row;
		}
		$row['payload']['sensitive_topic'] = $topic;
		$row['needs_input']                = array_values(
			array_filter(
				(array) ( $row['needs_input'] ?? array() ),
				static function ( $n ) {
					return self::REVIEWER_KEY !== (string) ( $n['id'] ?? '' );
				}
			)
		);
		$row['needs_input'][]              = array(
			'id'        => self::REVIEWER_KEY,
			'key'       => self::REVIEWER_KEY,
			'kind'      => 'reviewer',
			'label'     => __( 'Who reviewed this for accuracy?', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'prompt'    => __( 'Who reviewed this for accuracy?', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'why'       => __( 'This topic can affect health, money, legal or safety decisions, so a person must check it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'required'  => true,
			'published' => false,
		);
		$row['status']                     = 'needs_input';
		$claimed                           = array();
		foreach ( (array) ( $row['payload']['claims_to_verify'] ?? array() ) as $c ) {
			if ( isset( $c['op_index'] ) ) {
				$claimed[ (int) $c['op_index'] ] = true;
			}
		}
		foreach ( (array) ( $row['payload']['ops'] ?? array() ) as $i => $op ) {
			$text = (string) ( $op['new_html'] ?? '' ) . ' ' . (string) ( $op['new_value'] ?? '' );
			if ( isset( $claimed[ (int) $i ] ) || 1 === preg_match( '/\d/', wp_strip_all_tags( $text ) ) ) {
				$row['payload']['ops'][ $i ]['default_decision'] = 'reject';
			}
		}
		return $row;
	}

	/**
	 * Whether a needs_input definition must never be published (token fill skips it).
	 *
	 * @param array $def Definition.
	 * @return bool
	 */
	public static function unpublished( array $def ): bool {
		return array_key_exists( 'published', $def ) && false === $def['published'];
	}
}
