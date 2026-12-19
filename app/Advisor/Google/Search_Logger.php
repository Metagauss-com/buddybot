<?php
/**
 * Opt-in site search and 404 logging (SRS 04 7.2, GOO-077; A-09-7).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggregate counts per term per ISO week. Never an IP, user id, user agent or referrer.
 */
final class Search_Logger {

	public const MAX_LEN = 80;

	/**
	 * Terms counted in this request.
	 *
	 * @var array<string,bool>
	 */
	private static array $seen = array();

	/**
	 * Opt-in state {search, not_found}; both off by default.
	 *
	 * @return array{search:bool,not_found:bool}
	 */
	public static function settings(): array {
		$s = get_option( Options::LOG_SEARCHES, array() );
		return array(
			'search'    => is_array( $s ) && true === ( $s['search'] ?? null ),
			'not_found' => is_array( $s ) && true === ( $s['not_found'] ?? null ),
		);
	}

	/**
	 * Saves the opt-in (autoload yes so the front check costs no query).
	 *
	 * @param bool $search    Log searches.
	 * @param bool $not_found Log 404 paths.
	 * @return void
	 */
	public static function save_settings( bool $search, bool $not_found ): void {
		if ( ! $search && ! $not_found ) {
			delete_option( Options::LOG_SEARCHES );
			return;
		}
		update_option(
			Options::LOG_SEARCHES,
			array(
				'search'    => $search,
				'not_found' => $not_found,
			),
			true
		);
	}

	/**
	 * Registers the front hook only when an opt-in is on.
	 *
	 * @return bool Whether a hook was added.
	 */
	public static function register(): bool {
		// Front-end cost: read from the already loaded autoload cache only (no query; TST-041). The option is saved autoload yes.
		$all = wp_load_alloptions();
		if ( ! is_array( $all ) || ! isset( $all[ Options::LOG_SEARCHES ] ) ) {
			return false;
		}
		$s = self::settings();
		if ( ! $s['search'] && ! $s['not_found'] ) {
			return false;
		}
		add_action( 'template_redirect', array( self::class, 'on_template_redirect' ), 99 );
		return true;
	}

	/**
	 * Callback of template_redirect.
	 *
	 * @return void
	 */
	public static function on_template_redirect(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		$s = self::settings();
		if ( $s['search'] && is_search() ) {
			self::record( 'search', (string) get_search_query( false ) );
		} elseif ( $s['not_found'] && is_404() ) {
			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );
			self::record( '404', $path );
		}
	}

	/**
	 * Normalises and records one term. At most one DB write per term per request.
	 *
	 * @param string                  $type search|404.
	 * @param string                  $term Raw term or path.
	 * @param SnapshotRepository|null $repo Repository.
	 * @return bool Whether a write happened.
	 */
	public static function record( string $type, string $term, ?SnapshotRepository $repo = null ): bool {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return false;
		}
		$term = trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $term, 'UTF-8' ) : strtolower( $term ) ) );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $term, 'UTF-8' ) : strlen( $term );
		if ( '' === $term || $len > self::MAX_LEN || '' !== PiiFilter::reason( $term ) ) {
			return false;
		}
		$query = ( '404' === $type ? '_404:' : '_search:' ) . $term;
		if ( isset( self::$seen[ $query ] ) ) {
			return false;
		}
		self::$seen[ $query ] = true;
		$now                  = Clock::now();
		$monday               = gmdate( 'Y-m-d', $now - ( (int) gmdate( 'N', $now ) - 1 ) * DAY_IN_SECONDS );
		$sunday               = gmdate( 'Y-m-d', strtotime( $monday . ' +6 days UTC' ) );
		$repo                 = null === $repo ? new SnapshotRepository() : $repo;
		try {
			$repo->increment_impressions(
				array(
					'source'       => 'wp',
					'period_type'  => 'week',
					'period_start' => $monday,
					'period_end'   => $sunday,
					'page_id'      => 0,
					'query_hash'   => Hasher::sha1( $query ),
					'query'        => $query,
					'row_kind'     => 'query',
					'fetched_gmt'  => Clock::now_gmt(),
				)
			);
		} catch ( \Throwable $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Clears the per-request memory.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$seen = array();
	}
}
