<?php
/**
 * Freemius SDK bootstrap (SRS 11 LIC-032..LIC-042; WP-20a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing {

	use BuddyBot\Advisor\Loader;

	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	/**
	 * Requires the vendored SDK (`freemius/start.php`) once, after the runtime gate passed and only while
	 * the module is enabled, and keeps the instance in the global `$bbai_fs` (accessor `bbai_fs()`).
	 * Nothing here talks to Freemius: the SDK makes no request before the admin opts in or enters a
	 * licence. Only this file, FreemiusClient and Refresh call `bbai_fs()`.
	 */
	final class Freemius {

		public const PRODUCT_ID  = '48886';
		public const SLUG        = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
		public const PUBLIC_KEY  = 'pk_ae03a41a6e5968e45da94f01f2c10';
		public const PLACEHOLDER = 'pk_OWNER_FILLS_IN';
		public const MENU_SLUG   = 'bbai';

		/**
		 * Whether init() already ran in this request.
		 *
		 * @var bool
		 */
		private static bool $tried = false;

		/**
		 * Test seam: returns the SDK instance (or null) instead of requiring the real SDK.
		 *
		 * @var callable|null
		 */
		private static $factory = null;

		/**
		 * The fs_dynamic_init() arguments (key names as in SDK 2.13.5 `Freemius::dynamic_init()`).
		 *
		 * @return array
		 */
		public static function config(): array {
			return array(
				'id'                  => self::PRODUCT_ID,
				'slug'                => self::SLUG,
				'type'                => 'plugin',
				'public_key'          => self::PUBLIC_KEY,
				'is_premium'          => false,
				'premium_suffix'      => 'Premium',
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'menu'                => array(
					'slug'       => self::MENU_SLUG,
					'first-path' => 'admin.php?page=' . self::MENU_SLUG,
					'account'    => true,
					'support'    => false,
					'contact'    => false,
				),
			);
		}

		/**
		 * Whether a real public key is set (not the placeholder).
		 *
		 * @return bool
		 */
		public static function has_public_key(): bool {
			return self::PLACEHOLDER !== self::PUBLIC_KEY && 1 === preg_match( '/^pk_[A-Za-z0-9]{20,}$/', self::PUBLIC_KEY );
		}

		/**
		 * Path of the vendored SDK entry file.
		 *
		 * @return string
		 */
		public static function sdk_file(): string {
			return __DIR__ . '/freemius/start.php';
		}

		/**
		 * Loads and initialises the SDK once (called from Bootstrap::run(), i.e. after the gate, in every
		 * request type). Returns the instance or null (module off, SDK absent, constant
		 * BBAI_FREEMIUS_DISABLE, or init failure). Fires `bbai_fs_loaded` after a successful init.
		 *
		 * @return object|null
		 */
		public static function init() {
			global $bbai_fs;
			if ( self::$tried ) {
				return is_object( $bbai_fs ) ? $bbai_fs : null;
			}
			self::$tried = true;
			if ( ! Loader::is_enabled() ) {
				return null;
			}
			try {
				$fs = null === self::$factory ? self::load_sdk() : call_user_func( self::$factory, self::config() );
			} catch ( \Throwable $e ) {
				$fs = null;
			}
			if ( ! is_object( $fs ) ) {
				$bbai_fs = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- own prefixed global (LIC-033 accessor).
				return null;
			}
			$bbai_fs = $fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- own prefixed global (LIC-033 accessor).
			if ( is_callable( array( $fs, 'add_filter' ) ) ) {
				$fs->add_filter( 'show_admin_notice', array( self::class, 'show_admin_notice' ), 10, 2 );
			}
			add_filter( 'bbai_upgrade_url', array( self::class, 'upgrade_url' ), 5 );
			do_action( 'bbai_fs_loaded' );
			return $fs;
		}

		/**
		 * Requires the real SDK and calls fs_dynamic_init().
		 *
		 * @return object|null
		 */
		private static function load_sdk() {
			if ( defined( 'BBAI_FREEMIUS_DISABLE' ) && constant( 'BBAI_FREEMIUS_DISABLE' ) ) {
				return null;
			}
			if ( ! self::has_public_key() || ! is_readable( self::sdk_file() ) ) {
				return null;
			}
			require_once self::sdk_file();
			if ( ! function_exists( 'fs_dynamic_init' ) ) {
				return null;
			}
			return fs_dynamic_init( self::config() );
		}

		/**
		 * Whether the SDK instance exists in this request.
		 *
		 * @return bool
		 */
		public static function loaded(): bool {
			global $bbai_fs;
			return is_object( $bbai_fs );
		}

		/**
		 * SDK filter `show_admin_notice`: Freemius notices (opt-in, licence) only on BuddyBot screens
		 * (LIC-041: no admin-wide notice).
		 *
		 * @param mixed $show Whether the SDK would show it.
		 * @param mixed $msg  Notice data (unused).
		 * @return bool
		 */
		public static function show_admin_notice( $show, $msg = array() ): bool {
			unset( $msg );
			return (bool) $show && self::is_own_screen();
		}

		/**
		 * Whether the current admin screen is a BuddyBot page (menu slug `bbai`, its submenus and the SDK pages).
		 *
		 * @return bool
		 */
		public static function is_own_screen(): bool {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! is_object( $screen ) || ! isset( $screen->id ) ) {
				return false;
			}
			return 1 === preg_match( '/(^|_)page_' . self::MENU_SLUG . '(-|$)/', (string) $screen->id );
		}

		/**
		 * Default `bbai_upgrade_url`: the SDK pricing page (wp-admin URL under the BuddyBot menu).
		 *
		 * @param mixed $url Current value.
		 * @return string
		 */
		public static function upgrade_url( $url ): string {
			$url = is_string( $url ) ? $url : '';
			if ( '' !== $url || ! self::loaded() ) {
				return $url;
			}
			try {
				$fs  = bbai_fs();
				$out = is_object( $fs ) && is_callable( array( $fs, 'get_upgrade_url' ) ) ? (string) $fs->get_upgrade_url() : '';
			} catch ( \Throwable $e ) {
				$out = '';
			}
			return 0 === strpos( $out, admin_url() ) || 0 === strpos( $out, network_admin_url() ) ? $out : '';
		}

		/**
		 * Test seam: SDK factory (receives config(), returns a fake SDK object or null).
		 *
		 * @internal tests only.
		 * @param callable|null $factory Factory.
		 * @return void
		 */
		public static function set_factory_for_tests( ?callable $factory ): void {
			self::$factory = $factory;
		}

		/**
		 * Clears the per-request state.
		 *
		 * @internal tests only.
		 * @return void
		 */
		public static function reset_for_tests(): void {
			global $bbai_fs;
			self::$tried = false;
			$bbai_fs     = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- own prefixed global (tests).
			remove_filter( 'bbai_upgrade_url', array( self::class, 'upgrade_url' ), 5 );
		}
	}
}

namespace {

	if ( ! function_exists( 'bbai_fs' ) ) {
		/**
		 * BuddyBot's Freemius accessor (LIC-033): the SDK instance, or null when it is not loaded.
		 *
		 * @return object|null
		 */
		function bbai_fs() {
			global $bbai_fs;
			if ( ! is_object( $bbai_fs ) ) {
				\BuddyBot\Advisor\Licensing\Freemius::init();
			}
			return is_object( $bbai_fs ) ? $bbai_fs : null;
		}
	}
}
