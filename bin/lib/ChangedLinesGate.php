<?php
/**
 * Changed-lines gate helpers (dev only, not shipped; PHP 8.2+, no WordPress).
 */

namespace BuddyBot\DevTools;

final class ChangedLinesGate {

	private const SECURITY_PREFIXES = array(
		'WordPress.Security.',
		'WordPress.DB.PreparedSQL',
		'WordPress.DB.PreparedSQLPlaceholders',
		'PluginCheck.CodeAnalysis.',
		'WordPress.WP.AlternativeFunctions.file_system',
		'Generic.PHP.ForbiddenFunctions',
		'WordPress.PHP.DiscouragedPHPFunctions.obfuscation',
		'Squiz.PHP.Eval',
	);

	/**
	 * Parse a `git diff -U0 --no-renames` into changed line sets.
	 *
	 * @return array<string,array{all:bool,lines:array<int,bool>}>
	 */
	public static function parse_diff( string $diff ): array {
		$files   = array();
		$current     = null;
		$pending_new = false;
		foreach ( preg_split( '/\r?\n/', $diff ) as $line ) {
			if ( 0 === strpos( $line, 'diff --git ' ) ) {
				$current     = null;
				$pending_new = false;
				continue;
			}
			if ( 0 === strpos( $line, 'new file mode' ) ) {
				$pending_new = true;
				continue;
			}
			if ( 0 === strpos( $line, '+++ ' ) ) {
				$path = substr( $line, 4 );
				if ( '/dev/null' === $path ) {
					$current = null;
					continue;
				}
				$path = preg_replace( '#^b/#', '', $path );
				$files[ $path ] = array(
					'all'   => ! empty( $pending_new ),
					'lines' => array(),
				);
				$current        = $path;
				$pending_new    = false;
				continue;
			}
			if ( null !== $current && preg_match( '/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/', $line, $m ) ) {
				$start = (int) $m[1];
				$count = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 1;
				for ( $i = 0; $i < $count; $i++ ) {
					$files[ $current ]['lines'][ $start + $i ] = true;
				}
			}
		}
		return $files;
	}

	/**
	 * Normalise PHPCS --report=json output.
	 */
	public static function normalise_phpcs( array $json ): array {
		$out = array();
		foreach ( isset( $json['files'] ) ? $json['files'] : array() as $file => $data ) {
			foreach ( isset( $data['messages'] ) ? $data['messages'] : array() as $msg ) {
				$out[] = array(
					'tool'    => 'phpcs',
					'file'    => self::clean_path( (string) $file ),
					'line'    => (int) $msg['line'],
					'column'  => (int) $msg['column'],
					'type'    => strtoupper( (string) $msg['type'] ),
					'source'  => (string) $msg['source'],
					'message' => (string) $msg['message'],
				);
			}
		}
		return $out;
	}

	/**
	 * Normalise raw Plugin Check CLI output (--format=json): `FILE: <path>` header lines, each
	 * followed by a JSON array of {line,column,type,code,message}. Verified against a real run
	 * in WP-02 step 8 when MySQL is available; adjust here if the real format differs.
	 */
	public static function normalise_plugin_check( string $raw ): array {
		$out  = array();
		$file = null;
		$buf  = '';
		$flush = static function () use ( &$out, &$file, &$buf ) {
			$buf = trim( $buf );
			if ( null !== $file && '' !== $buf ) {
				$rows = json_decode( $buf, true );
				if ( is_array( $rows ) ) {
					foreach ( $rows as $row ) {
						if ( ! is_array( $row ) ) {
							continue;
						}
						// Artifact of checking a copy in a temp directory (bin/harness.sh): the expected text domain is the directory name.
						$msg = (string) ( $row['message'] ?? '' );
						if ( false !== strpos( $msg, "Expected 'bb-pc-" ) || ( 'textdomain_mismatch' === ( $row['code'] ?? '' ) && false !== strpos( $msg, 'expected "bb-pc-' ) ) ) {
							continue;
						}
						$out[] = array(
							'tool'    => 'plugin-check',
							'file'    => self::plugin_check_path( (string) $file ),
							'line'    => (int) ( $row['line'] ?? 0 ),
							'column'  => (int) ( $row['column'] ?? 0 ),
							'type'    => strtoupper( (string) ( $row['type'] ?? 'ERROR' ) ),
							'source'  => (string) ( $row['code'] ?? '' ),
							'message' => (string) ( $row['message'] ?? '' ),
						);
					}
				}
			}
			$buf = '';
		};
		foreach ( preg_split( '/\r?\n/', $raw ) as $line ) {
			if ( preg_match( '/^FILE:\s*(.+)$/', $line, $m ) ) {
				$flush();
				$file = trim( $m[1] );
				continue;
			}
			$buf .= $line . "\n";
		}
		$flush();
		return $out;
	}

	/**
	 * Findings that sit on changed lines.
	 *
	 * @param array $findings Normalised findings.
	 * @param array $changed  Output of parse_diff().
	 */
	public static function intersect( array $findings, array $changed ): array {
		$map = array();
		foreach ( $changed as $path => $info ) {
			$map[ self::clean_path( $path ) ] = $info;
		}
		$out = array();
		foreach ( $findings as $f ) {
			$p = self::clean_path( $f['file'] );
			if ( ! isset( $map[ $p ] ) ) {
				continue;
			}
			if ( $map[ $p ]['all'] || isset( $map[ $p ]['lines'][ $f['line'] ] ) ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	public static function is_security_relevant( array $finding ): bool {
		$source = (string) ( $finding['source'] ?? '' );
		foreach ( self::SECURITY_PREFIXES as $prefix ) {
			if ( 0 === strpos( $source, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plugin Check prints some files as absolute paths that omit the plugin directory
	 * (`.../wp-content/plugins/app/Advisor/Loader.php`) and others relative to the plugin root.
	 * Reduce both to a plugin-relative path.
	 */
	private static function plugin_check_path( string $path ): string {
		$path = trim( $path );
		if ( preg_match( '#/wp-content/plugins/(.*)$#', $path, $m ) ) {
			$path = $m[1];
			$path = preg_replace( '#^(?:bb-pc-[^/]+|buddybot-ai-custom-ai-assistant-and-chat-agent)/(?=.)#', '', $path );
		}
		return self::clean_path( $path );
	}

	private static function clean_path( string $path ): string {
		$path = preg_replace( '#^\./#', '', $path );
		$root = getenv( 'BBAI_PLUGIN_ROOT' );
		if ( $root && 0 === strpos( $path, rtrim( $root, '/' ) . '/' ) ) {
			$path = substr( $path, strlen( rtrim( $root, '/' ) ) + 1 );
		}
		return ltrim( $path, '/' );
	}
}
