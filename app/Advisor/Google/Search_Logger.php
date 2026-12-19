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
	 * Distinct new terms stored per site per day and per ISO week; later ones count into one `_other` row
	 * per kind and week, so random 404 paths or search strings cannot grow `bbai_snapshots` without bound
	 * (WP-21d, F-05). Filters: `bbai_search_log_max_terms_per_day`, `bbai_search_log_max_terms_per_week`
	 * (integers, minimum 1) and `bbai_search_log_max_length` (clamped 20 to 191 characters).
	 */
	public const MAX_TERMS_PER_DAY  = 500;
	public const MAX_TERMS_PER_WEEK = 2000;
	public const OTHER_TERM         = '_other';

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
			self::record( '404', self::path_key( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ) );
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
		if ( '404' === $type ) {
			$term = (string) preg_replace( '/[?#].*$/s', '', $term ); // A 404 key is a path: never a query string or fragment.
		}
		$term = trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $term, 'UTF-8' ) : strtolower( $term ) ) );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $term, 'UTF-8' ) : strlen( $term );
		if ( '' === $term || $len > self::max_length() || '' !== PiiFilter::reason( $term ) ) {
			return false;
		}
		$prefix = '404' === $type ? '_404:' : '_search:';
		$query  = $prefix . $term;
		if ( isset( self::$seen[ $query ] ) ) {
			return false;
		}
		self::$seen[ $query ] = true;
		$now                  = Clock::now();
		$monday               = gmdate( 'Y-m-d', $now - ( (int) gmdate( 'N', $now ) - 1 ) * DAY_IN_SECONDS );
		$sunday               = gmdate( 'Y-m-d', strtotime( $monday . ' +6 days UTC' ) );
		$repo                 = null === $repo ? new SnapshotRepository() : $repo;
		try {
			// A term that already has its row this week only adds 1 (no growth). A new distinct term takes a slot of the day and week caps.
			if ( ! $repo->wp_term_exists( $monday, Hasher::sha1( $query ) ) && ! self::take_slot( gmdate( 'Y-m-d', $now ), $monday ) ) {
				$query = $prefix . self::OTHER_TERM;
			}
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
	 * Path key of a request URI for 404 logging: the path only (never a query string or fragment),
	 * lower case, one leading slash, repeated slashes collapsed, no trailing slash (root stays `/`).
	 *
	 * @param string $uri Request URI.
	 * @return string Empty when there is no path.
	 */
	public static function path_key( string $uri ): string {
		$uri  = (string) preg_replace( '#^/{2,}#', '/', $uri ); // `//x/y` is a path here, not a network-path reference.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		if ( '' === $path ) {
			return '';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
	}

	/**
	 * Length limit of a term (filter `bbai_search_log_max_length`, 20 to 191; the column holds 255 and the type prefix is added).
	 *
	 * @return int
	 */
	public static function max_length(): int {
		return max( 20, min( 191, (int) apply_filters( 'bbai_search_log_max_length', self::MAX_LEN ) ) );
	}

	/**
	 * Reserves one new distinct term in the day and week budgets. Soft cap (two simultaneous requests
	 * may both pass), which is enough to bound growth.
	 *
	 * @param string $day    Today (Y-m-d, UTC).
	 * @param string $monday Monday of this week (Y-m-d).
	 * @return bool False when a cap is reached.
	 */
	private static function take_slot( string $day, string $monday ): bool {
		$max_day  = max( 1, (int) apply_filters( 'bbai_search_log_max_terms_per_day', self::MAX_TERMS_PER_DAY ) );
		$max_week = max( 1, (int) apply_filters( 'bbai_search_log_max_terms_per_week', self::MAX_TERMS_PER_WEEK ) );
		$caps     = get_option( Options::LOGGER_CAPS, array() );
		$caps     = is_array( $caps ) ? $caps : array();
		$day_n    = ( isset( $caps['day'] ) && $day === $caps['day'] ) ? (int) ( $caps['day_n'] ?? 0 ) : 0;
		$week_n   = ( isset( $caps['week'] ) && $monday === $caps['week'] ) ? (int) ( $caps['week_n'] ?? 0 ) : 0;
		if ( $day_n >= $max_day || $week_n >= $max_week ) {
			return false;
		}
		update_option(
			Options::LOGGER_CAPS,
			array(
				'day'    => $day,
				'day_n'  => $day_n + 1,
				'week'   => $monday,
				'week_n' => $week_n + 1,
			),
			false
		);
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
