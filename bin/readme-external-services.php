<?php
/**
 * Builds the readme `== External services ==` section from app/Advisor/external-services.php (dev only, not shipped;
 * NFR-053, NFR-058, LIC-041, TST-082).
 *
 *   php bin/readme-external-services.php            write the section into readme.txt
 *   php bin/readme-external-services.php --check    exit 1 when readme.txt and the data differ, or when a provider class
 *                                                   in app/Advisor/Providers/ has no entry (or an entry has no class)
 *
 * Options (tests): --readme=<file> --data=<file> --providers=<dir>
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 2 );
}

$root   = dirname( __DIR__ );
$opts   = array(
	'readme'    => $root . '/readme.txt',
	'data'      => $root . '/app/Advisor/external-services.php',
	'providers' => $root . '/app/Advisor/Providers',
);
$check  = false;
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( '--check' === $arg ) {
		$check = true;
	} elseif ( preg_match( '/^--(readme|data|providers)=(.+)$/', $arg, $m ) ) {
		$opts[ $m[1] ] = $m[2];
	} else {
		fwrite( STDERR, "Unknown argument: $arg\n" );
		exit( 2 );
	}
}

define( 'ABSPATH', '/' );
$data = require $opts['data'];

// Provider classes: every `*_Provider.php` file of the providers folder (the base class and routers are not providers).
$classes = array();
foreach ( glob( rtrim( $opts['providers'], '/' ) . '/*_Provider.php' ) as $file ) {
	$classes[] = basename( $file, '.php' );
}
sort( $classes );
$problems = array();
foreach ( $classes as $class ) {
	if ( ! isset( $data['providers'][ $class ] ) ) {
		$problems[] = "provider class $class has no entry in external-services.php";
	}
}
foreach ( array_keys( $data['providers'] ) as $class ) {
	if ( ! in_array( $class, $classes, true ) ) {
		$problems[] = "entry $class in external-services.php has no provider class";
	}
}

$entry = static function ( $e ) {
	$out  = '= ' . $e['title'] . " =\n";
	$out .= '* What it is: ' . $e['what'] . "\n";
	$out .= '* What is sent: ' . $e['sent'] . "\n";
	$out .= '* When: ' . $e['when'] . "\n";
	if ( '' !== $e['service'] ) {
		$out .= '* Service: ' . $e['service'] . "\n";
	}
	if ( '' !== $e['terms'] || '' !== $e['privacy'] ) {
		$out .= '* Terms: ' . $e['terms'] . "\n";
		$out .= '* Privacy: ' . $e['privacy'] . "\n";
	} else {
		$out .= "* Terms and privacy: the terms and privacy policy of the service you use apply.\n";
	}
	return $out;
};

$section = "== External services ==\n\n" . trim( $data['intro'] ) . "\n\n";
foreach ( $data['providers'] as $e ) {
	if ( isset( $e['skip'] ) ) {
		continue;
	}
	$section .= $entry( $e ) . "\n";
}
foreach ( $data['services'] as $e ) {
	$section .= $entry( $e ) . "\n";
}

$readme = (string) file_get_contents( $opts['readme'] );
if ( 1 !== preg_match( '/^== External services ==\R.*?(?=^== )/ms', $readme, $m ) ) {
	fwrite( STDERR, "readme-external-services: no External services section followed by another section in {$opts['readme']}\n" );
	exit( 1 );
}

if ( $check ) {
	if ( trim( $m[0] ) !== trim( $section ) ) {
		$problems[] = 'the External services section of the readme differs from the data file (run php bin/readme-external-services.php)';
		$a          = explode( "\n", trim( $m[0] ) );
		$b          = explode( "\n", trim( $section ) );
		for ( $i = 0, $n = max( count( $a ), count( $b ) ); $i < $n; $i++ ) {
			if ( ( $a[ $i ] ?? '' ) !== ( $b[ $i ] ?? '' ) ) {
				$problems[] = 'first difference at section line ' . ( $i + 1 ) . ': readme "' . substr( $a[ $i ] ?? '', 0, 80 ) . '" / data "' . substr( $b[ $i ] ?? '', 0, 80 ) . '"';
				break;
			}
		}
	}
	if ( array() !== $problems ) {
		foreach ( $problems as $p ) {
			fwrite( STDERR, "readme-external-services: $p\n" );
		}
		exit( 1 );
	}
	echo 'readme-external-services: OK (' . count( $classes ) . " provider classes, section matches)\n";
	exit( 0 );
}

if ( array() !== $problems ) {
	foreach ( $problems as $p ) {
		fwrite( STDERR, "readme-external-services: $p\n" );
	}
	exit( 1 );
}
file_put_contents( $opts['readme'], str_replace( $m[0], $section, $readme ) );
echo "readme-external-services: section written\n";
exit( 0 );
