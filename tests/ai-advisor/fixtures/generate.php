<?php
/**
 * CLI: php tests/ai-advisor/fixtures/generate.php --seed=42 --posts=30 [--out=DIR]
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

require __DIR__ . '/FixtureGenerator.php';

$opts  = getopt( '', array( 'seed:', 'posts:', 'out:' ) );
$seed  = isset( $opts['seed'] ) ? (int) $opts['seed'] : 42;
$posts = isset( $opts['posts'] ) ? (int) $opts['posts'] : 30;
$dir   = isset( $opts['out'] ) ? rtrim( $opts['out'], '/' ) : __DIR__ . '/generated';

if ( ! is_dir( $dir ) && ! mkdir( $dir, 0777, true ) ) {
	fwrite( STDERR, "Cannot create $dir\n" );
	exit( 1 );
}

$file = sprintf( '%s/site-seed%d-posts%d.json', $dir, $seed, $posts );
file_put_contents( $file, json_encode( \BuddyBot\Advisor\Tests\Fixtures\FixtureGenerator::site( $seed, $posts ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
echo $file . "\n";
