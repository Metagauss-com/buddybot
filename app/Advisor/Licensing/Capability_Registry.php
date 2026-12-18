<?php
/**
 * Premium capability registry seam (SRS 11 LIC-036, LIC-082).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Premium-only files (premium zip, WP-20) register their features on `dpwap_ai_register_capabilities`.
 * The free build registers nothing, so Entitlements::can() is false for premium-only features there.
 */
final class Capability_Registry {

	/**
	 * Factories by feature id.
	 *
	 * @var array<string,callable>
	 */
	private array $factories = array();

	/**
	 * Built instances by feature id.
	 *
	 * @var array<string,mixed>
	 */
	private array $instances = array();

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Fires the registration action once.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		do_action( 'dpwap_ai_register_capabilities', $this );
	}

	/**
	 * Registers a feature; the first registration wins.
	 *
	 * @param string   $feature_id Feature id (e.g. multi_provider, detector.content_decay).
	 * @param callable $factory    Builds the feature's service.
	 * @return void
	 */
	public function register( string $feature_id, callable $factory ): void {
		if ( '' === $feature_id || isset( $this->factories[ $feature_id ] ) ) {
			return;
		}
		$this->factories[ $feature_id ] = $factory;
	}

	/**
	 * Whether a feature is registered.
	 *
	 * @param string $feature_id Feature id.
	 * @return bool
	 */
	public function has( string $feature_id ): bool {
		return isset( $this->factories[ $feature_id ] );
	}

	/**
	 * The feature's service (built once), or null.
	 *
	 * @param string $feature_id Feature id.
	 * @return mixed
	 */
	public function get( string $feature_id ) {
		if ( ! $this->has( $feature_id ) ) {
			return null;
		}
		if ( ! array_key_exists( $feature_id, $this->instances ) ) {
			$this->instances[ $feature_id ] = call_user_func( $this->factories[ $feature_id ] );
		}
		return $this->instances[ $feature_id ];
	}

	/**
	 * Registered feature ids.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->factories );
	}
}
