<?php
/**
 * Leftovers of BuddyBot 1.x on an upgraded site (WP-21d, audit F-02, F-03).
 *
 * Read-only toward 1.x data: this class never reads, changes or deletes an old table, option or
 * row. The one thing it does is unschedule the old daily cron hook, which has no handler in 2.0.
 * Removing a cron event is not touching data.
 *
 * What the 1.6.5.0 plugin left behind (read from its source, tag 1.6.5.0):
 * - cron hook `buddybot_delete_expired_chats` (admin/responses/settings.php), the only `buddybot_*` hook it scheduled;
 * - tables `{prefix}buddybot_threads`, `_chatbot`, `_settings` (holds the OpenAI key as `openai_api_key`) and `_logs` (modb.php, moconfig.php);
 * - options `buddybot_db_version`, `buddybot_vectorstore_data`, `buddybot_columns_per_page`, `buddybot_conversations_per_page`,
 *   `buddybot_welcome_modal_dismissed`, `buddybot-posts-remote-file-id`, `buddybot-comments-remote-file-id`.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Old cron hook cleanup and the data needed for the one-time upgrade notice.
 */
final class Legacy_1x {

	/**
	 * Every cron hook the 1.x plugin scheduled. None has a handler in 2.0.
	 */
	public const CRON_HOOKS = array( 'buddybot_delete_expired_chats' );

	/**
	 * Table name parts after `{prefix}buddybot_`.
	 */
	public const TABLE_PARTS = array( 'threads', 'chatbot', 'settings', 'logs' );

	/**
	 * Option name prefixes the 1.x plugin used.
	 */
	public const OPTION_PREFIXES = array( 'buddybot_', 'buddybot-' );

	/**
	 * The option 1.x wrote on every site where it ran (autoloaded, so reading it costs no query).
	 */
	public const MARKER_OPTION = 'buddybot_db_version';

	/**
	 * Hook (admin_init): unschedules the old cron hook. Idempotent, no write when nothing is scheduled,
	 * per site (cron is per site, so multisite is covered when each site's admin loads).
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			if ( false !== wp_next_scheduled( $hook ) ) {
				wp_unschedule_hook( $hook );
			}
		}
	}

	/**
	 * Whether 1.x data is on this site (read-only: one option, autoloaded by 1.x).
	 *
	 * @return bool
	 */
	public static function present(): bool {
		return false !== get_option( self::MARKER_OPTION, false );
	}

	/**
	 * Notice data for window.bbaiBoot, or null when no notice is due: no 1.x data, user cannot manage,
	 * or this user dismissed it.
	 *
	 * @param int $user_id User.
	 * @return array|null
	 */
	public static function notice( int $user_id ): ?array {
		if ( $user_id < 1 || ! user_can( $user_id, Capabilities::MANAGE ) || ! self::present() ) {
			return null;
		}
		$state = get_user_meta( $user_id, Options::USER_META_UI_STATE, true );
		if ( is_array( $state ) && ! empty( $state['legacy_notice'] ) ) {
			return null;
		}
		$tables = array();
		foreach ( self::TABLE_PARTS as $part ) {
			$tables[] = Schema::site_prefix() . 'buddybot_' . $part;
		}
		return array(
			'tables'  => $tables,
			'options' => self::OPTION_PREFIXES,
		);
	}
}
