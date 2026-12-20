<?php
/**
 * PHP 8.2 compatibility check of the plugin tree (dev only, not shipped; WP-21d audit F-06, WP-21f).
 *
 * php bin/check-php82.php [<plugin-root>]
 *
 * Reads every PHP file of buddybot.php, uninstall.php and app/Advisor (skipping the vendored Freemius SDK and
 * the JS tree) with bin/lib/Php82Check.php. Prints file:line: rule for each finding. Exit 0 only when none.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 2 );
}
if ( PHP_VERSION_ID < 80100 ) {
	fwrite( STDERR, "check-php82: run it with PHP 8.1 or newer (it reads the PHP 8 token stream)\n" );
	exit( 2 );
}
require __DIR__ . '/lib/Php82Check.php';

$root  = rtrim( isset( $argv[1] ) ? (string) realpath( $argv[1] ) : dirname( __DIR__ ), '/' );
$files = array_merge( glob( $root . '/*.php' ) ?: array(), array() );
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/app', FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
	$p = $f->getPathname();
	if ( $f->isFile() && 'php' === $f->getExtension() && false === strpos( $p, '/Licensing/freemius/' ) && false === strpos( $p, '/assets/' ) && false === strpos( $p, '/node_modules/' ) ) {
		$files[] = $p;
	}
}
sort( $files );
$bad = 0;
foreach ( $files as $file ) {
	foreach ( Php82Check::check_file( $file ) as $finding ) {
		++$bad;
		echo substr( $file, strlen( $root ) + 1 ) . ':' . $finding['line'] . ': ' . $finding['rule'] . "\n";
	}
}
echo 'check-php82: ' . count( $files ) . ' file(s), ' . $bad . " finding(s)\n";
exit( 0 === $bad ? 0 : 1 );
