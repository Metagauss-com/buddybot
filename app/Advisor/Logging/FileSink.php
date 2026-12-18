<?php
/**
 * Optional file log sink, off by default (SRS 10 LOG-022, AC-10-O).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes JSON lines under uploads/dpwap-ai/logs-<16 hex>/ (A-05-2), never under the plugin folder.
 */
final class FileSink implements Sink {

	public const MAX_BYTES = 1048576;
	public const KEEP      = 5;
	public const GUARDS    = array(
		'index.php'  => "<?php\n// Silence is golden.\n",
		'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
	);

	/**
	 * Uploads base directory override (tests).
	 *
	 * @var string|null
	 */
	private ?string $basedir;

	/**
	 * Disabled for the rest of the request after a failure.
	 *
	 * @var bool
	 */
	private bool $disabled = false;

	/**
	 * Constructor.
	 *
	 * @param string|null $basedir Uploads base directory; defaults to wp_upload_dir()['basedir'].
	 */
	public function __construct( ?string $basedir = null ) {
		$this->basedir = $basedir;
	}

	/**
	 * Whether the sink is on (debug window file checkbox or filter dpwap_ai_log_file_enabled).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return DebugWindow::file_enabled() || true === apply_filters( 'dpwap_ai_log_file_enabled', false );
	}

	/**
	 * Log folder path, or '' when no folder key exists yet.
	 *
	 * @param string|null $basedir Uploads base directory.
	 * @param bool        $create_key Create the key when missing.
	 * @return string
	 */
	public static function dir( ?string $basedir = null, bool $create_key = false ): string {
		$key = (string) get_option( Options::LOG_DIR_KEY, '' );
		if ( 1 !== preg_match( '/^[0-9a-f]{16}$/', $key ) ) {
			if ( ! $create_key ) {
				return '';
			}
			$key = bin2hex( random_bytes( 8 ) );
			update_option( Options::LOG_DIR_KEY, $key, false );
		}
		if ( null === $basedir ) {
			$up      = wp_upload_dir( null, false );
			$basedir = (string) $up['basedir'];
		}
		return trailingslashit( $basedir ) . 'dpwap-ai/logs-' . $key . '/';
	}

	/**
	 * Whether the folder exists with its three guard files.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	public static function is_protected( string $dir ): bool {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return false;
		}
		foreach ( array_keys( self::GUARDS ) as $name ) {
			if ( ! is_file( $dir . $name ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Log files in a folder, newest first.
	 *
	 * @param string $dir Folder.
	 * @return string[]
	 */
	public static function files( string $dir ): array {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}
		$files = glob( $dir . 'ai-*.log' );
		$files = is_array( $files ) ? $files : array();
		usort(
			$files,
			static function ( $a, $b ) {
				return strcmp( basename( $b ), basename( $a ) );
			}
		);
		return $files;
	}

	/**
	 * Appends the batch as JSON lines.
	 *
	 * @param array[] $records Records.
	 * @return void
	 */
	public function write( array $records ): void {
		if ( $this->disabled || array() === $records || ! self::enabled() ) {
			return;
		}
		$dir = self::dir( $this->basedir, true );
		if ( ! $this->prepare( $dir ) ) {
			$this->disabled = true;
			Failures::record( 'file' );
			return;
		}
		$names = array_flip( LogRepository::LEVELS );
		$lines = '';
		foreach ( $records as $r ) {
			$r['level_name'] = $names[ (int) ( $r['level'] ?? 200 ) ] ?? 'info';
			$json            = wp_json_encode( $r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( false !== $json ) {
				$lines .= $json . "\n";
			}
		}
		$file = $this->current_file( $dir );
		$new  = ! is_file( $file );
		$ok   = file_put_contents( $file, $lines, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- append-only log line under uploads; WP_Filesystem has no atomic append
		if ( false === $ok ) {
			$this->disabled = true;
			Failures::record( 'file' );
			return;
		}
		if ( $new ) {
			chmod( $file, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- LOG-022 asks for 0640 on our own log file; WP_Filesystem not loaded on front requests
			$this->rotate( $dir );
		}
	}

	/**
	 * Creates the folder and its guard files.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	private function prepare( string $dir ): bool {
		if ( self::is_protected( $dir ) ) {
			return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- cheap check on our own uploads folder; WP_Filesystem not loaded on front requests
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		foreach ( self::GUARDS as $name => $content ) {
			if ( false === file_put_contents( $dir . $name, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- guard file next to the log; WP_Filesystem not loaded on front requests
				return false;
			}
		}
		return self::is_protected( $dir );
	}

	/**
	 * Current file, or a new one when the newest reached MAX_BYTES.
	 *
	 * @param string $dir Folder.
	 * @return string
	 */
	private function current_file( string $dir ): string {
		$files = self::files( $dir );
		if ( array() !== $files ) {
			clearstatcache( true, $files[0] );
			if ( (int) filesize( $files[0] ) < self::MAX_BYTES ) {
				return $files[0];
			}
		}
		// 8 hex = milliseconds since midnight UTC, so names sort by age (the folder name is the secret).
		$now  = microtime( true );
		$ms   = (int) floor( fmod( $now, 86400 ) * 1000 );
		$day  = gmdate( 'Ymd', (int) $now );
		$name = $dir . 'ai-' . $day . '-' . sprintf( '%08x', $ms ) . '.log';
		while ( is_file( $name ) ) {
			$name = $dir . 'ai-' . $day . '-' . sprintf( '%08x', ++$ms ) . '.log';
		}
		return $name;
	}

	/**
	 * Keeps the KEEP newest files.
	 *
	 * @param string $dir Folder.
	 * @return void
	 */
	private function rotate( string $dir ): void {
		foreach ( array_slice( self::files( $dir ), self::KEEP ) as $old ) {
			wp_delete_file( $old );
		}
	}
}
