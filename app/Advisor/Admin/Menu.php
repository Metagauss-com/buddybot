<?php
/**
 * Admin menu: top-level BuddyBot menu, four submenus and the pending-review badge (SRS 09 UIX-010..014; WP-18a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Admin;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the menu and keeps the hook names WordPress returns.
 */
final class Menu {

	public const SLUG          = 'bbai';
	public const SLUG_REVIEW   = 'bbai-review';
	public const SLUG_SETTINGS = 'bbai-settings';
	public const SLUG_LOGS     = 'bbai-logs';
	public const POSITION      = '58.7';
	public const ICON          = 'dashicons-lightbulb';

	/**
	 * Page slug => hook suffix returned by add_menu_page()/add_submenu_page().
	 *
	 * @var array<string,string>
	 */
	private static array $hooks = array();

	/**
	 * Hooks the menu, assets and alias redirects (admin context only).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( Assets::class, 'enqueue' ) );
		AdminBar::register();
	}

	/**
	 * Adds the menu pages. Nothing when the module is switched off.
	 *
	 * @return void
	 */
	public static function add(): void {
		self::$hooks = array();
		if ( ! Loader::is_enabled() || ! current_user_can( Capabilities::REVIEW ) ) {
			return;
		}
		$count  = self::pending_count();
		$badge  = self::badge( $count );
		$render = array( PageFrame::class, 'render' );
		$top    = add_menu_page( __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), Capabilities::REVIEW, self::SLUG, $render, self::ICON, self::POSITION );
		if ( false === $top ) {
			return;
		}
		// Badge appended after registration: the submenu hook prefix comes from the sanitized
		// top-level title, so a count inside that title would change the hook names.
		self::append_badge( $badge );
		$pages = array(
			self::SLUG          => array( __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Overview', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), Capabilities::REVIEW ),
			self::SLUG_REVIEW   => array( __( 'Review suggestions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Review', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) . $badge, Capabilities::REVIEW ),
			self::SLUG_SETTINGS => array( __( 'BuddyBot settings', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Settings', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), Capabilities::MANAGE ),
			self::SLUG_LOGS     => array( __( 'Logs and health', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Logs and health', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), Capabilities::MANAGE ),
		);
		foreach ( $pages as $slug => list( $page_title, $menu_title, $cap ) ) {
			$hook = add_submenu_page( self::SLUG, $page_title, $menu_title, $cap, $slug, $render );
			if ( is_string( $hook ) && '' !== $hook ) {
				self::$hooks[ $slug ] = $hook;
			}
		}
		if ( isset( self::$hooks[ self::SLUG ] ) ) {
			add_action( 'load-' . self::$hooks[ self::SLUG ], array( Redirects::class, 'maybe_redirect' ) );
		}
	}

	/**
	 * Appends the badge to the top-level menu entry.
	 *
	 * @param string $badge Badge markup ('' for none).
	 * @return void
	 */
	private static function append_badge( string $badge ): void {
		global $menu;
		if ( '' === $badge || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $pos => $item ) {
			if ( isset( $item[2] ) && self::SLUG === $item[2] ) {
				$menu[ $pos ][0] .= $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core pattern for menu count bubbles.
			}
		}
	}

	/**
	 * Stored hook suffixes (page slug => hook), as WordPress returned them.
	 *
	 * @return array<string,string>
	 */
	public static function hooks(): array {
		return self::$hooks;
	}

	/**
	 * Page slug for a stored hook suffix, or '' when the hook is not one of ours.
	 *
	 * @param string $hook Hook suffix.
	 * @return string
	 */
	public static function page_for_hook( string $hook ): string {
		$slug = array_search( $hook, self::$hooks, true );
		return false === $slug ? '' : (string) $slug;
	}

	/**
	 * Pending review count (same source as /status pending_review); 0 when it cannot be read.
	 *
	 * @return int
	 */
	public static function pending_count(): int {
		if ( ! Migrator::is_installed() ) {
			return 0;
		}
		try {
			return StatusController::pending_review_count();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Core awaiting-mod badge with screen-reader text; empty at 0.
	 *
	 * @param int $count Count.
	 * @return string
	 */
	public static function badge( int $count ): string {
		if ( $count <= 0 ) {
			return '';
		}
		/* translators: %1$d: number of suggestions waiting for review. */
		$sr = sprintf( _n( '%1$d suggestion waiting for review', '%1$d suggestions waiting for review', $count, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $count );
		return sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			(int) $count,
			esc_html( number_format_i18n( $count ) ),
			esc_html( $sr )
		);
	}

	/**
	 * Test seam.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$hooks = array();
	}
}
