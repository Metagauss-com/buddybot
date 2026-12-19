<?php
/**
 * Free-tree stripper (dev only, not shipped; WP-20b, LIC-036, LIC-038).
 *
 * php bin/lib/strip-premium.php <tree>
 *
 * Applies the rule the Freemius deployment applies when it makes the free version (public docs,
 * "Deployment process" and "Adding license checks"; recorded in README-MODULE.md, VERIFY on the
 * owner's first deploy):
 *   1. a file named `*__premium_only.<ext>` is removed;
 *   2. a file or folder listed in an `@fs_premium_only` header tag of the main plugin file is removed;
 *   3. an `if` block whose condition calls a method that ends in `__premium_only` is removed;
 *   4. a function or method whose name ends in `__premium_only` is removed.
 * Not documented by Freemius, so refused here (exit 3) instead of guessed: `else`/`elseif` after a
 * premium-only block, an `if` without braces, or a premium-only call outside an `if` condition.
 * The vendored Freemius SDK (Licensing/freemius/) is left as shipped.
 */

if ( 'cli' !== PHP_SAPI || $argc < 2 || ! is_dir( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php strip-premium.php <tree>\n" );
	exit( 2 );
}

$root     = rtrim( realpath( $argv[1] ), '/' );
$suffix   = '__premium_only';
$removed  = array();
$stripped = array();

$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );

// 2. @fs_premium_only tag in the main plugin file header.
foreach ( glob( $root . '/*.php' ) as $main ) {
	$head = substr( (string) file_get_contents( $main ), 0, 8192 );
	if ( false !== strpos( $head, 'Plugin Name:' ) && preg_match( '/@fs_premium_only\s+([^\r\n*]+)/', $head, $m ) ) {
		foreach ( array_map( 'trim', explode( ',', $m[1] ) ) as $rel ) {
			$path = $root . '/' . ltrim( $rel, '/' );
			if ( '' !== $rel && 0 === strpos( (string) realpath( $path ), $root . '/' ) ) {
				bbai_rm( $path );
				$removed[] = $rel;
			}
		}
	}
}

// 1. Files with the suffix before the extension.
foreach ( $files as $f ) {
	if ( $f->isFile() && preg_match( '/' . preg_quote( $suffix, '/' ) . '\.[A-Za-z0-9]+$/', $f->getFilename() ) ) {
		unlink( $f->getPathname() );
		$removed[] = substr( $f->getPathname(), strlen( $root ) + 1 );
	}
}

// 3 and 4. Blocks and functions in PHP files.
$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $files as $f ) {
	$path = $f->getPathname();
	if ( ! $f->isFile() || 'php' !== $f->getExtension() || false !== strpos( $path, '/Licensing/freemius/' ) || false !== strpos( $path, '/node_modules/' ) ) {
		continue;
	}
	$src = (string) file_get_contents( $path );
	if ( false === strpos( $src, $suffix ) ) {
		continue;
	}
	$out = bbai_strip( $src, $suffix, substr( $path, strlen( $root ) + 1 ) );
	if ( $out !== $src ) {
		file_put_contents( $path, $out );
		$stripped[] = substr( $path, strlen( $root ) + 1 );
	}
}

// Empty folders left behind.
$dirs = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $dirs as $d ) {
	if ( $d->isDir() && array() === array_diff( scandir( $d->getPathname() ), array( '.', '..' ) ) ) {
		rmdir( $d->getPathname() );
	}
}

echo 'strip-premium: removed ' . count( $removed ) . ' file(s), stripped ' . count( $stripped ) . " file(s)\n";
foreach ( $removed as $r ) {
	echo '  removed  ' . $r . "\n";
}
foreach ( $stripped as $s ) {
	echo '  stripped ' . $s . "\n";
}
exit( 0 );

/**
 * Removes a file or folder.
 *
 * @param string $path Path.
 */
function bbai_rm( $path ) {
	if ( is_dir( $path ) ) {
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $e ) {
			bbai_rm( $path . '/' . $e );
		}
		rmdir( $path );
	} elseif ( is_file( $path ) ) {
		unlink( $path );
	}
}

/**
 * Refuses a construct the rule does not cover.
 *
 * @param string $why  Reason.
 * @param string $file File.
 */
function bbai_refuse( $why, $file ) {
	fwrite( STDERR, "strip-premium: refused in $file: $why\n" );
	exit( 3 );
}

/**
 * Index of the next non-whitespace, non-comment token.
 *
 * @param array $t Tokens.
 * @param int   $i From (exclusive).
 * @return int
 */
function bbai_next( array $t, $i ) {
	$n = count( $t );
	for ( $i++; $i < $n; $i++ ) {
		if ( is_array( $t[ $i ] ) && in_array( $t[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $i;
	}
	return $n;
}

/**
 * Index of the matching closer of the opener at $i ( '(' or '{' ).
 *
 * @param array $t Tokens.
 * @param int   $i Opener.
 * @return int
 */
function bbai_match( array $t, $i ) {
	$depth = 0;
	$n     = count( $t );
	for ( ; $i < $n; $i++ ) {
		$x = $t[ $i ];
		if ( '(' === $x || '{' === $x || ( is_array( $x ) && in_array( $x[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
		} elseif ( ')' === $x || '}' === $x ) {
			--$depth;
			if ( 0 === $depth ) {
				return $i;
			}
		}
	}
	return $n - 1;
}

/**
 * Whether the tokens in [a, b] call a method or function with the suffix.
 *
 * @param array  $t      Tokens.
 * @param int    $a      From.
 * @param int    $b      To.
 * @param string $suffix Suffix.
 * @return bool
 */
function bbai_calls_suffix( array $t, $a, $b, $suffix ) {
	for ( $i = $a; $i <= $b; $i++ ) {
		if ( is_array( $t[ $i ] ) && T_STRING === $t[ $i ][0] && substr( $t[ $i ][1], -strlen( $suffix ) ) === $suffix ) {
			return true;
		}
	}
	return false;
}

/**
 * Strips premium-only blocks and functions from one file's source.
 *
 * @param string $src    Source.
 * @param string $suffix Suffix.
 * @param string $file   File (messages).
 * @return string
 */
function bbai_strip( $src, $suffix, $file ) {
	$t      = token_get_all( $src );
	$n      = count( $t );
	$ranges = array();
	for ( $i = 0; $i < $n; $i++ ) {
		if ( ! is_array( $t[ $i ] ) ) {
			continue;
		}
		if ( T_IF === $t[ $i ][0] ) {
			$open = bbai_next( $t, $i );
			if ( '(' !== $t[ $open ] ) {
				continue;
			}
			$close = bbai_match( $t, $open );
			if ( ! bbai_calls_suffix( $t, $open, $close, $suffix ) ) {
				continue;
			}
			$brace = bbai_next( $t, $close );
			if ( '{' !== $t[ $brace ] ) {
				bbai_refuse( 'a premium-only `if` without braces', $file );
			}
			$end  = bbai_match( $t, $brace );
			$next = bbai_next( $t, $end );
			if ( $next < $n && is_array( $t[ $next ] ) && in_array( $t[ $next ][0], array( T_ELSE, T_ELSEIF ), true ) ) {
				bbai_refuse( 'else or elseif after a premium-only block (not covered by the Freemius rule)', $file );
			}
			$ranges[] = array( $i, $end );
			$i        = $end;
			continue;
		}
		if ( T_FUNCTION === $t[ $i ][0] ) {
			$name = bbai_next( $t, $i );
			if ( '&' === $t[ $name ] ) {
				$name = bbai_next( $t, $name );
			}
			if ( ! is_array( $t[ $name ] ) || T_STRING !== $t[ $name ][0] || substr( $t[ $name ][1], -strlen( $suffix ) ) !== $suffix ) {
				continue;
			}
			// Back over modifiers and the doc comment.
			$start = $i;
			for ( $j = $i - 1; $j >= 0; $j-- ) {
				if ( is_array( $t[ $j ] ) && in_array( $t[ $j ][0], array( T_WHITESPACE, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT, T_DOC_COMMENT ), true ) ) {
					$start = $j;
					continue;
				}
				break;
			}
			$k = $name;
			while ( $k < $n && '{' !== $t[ $k ] && ';' !== $t[ $k ] ) {
				++$k;
			}
			$end      = '{' === $t[ $k ] ? bbai_match( $t, $k ) : $k;
			$ranges[] = array( $start, $end );
			$i        = $end;
		}
	}
	// A premium-only call outside an `if` condition is refused (the rule would leave it behind).
	$covered = array();
	foreach ( $ranges as $r ) {
		for ( $x = $r[0]; $x <= $r[1]; $x++ ) {
			$covered[ $x ] = true;
		}
	}
	for ( $i = 0; $i < $n; $i++ ) {
		if ( is_array( $t[ $i ] ) && T_STRING === $t[ $i ][0] && substr( $t[ $i ][1], -strlen( $suffix ) ) === $suffix && empty( $covered[ $i ] ) ) {
			$nx = bbai_next( $t, $i );
			if ( $nx < $n && '(' === $t[ $nx ] ) {
				// Is it inside an `if` condition already handled? Those are covered; anything else is refused.
				bbai_refuse( 'a call to ' . $t[ $i ][1] . '() outside a premium-only `if` condition (line ' . $t[ $i ][2] . ')', $file );
			}
		}
	}
	$out = '';
	$r   = 0;
	usort(
		$ranges,
		static function ( $a, $b ) {
			return $a[0] <=> $b[0];
		}
	);
	for ( $i = 0; $i < $n; $i++ ) {
		if ( isset( $ranges[ $r ] ) && $i === $ranges[ $r ][0] ) {
			// Drop the indent before the removed block and the line break after it.
			$out = (string) preg_replace( '/[ \t]+$/', '', $out );
			$i   = $ranges[ $r ][1];
			++$r;
			if ( $i + 1 < $n && is_array( $t[ $i + 1 ] ) && T_WHITESPACE === $t[ $i + 1][0] ) {
				$t[ $i + 1 ][1] = (string) preg_replace( '/^[ \t]*\r?\n/', '', $t[ $i + 1 ][1], 1 );
			}
			continue;
		}
		$out .= is_array( $t[ $i ] ) ? $t[ $i ][1] : $t[ $i ];
	}
	return $out;
}
