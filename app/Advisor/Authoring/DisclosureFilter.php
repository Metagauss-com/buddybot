<?php
/**
 * Optional front-end AI-assistance note (SRS 07 SUG-131; WP-16a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Authoring;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Off by default: with the setting off no callback is added and the front end is unchanged (TST-041).
 */
final class DisclosureFilter {

	public const PRIORITY = 20;

	/**
	 * Settings from the autoloaded cache only (no query).
	 *
	 * @return array{enabled:bool,text:string,scope:string}
	 */
	public static function settings(): array {
		$all = wp_load_alloptions();
		$set = is_array( $all ) && isset( $all[ Options::SETTINGS ] ) ? get_option( Options::SETTINGS, array() ) : array(); // Cached: no query.
		$set = is_array( $set ) ? $set : array();
		$txt = sanitize_text_field( (string) ( $set[ Options::SET_DISCLOSURE_TEXT ] ?? '' ) );
		return array(
			'enabled' => ! empty( $set[ Options::SET_DISCLOSURE_ENABLED ] ),
			'text'    => '' !== $txt ? $txt : self::default_text(),
			'scope'   => 'new_and_edited' === ( $set[ Options::SET_DISCLOSURE_SCOPE ] ?? '' ) ? 'new_and_edited' : 'new_only',
		);
	}

	/**
	 * Default note.
	 *
	 * @return string
	 */
	public static function default_text(): string {
		return __( 'This article was drafted with AI assistance and reviewed by our editorial team.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}

	/**
	 * Adds the the_content callback only when enabled.
	 *
	 * @return bool Whether added.
	 */
	public static function register(): bool {
		$all = wp_load_alloptions();
		$set = is_array( $all ) && isset( $all[ Options::SETTINGS ] ) ? get_option( Options::SETTINGS, array() ) : array(); // Cached: no query.
		if ( ! is_array( $set ) || empty( $set[ Options::SET_DISCLOSURE_ENABLED ] ) ) {
			return false;
		}
		add_filter( 'the_content', array( self::class, 'filter' ), self::PRIORITY );
		return true;
	}

	/**
	 * Appends the note on the singular main query for posts with a matching record.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function filter( $content ) {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return $content;
		}
		$content = (string) $content;
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		$set     = self::settings();
		$types   = 'new_and_edited' === $set['scope'] ? array( 'new_post', 'edit_existing' ) : array( 'new_post' );
		if ( $post_id <= 0 || ! DisclosureMeta::has( $post_id, $types ) ) {
			return $content;
		}
		return $content . '<p class="bbai-disclosure">' . esc_html( (string) apply_filters( 'bbai_disclosure_text', $set['text'], $post_id ) ) . '</p>';
	}
}
