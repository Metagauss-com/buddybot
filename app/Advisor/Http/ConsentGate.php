<?php
/**
 * Consent record and the gate every outbound call passes (SRS 12 NFR-020..023, SRS 08 JOB-002).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Http;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, validates, saves and revokes the consent record (option Options::CONSENT, autoload no).
 */
final class ConsentGate {

	public const VERSION   = 1;
	public const PROVIDERS = array( 'anthropic', 'openai', 'gemini', 'compat', 'wp_client', 'hosted', 'google_gsc', 'google_ga4' );
	public const SCOPES    = array( 'titles', 'excerpts', 'bodies', 'urls', 'gsc', 'ga4' );

	/**
	 * Validated consent record, or null when missing or malformed.
	 *
	 * @return array|null
	 */
	public static function record(): ?array {
		$raw = get_option( Options::CONSENT, false );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		foreach ( Options::CONSENT_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				return null;
			}
		}
		if ( ! is_numeric( $raw['version'] ) || ! is_numeric( $raw['granted_by'] ) || ! is_array( $raw['providers'] ) || ! is_array( $raw['scopes'] ) || ! in_array( $raw['payload_level'], Options::PAYLOAD_LEVELS, true ) ) {
			return null;
		}
		return array(
			'version'       => (int) $raw['version'],
			'granted_gmt'   => (string) $raw['granted_gmt'],
			'granted_by'    => (int) $raw['granted_by'],
			'providers'     => array_values( array_map( 'strval', $raw['providers'] ) ),
			'scopes'        => array_values( array_map( 'strval', $raw['scopes'] ) ),
			'payload_level' => (string) $raw['payload_level'],
		);
	}

	/**
	 * Record present, current version, granted by a user.
	 *
	 * @return bool
	 */
	public static function is_valid(): bool {
		$r = self::record();
		return null !== $r && $r['version'] >= self::VERSION && $r['granted_by'] > 0;
	}

	/**
	 * Throws ConsentRequired unless the service, scopes and payload level are consented.
	 *
	 * @param string $service       One of PROVIDERS.
	 * @param array  $scopes        Scopes needed.
	 * @param string $payload_level Payload level needed ('' = none).
	 * @return void
	 * @throws ConsentRequired When not consented.
	 */
	public static function assert( string $service, array $scopes = array(), string $payload_level = '' ): void {
		$reason = self::block_reason( $service, $scopes, $payload_level );
		if ( '' === $reason ) {
			return;
		}
		do_action(
			'bbai_security_event',
			'consent_blocked',
			array(
				'service' => $service,
				'reason'  => $reason,
			)
		);
		throw new ConsentRequired( esc_html( $reason ) );
	}

	/**
	 * Throws ConsentRequired when the module is switched off (WP-20b: for a call the admin set up
	 * themselves and that carries no site content, such as a webhook; no consent record applies).
	 *
	 * @return void
	 * @throws ConsentRequired When the module is disabled.
	 */
	public static function assert_enabled(): void {
		if ( ! Loader::is_enabled() ) {
			throw new ConsentRequired( 'module_disabled' );
		}
	}

	/**
	 * Validates and stores consent (autoload no).
	 *
	 * @param int    $user_id       Granting user.
	 * @param array  $providers     Providers.
	 * @param array  $scopes        Scopes.
	 * @param string $payload_level Payload level.
	 * @return array The stored record.
	 * @throws \InvalidArgumentException On invalid input.
	 */
	public static function save( int $user_id, array $providers, array $scopes, string $payload_level ): array {
		if ( $user_id <= 0 ) {
			throw new \InvalidArgumentException( 'Consent needs a user.' );
		}
		if ( ! in_array( $payload_level, Options::PAYLOAD_LEVELS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown payload level.' );
		}
		foreach ( $providers as $p ) {
			if ( ! in_array( $p, self::PROVIDERS, true ) ) {
				throw new \InvalidArgumentException( 'Unknown provider.' );
			}
		}
		foreach ( $scopes as $s ) {
			if ( ! in_array( $s, self::SCOPES, true ) ) {
				throw new \InvalidArgumentException( 'Unknown scope.' );
			}
		}
		$previous = self::record();
		$record   = array(
			'version'       => self::VERSION,
			'granted_gmt'   => Clock::now_gmt(),
			'granted_by'    => $user_id,
			'providers'     => array_values( array_unique( $providers ) ),
			'scopes'        => array_values( array_unique( $scopes ) ),
			'payload_level' => $payload_level,
		);
		update_option( Options::CONSENT, $record, false );
		do_action( 'bbai_consent_saved', $record, $previous );
		return $record;
	}

	/**
	 * Deletes the consent record.
	 *
	 * @param int $user_id Revoking user.
	 * @return void
	 */
	public static function revoke( int $user_id ): void {
		delete_option( Options::CONSENT );
		do_action( 'bbai_consent_revoked', $user_id );
	}

	/**
	 * NFR-023: re-prompt when a provider is added, a scope widened, the payload level raised or the version raised.
	 *
	 * @param array $previous Previous record.
	 * @param array $next     New record.
	 * @return bool
	 */
	public static function needs_reprompt( array $previous, array $next ): bool {
		if ( (int) ( $next['version'] ?? 0 ) > (int) ( $previous['version'] ?? 0 ) ) {
			return true;
		}
		if ( array() !== array_diff( (array) ( $next['providers'] ?? array() ), (array) ( $previous['providers'] ?? array() ) ) ) {
			return true;
		}
		if ( array() !== array_diff( (array) ( $next['scopes'] ?? array() ), (array) ( $previous['scopes'] ?? array() ) ) ) {
			return true;
		}
		return self::level_rank( (string) ( $next['payload_level'] ?? '' ) ) > self::level_rank( (string) ( $previous['payload_level'] ?? '' ) );
	}

	/**
	 * Why a call is blocked, or ''.
	 *
	 * @param string $service       Service.
	 * @param array  $scopes        Scopes.
	 * @param string $payload_level Payload level.
	 * @return string
	 */
	private static function block_reason( string $service, array $scopes, string $payload_level ): string {
		if ( ! Loader::is_enabled() ) {
			return 'module_disabled';
		}
		$r = self::record();
		if ( null === $r || $r['granted_by'] <= 0 ) {
			return 'missing';
		}
		if ( $r['version'] < self::VERSION ) {
			return 'stale_version';
		}
		if ( ! in_array( $service, $r['providers'], true ) ) {
			return 'provider_not_consented';
		}
		foreach ( $scopes as $scope ) {
			if ( ! in_array( $scope, $r['scopes'], true ) ) {
				return 'scope_not_consented';
			}
		}
		if ( '' !== $payload_level && self::level_rank( $payload_level ) > self::level_rank( $r['payload_level'] ) ) {
			return 'payload_level_exceeded';
		}
		return '';
	}

	/**
	 * Rank of a payload level (unknown non-empty levels rank above every known one).
	 *
	 * @param string $level Level.
	 * @return int
	 */
	private static function level_rank( string $level ): int {
		if ( '' === $level ) {
			return -1;
		}
		$i = array_search( $level, Options::PAYLOAD_LEVELS, true );
		return false === $i ? PHP_INT_MAX : (int) $i;
	}
}
