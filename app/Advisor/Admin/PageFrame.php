<?php
/**
 * Page frame shared by every BuddyBot admin page (SRS 09 UIX-013; WP-18a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the wrap, H1, header end marker, app root and noscript text. The app fills the root.
 */
final class PageFrame {

	/**
	 * Screen for the current request (page slug plus view).
	 *
	 * @param string $page Page slug.
	 * @param string $view View query arg.
	 * @return string One of setup, overview, review, settings, logs.
	 */
	public static function screen( string $page, string $view = '' ): string {
		switch ( $page ) {
			case Menu::SLUG_REVIEW:
				return 'review';
			case Menu::SLUG_SETTINGS:
				return 'settings';
			case Menu::SLUG_LOGS:
				return 'logs';
			default:
				return 'setup' === $view ? 'setup' : 'overview';
		}
	}

	/**
	 * Screen of the current request.
	 *
	 * @return string
	 */
	public static function current_screen(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only page routing.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$view = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		// phpcs:enable
		return self::screen( $page, $view );
	}

	/**
	 * H1 text per screen.
	 *
	 * @param string $screen Screen.
	 * @return string
	 */
	public static function title( string $screen ): string {
		switch ( $screen ) {
			case 'setup':
				return __( 'Set up BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'review':
				return __( 'Review suggestions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'settings':
				return __( 'BuddyBot settings', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'logs':
				return __( 'Logs and health', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			default:
				return __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
	}

	/**
	 * Menu callback.
	 *
	 * @return void
	 */
	public static function render(): void {
		$screen = self::current_screen();
		?>
		<div class="wrap bbai-wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( self::title( $screen ) ); ?></h1>
			<hr class="wp-header-end">
			<div id="bbai-root" data-screen="<?php echo esc_attr( $screen ); ?>"></div>
			<noscript><div class="notice notice-error inline"><p><?php echo esc_html__( 'BuddyBot needs JavaScript. Turn it on in your browser and reload this page.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ); ?></p></div></noscript>
		</div>
		<?php
	}
}
