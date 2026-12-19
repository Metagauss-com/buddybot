<?php
/**
 * PHP 7.4 syntax and API compatibility check (dev only, not shipped; WP-21d, audit F-06).
 *
 * Why this exists: the installed PHPCompatibility sniffs (9.3.5) know PHP features only up to 7.4, so they
 * cannot flag a `match`, a union type, `?->` or `str_contains`-style API added in PHP 8. No PHP 7.4 binary is
 * available on the build machine either (Herd ships 8.2 to 8.4). This check reads the PHP 8 token stream and
 * reports every construct that does not exist in PHP 7.4, plus calls to functions, classes and constants
 * that were added in PHP 8.0 to 8.4.
 *
 * Allowed on purpose: attributes (`#[...]` is a comment in 7.4), and `str_contains`, `str_starts_with`,
 * `str_ends_with` and `array_is_list` (WordPress 6.6, the minimum, polyfills them in wp-includes/compat.php).
 * A line holding the marker `php74-ok` is skipped (for a call guarded by function_exists()).
 *
 * @package BuddyBot\Advisor
 */

/**
 * Token-based PHP 7.4 compatibility check.
 */
final class Php74Check {

	/** Functions added after PHP 7.4 and not polyfilled by WordPress 6.6 (lower case). */
	private const FUNCTIONS = array(
		'fdiv', 'get_debug_type', 'get_resource_id', 'preg_last_error_msg', 'enum_exists', 'fsync', 'fdatasync',
		'array_find', 'array_find_key', 'array_any', 'array_all', 'json_validate', 'mb_str_pad', 'mb_trim', 'mb_ltrim', 'mb_rtrim',
		'mb_ucfirst', 'mb_lcfirst', 'ini_parse_quantity', 'memory_reset_peak_usage', 'openssl_cipher_key_length', 'curl_upkeep',
		'libxml_get_external_entity_loader', 'imagecreatefromavif', 'imageavif', 'mysqli_execute_query', 'stream_context_set_options',
	);

	/** Classes and interfaces added after PHP 7.4 (lower case, no leading backslash). */
	private const CLASSES = array(
		'stringable', 'valueerror', 'unhandledmatcherror', 'weakmap', 'phptoken', 'attribute', 'returntypewillchange', 'allowdynamicproperties',
		'sensitiveparameter', 'fiber', 'fibererror', 'override', 'jsonvalidate', 'backedenum', 'unitenum', 'internaliterator',
		'datemalformedstringexception', 'datemalformedintervalstringexception', 'datemalformedperiodstringexception',
		'dateinvalidoperationexception', 'dateerror', 'dateobjecterror', 'daterangeerror', 'dateexception',
		'random\\randomizer', 'random\\engine', 'random\\randomerror', 'random\\brokenrandomengineerror', 'random\\randomexception',
		'curlstringfile', 'opensslcertificate', 'opensslasymmetrickey',
	);

	/** Constants added after PHP 7.4 (upper case). */
	private const CONSTANTS = array( 'FILTER_VALIDATE_BOOL', 'MB_CASE_FOLD', 'JSON_ERROR_NON_BACKED_ENUM' );

	/**
	 * Checks one source string.
	 *
	 * @param string $code PHP source.
	 * @return array[] Findings: {line:int, rule:string}.
	 */
	public static function check_source( string $code ): array {
		$ok_lines = array();
		foreach ( explode( "\n", $code ) as $i => $text ) {
			if ( false !== strpos( $text, 'php74-ok' ) ) {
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
		$depth = 0; // Parenthesis depth (declarations inside parens are handled by the function scan).

		for ( $i = 0; $i < $n; $i++ ) {
			$t  = $toks[ $i ];
			$id = $t['id'];
			$ln = $t['line'];
			if ( '(' === $id ) {
				++$depth;
				if ( $i + 2 < $n && T_ELLIPSIS === $toks[ $i + 1 ]['id'] && ')' === $toks[ $i + 2 ]['id'] ) {
					$add( $ln, 'first-class callable syntax (PHP 8.1)' );
				}
			} elseif ( ')' === $id ) {
				$depth = max( 0, $depth - 1 );
			}

			$after_member = $i > 0 && in_array( $toks[ $i - 1 ]['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true );
			if ( $after_member && in_array( $id, array( T_MATCH, T_ENUM, T_READONLY ), true ) ) {
				continue; // A method or constant that happens to be called match, enum or readonly.
			}
			if ( T_MATCH === $id ) {
				$add( $ln, 'match expression (PHP 8.0)' );
			} elseif ( T_NULLSAFE_OBJECT_OPERATOR === $id ) {
				$add( $ln, 'nullsafe operator ?-> (PHP 8.0)' );
			} elseif ( T_ENUM === $id ) {
				$add( $ln, 'enum (PHP 8.1)' );
			} elseif ( T_READONLY === $id ) {
				$add( $ln, 'readonly (PHP 8.1)' );
			} elseif ( T_LNUMBER === $id && preg_match( '/^0[oO]/', $t['text'] ) ) {
				$add( $ln, 'explicit octal 0o literal (PHP 8.1)' );
			} elseif ( T_FINAL === $id && $i + 1 < $n && T_CONST === $toks[ $i + 1 ]['id'] ) {
				$add( $ln, 'final class constant (PHP 8.1)' );
			} elseif ( T_CATCH === $id ) {
				$close   = self::match_paren( $toks, $i + 1 );
				$has_var = false;
				for ( $k = $i + 2; $k < $close; $k++ ) {
					if ( T_VARIABLE === $toks[ $k ]['id'] ) {
						$has_var = true;
					}
				}
				if ( ! $has_var ) {
					$add( $ln, 'catch without a variable (PHP 8.0)' );
				}
			} elseif ( T_THROW === $id && $i > 0 ) {
				$p = $toks[ $i - 1 ]['id'];
				if ( in_array( $p, array( '?', T_COALESCE, T_COALESCE_EQUAL, T_DOUBLE_ARROW, '=', '(', ',', T_BOOLEAN_OR, T_BOOLEAN_AND, T_LOGICAL_OR, T_LOGICAL_AND, '.', T_RETURN ), true ) ) {
					$add( $ln, 'throw as an expression (PHP 8.0)' );
				}
			} elseif ( T_DOUBLE_COLON === $id && $i > 0 && $i + 1 < $n && T_CLASS === $toks[ $i + 1 ]['id'] && in_array( $toks[ $i - 1 ]['id'], array( T_VARIABLE, ')', ']' ), true ) ) {
				$add( $ln, '$object::class (PHP 8.0)' );
			} elseif ( T_STRING === $id && $i > 0 && $i + 1 < $n && ':' === $toks[ $i + 1 ]['id'] && in_array( $toks[ $i - 1 ]['id'], array( '(', ',' ), true ) && $depth > 0 ) {
				$add( $ln, 'named argument (PHP 8.0)' );
			} elseif ( T_FUNCTION === $id || T_FN === $id ) {
				self::scan_declaration( $toks, $i, $add );
			} elseif ( 0 === $depth && in_array( $id, array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC ), true ) ) {
				self::scan_property( $toks, $i, $add );
			}

			// Calls and names that do not exist in 7.4.
			if ( in_array( $id, array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
				$name = strtolower( ltrim( $t['text'], '\\' ) );
				$prev = $i > 0 ? $toks[ $i - 1 ]['id'] : '';
				$next = $i + 1 < $n ? $toks[ $i + 1 ]['id'] : '';
				$ref  = in_array( $prev, array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST ), true );
				if ( '(' === $next && ! $ref && T_NEW !== $prev && in_array( $name, self::FUNCTIONS, true ) ) {
					$add( $ln, 'function added after PHP 7.4: ' . $name . '()' );
				} elseif ( ( '(' !== $next || T_NEW === $prev ) && ! $ref && in_array( $name, self::CLASSES, true ) ) {
					$add( $ln, 'class or interface added after PHP 7.4: ' . $t['text'] );
				} elseif ( '(' !== $next && ! in_array( $prev, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CONST ), true ) && in_array( strtoupper( $name ), self::CONSTANTS, true ) ) {
					$add( $ln, 'constant added after PHP 7.4: ' . $t['text'] );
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
	 * Index of the `)` matching the `(` at $open, or the last index when unbalanced.
	 *
	 * @param array $toks Tokens.
	 * @param int   $open Index of `(`.
	 * @return int
	 */
	private static function match_paren( array $toks, int $open ): int {
		$d = 0;
		$n = count( $toks );
		for ( $k = $open; $k < $n; $k++ ) {
			if ( '(' === $toks[ $k ]['id'] ) {
				++$d;
			} elseif ( ')' === $toks[ $k ]['id'] && 0 === --$d ) {
				return $k;
			}
		}
		return $n - 1;
	}

	/**
	 * A function or closure or arrow function declaration: parameter list, closure `use` list and return type.
	 *
	 * @param array    $toks Tokens.
	 * @param int      $at   Index of `function` or `fn`.
	 * @param callable $add  Reporter.
	 * @return void
	 */
	private static function scan_declaration( array $toks, int $at, callable $add ): void {
		$n    = count( $toks );
		$open = $at + 1;
		while ( $open < $n && '(' !== $toks[ $open ]['id'] ) {
			if ( in_array( $toks[ $open ]['id'], array( ';', '{' ), true ) ) {
				return; // `function` used as something else (use function ...;).
			}
			++$open;
		}
		if ( $open >= $n ) {
			return;
		}
		$close = self::match_paren( $toks, $open );
		self::scan_params( $toks, $open, $close, $add, true );
		$k = $close + 1;
		if ( $k < $n && T_USE === $toks[ $k ]['id'] && $k + 1 < $n && '(' === $toks[ $k + 1 ]['id'] ) {
			$uclose = self::match_paren( $toks, $k + 1 );
			self::scan_params( $toks, $k + 1, $uclose, $add, false );
			$k = $uclose + 1;
		}
		if ( $k < $n && ':' === $toks[ $k ]['id'] ) {
			$type = array();
			for ( ++$k; $k < $n && ! in_array( $toks[ $k ]['id'], array( '{', ';', T_DOUBLE_ARROW ), true ); $k++ ) {
				$type[] = $toks[ $k ];
			}
			self::check_type( $type, true, $add );
		}
	}

	/**
	 * Parameter or `use` list between $open and $close.
	 *
	 * @param array    $toks     Tokens.
	 * @param int      $open     Index of `(`.
	 * @param int      $close    Index of `)`.
	 * @param callable $add      Reporter.
	 * @param bool     $is_param True for parameters, false for a closure `use` list.
	 * @return void
	 */
	private static function scan_params( array $toks, int $open, int $close, callable $add, bool $is_param ): void {
		$groups = array();
		$cur    = array();
		$d      = 0;
		for ( $k = $open + 1; $k < $close; $k++ ) {
			$id = $toks[ $k ]['id'];
			if ( in_array( $id, array( '(', '[', '{' ), true ) ) {
				++$d;
			} elseif ( in_array( $id, array( ')', ']', '}' ), true ) ) {
				--$d;
			}
			if ( ',' === $id && 0 === $d ) {
				$groups[] = $cur;
				$cur      = array();
				continue;
			}
			$cur[] = $toks[ $k ];
		}
		if ( array() === $cur && array() !== $groups ) {
			$add( $toks[ $close ]['line'], 'trailing comma in a parameter or use list (PHP 8.0)' );
		} else {
			$groups[] = $cur;
		}
		if ( ! $is_param ) {
			return;
		}
		foreach ( $groups as $g ) {
			if ( array() === $g ) {
				continue;
			}
			$prefix = array();
			foreach ( $g as $x ) {
				if ( T_VARIABLE === $x['id'] || T_ELLIPSIS === $x['id'] ) {
					break;
				}
				$prefix[] = $x;
			}
			// By-reference marker `&` right before the variable is not an intersection type.
			if ( array() !== $prefix && '&' === end( $prefix )['id'] ) {
				array_pop( $prefix );
			}
			if ( array() !== $prefix && in_array( $prefix[0]['id'], array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY ), true ) ) {
				$add( $prefix[0]['line'], 'constructor property promotion (PHP 8.0)' );
				while ( array() !== $prefix && in_array( $prefix[0]['id'], array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY ), true ) ) {
					array_shift( $prefix );
				}
			}
			self::check_type( $prefix, false, $add );
		}
	}

	/**
	 * A property declaration: modifiers, optional type, variable.
	 *
	 * @param array    $toks Tokens.
	 * @param int      $at   Index of the first modifier.
	 * @param callable $add  Reporter.
	 * @return void
	 */
	private static function scan_property( array $toks, int $at, callable $add ): void {
		$n = count( $toks );
		$k = $at;
		while ( $k < $n && in_array( $toks[ $k ]['id'], array( T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC, T_FINAL, T_ABSTRACT ), true ) ) {
			++$k;
		}
		if ( $k >= $n || in_array( $toks[ $k ]['id'], array( T_FUNCTION, T_CONST, T_FN, T_DOUBLE_COLON, '(' ), true ) ) {
			return;
		}
		$type = array();
		for ( ; $k < $n && T_VARIABLE !== $toks[ $k ]['id']; $k++ ) {
			if ( in_array( $toks[ $k ]['id'], array( ';', '{', '}', '=', ',' ), true ) ) {
				return;
			}
			$type[] = $toks[ $k ];
		}
		self::check_type( $type, false, $add );
	}

	/**
	 * A type declaration.
	 *
	 * @param array    $type   Tokens of the type.
	 * @param bool     $return True for a return type (`static` is new there).
	 * @param callable $add    Reporter.
	 * @return void
	 */
	private static function check_type( array $type, bool $return, callable $add ): void {
		if ( array() === $type ) {
			return;
		}
		$words = array();
		foreach ( $type as $x ) {
			if ( '|' === $x['id'] ) {
				$add( $x['line'], 'union type (PHP 8.0)' );
			} elseif ( '&' === $x['id'] || T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG === $x['id'] || T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG === $x['id'] ) {
				if ( T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG !== $x['id'] && '&' !== $x['id'] ) {
					$add( $x['line'], 'intersection type (PHP 8.1)' );
				}
			} elseif ( T_STATIC === $x['id'] && $return ) {
				$add( $x['line'], 'static return type (PHP 8.0)' );
			} elseif ( in_array( $x['id'], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true ) ) {
				$w = strtolower( ltrim( $x['text'], '\\' ) );
				if ( in_array( $w, array( 'mixed', 'never' ), true ) ) {
					$add( $x['line'], $w . ' type (PHP 8.0 or 8.1)' );
				}
				$words[] = $w;
			}
		}
		if ( 1 === count( $words ) && 1 === count( array_filter( $type, static fn( $x ) => '?' !== $x['id'] ) ) && in_array( $words[0], array( 'null', 'false', 'true' ), true ) ) {
			$add( $type[0]['line'], 'standalone null, false or true type (PHP 8.2)' );
		}
	}
}
