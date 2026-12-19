<?php
/**
 * Changed-lines gate CLI (dev only, not shipped).
 *
 * php bin/gate-changed-lines.php --base=<sha> --phpcs=<json>[,<json>...] [--plugin-check=<raw>[,<raw>...]] [--out=<json>]
 */

require __DIR__ . '/lib/ChangedLinesGate.php';

use BuddyBot\DevTools\ChangedLinesGate;

$opts = getopt( '', array( 'base:', 'phpcs:', 'plugin-check:', 'out:' ) );
if ( empty( $opts['base'] ) ) {
	fwrite( STDERR, "Usage: gate-changed-lines.php --base=<sha> --phpcs=a.json[,b.json] [--plugin-check=raw[,raw]] [--out=json]\n" );
	exit( 2 );
}

$root = dirname( __DIR__ );
chdir( $root );
putenv( 'BBAI_PLUGIN_ROOT=' . $root );

function bbai_gate_git( $args ) {
	$out = array();
	$rc  = 0;
	exec( 'git ' . $args . ' 2>/dev/null', $out, $rc );
	return implode( "\n", $out );
}

$base    = (string) $opts['base'];
$changed = ChangedLinesGate::parse_diff( bbai_gate_git( 'diff -U0 --no-renames --no-color ' . escapeshellarg( $base . '...HEAD' ) ) );
foreach ( ChangedLinesGate::parse_diff( bbai_gate_git( 'diff -U0 --no-renames --no-color HEAD' ) ) as $path => $info ) {
	if ( isset( $changed[ $path ] ) ) {
		$changed[ $path ]['all']   = $changed[ $path ]['all'] || $info['all'];
		$changed[ $path ]['lines'] = $changed[ $path ]['lines'] + $info['lines'];
	} else {
		$changed[ $path ] = $info;
	}
}
$untracked = bbai_gate_git( 'ls-files --others --exclude-standard' );
foreach ( array_filter( explode( "\n", $untracked ) ) as $path ) {
	$changed[ $path ] = array( 'all' => true, 'lines' => array() );
}

$findings = array();
foreach ( array_filter( explode( ',', isset( $opts['phpcs'] ) ? $opts['phpcs'] : '' ) ) as $file ) {
	$json = json_decode( (string) file_get_contents( $file ), true );
	if ( ! is_array( $json ) ) {
		fwrite( STDERR, "Cannot parse PHPCS JSON: $file\n" );
		exit( 2 );
	}
	$findings = array_merge( $findings, ChangedLinesGate::normalise_phpcs( $json ) );
}
// WP-20b: one raw file per tree (full tree, free tree); identical findings are de-duplicated below.
foreach ( array_filter( explode( ',', isset( $opts['plugin-check'] ) ? (string) $opts['plugin-check'] : '' ) ) as $file ) {
	if ( is_readable( $file ) ) {
		$findings = array_merge( $findings, ChangedLinesGate::normalise_plugin_check( (string) file_get_contents( $file ) ) );
	}
}

// De-duplicate identical findings reported by overlapping PHPCS runs.
$seen   = array();
$unique = array();
foreach ( $findings as $f ) {
	$k = implode( '|', array( $f['tool'], $f['file'], $f['line'], $f['column'], $f['source'] ) );
	if ( ! isset( $seen[ $k ] ) ) {
		$seen[ $k ] = true;
		$unique[]   = $f;
	}
}

// Vendored third-party code (Freemius SDK, WP-20a): findings are listed for the owner, never gated.
$vendored = array();
$own      = array();
foreach ( $unique as $f ) {
	if ( false !== strpos( (string) $f['file'], 'Licensing/freemius/' ) ) {
		$vendored[] = $f;
	} else {
		$own[] = $f;
	}
}
$unique = $own;

$new      = ChangedLinesGate::intersect( $unique, $changed );
$security = 0;
foreach ( $new as $f ) {
	$sec = ChangedLinesGate::is_security_relevant( $f );
	$security += $sec ? 1 : 0;
	fwrite( STDOUT, sprintf( "%sNEW %s %s %s:%d %s %s\n", $sec ? 'SECURITY ' : '', $f['tool'], $f['type'], $f['file'], $f['line'], $f['source'], $f['message'] ) );
}

$result = array(
	'base'         => $base,
	'head'         => trim( bbai_gate_git( 'rev-parse HEAD' ) ),
	'new'          => $new,
	'total'        => count( $unique ),
	'security_new' => $security,
	'vendored'     => $vendored,
);
if ( ! empty( $opts['out'] ) ) {
	file_put_contents( $opts['out'], json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
}

if ( $new ) {
	echo 'GATE FAIL: ' . count( $new ) . " new findings on changed lines ($security security-relevant)\n";
	exit( 1 );
}
printf( "GATE PASS: 0 new findings on changed lines (%d findings total, %d on untouched lines; %d in vendored code, not gated)\n", count( $unique ), count( $unique ), count( $vendored ) );
exit( 0 );
