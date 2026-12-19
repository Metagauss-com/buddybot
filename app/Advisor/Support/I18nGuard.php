<?php
/**
 * Static text-domain checker (SRS 12 NFR-080, NFR-081, NFR-085; A-04-13).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Token-based scan: every gettext call has literal text and the literal 'buddybot-ai-custom-ai-assistant-and-chat-agent' domain.
 * No runtime hooks. The make-pot count check (NFR-085) stays a release-time step (WP-20).
 */
final class I18nGuard {

	public const DOMAIN    = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
	public const FUNCTIONS = array( '__', '_e', '_x', '_ex', '_n', '_nx', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x', '_n_noop', '_nx_noop' );

	/**
	 * Index of the domain argument per function.
	 */
	public const DOMAIN_INDEX = array(
		'__'         => 1,
		'_e'         => 1,
		'esc_html__' => 1,
		'esc_html_e' => 1,
		'esc_attr__' => 1,
		'esc_attr_e' => 1,
		'_x'         => 2,
		'_ex'        => 2,
		'esc_html_x' => 2,
		'esc_attr_x' => 2,
		'_n_noop'    => 2,
		'_n'         => 3,
		'_nx_noop'   => 3,
		'_nx'        => 4,
	);

	/**
	 * Scans every *.php file under a directory.
	 *
	 * @param string $dir Directory.
	 * @return array[] Violations: file, line, function, problem.
	 */
	public static function scan( string $dir ): array {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$files = array();
		foreach ( $it as $file ) {
			// The vendored Freemius SDK uses its own text domain helpers (WP-20a): not scanned.
			if ( 'php' === $file->getExtension() && false === strpos( $file->getPathname(), '/Licensing/freemius/' ) ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );
		foreach ( $files as $file ) {
			$out = array_merge( $out, self::scan_source( (string) file_get_contents( $file ), $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin source file read by a CLI/test checker.
		}
		return $out;
	}

	/**
	 * Scans one source string.
	 *
	 * @param string $src  PHP source.
	 * @param string $file File label.
	 * @return array[]
	 */
	public static function scan_source( string $src, string $file = '' ): array {
		$tokens = token_get_all( $src );
		$count  = count( $tokens );
		$out    = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( ! is_array( $t ) ) {
				continue;
			}
			$name = self::call_name( $t );
			if ( '' === $name || ! isset( self::DOMAIN_INDEX[ $name ] ) ) {
				continue;
			}
			$prev = self::prev_significant( $tokens, $i );
			if ( is_array( $prev ) && in_array( $prev[0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_CONST ), true ) ) {
				continue;
			}
			if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) && is_array( $prev ) && T_NULLSAFE_OBJECT_OPERATOR === $prev[0] ) {
				continue;
			}
			$open = self::next_significant_index( $tokens, $i );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				continue;
			}
			$args    = self::args( $tokens, $open );
			$problem = self::problem( $args, self::DOMAIN_INDEX[ $name ] );
			if ( '' !== $problem ) {
				$out[] = array(
					'file'     => $file,
					'line'     => (int) $t[2],
					'function' => $name,
					'problem'  => $problem,
				);
			}
		}
		return $out;
	}

	/**
	 * Function name of a call token, or ''.
	 *
	 * @param array $t Token.
	 * @return string
	 */
	private static function call_name( array $t ): string {
		if ( T_STRING === $t[0] ) {
			return $t[1];
		}
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $t[0] ) {
			return ltrim( $t[1], '\\' );
		}
		return '';
	}

	/**
	 * Problem for parsed args, or ''.
	 *
	 * @param array $args         Args as lists of significant tokens.
	 * @param int   $domain_index Domain index.
	 * @return string
	 */
	private static function problem( array $args, int $domain_index ): string {
		if ( ! isset( $args[0] ) || ! self::is_literal( $args[0] ) ) {
			return 'non_literal_text';
		}
		if ( count( $args ) <= $domain_index ) {
			return 'missing_domain';
		}
		$domain = $args[ $domain_index ];
		if ( ! self::is_literal( $domain ) ) {
			return 'non_literal_domain';
		}
		return self::DOMAIN === substr( $domain[0][1], 1, -1 ) ? '' : 'wrong_domain';
	}

	/**
	 * Whether an argument is one constant string token.
	 *
	 * @param array $arg Tokens.
	 * @return bool
	 */
	private static function is_literal( array $arg ): bool {
		return 1 === count( $arg ) && is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0];
	}

	/**
	 * Splits the argument list starting at the '(' index.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of '('.
	 * @return array
	 */
	private static function args( array $tokens, int $open ): array {
		$args    = array();
		$current = array();
		$depth   = 0;
		$count   = count( $tokens );
		for ( $j = $open; $j < $count; $j++ ) {
			$t    = $tokens[ $j ];
			$text = is_array( $t ) ? $t[1] : $t;
			if ( in_array( $text, array( '(', '[', '{' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				if ( 1 === $depth ) {
					continue;
				}
			} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					if ( array() !== $current ) {
						$args[] = $current;
					}
					break;
				}
			} elseif ( ',' === $text && 1 === $depth ) {
				$args[]  = $current;
				$current = array();
				continue;
			}
			if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$current[] = $t;
		}
		return $args;
	}

	/**
	 * Previous non-whitespace token.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return mixed
	 */
	private static function prev_significant( array $tokens, int $i ) {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $tokens[ $j ];
		}
		return null;
	}

	/**
	 * Index of the next non-whitespace token.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return int|null
	 */
	private static function next_significant_index( array $tokens, int $i ): ?int {
		$count = count( $tokens );
		for ( $j = $i + 1; $j < $count; $j++ ) {
			if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $j;
		}
		return null;
	}
}
