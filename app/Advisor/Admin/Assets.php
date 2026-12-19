<?php
/**
 * Screen scripts and styles: enqueued only on the four stored menu hooks (SRS 09 UIX-020..024; WP-18a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Admin;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Legacy_1x;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One script handle per screen entry: bbai-screen-<name>.
 */
final class Assets {

	public const SCREENS  = array( 'setup', 'overview', 'settings', 'logs', 'review' );
	public const FEATURES = array( 'detector.content_decay', 'detector.cannibalisation', 'multi_provider', 'webhook_notifications', 'refine_panel', 'image_generation', 'white_label', 'client_reports' );

	/**
	 * Handle for a screen.
	 *
	 * @param string $screen Screen.
	 * @return string
	 */
	public static function handle( string $screen ): string {
		return 'bbai-screen-' . $screen;
	}

	/**
	 * Absolute path of the build folder.
	 *
	 * @return string
	 */
	public static function build_dir(): string {
		return dirname( __DIR__ ) . '/assets/build/';
	}

	/**
	 * Enqueues the screen entry when the hook is one of ours.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		$page = Menu::page_for_hook( (string) $hook_suffix );
		if ( '' === $page || ! Loader::is_enabled() ) {
			return;
		}
		$screen     = Menu::SLUG === $page ? PageFrame::current_screen() : PageFrame::screen( $page );
		$asset_file = self::build_dir() . $screen . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset  = require $asset_file;
		$deps   = array_values( array_unique( array_merge( (array) ( $asset['dependencies'] ?? array() ), array( 'wp-api-fetch', 'wp-i18n' ) ) ) );
		$ver    = (string) ( $asset['version'] ?? BBAI_VERSION );
		$handle = self::handle( $screen );
		$url    = plugins_url( 'app/Advisor/assets/build/', BBAI_PLUGIN_FILE );

		wp_register_script( $handle, $url . $screen . '.js', $deps, $ver, true );
		wp_add_inline_script( $handle, self::boot_script( self::boot( $screen ) ), 'before' );
		wp_set_script_translations( $handle, 'buddybot-ai-custom-ai-assistant-and-chat-agent', plugin_dir_path( BBAI_PLUGIN_FILE ) . 'languages' );
		wp_enqueue_script( $handle );

		wp_enqueue_style( 'wp-components' );
		if ( is_readable( self::build_dir() . $screen . '.css' ) ) {
			wp_register_style( $handle, $url . $screen . '.css', array( 'wp-components' ), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
			wp_enqueue_style( $handle );
		}
	}

	/**
	 * The inline script that hands the boot object to the app. Tags, ampersands and quotes are hex
	 * escaped so no value can end the script element or the string (WP-21d, F-17).
	 *
	 * @param array $boot Boot object.
	 * @return string
	 */
	public static function boot_script( array $boot ): string {
		return 'window.bbaiBoot = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';';
	}

	/**
	 * Boot object for window.bbaiBoot. Never keys, tokens, consent payloads or emails.
	 *
	 * @param string $screen Screen.
	 * @return array
	 */
	public static function boot( string $screen ): array {
		$plan     = array(
			'key'   => 'free',
			'label' => '',
		);
		$features = array_fill_keys( self::FEATURES, false );
		try {
			$c = Bootstrap::container();
			if ( null !== $c ) {
				$ent      = $c->get( 'entitlements' );
				$plan     = array(
					'key'   => (string) $ent->plan_key(),
					'label' => (string) $ent->plan_label(),
				);
				$features = array();
				foreach ( self::FEATURES as $f ) {
					$features[ $f ] = (bool) $ent->can( $f );
				}
			}
		} catch ( \Throwable $e ) {
			$plan['key'] = 'free';
		}
		$boot = array(
			'restRoot'  => esc_url_raw( rest_url( 'bbai/v1/' ) ),
			'screen'    => $screen,
			'assetsUrl' => esc_url_raw( plugins_url( 'app/Advisor/assets/', BBAI_PLUGIN_FILE ) ),
			'caps'      => array(
				'review'  => current_user_can( Capabilities::REVIEW ),
				'manage'  => current_user_can( Capabilities::MANAGE ),
				'secrets' => current_user_can( Capabilities::SECRETS ),
			),
			'plan'      => $plan,
			'features'  => $features,
			'siteTz'    => wp_timezone_string(),
			/**
			 * Filters the help link base shown in the admin screens (empty: no link).
			 *
			 * @param string $url Docs URL.
			 */
			'docsUrl'   => esc_url_raw( (string) apply_filters( 'bbai_docs_url', '' ) ),
			'adminUrl'  => esc_url_raw( admin_url() ),
			'version'   => BBAI_VERSION,
		);
		// One-time 1.x upgrade notice (WP-21d, F-02/F-03): the key exists only when a notice is due for this user.
		$legacy = Legacy_1x::notice( get_current_user_id() );
		if ( null !== $legacy ) {
			$boot['legacy'] = $legacy;
		}
		return $boot;
	}
}
