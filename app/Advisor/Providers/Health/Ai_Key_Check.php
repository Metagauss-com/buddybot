<?php
/**
 * Health check `ai_key` (SRS 05 AIP-081; 10 LOG-080; WP-05 rule: passive).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers\Health;

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Passive forever: key status (never the key) plus the cached connection-test result. No network,
 * no decryption of the key, no provider constructed.
 */
final class Ai_Key_Check implements Check {

	/**
	 * Secret store (status only).
	 *
	 * @var Secret_Store
	 */
	private Secret_Store $secrets;

	/**
	 * Constructor.
	 *
	 * @param Secret_Store|null $secrets Secret store.
	 */
	public function __construct( ?Secret_Store $secrets = null ) {
		$this->secrets = null === $secrets ? new Secret_Store() : $secrets;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'ai_key';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		$s        = get_option( Options::PROVIDER_SETTINGS, array() );
		$provider = is_array( $s ) && isset( $s['active'] ) && is_string( $s['active'] ) ? $s['active'] : '';
		if ( '' === $provider ) {
			return new Result( 'ai_key', 'skip' );
		}
		$data   = array( 'provider' => $provider );
		$status = $this->secrets->status( 'provider:' . $provider );
		if ( ! in_array( $status, array( 'constant', 'stored' ), true ) ) {
			$code = 'cannot_encrypt' === $status ? ErrorCatalogue::for_code( 'cannot_encrypt' ) : 'AI-AIP-001';
			return new Result( 'ai_key', 'fail', $code, $data + array( 'source' => $status ) );
		}
		$cached = get_transient( Options::CONN_TEST_PREFIX . $provider );
		if ( ! is_array( $cached ) || ! isset( $cached['checks'] ) || ! is_array( $cached['checks'] ) ) {
			return new Result( 'ai_key', 'warn', '', $data + array( 'not_tested' => true ) );
		}
		$data['checked_gmt'] = (string) ( $cached['checked_gmt'] ?? '' );
		$out                 = 'ok';
		$code                = '';
		foreach ( $cached['checks'] as $c ) {
			// region_hint is an informational note, not a health signal.
			if ( ! is_array( $c ) || 'region_hint' === ( $c['id'] ?? '' ) ) {
				continue;
			}
			$st = (string) ( $c['status'] ?? '' );
			if ( 'fail' === $st ) {
				return new Result( 'ai_key', 'fail', (string) ( $c['code'] ?? '' ), $data + array( 'check' => (string) ( $c['id'] ?? '' ) ) );
			}
			if ( 'warn' === $st && 'ok' === $out ) {
				$out  = 'warn';
				$code = (string) ( $c['code'] ?? '' );
			}
		}
		return new Result( 'ai_key', $out, $code, $data );
	}
}
