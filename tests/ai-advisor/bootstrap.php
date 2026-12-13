<?php
/**
 * Module test bootstrap (dev only, not shipped): network guard and test autoloader.
 */

require_once __DIR__ . '/NetworkGuard.php';

spl_autoload_register(
	function ( $class ) {
		$prefix = 'DPWAP\\AIAdvisor\\Tests\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

\DPWAP\AIAdvisor\Tests\NetworkGuard::install();
