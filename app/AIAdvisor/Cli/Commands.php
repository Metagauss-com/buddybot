<?php
/**
 * WP-CLI commands `wp dpwap-ai status|install`, `secrets status|rotate` and `i18n-check` (purge lives in Uninstaller, ARC-143).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Cli;

use DPWAP\AIAdvisor\Bootstrap;
use DPWAP\AIAdvisor\Loader;
use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Storage\Schema;
use DPWAP\AIAdvisor\Support\I18nGuard;
use DPWAP\AIAdvisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Module status and install. No direct SQL here (NFR-052).
 */
final class Commands {

	/**
	 * Shows module state, schema version, tables and secret presence (never values). Creates nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function status( array $args, array $assoc_args ): void {
		$data = self::status_data();
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			\WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		$rows = array();
		foreach ( $data as $key => $value ) {
			$rows[] = array(
				'key'   => $key,
				'value' => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Installs or upgrades the schema (Migrator::ensure()).
	 *
	 * @return void
	 */
	public static function install(): void {
		if ( Migrator::ensure() ) {
			/* translators: %d: schema version. */
			\WP_CLI::success( sprintf( __( 'AI Content Automator schema installed (version %d).', 'download-plugin' ), Migrator::installed_version() ) );
			return;
		}
		\WP_CLI::error( __( 'AI Content Automator schema was not installed (read-only, locked or failed; see status).', 'download-plugin' ) );
	}

	/**
	 * Status values (testable without WP-CLI). Reads only; never creates tables or options.
	 *
	 * @return array
	 */
	public static function status_data(): array {
		$missing = Schema::missing_tables();
		$counts  = array();
		$c       = Bootstrap::container();
		foreach ( Schema::NAMES as $name ) {
			if ( in_array( $name, $missing, true ) || null === $c ) {
				$counts[ $name ] = null;
				continue;
			}
			$counts[ $name ] = $c->get( 'repo.' . $name )->count_rows();
		}
		$consent = get_option( Options::CONSENT, false );
		$secrets = array();
		foreach ( Options::SECRET_OPTIONS as $name ) {
			$secrets[ $name ] = false !== get_option( $name, false ) ? 'yes' : 'no';
		}
		return array(
			'module'           => Loader::state(),
			'schema_target'    => defined( 'DPWAP_AI_SCHEMA_VERSION' ) ? (int) DPWAP_AI_SCHEMA_VERSION : Schema::VERSION,
			'schema_installed' => Migrator::installed_version(),
			'installed'        => Migrator::is_installed() ? 'yes' : 'no',
			'safe_mode'        => Migrator::is_safe_mode() ? 'yes' : 'no',
			'read_only'        => Migrator::is_read_only() ? 'yes' : 'no',
			'missing_tables'   => $missing,
			'rows'             => $counts,
			'delete_data_flag' => (string) get_option( Options::DELETE_DATA, '0' ),
			'consent'          => is_array( $consent ) ? sprintf( 'yes (version %d, %s)', (int) ( $consent['version'] ?? 0 ), (string) ( $consent['granted_gmt'] ?? '' ) ) : 'no',
			'secrets'          => $secrets,
		);
	}
	/**
	 * Lists secret ids and their status (never values or masked values).
	 *
	 * @return void
	 */
	public static function secrets_status(): void {
		$rows = array();
		foreach ( self::secrets_status_data() as $id => $status ) {
			$rows[] = array(
				'id'     => $id,
				'status' => $status,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'status' ) );
	}

	/**
	 * Re-encrypts every readable stored secret with the current key and method.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function secrets_rotate( array $args, array $assoc_args ): void {
		\WP_CLI::confirm( __( 'Re-encrypt all stored AI Content Automator secrets with the current key?', 'download-plugin' ), $assoc_args );
		$rows = array();
		foreach ( self::store()->rotate() as $id => $result ) {
			$rows[] = array(
				'id'     => $id,
				'result' => $result,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'result' ) );
	}

	/**
	 * Checks every gettext call in the module for a literal 'download-plugin' text domain.
	 *
	 * @return void
	 */
	public static function i18n_check(): void {
		$violations = I18nGuard::scan( dirname( __DIR__ ) );
		foreach ( $violations as $v ) {
			\WP_CLI::line( sprintf( '%s:%d %s %s', $v['file'], $v['line'], $v['function'], $v['problem'] ) );
		}
		/* translators: %d: number of violations. */
		$summary = sprintf( _n( '%d violation', '%d violations', count( $violations ), 'download-plugin' ), count( $violations ) );
		if ( array() !== $violations ) {
			\WP_CLI::error( $summary );
		}
		\WP_CLI::success( $summary );
	}

	/**
	 * Secret id => status (testable without WP-CLI).
	 *
	 * @return array<string,string>
	 */
	public static function secrets_status_data(): array {
		$store = self::store();
		$out   = array();
		foreach ( Secret_Store::IDS as $id ) {
			$out[ $id ] = $store->status( $id );
		}
		return $out;
	}

	/**
	 * Secret store from the container.
	 *
	 * @return Secret_Store
	 */
	private static function store(): Secret_Store {
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'secrets' ) ? $c->get( 'secrets' ) : new Secret_Store();
	}
}
