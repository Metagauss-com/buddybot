<?php
/**
 * Premium loader: registers every premium feature through the capability registry (SRS 11 LIC-036, LIC-037; WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Premium;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Provider_Router;
use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Providers\Multi_Provider_Router;
use BuddyBot\Advisor\Providers\Provider_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/Providers/Multi_Provider_Router__premium_only.php';

/**
 * Included by Licensing\Premium_Gate only when the premium code may run. Feature ids are the keys of
 * `Licensing/plans.php` (`Entitlements::can()` = plan flag AND registered here). The shared code never
 * names a class in this file set: it reaches them through the filters and actions below.
 */
final class Premium_Loader {

	public const ROUTER = 'multi_provider';

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Adds the hooks once.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'bbai_register_capabilities', array( self::class, 'register' ) );
		add_filter( 'bbai_provider_router', array( self::class, 'router' ), 10, 2 );
	}

	/**
	 * Tests only: forget that boot() ran (the hooks are removed by the test).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$booted = false;
	}

	/**
	 * Registers the premium features on `bbai_register_capabilities`.
	 *
	 * @param Capability_Registry $registry Registry.
	 * @return void
	 */
	public static function register( $registry ): void {
		if ( ! $registry instanceof Capability_Registry ) {
			return;
		}
		// The service is a builder: the router is made around the registry that asked for it.
		$registry->register(
			self::ROUTER,
			static function () {
				return static fn( Provider_Registry $providers ) => new Multi_Provider_Router( $providers );
			}
		);
	}

	/**
	 * `bbai_provider_router`: the multi-provider router when the plan allows it.
	 *
	 * @param mixed $router   Router so far.
	 * @param mixed $registry Provider registry.
	 * @return mixed
	 */
	public static function router( $router, $registry = null ) {
		if ( ! $registry instanceof Provider_Registry ) {
			return $router;
		}
		$builder = self::service( self::ROUTER );
		if ( ! is_callable( $builder ) ) {
			return $router;
		}
		$made = $builder( $registry );
		return $made instanceof Provider_Router ? $made : $router;
	}

	/**
	 * The registered service of a feature when the plan allows it, else null.
	 *
	 * @param string $feature_id Feature id.
	 * @return mixed
	 */
	public static function service( string $feature_id ) {
		$c = Bootstrap::container();
		if ( null === $c ) {
			return null;
		}
		try {
			return $c->get( 'entitlements' )->can( $feature_id ) ? $c->get( 'capabilities.registry' )->get( $feature_id ) : null;
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
	}
}
