<?php
/**
 * Plan configuration loader and validator (SRS 11 LIC-021, LIC-080..081, AC-11-E).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Contracts\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads plans.php once per request, applies `dpwap_ai_plan_config`, validates and clamps to `bounds`.
 * No remote override in this build (A-11-10).
 */
final class LimitConfig {

	/**
	 * Data file.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Validated config (per request).
	 *
	 * @var array|null
	 */
	private ?array $config = null;

	/**
	 * Warnings of the last load.
	 *
	 * @var string[]
	 */
	private array $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param string|null $file   Data file (default plans.php next to this class).
	 * @param Logger|null $logger Logger.
	 */
	public function __construct( ?string $file = null, ?Logger $logger = null ) {
		$this->file   = null === $file ? __DIR__ . '/plans.php' : $file;
		$this->logger = $logger;
	}

	/**
	 * The validated config. A filtered array that fails validation falls back to the file array.
	 *
	 * @return array
	 */
	public function config(): array {
		if ( null !== $this->config ) {
			return $this->config;
		}
		$raw      = $this->raw();
		$filtered = apply_filters( 'dpwap_ai_plan_config', $raw );
		$result   = is_array( $filtered ) ? $this->validate( $filtered, $raw ) : new \WP_Error( 'dpwap_ai_plan_config_invalid', 'Filtered plan config is not an array.' );
		if ( is_wp_error( $result ) ) {
			$this->warn( 'Filtered plan config rejected; using the shipped config.', array( 'reason' => $result->get_error_message() ) );
			$result = $this->validate( $raw, $raw );
		}
		if ( is_wp_error( $result ) ) {
			// The shipped file is covered by LimitConfigTest; this path only guards a broken install.
			$this->warn( 'Shipped plan config invalid.', array( 'reason' => $result->get_error_message() ) );
			$result = array(
				'config'   => $raw,
				'warnings' => array(),
			);
		}
		foreach ( $result['warnings'] as $w ) {
			$this->warn( 'Plan config adjusted.', array( 'detail' => $w ) );
		}
		$this->warnings = $result['warnings'];
		$this->config   = $result['config'];
		return $this->config;
	}

	/**
	 * Validates a config. Missing/non-numeric limits copy the free value (warning); missing in free or
	 * non-increasing ranks are errors; values over `bounds` are clamped (warning); unknown keys dropped.
	 *
	 * @param array      $c       Config.
	 * @param array|null $shipped Shipped config; its bounds cap any filtered bounds (null = file).
	 * @return array|\WP_Error array{config:array,warnings:string[]}
	 */
	public function validate( array $c, ?array $shipped = null ) {
		$shipped  = null === $shipped ? $this->raw() : $shipped;
		$warnings = array();
		$order    = isset( $c['order'] ) && is_array( $c['order'] ) ? array_values( $c['order'] ) : array();
		$plans    = isset( $c['plans'] ) && is_array( $c['plans'] ) ? $c['plans'] : array();
		if ( array() === $order || 'free' !== $order[0] ) {
			return new \WP_Error( 'dpwap_ai_plan_config_invalid', 'order must start with free.' );
		}
		if ( ! isset( $plans['free']['limits'] ) || ! is_array( $plans['free']['limits'] ) || array() === $plans['free']['limits'] ) {
			return new \WP_Error( 'dpwap_ai_plan_config_invalid', 'free plan limits missing.' );
		}
		$free_limits = array();
		foreach ( $plans['free']['limits'] as $key => $v ) {
			if ( ! is_int( $v ) && ! ( is_string( $v ) && is_numeric( $v ) ) ) {
				return new \WP_Error( 'dpwap_ai_plan_config_invalid', 'free limit not numeric: ' . $key );
			}
			$free_limits[ (string) $key ] = (int) $v;
		}
		$free_features = isset( $plans['free']['features'] ) && is_array( $plans['free']['features'] ) ? $plans['free']['features'] : array();

		$bounds = $this->bounds_from( $c, $shipped );
		$out    = array();
		$last   = -1;
		foreach ( $order as $key ) {
			$key = (string) $key;
			if ( ! isset( $plans[ $key ] ) || ! is_array( $plans[ $key ] ) ) {
				return new \WP_Error( 'dpwap_ai_plan_config_invalid', 'plan missing: ' . $key );
			}
			$p    = $plans[ $key ];
			$rank = isset( $p['rank'] ) && is_numeric( $p['rank'] ) ? (int) $p['rank'] : -1;
			if ( $rank <= $last ) {
				return new \WP_Error( 'dpwap_ai_plan_config_invalid', 'ranks must strictly increase in order: ' . $key );
			}
			$last   = $rank;
			$limits = array();
			$given  = isset( $p['limits'] ) && is_array( $p['limits'] ) ? $p['limits'] : array();
			foreach ( $free_limits as $lk => $free_value ) {
				if ( ! array_key_exists( $lk, $given ) ) {
					$warnings[]    = $key . '.' . $lk . ' missing; free value used';
					$limits[ $lk ] = $free_value;
					continue;
				}
				$v = $given[ $lk ];
				if ( ! is_int( $v ) && ! ( is_string( $v ) && is_numeric( $v ) ) ) {
					$warnings[]    = $key . '.' . $lk . ' not numeric; free value used';
					$limits[ $lk ] = $free_value;
					continue;
				}
				$limits[ $lk ] = (int) $v;
			}
			$limits   = $this->clamp( $key, $limits, $bounds, $warnings );
			$features = isset( $p['features'] ) && is_array( $p['features'] ) ? $p['features'] : array();
			$features = array_intersect_key( $features, $free_features ) + $free_features;
			$display  = isset( $p['display'] ) && is_array( $p['display'] ) ? $p['display'] : array();

			$out[ $key ] = array(
				'label'    => $key,
				'rank'     => $rank,
				'display'  => array(
					'price_usd_year' => isset( $display['price_usd_year'] ) ? (int) $display['price_usd_year'] : 0,
					'sites'          => isset( $display['sites'] ) ? (int) $display['sites'] : 1,
				),
				'limits'   => $limits,
				'features' => $features,
			);
		}
		return array(
			'config'   => array(
				'version' => isset( $c['version'] ) ? (int) $c['version'] : 1,
				'order'   => array_map( 'strval', $order ),
				'plans'   => $out,
				'bounds'  => $bounds,
			),
			'warnings' => $warnings,
		);
	}

	/**
	 * One plan, or null.
	 *
	 * @param string $key Plan key.
	 * @return array|null
	 */
	public function plan( string $key ): ?array {
		$c = $this->config();
		return isset( $c['plans'][ $key ] ) ? $c['plans'][ $key ] : null;
	}

	/**
	 * Rank of a plan key; -1 when unknown.
	 *
	 * @param string $key Plan key.
	 * @return int
	 */
	public function rank( string $key ): int {
		$p = $this->plan( $key );
		return null === $p ? -1 : (int) $p['rank'];
	}

	/**
	 * Plan keys in rank order.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		return $this->config()['order'];
	}

	/**
	 * Bounds in force.
	 *
	 * @return array<string,int>
	 */
	public function bounds(): array {
		return $this->config()['bounds'];
	}

	/**
	 * Warnings of the last load.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		$this->config();
		return $this->warnings;
	}

	/**
	 * Drops the per-request cache.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public function reset_cache(): void {
		$this->config   = null;
		$this->warnings = array();
	}

	/**
	 * The shipped array.
	 *
	 * @return array
	 */
	private function raw(): array {
		$data = is_readable( $this->file ) ? require $this->file : array();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Bounds: the shipped values; a filter may only lower them.
	 *
	 * @param array $c       Config.
	 * @param array $shipped Shipped config.
	 * @return array<string,int>
	 */
	private function bounds_from( array $c, array $shipped ): array {
		$base  = isset( $shipped['bounds'] ) && is_array( $shipped['bounds'] ) ? $shipped['bounds'] : array();
		$given = isset( $c['bounds'] ) && is_array( $c['bounds'] ) ? $c['bounds'] : array();
		$out   = array();
		foreach ( $base as $k => $v ) {
			$v = (int) $v;
			if ( isset( $given[ $k ] ) && is_numeric( $given[ $k ] ) && (int) $given[ $k ] >= 0 ) {
				$v = min( $v, (int) $given[ $k ] );
			}
			$out[ (string) $k ] = $v;
		}
		return $out;
	}

	/**
	 * Clamps limits to bounds; -1 (unlimited) counts as above any bound.
	 *
	 * @param string   $plan     Plan key.
	 * @param array    $limits   Limits.
	 * @param array    $bounds   Bounds.
	 * @param string[] $warnings Warnings (appended).
	 * @return array
	 */
	private function clamp( string $plan, array $limits, array $bounds, array &$warnings ): array {
		$map = array(
			'new_posts_per_run'         => 'new_posts_per_run_max',
			'regenerate_per_suggestion' => 'regenerate_max',
		);
		foreach ( $map as $lk => $bk ) {
			if ( ! isset( $limits[ $lk ], $bounds[ $bk ] ) ) {
				continue;
			}
			if ( $limits[ $lk ] < 0 || $limits[ $lk ] > $bounds[ $bk ] ) {
				$warnings[]    = $plan . '.' . $lk . ' clamped to ' . $bounds[ $bk ];
				$limits[ $lk ] = $bounds[ $bk ];
			}
		}
		return $limits;
	}

	/**
	 * Logs a warning.
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function warn( string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->warning( $message, $context + array( 'channel' => 'runner' ) );
		}
	}
}
