<?php
/**
 * Health check runner (SRS 10 LOG-080).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Storage\Options;

/**
 * Runs registered checks; results are cached 5 minutes in transient dpwap_ai_health.
 * Later work packages add checks (google, ai_key, site_kit, budget, license, loopback)
 * through the filter dpwap_ai_health_checks (A-05-7).
 */
final class HealthCheck {

	public const CACHE_TTL = 300;

	/**
	 * Checks.
	 *
	 * @var Check[]
	 */
	private array $checks;

	/**
	 * Constructor.
	 *
	 * @param Check[] $checks Checks.
	 */
	public function __construct( array $checks ) {
		$this->checks = array_values(
			array_filter(
				$checks,
				static function ( $c ) {
					return $c instanceof Check;
				}
			)
		);
	}

	/**
	 * Runs every check (or returns the cached results).
	 *
	 * @param bool $force Bypass the cache.
	 * @return array<string,Result>
	 */
	public function run( bool $force = false ): array {
		if ( ! $force ) {
			$cached = get_transient( Options::TRANSIENT_HEALTH );
			if ( is_array( $cached ) ) {
				$out = array();
				foreach ( $cached as $id => $row ) {
					if ( is_array( $row ) ) {
						$out[ (string) $id ] = Result::from_array( $row );
					}
				}
				return $out;
			}
		}
		$out   = array();
		$cache = array();
		foreach ( $this->checks as $check ) {
			try {
				$result = $check->run();
			} catch ( \Throwable $e ) {
				$result = new Result( $check->id(), 'fail', 'AI-SYS-099', array( 'exception' => get_class( $e ) ) );
			}
			$out[ $result->id ]   = $result;
			$cache[ $result->id ] = $result->to_array();
		}
		set_transient( Options::TRANSIENT_HEALTH, $cache, self::CACHE_TTL );
		return $out;
	}

	/**
	 * Checks buildable without network, provider or Google, filterable.
	 *
	 * @return Check[]
	 */
	public static function default_checks(): array {
		$checks   = array(
			new Checks\TablesCheck(),
			new Checks\CronCheck(),
			new Checks\StorageLogCheck(),
			new Checks\LogFailuresCheck(),
			new Checks\RevisionsCheck(),
			new Checks\EmailCheck(),
		);
		$filtered = apply_filters( 'dpwap_ai_health_checks', $checks );
		return is_array( $filtered ) ? $filtered : $checks;
	}
}
