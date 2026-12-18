<?php
/**
 * Time-boxed debug logging (SRS 10 LOG-030/031, D-031).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Debug window stored in option dpwap_ai_debug_until; expiry is checked lazily (no cron, AC-10-M).
 */
final class DebugWindow {

	public const DURATIONS = array(
		'15m' => 900,
		'1h'  => 3600,
		'24h' => 86400,
	);

	/**
	 * Opens the window.
	 *
	 * @param string $duration    One of DURATIONS keys.
	 * @param int    $user_id     User who turned it on.
	 * @param bool   $prompt_text "Include prompt text in debug logs" (LOG-063).
	 * @param bool   $file        Also write the file sink (LOG-022).
	 * @return int Until (unix).
	 * @throws \InvalidArgumentException On an unknown duration.
	 */
	public static function start( string $duration, int $user_id, bool $prompt_text = false, bool $file = false ): int {
		if ( ! isset( self::DURATIONS[ $duration ] ) ) {
			throw new \InvalidArgumentException( 'Unknown debug duration.' );
		}
		$until = Clock::now() + self::DURATIONS[ $duration ];
		update_option(
			Options::DEBUG_UNTIL,
			array(
				'until'       => $until,
				'by'          => $user_id,
				'prompt_text' => $prompt_text,
				'file'        => $file,
			),
			false
		);
		self::audit(
			'Debug logging enabled',
			array(
				'user_id'  => $user_id,
				'duration' => $duration,
				'file'     => $file,
			)
		);
		return $until;
	}

	/**
	 * Closes the window now.
	 *
	 * @param int $user_id User who turned it off.
	 * @return void
	 */
	public static function stop( int $user_id ): void {
		if ( array() === self::record() ) {
			return;
		}
		delete_option( Options::DEBUG_UNTIL );
		self::audit( 'Debug logging disabled', array( 'user_id' => $user_id ) );
	}

	/**
	 * Whether debug is on. An expired window is cleared once and logged (lazy, no cron).
	 *
	 * @return bool
	 */
	public static function active(): bool {
		$r = self::record();
		if ( array() === $r ) {
			return false;
		}
		if ( Clock::now() < (int) $r['until'] ) {
			return true;
		}
		delete_option( Options::DEBUG_UNTIL );
		self::audit( 'Debug logging expired', array( 'until' => (int) $r['until'] ) );
		return false;
	}

	/**
	 * Until timestamp, 0 when off.
	 *
	 * @return int
	 */
	public static function until(): int {
		$r = self::record();
		return array() === $r ? 0 : (int) $r['until'];
	}

	/**
	 * Whether prompt excerpts may be logged (LOG-063 checkbox) while the window is active.
	 *
	 * @return bool
	 */
	public static function prompt_text_allowed(): bool {
		$r = self::record();
		return array() !== $r && ! empty( $r['prompt_text'] ) && self::active();
	}

	/**
	 * Whether the window turned the file sink on.
	 *
	 * @return bool
	 */
	public static function file_enabled(): bool {
		$r = self::record();
		return array() !== $r && ! empty( $r['file'] ) && self::active();
	}

	/**
	 * Valid stored record or empty array.
	 *
	 * @return array
	 */
	private static function record(): array {
		$r = get_option( Options::DEBUG_UNTIL, array() );
		return is_array( $r ) && isset( $r['until'] ) && is_numeric( $r['until'] ) ? $r : array();
	}

	/**
	 * Writes an info audit line through the container logger (whatever the threshold, LOG-030/031).
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private static function audit( string $message, array $context ): void {
		try {
			$c = Bootstrap::container();
			if ( null === $c || ! $c->has( 'logger' ) ) {
				return;
			}
			$logger = $c->get( 'logger' );
			if ( $logger instanceof Logger ) {
				$logger->reset_threshold();
				$logger->audit( $message, $context );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
