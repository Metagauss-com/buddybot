<?php
/**
 * Diagnostics bundle content (SRS 10 LOG-070..073, D-031). Data only: no route, no file (A-05-8).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Diagnostics;

use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Logging\FileSink;
use BuddyBot\Advisor\Logging\LogPruner;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\CoreBridge;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the bundle array. Never includes keys or key tails, tokens, licence keys, emails, titles,
 * content, prompts or full URLs (host only). Aborts with AI-SYS-009 if a final redaction pass would
 * change anything (LOG-072).
 */
final class BundleBuilder {

	public const VERSION    = 1;
	public const ABORT_CODE = 'AI-SYS-009';
	public const LOG_ROWS   = 200;
	public const ERROR_DAYS = 30;
	public const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
	public const LATER_WORK = array( 'connections', 'runs', 'ledger', 'suggestions_summary', 'limits' );

	/**
	 * Redactor.
	 *
	 * @var Redactor
	 */
	private Redactor $redactor;

	/**
	 * Health runner.
	 *
	 * @var HealthCheck
	 */
	private HealthCheck $health;

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private LogRepository $log;

	/**
	 * Repositories by name (row counts).
	 *
	 * @var array<string,object>
	 */
	private array $repos;

	/**
	 * Constructor.
	 *
	 * @param Redactor      $redactor Redactor.
	 * @param HealthCheck   $health   Health runner.
	 * @param LogRepository $log      Log repository.
	 * @param array         $repos    Repositories by name.
	 */
	public function __construct( Redactor $redactor, HealthCheck $health, LogRepository $log, array $repos ) {
		$this->redactor = $redactor;
		$this->health   = $health;
		$this->log      = $log;
		$this->repos    = $repos;
	}

	/**
	 * Builds the bundle.
	 *
	 * @param array $options 'plugins' (default true), 'sample_queries' (default false; empty until WP-10).
	 * @return array
	 * @throws \RuntimeException With message AI-SYS-009 when the redaction re-check would change the bundle.
	 */
	public function build( array $options = array() ): array {
		$installed = Migrator::is_installed() && array() === Schema::missing_tables();
		$bundle    = array(
			'meta'        => $this->meta(),
			'environment' => $this->environment(),
			'plugins'     => ( $options['plugins'] ?? true ) ? $this->plugins() : array( 'included' => false ),
			'settings'    => $this->settings(),
			'scheduler'   => $this->scheduler(),
			'storage'     => $this->storage( $installed ),
			'errors'      => $installed ? $this->log->count_by_code_since( Clock::now_gmt( -self::ERROR_DAYS * DAY_IN_SECONDS ) ) : array(),
			'log'         => $installed ? $this->log_rows() : array(),
			'checks'      => $this->checks(),
		);
		foreach ( self::LATER_WORK as $section ) {
			$bundle[ $section ] = array( 'available' => false );
		}
		$bundle['sample_queries'] = ( $options['sample_queries'] ?? false ) ? array() : array( 'included' => false );

		if ( $this->redactor->redact( $bundle, 'info' ) !== $bundle ) {
			throw new \RuntimeException( self::ABORT_CODE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant catalogue code, not output
		}
		return $bundle;
	}

	/**
	 * JSON text with redaction_check and a sha256 of the content without the sha256 field.
	 *
	 * @param array $bundle Output of build().
	 * @return string
	 */
	public function to_json( array $bundle ): string {
		unset( $bundle['sha256'] );
		$bundle['redaction_check'] = 'passed';
		$body                      = (string) wp_json_encode( $bundle, self::JSON_FLAGS );
		$bundle['sha256']          = hash( 'sha256', $body );
		return (string) wp_json_encode( $bundle, self::JSON_FLAGS );
	}

	/**
	 * Fifteen-line plain summary for a support ticket (LOG-073).
	 *
	 * @param array $bundle Output of build().
	 * @return string
	 */
	public function summary( array $bundle ): string {
		$m      = $bundle['meta'] ?? array();
		$e      = $bundle['environment'] ?? array();
		$checks = $bundle['checks'] ?? array();
		$bad    = array();
		foreach ( $checks as $id => $c ) {
			if ( in_array( $c['status'] ?? '', array( 'warn', 'fail' ), true ) ) {
				$bad[] = $id . '=' . $c['status'] . ( '' !== ( $c['code'] ?? '' ) ? ' ' . $c['code'] : '' );
			}
		}
		$errors = $bundle['errors'] ?? array();
		$top    = array();
		foreach ( array_slice( $errors, 0, 3, true ) as $code => $n ) {
			$top[] = $code . ' x' . $n;
		}
		$last  = $bundle['log'][0] ?? array();
		$lines = array(
			'AI Content Automator diagnostics summary',
			'Generated (UTC): ' . ( $m['generated_gmt'] ?? '' ),
			'Site host: ' . ( $m['site_url_host'] ?? '' ) . ( ! empty( $m['is_multisite'] ) ? ' (multisite)' : '' ),
			'Module: ' . ( $m['module_version'] ?? '' ) . ', schema: ' . ( $m['db_version'] ?? '' ),
			'Kill switch: ' . ( ! empty( $m['kill_switch']['constant'] ) || empty( $m['kill_switch']['enabled'] ) ? 'off/blocked' : 'enabled' ),
			'WordPress: ' . ( $e['wp_version'] ?? '' ) . ', PHP: ' . ( $e['php_version'] ?? '' ) . ' (' . ( $e['php_sapi'] ?? '' ) . ')',
			'Database: ' . ( $e['db_server'] ?? '' ) . ', charset ' . ( $e['db_charset'] ?? '' ),
			'Memory limit: ' . ( $e['memory_limit'] ?? '' ) . ', max execution: ' . ( $e['max_execution_time'] ?? '' ) . ' s',
			'Object cache: ' . ( ! empty( $e['object_cache'] ) ? 'yes' : 'no' ) . ', WP-Cron disabled: ' . ( ! empty( $e['disable_wp_cron'] ) ? 'yes' : 'no' ),
			'Next daily run (UTC): ' . ( ! empty( $bundle['scheduler']['next']['bbai_daily'] ) ? gmdate( 'Y-m-d H:i:s', (int) $bundle['scheduler']['next']['bbai_daily'] ) : 'not scheduled' ),
			'Log level: ' . ( $bundle['settings']['log_level'] ?? '' ) . ', debug window: ' . ( ! empty( $bundle['settings']['debug_until'] ) ? 'on' : 'off' ),
			'Health issues: ' . ( array() === $bad ? 'none' : implode( ', ', $bad ) ),
			'Errors (30 days): ' . ( array() === $top ? 'none' : implode( ', ', $top ) ),
			'Last log entry: ' . ( array() === $last ? 'none' : ( $last['created_gmt'] ?? '' ) . ' ' . ( $last['code'] ?? '' ) ),
			'Secrets are redacted. No keys, tokens, emails or post content are included.',
		);
		if ( ! empty( $m['download_plugin']['present'] ) ) {
			// Interop line only when Download Plugin is installed (D-102); BuddyBot is standalone otherwise.
			array_splice( $lines, 3, 0, array( 'Download Plugin: ' . (string) ( $m['download_plugin']['version'] ?? '' ) ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Meta section.
	 *
	 * @return array
	 */
	private function meta(): array {
		return array(
			'bundle_version'  => self::VERSION,
			'generated_gmt'   => Clock::now_gmt(),
			'module_version'  => defined( 'BBAI_VERSION' ) ? (string) BBAI_VERSION : '',
			'download_plugin' => array(
				'present' => CoreBridge::core_present(),
				'version' => CoreBridge::core_version(),
			),
			'db_version'      => Migrator::installed_version(),
			'kill_switch'     => array(
				'constant' => defined( 'BBAI_DISABLE' ) && BBAI_DISABLE,
				'enabled'  => (bool) Loader::is_enabled(),
			),
			'site_url_host'   => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'is_multisite'    => is_multisite(),
		);
	}

	/**
	 * Environment section (no paths).
	 *
	 * @return array
	 */
	private function environment(): array {
		$db    = Schema::server_info();
		$hosts = defined( 'WP_ACCESSIBLE_HOSTS' ) ? array_filter( array_map( 'trim', explode( ',', (string) WP_ACCESSIBLE_HOSTS ) ) ) : array();
		return array(
			'php_version'            => PHP_VERSION,
			'php_sapi'               => PHP_SAPI,
			'memory_limit'           => (string) ini_get( 'memory_limit' ),
			'max_execution_time'     => (int) ini_get( 'max_execution_time' ),
			'wp_version'             => (string) get_bloginfo( 'version' ),
			'locale'                 => (string) get_locale(),
			'timezone'               => (string) get_option( 'timezone_string', '' ),
			'gmt_offset'             => (float) get_option( 'gmt_offset', 0 ),
			'db_server'              => $db['server'],
			'db_charset'             => $db['charset'],
			'object_cache'           => (bool) wp_using_ext_object_cache(),
			'wp_debug'               => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_debug_log'           => defined( 'WP_DEBUG_LOG' ) && (bool) WP_DEBUG_LOG,
			'disable_wp_cron'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'wp_http_block_external' => defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL,
			'accessible_hosts_count' => count( $hosts ),
			'wp_post_revisions'      => defined( 'WP_POST_REVISIONS' ) ? ( is_bool( WP_POST_REVISIONS ) ? WP_POST_REVISIONS : (int) WP_POST_REVISIONS ) : true,
			'permalink_structure'    => (string) get_option( 'permalink_structure', '' ),
			'rest_self_test'         => 'not_run',
		);
	}

	/**
	 * Active plugin names and versions.
	 *
	 * @return array
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$out    = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = array(
					'name'    => (string) $all[ $file ]['Name'],
					'version' => (string) $all[ $file ]['Version'],
				);
			}
		}
		$site_kit = isset( $all['google-site-kit/google-site-kit.php'] ) && in_array( 'google-site-kit/google-site-kit.php', $active, true );
		return array(
			'included' => true,
			'active'   => $out,
			'site_kit' => $site_kit ? (string) $all['google-site-kit/google-site-kit.php']['Version'] : '',
		);
	}

	/**
	 * Settings with secrets as presence flags only (Secret_Store::status(), never get()).
	 *
	 * @return array
	 */
	private function settings(): array {
		$store   = new Secret_Store( $this->redactor );
		$present = array();
		foreach ( Secret_Store::IDS as $id ) {
			$present[ $id ] = array( 'present' => in_array( $store->status( $id ), array( 'stored', 'constant' ), true ) );
		}
		$consent = get_option( Options::CONSENT, array() );
		$consent = is_array( $consent ) ? $consent : array();
		$module  = get_option( Options::SETTINGS, array() );
		return array(
			'module'       => is_array( $module ) ? $module : array(),
			'keys_present' => $present,
			'consent'      => array(
				'version'       => (int) ( $consent['version'] ?? 0 ),
				'providers'     => array_values( (array) ( $consent['providers'] ?? array() ) ),
				'scopes'        => array_values( (array) ( $consent['scopes'] ?? array() ) ),
				'payload_level' => (string) ( $consent['payload_level'] ?? '' ),
			),
			'log_level'    => (string) get_option( Options::LOG_LEVEL, 'warning' ),
			'debug_until'  => DebugWindow::until(),
			'retention'    => LogPruner::retention_days(),
			'safe_mode'    => Migrator::is_safe_mode(),
		);
	}

	/**
	 * Next scheduled module events.
	 *
	 * @return array
	 */
	private function scheduler(): array {
		$next = array();
		foreach ( Options::CRON_HOOKS as $hook ) {
			$ts            = wp_next_scheduled( $hook );
			$next[ $hook ] = false === $ts ? 0 : (int) $ts;
		}
		return array(
			'next'      => $next,
			'last_runs' => array( 'available' => false ),
			'locks'     => array( 'available' => false ),
			'loopback'  => array( 'available' => false ),
		);
	}

	/**
	 * Tables, row counts, sizes and the log folder state.
	 *
	 * @param bool $installed Tables present.
	 * @return array
	 */
	private function storage( bool $installed ): array {
		$tables = array();
		$sizes  = $installed ? Schema::table_sizes() : array();
		foreach ( Schema::tables() as $name => $table ) {
			$repo            = $this->repos[ $name ] ?? null;
			$tables[ $name ] = array(
				'table' => $table,
				'rows'  => $installed && is_object( $repo ) && method_exists( $repo, 'count_rows' ) ? (int) $repo->count_rows() : 0,
				'bytes' => (int) ( $sizes[ $name ] ?? 0 ),
			);
		}
		return array(
			'installed' => $installed,
			'tables'    => $tables,
			'log_dir'   => array(
				'file_sink' => FileSink::enabled(),
				'protected' => FileSink::is_protected( FileSink::dir() ),
			),
		);
	}

	/**
	 * Last log rows at warning+ (debug too while the window is active), redacted again.
	 *
	 * @return array
	 */
	private function log_rows(): array {
		$min  = DebugWindow::active() ? LogRepository::LEVELS['debug'] : LogRepository::LEVELS['warning'];
		$out  = array();
		$rows = $this->log->query( array( 'level' => $min ), self::LOG_ROWS, 0 );
		foreach ( $rows as $r ) {
			$out[] = array(
				'created_gmt' => (string) $r['created_gmt'],
				'level'       => (int) $r['level'],
				'channel'     => (string) $r['channel'],
				'code'        => (string) $r['code'],
				'message'     => (string) $r['message'],
				'context'     => $r['context'],
				'run_id'      => (int) $r['run_id'],
			);
		}
		return $this->redactor->redact( $out, 'info' );
	}

	/**
	 * Every health result.
	 *
	 * @return array
	 */
	private function checks(): array {
		$out = array();
		foreach ( $this->health->run() as $id => $result ) {
			$out[ $id ] = $result->to_array();
		}
		return $out;
	}
}
