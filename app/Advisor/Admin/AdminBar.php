<?php
/**
 * Admin bar bell: unread notice count only, link to Overview > Notifications (SRS 09 UIX-012; WP-18a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Admin;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds node bbai-bell. Loads no script; on module screens the app upgrades it (WP-18c).
 */
final class AdminBar {

	public const NODE = 'bbai-bell';

	/**
	 * Hooks the node.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_bar_menu', array( self::class, 'add' ), 80 );
	}

	/**
	 * Adds the node for users with bbai_review while the module is on.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function add( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! Loader::is_enabled() || ! current_user_can( Capabilities::REVIEW ) ) {
			return;
		}
		$count = self::unread_count( get_current_user_id() );
		$badge = '';
		if ( $count > 0 ) {
			/* translators: %1$d: number of unread BuddyBot notifications. */
			$label = sprintf( __( 'BuddyBot: %1$d new', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $count );
			$badge = self::badge( $count, $label );
		} else {
			$label = __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => '<span class="ab-icon dashicons dashicons-bell" aria-hidden="true"></span><span class="ab-label">' . esc_html( $badge ? __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) : $label ) . '</span>' . $badge,
				'href'  => add_query_arg(
					array(
						'page' => Menu::SLUG,
						'tab'  => 'notifications',
					),
					admin_url( 'admin.php' )
				),
				'meta'  => array( 'title' => $label ),
			)
		);
	}

	/**
	 * Count badge (WP-QA-d7b): number capped at 99+, hidden from assistive tech in favour of the
	 * screen-reader sentence. Inline style: the bar loads no stylesheet of ours.
	 *
	 * @param int    $count Unread notices (> 0).
	 * @param string $label Sentence for screen readers.
	 * @return string
	 */
	private static function badge( int $count, string $label ): string {
		$text  = $count > 99 ? '99+' : (string) $count;
		$style = 'display:inline-block;box-sizing:border-box;min-width:18px;height:18px;margin-inline-start:6px;padding:0 5px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;font-weight:600;line-height:18px;text-align:center;vertical-align:middle;';
		return '<span class="bbai-bell__count" style="' . esc_attr( $style ) . '" aria-hidden="true">' . esc_html( $text ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Unread notices of a user; 0 when they cannot be read.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function unread_count( int $user_id ): int {
		if ( ! Migrator::is_installed() ) {
			return 0;
		}
		try {
			$c = Bootstrap::container();
			return null === $c ? 0 : max( 0, (int) $c->get( 'notifications' )->unread_count( $user_id ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}
}
