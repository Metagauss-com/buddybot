<?php
/**
 * BuddyBot module loader: runtime gate and kill switch.
 *
 * PHP 5.6-SAFE FILE (ARC-120): this file is parsed on every supported PHP
 * version, so it must not use any syntax newer than PHP 5.6.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the module boot when it is enabled and the runtime gate passes.
 */
final class Loader {

	const MIN_PHP        = '7.4';
	const MIN_WP         = '6.6';
	const GATE_TRANSIENT = 'bbai_gate_reason';
	const OPTION_ENABLED = 'bbai_module_enabled';
	const BOOT_PRIORITY  = 20;

	/**
	 * Whether register() already ran.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Which kill switch disabled the module: '', 'constant', 'filter' or 'option'.
	 *
	 * @var string
	 */
	private static $switch = '';

	/**
	 * Gate result: null = not evaluated, '' = passed, else a reason code.
	 *
	 * @var string|null
	 */
	private static $gate = null;

	/**
	 * Called from buddybot.php at plugin-file load. No DB query, no include, no output, no write.
	 *
	 * @return void
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		defined( 'BBAI_LOADER_SEEN' ) || define( 'BBAI_LOADER_SEEN', true );

		// Registered before the kill switch check so purge works when the module is off (ARC-143, ARC-175).
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'bbai purge', array( __CLASS__, 'cli_purge' ) );
		}

		if ( ! self::is_enabled() ) {
			return;
		}

		add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), self::BOOT_PRIORITY );
	}

	/**
	 * `wp bbai purge` entry point. Loads the uninstaller on demand: at registration time no
	 * autoloader exists (the module may be off), so WP-CLI must get a callable it can resolve.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function cli_purge( $args, $assoc_args ) {
		require_once __DIR__ . '/Uninstaller.php';
		Uninstaller::cli_purge( $args, $assoc_args );
	}

	/**
	 * Kill switch (ARC-140): constant beats filter beats option.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( defined( 'BBAI_DISABLE' ) && BBAI_DISABLE ) {
			self::$switch = 'constant';
			return false;
		}

		if ( false === (bool) apply_filters( 'bbai_enabled', true ) ) {
			self::$switch = 'filter';
			return false;
		}

		// Read through the autoloaded options cache: a missing option costs no query.
		$all = wp_load_alloptions();
		if ( isset( $all[ self::OPTION_ENABLED ] ) && '0' === (string) $all[ self::OPTION_ENABLED ] ) {
			self::$switch = 'option';
			return false;
		}

		self::$switch = '';
		return true;
	}

	/**
	 * Runs on plugins_loaded (ARC-132): gate, then load the module.
	 *
	 * @return void
	 */
	public static function boot() {
		// Re-check the kill switch: a plugin sorted after this one adds its `bbai_enabled` filter after register() ran (WP-21d, F-04).
		if ( ! self::is_enabled() ) {
			return;
		}

		$reason = self::gate_reason();

		if ( '' !== $reason ) {
			// Transient bookkeeping only in wp-admin (the only place the notice shows): keeps the front end at zero extra queries (TST-041, D-064(2)).
			if ( is_admin() ) {
				if ( get_transient( self::GATE_TRANSIENT ) !== $reason ) {
					set_transient( self::GATE_TRANSIENT, $reason, 12 * HOUR_IN_SECONDS );
				}
				add_action( 'admin_notices', array( __CLASS__, 'render_gate_notice' ) );
			}
			return;
		}

		if ( is_admin() && false !== get_transient( self::GATE_TRANSIENT ) ) {
			delete_transient( self::GATE_TRANSIENT );
		}

		require_once __DIR__ . '/Autoloader.php';
		require_once __DIR__ . '/Bootstrap.php';
		Autoloader::register( __DIR__ );
		Bootstrap::run( self::context() );
	}

	/**
	 * Runtime gate (ARC-121). Returns '' when every check passes, else the first failing code.
	 *
	 * @param array|null $env Optional environment values (tests).
	 * @return string
	 */
	public static function gate_reason( $env = null ) {
		if ( null === $env && null !== self::$gate ) {
			return self::$gate;
		}

		if ( null === $env ) {
			$env = self::environment();
		}

		$reason = '';
		if ( version_compare( $env['php'], self::MIN_PHP, '<' ) ) {
			$reason = 'php_version';
		} elseif ( version_compare( $env['wp'], self::MIN_WP, '<' ) ) {
			$reason = 'wp_version';
		} elseif ( ! $env['json'] ) {
			$reason = 'ext_json';
		} elseif ( ! $env['crypto'] ) {
			$reason = 'ext_openssl_or_sodium';
		} elseif ( ! $env['utf8mb4'] ) {
			$reason = 'utf8mb4_db';
		} elseif ( $env['dup'] ) {
			$reason = 'not_standalone_dup';
		}

		self::$gate = $reason;
		return $reason;
	}

	/**
	 * Builds the real environment for the gate.
	 *
	 * @return array
	 */
	private static function environment() {
		$utf8mb4 = true;
		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && method_exists( $GLOBALS['wpdb'], 'has_cap' ) ) {
			$utf8mb4 = (bool) $GLOBALS['wpdb']->has_cap( 'utf8mb4' );
		}

		return array(
			'php'     => PHP_VERSION,
			'wp'      => (string) get_bloginfo( 'version' ),
			'json'    => function_exists( 'json_encode' ),
			'crypto'  => function_exists( 'sodium_crypto_secretbox' ) || extension_loaded( 'openssl' ),
			'utf8mb4' => $utf8mb4,
			'dup'     => defined( 'BBAI_LOADED' ),
		);
	}

	/**
	 * Request context at plugins_loaded.
	 *
	 * REST caveat: REST_REQUEST is defined later (parse_request), so REST requests
	 * report 'front' here. Later work packages register REST routes on rest_api_init
	 * in the 'front' context, so no URL sniffing is done.
	 *
	 * @return string One of admin, ajax, rest, cron, cli, front.
	 */
	public static function context() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( is_admin() ) {
			return 'admin';
		}
		return 'front';
	}

	/**
	 * Admin notice shown when the runtime gate fails (ARC-123).
	 *
	 * @return void
	 */
	public static function render_gate_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$screen_id = '';
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( is_object( $screen ) && isset( $screen->id ) ) {
				$screen_id = (string) $screen->id;
			}
		}

		if ( 'plugins' !== $screen_id && false === strpos( $screen_id, 'buddybot' ) && false === strpos( $screen_id, 'bbai' ) ) {
			return;
		}

		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( self::gate_message( self::gate_reason(), self::environment() ) ) . '</p></div>';
	}

	/**
	 * Notice text for a failing gate code: names the requirement that really failed (WP-21d, F-09).
	 *
	 * @param string $reason Code from gate_reason().
	 * @param array  $env    Environment values (see environment()).
	 * @return string Translated, plain text.
	 */
	public static function gate_message( $reason, array $env ) {
		switch ( $reason ) {
			case 'php_version':
			case 'wp_version':
				$php_bad = version_compare( (string) $env['php'], self::MIN_PHP, '<' );
				$wp_bad  = version_compare( (string) $env['wp'], self::MIN_WP, '<' );
				if ( $php_bad && $wp_bad ) {
					return __( 'BuddyBot needs WordPress 6.6 or newer and PHP 7.4 or newer. It stays inactive until your site is updated.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
				}
				if ( $php_bad ) {
					return __( 'BuddyBot needs PHP 7.4 or newer. It stays inactive until your site runs a newer PHP version.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
				}
				return __( 'BuddyBot needs WordPress 6.6 or newer. It stays inactive until you update WordPress.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'ext_json':
				return __( 'BuddyBot needs the PHP JSON extension. It stays inactive until your host turns it on.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'ext_openssl_or_sodium':
				return __( 'BuddyBot needs the PHP OpenSSL or Sodium extension to store keys safely. It stays inactive until your host turns one on.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'utf8mb4_db':
				return __( 'BuddyBot needs a database that supports utf8mb4. It stays inactive until your host upgrades the database.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'not_standalone_dup':
				return __( 'Another copy of BuddyBot is already active. This copy stays inactive. Deactivate one of them.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		return __( 'BuddyBot can\'t start on this site, so it stays inactive.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}

	/**
	 * Module state for Site Health (ARC-144).
	 *
	 * @return array
	 */
	public static function state() {
		return array(
			'enabled' => '' === self::$switch && self::$registered,
			'switch'  => self::$switch,
			'gate'    => self::$gate,
			'version' => defined( 'BBAI_VERSION' ) ? BBAI_VERSION : '',
		);
	}

	/**
	 * Clears the static state.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$registered = false;
		self::$switch     = '';
		self::$gate       = null;
	}
}
