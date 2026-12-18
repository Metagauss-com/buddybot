<?php
/**
 * WP-CLI `wp dpwap-ai tick`, `cron status|reschedule`, `lock list`, `circuit status|reset` (WP-12).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\Cron;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Providers\Provider_Ids;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runner, cron, lock and circuit commands. No secret or prompt text is printed.
 */
final class Runner_Commands {

	/**
	 * Runs one bounded slice of the active run.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Time budget in seconds (default: the cron budget).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function tick( $args, $assoc_args ): void {
		unset( $args );
		$budget = isset( $assoc_args['budget'] ) ? max( 1.0, (float) $assoc_args['budget'] ) : null;
		$t      = self::c()->get( 'runner' )->tick( 'cli', $budget )->to_array();
		if ( 'idle' === $t['status'] ) {
			\WP_CLI::line( __( 'No active run.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		\WP_CLI::line( (string) wp_json_encode( $t ) );
	}

	/**
	 * Shows cron state: next daily event, last tick, last daily run, staleness.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function cron_status( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$rows = array();
		foreach ( self::c()->get( 'cron.health' )->status() as $k => $v ) {
			$rows[] = array(
				'key'   => $k,
				'value' => is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : (string) $v,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Restores exactly one daily event.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function cron_reschedule( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		if ( Cron::ensure_scheduled() ) {
			\WP_CLI::success( __( 'Daily event scheduled.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		\WP_CLI::error( __( 'The daily event could not be scheduled.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
	}

	/**
	 * Lists held module locks (owner shortened).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function lock_list( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$lock = self::c()->get( 'lock' );
		$rows = array();
		foreach ( ( new LockRepository() )->list_prefixed( Options::LOCK_PREFIX ) as $row ) {
			$name   = (string) $row['name'];
			$raw    = (string) $row['value'];
			$short  = substr( (string) $name, strlen( Options::LOCK_PREFIX ) );
			$v      = json_decode( (string) $raw, true );
			$rows[] = array(
				'name'    => $short,
				'owner'   => is_array( $v ) ? substr( (string) ( $v['owner'] ?? '' ), 0, 8 ) : '',
				'expires' => is_array( $v ) && isset( $v['expires'] ) ? gmdate( 'Y-m-d H:i:s', (int) $v['expires'] ) : '',
				'expired' => $lock instanceof Lock && $lock->is_expired( (string) $raw ) ? 'yes' : 'no',
			);
		}
		if ( array() === $rows ) {
			\WP_CLI::line( __( 'No locks held.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'owner', 'expires', 'expired' ) );
	}

	/**
	 * Circuit state per provider (and google).
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Provider id or google.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function circuit_status( $args, $assoc_args ): void {
		unset( $assoc_args );
		$ids  = isset( $args[0] ) ? array( (string) $args[0] ) : array_merge( Provider_Ids::ALL, array( 'google' ) );
		$cb   = self::c()->get( 'circuit' );
		$rows = array();
		foreach ( $ids as $id ) {
			$s      = $cb->state( $id );
			$rows[] = array(
				'id'       => $id,
				'state'    => (string) ( $s['state'] ?? 'closed' ),
				'kind'     => (string) ( $s['kind'] ?? '' ),
				'failures' => (int) ( $s['failures'] ?? 0 ),
				'retry_in' => $cb->retry_in( $id ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'state', 'kind', 'failures', 'retry_in' ) );
	}

	/**
	 * Closes a circuit.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Provider id or google.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function circuit_reset( $args, $assoc_args ): void {
		$id = (string) ( $args[0] ?? '' );
		if ( ! in_array( $id, array_merge( Provider_Ids::ALL, array( 'google' ) ), true ) ) {
			\WP_CLI::error( __( 'Unknown circuit id.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		\WP_CLI::confirm( __( 'Close this circuit?', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $assoc_args );
		self::c()->get( 'circuit' )->close( $id );
		\WP_CLI::success( __( 'Circuit closed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
	}

	/**
	 * Container.
	 *
	 * @return \BuddyBot\Advisor\Container
	 */
	private static function c() {
		$c = Bootstrap::container();
		if ( null === $c ) {
			\WP_CLI::error( __( 'The module is not loaded.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		return $c;
	}
}
