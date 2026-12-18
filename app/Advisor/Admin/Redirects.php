<?php
/**
 * Alias redirects: page=bbai&tab=settings|logs|runs|ledger|health -> the real page (WP-18a, A-18a-2).
 * D-128: the email opt-out link (tab=settings&section=notifications) sends users without
 * bbai_manage to the reviewer "Your emails" block at page=bbai&tab=notifications.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Admin;

use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs on load-<top-level hook>, before output.
 */
final class Redirects {

	public const LOG_TABS = array( 'logs', 'runs', 'ledger', 'health' );

	/**
	 * Redirects an alias URL and stops; does nothing for any other request.
	 *
	 * @return void
	 */
	public static function maybe_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation alias.
		$target = self::target( wp_unslash( $_GET ) );
		if ( null === $target ) {
			return;
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Target URL for an alias query, or null. Only allowed args are kept.
	 *
	 * @param array $query Query args.
	 * @return string|null
	 */
	public static function target( array $query ): ?string {
		if ( Menu::SLUG !== ( is_string( $query['page'] ?? null ) ? $query['page'] : '' ) ) {
			return null;
		}
		$tab = is_string( $query['tab'] ?? null ) ? sanitize_key( $query['tab'] ) : '';
		if ( 'settings' === $tab ) {
			$args    = array( 'page' => Menu::SLUG_SETTINGS );
			$section = is_string( $query['section'] ?? null ) ? sanitize_key( $query['section'] ) : '';
			if ( 'notifications' === $section && ! current_user_can( Capabilities::MANAGE ) ) {
				$args = array(
					'page' => Menu::SLUG,
					'tab'  => 'notifications',
				);
			} elseif ( '' !== $section ) {
				$args['section'] = $section;
			}
		} elseif ( in_array( $tab, self::LOG_TABS, true ) ) {
			$args = array(
				'page' => Menu::SLUG_LOGS,
				'tab'  => $tab,
			);
		} else {
			return null;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
