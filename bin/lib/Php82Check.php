<?php
/**
 * PHP 8.2 syntax and API compatibility check (dev only, not shipped; WP-21d audit F-06, floor raised in WP-21f).
 *
 * Why this exists: the installed PHPCompatibility sniffs (9.3.5) cannot judge anything newer than PHP 7.4, so a
 * construct from PHP 8.3 or later would pass unnoticed. No PHP 8.2 binary is guaranteed on the build machine
 * (Herd ships 8.2 to 8.4). This check reads the token stream and reports syntax that does not exist in PHP 8.2
 * (typed class constants, dynamic class constant fetch, property hooks, asymmetric visibility, the pipe operator)
 * plus calls to functions, classes and constants added in PHP 8.3 to 8.5.
 *
 * Allowed on purpose: attributes (`#[\Override]` is ignored by 8.2), and the functions WordPress polyfills.
 * A line holding the marker `php82-ok` is skipped (for a call guarded by function_exists()).
 *
 * @package BuddyBot\Advisor
 */

/**
 * Token-based PHP 8.2 compatibility check.
 */
final class Php82Check {

	/** Functions added after PHP 8.2 and not polyfilled by WordPress 6.6 (lower case). */
	private const FUNCTIONS = array(
		'json_validate', 'mb_str_pad', 'str_increment', 'str_decrement', 'stream_context_set_options', 'posix_sysconf',
		'posix_pathconf', 'posix_fpathconf', 'posix_eaccess',
		'array_find', 'array_find_key', 'array_any', 'array_all', 'mb_trim', 'mb_ltrim', 'mb_rtrim', 'mb_ucfirst', 'mb_lcfirst',
		'bcdivmod', 'fpow', 'request_parse_body', 'http_get_last_response_headers', 'http_clear_last_response_headers',
		'array_first', 'array_last', 'grapheme_str_split',
	);

	/** Classes and interfaces added after PHP 8.2 (lower case, no leading backslash). */
	private const CLASSES = array(
		'datemalformedstringexception', 'datemalformedintervalstringexception', 'datemalformedperiodstringexception',
		'dateinvalidoperationexception', 'dateerror', 'dateobjecterror', 'daterangeerror', 'dateexception',
		'dom\\htmldocument', 'dom\\xmldocument', 'reflectionconstant', 'bcmath\\number', 'pdo\\mysql', 'pdo\\pgsql', 'pdo\\sqlite',
		'uri\\rfc3986\\uri', 'uri\\whatwg\\url', 'deprecated', 'nodiscard',
	);

	/** Constants added after PHP 8.2 (upper case); none are needed yet. */
	private const CONSTANTS = array();

	/**
	 * Checks one source string.
	 *
	 * @param string $code PHP source.
	 * @return array[] Findings: {line:int, rule:string}.
	 */
	public static function check_source( string $code ): array {
		$ok_lines = array();
		foreach ( explode( "\n", $code ) as $i => $text ) {
			if ( false !== strpos( $text, 'php82-ok' ) ) {
				$ok_lines[ $i + 1 ] = true;
			}
		}
		$toks = self::tokens( $code );
		$n    = count( $toks );
		$out  = array();
		$add  = static function ( int $line, string $rule ) use ( &$out, $ok_lines ) {
			if ( ! isset( $ok_lines[ $line ] ) ) {
				$out[] = array(
					'line' => $line,
					'rule' => $rule,
				);
			}
		};
		$set_tokens = array();
		foreach ( array( 'T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET' ) as $name ) {
			if ( defined( $name ) ) {
				$set_tokens[] = constant( $name );
			}
		}

		for ( $i = 0; $i < $n; $i++ ) {
			$t  = $toks[ $i ];
			$id = $t['id'];
			$ln = $t['line'];

			if ( in_array( $id, $set_tokens, true ) ) {
				$add( $ln, 'asymmetric visibility (PHP 8.4)' );
			} elseif ( in_array( $id, array( T_PUBLIC, T_PROTECTED, T_PRIVATE ), true ) && $i + 3 < $n && '(' === $toks[ $i + 1 ]['id'] && 'set' === strtolower( $toks[ $i + 2 ]['text'] ) && ')' === $toks[ $i + 3 ]['id'] ) {
				$add( $ln, 'asymmetric visibility (PHP 8.4)' );
			} elseif ( '|' === $id && $i + 1 < $n && '>' === $toks[ $i + 1 ]['id'] && $toks[ $i + 1 ]['line'] === $ln ) {
				$add( $ln, 'pipe operator |> (PHP 8.5)' );
			} elseif ( defined( 'T_PIPE' ) && constant( 'T_PIPE' ) === $id ) {
				$add( $ln, 'pipe operator |> (PHP 8.5)' );
			} elseif ( T_DOUBLE_COLON === $id && $i + 1 < $n && '{' === $toks[ $i + 1 ]['id'] && ! self::call_follows_brace( $toks, $i + 1 ) ) {
				$add( $ln, 'dynamic class constant fetch (PHP 8.3)' );
			} elseif ( T_CONST === $id && $i > 0 && T_USE !== $toks[ $i - 1 ]['id'] && $i + 2 < $n && '=' !== $toks[ $i + 2 ]['id'] ) {
				$add( $ln, 'typed class constant (PHP 8.3)' );
			} elseif ( T_VARIABLE === $id && $i + 1 < $n && '{' === $toks[ $i + 1 ]['id'] && self::is_property_decl( $toks, $i ) ) {
				$add( $ln, 'property hooks (PHP 8.4)' );
			}

			// Calls and names that do not exist in 8.2.
			if ( in_array( $id, array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
				$name = strtolower( ltrim( $t['text'], '\\' ) );
				$prev = $i > 0 ? $toks[ $i - 1 ]['id'] : '';
				$next = $i + 1 < $n ? $toks[ $i + 1 ]['id'] : '';
				$ref  = in_array( $prev, array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST ), true );
				if ( '(' === $next && ! $ref && T_NEW !== $prev && in_array( $name, self::FUNCTIONS, true ) ) {
					$add( $ln, 'function added after PHP 8.2: ' . $name . '()' );
				} elseif ( ( '(' !== $next || T_NEW === $prev ) && ! $ref && in_array( $name, self::CLASSES, true ) ) {
					$add( $ln, 'class or interface added after PHP 8.2: ' . $t['text'] );
				} elseif ( '(' !== $next && ! in_array( $prev, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST ), true ) && in_array( strtoupper( $name ), self::CONSTANTS, true ) ) {
					$add( $ln, 'constant added after PHP 8.2: ' . $t['text'] );
				}
			}
		}
		return $out;
	}

	/**
	 * Checks a file.
	 *
	 * @param string $path File.
	 * @return array[] Findings.
	 */
	public static function check_file( string $path ): array {
		return self::check_source( (string) file_get_contents( $path ) );
	}

	/**
	 * Significant tokens: no whitespace, comments or attribute bodies (`#[...]` is a comment in 7.4).
	 *
	 * @param string $code Source.
	 * @return array[] {id, text, line}.
	 */
	private static function tokens( string $code ): array {
		$out  = array();
		$line = 1;
		$raw  = token_get_all( $code );
		$n    = count( $raw );
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $raw[ $i ];
			if ( is_array( $t ) ) {
				$line = $t[2];
				if ( in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML ), true ) ) {
					$line += substr_count( $t[1], "\n" );
					continue;
				}
				if ( T_ATTRIBUTE === $t[0] ) {
					$d = 1;
					while ( ++$i < $n && $d > 0 ) {
						$x = $raw[ $i ];
						if ( is_array( $x ) ) {
							$line = $x[2] + substr_count( $x[1], "\n" );
							$d   += T_ATTRIBUTE === $x[0] ? 1 : 0;
						} elseif ( '[' === $x ) {
							++$d;
						} elseif ( ']' === $x ) {
							--$d;
						}
					}
					--$i;
					continue;
				}
				$out[] = array(
					'id'   => $t[0],
					'text' => $t[1],
					'line' => $t[2],
				);
				$line  = $t[2] + substr_count( $t[1], "\n" );
			} else {
				$out[] = array(
					'id'   => $t,
					'text' => $t,
					'line' => $line,
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the `{ ... }` opened at $open is followed by `(` (a dynamic static method call, valid in PHP 8.2).
	 *
	 * @param array $toks Tokens.
	 * @param int   $open Index of `{`.
	 * @return bool
	 */
	private static function call_follows_brace( array $toks, int $open ): bool {
		$d = 0;
		$n = count( $toks );
		for ( $k = $open; $k < $n; $k++ ) {
			if ( '{' === $toks[ $k ]['id'] || T_CURLY_OPEN === $toks[ $k ]['id'] || T_DOLLAR_OPEN_CURLY_BRACES === $toks[ $k ]['id'] ) {
				++$d;
			} elseif ( '}' === $toks[ $k ]['id'] && 0 === --$d ) {
				return $k + 1 < $n && '(' === $toks[ $k + 1 ]['id'];
			}
		}
		return false;
	}

	/**
	 * Whether the variable at $at is a property declaration (modifiers right before it, class scope).
	 *
	 * @param array $toks Tokens.
	 * @param int   $at   Index of the variable.
	 * @return bool
	 */
	private static function is_property_decl( array $toks, int $at ): bool {
		for ( $k = $at - 1; $k >= 0; $k-- ) {
			$id = $toks[ $k ]['id'];
			if ( in_array( $id, array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC, T_READONLY ), true ) ) {
				return true;
			}
			if ( in_array( $id, array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_ARRAY, T_CALLABLE, '?', '|', '&', '(', ')' ), true ) ) {
				continue; // Type tokens (and a DNF type group).
			}
			return false;
		}
		return false;
	}
}
