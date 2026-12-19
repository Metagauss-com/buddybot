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
use BuddyBot\Advisor\Notifications\Client_Digest;
use BuddyBot\Advisor\Notifications\Webhook_Notifier;
use BuddyBot\Advisor\Pipeline\Detectors\Cannibalisation;
use BuddyBot\Advisor\Pipeline\Detectors\Content_Decay;
use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Yoy;
use BuddyBot\Advisor\Providers\Multi_Provider_Router;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/Providers/Multi_Provider_Router__premium_only.php';
require_once dirname( __DIR__ ) . '/Pipeline/Detectors/Content_Decay__premium_only.php';
require_once dirname( __DIR__ ) . '/Pipeline/Detectors/Cannibalisation__premium_only.php';
require_once dirname( __DIR__ ) . '/Pipeline/Detectors/Yoy__premium_only.php';
require_once dirname( __DIR__ ) . '/Notifications/Webhook_Notifier__premium_only.php';
require_once dirname( __DIR__ ) . '/Notifications/Client_Digest__premium_only.php';

/**
 * Included by Licensing\Premium_Gate only when the premium code may run. Feature ids are the keys of
 * `Licensing/plans.php` (`Entitlements::can()` = plan flag AND registered here). The shared code never
 * names a class in this file set: it reaches them through the filters and actions below.
 */
final class Premium_Loader {

	public const ROUTER  = 'multi_provider';
	public const WEBHOOK = 'webhook_notifications';
	public const DIGEST  = 'client_reports';

	/**
	 * Detector feature id => class.
	 */
	public const DETECTORS = array(
		'detector.content_decay'   => Content_Decay::class,
		'detector.cannibalisation' => Cannibalisation::class,
		'detector.yoy'             => Yoy::class,
	);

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
		add_filter( 'bbai_detectors', array( self::class, 'detectors' ) );
		add_filter( 'bbai_settings_schema_keys', array( self::class, 'settings_keys' ) );
		add_action( 'bbai_notice_created', array( Webhook_Notifier::class, 'on_notice' ) );
		add_action( Options::CRON_DIGEST, array( Client_Digest::class, 'on_tick' ), 20 );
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
		$registry->register( self::WEBHOOK, array( Webhook_Notifier::class, 'make' ) );
		$registry->register( self::DIGEST, array( Client_Digest::class, 'make' ) );
		foreach ( self::DETECTORS as $feature_id => $class_name ) {
			$registry->register( $feature_id, static fn() => new $class_name() );
		}
	}

	/**
	 * `bbai_detectors`: adds the detectors the plan allows (the free seven stay as they are).
	 *
	 * @param mixed $detectors Detectors so far.
	 * @return mixed
	 */
	public static function detectors( $detectors ) {
		if ( ! is_array( $detectors ) ) {
			return $detectors;
		}
		foreach ( array_keys( self::DETECTORS ) as $feature_id ) {
			$d = self::service( $feature_id );
			if ( $d instanceof Detector ) {
				$detectors[] = $d;
			}
		}
		return $detectors;
	}

	/**
	 * `bbai_settings_schema_keys`: the premium setting keys, only while their feature is allowed
	 * (a lapsed licence drops the keys from the schema; the stored values stay untouched, LIC-071).
	 *
	 * @param mixed $keys Extra keys so far.
	 * @return mixed
	 */
	public static function settings_keys( $keys ) {
		if ( ! is_array( $keys ) ) {
			return $keys;
		}
		if ( self::allowed( self::WEBHOOK ) ) {
			$keys[ Webhook_Notifier::SETTING ] = array(
				'type'       => 'string',
				'default'    => '',
				'pattern'    => '#^$|^https://[^\s]{4,590}$#',
				'max_length' => 600,
				'store'      => 'settings',
				'secret'     => true, // Masked on read; changing it needs bbai_secrets.
				'secret_id'  => 'notify:webhook', // Encrypted at rest in the Secret_Store (H-51).
			);
		}
		if ( self::allowed( self::DIGEST ) ) {
			$keys[ Client_Digest::SETTING ] = array(
				'type'    => 'array',
				'default' => array(),
				'items'   => array(
					'type'       => 'string',
					'pattern'    => '/^[^\s@]+@[^\s@]+\.[^\s@]+$/',
					'max_length' => 120,
				),
				'store'   => 'settings',
			);
		}
		return $keys;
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
		if ( ! self::allowed( $feature_id ) ) {
			return null;
		}
		$c = Bootstrap::container();
		return null === $c ? null : $c->get( 'capabilities.registry' )->get( $feature_id );
	}

	/**
	 * Whether the plan allows a feature and its code is registered (`Entitlements::can()`).
	 *
	 * @param string $feature_id Feature id.
	 * @return bool
	 */
	public static function allowed( string $feature_id ): bool {
		$c = Bootstrap::container();
		if ( null === $c ) {
			return false;
		}
		try {
			return (bool) $c->get( 'entitlements' )->can( $feature_id );
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}
}
