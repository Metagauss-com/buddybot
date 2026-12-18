<?php
/**
 * Concurrency helper for LockRaceTest and RunnerConcurrencyTest (dev only, not shipped): boots
 * WordPress on the test database in its own process, waits for a shared start time, then either
 * tries a named lock (BBAI_MODE=lock) or runs one admin step tick (BBAI_MODE=tick). Prints one
 * JSON line. Env: WP_PHPUNIT__TESTS_CONFIG, BBAI_MODE, BBAI_LOCK, BBAI_TTL, BBAI_START,
 * BBAI_HOLD_MS (tick mode: fake handler latency while holding the runner lock).
 */

error_reporting( E_ALL );
ini_set( 'display_errors', 'stderr' );

define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']   = 'example.org';
$_SERVER['SERVER_NAME'] = 'example.org';
$_SERVER['REQUEST_URI'] = '/';
require getenv( 'WP_PHPUNIT__TESTS_CONFIG' );
require ABSPATH . 'wp-settings.php';

$root = dirname( __DIR__, 3 );
require_once $root . '/app/Advisor/Autoloader.php';
\BuddyBot\Advisor\Autoloader::register( $root . '/app/Advisor' );

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

$start = (float) getenv( 'BBAI_START' );
$wait  = (int) max( 0, ( $start - microtime( true ) ) * 1000000 );
if ( $wait > 0 && $wait < 10000000 ) {
	usleep( $wait );
}
$mode = (string) getenv( 'BBAI_MODE' );
if ( 'tick' === $mode ) {
	$lock = new Lock( new LockRepository() );
	$h    = $lock->try_acquire( 'runner', 60 );
	if ( null === $h ) {
		echo wp_json_encode( array( 'status' => 'locked' ) ), "\n";
		exit;
	}
	usleep( (int) getenv( 'BBAI_HOLD_MS' ) * 1000 );
	$lock->release( $h );
	echo wp_json_encode( array( 'status' => 'ran' ) ), "\n";
	exit;
}
$lock = new Lock( new LockRepository() );
$h    = $lock->try_acquire( (string) getenv( 'BBAI_LOCK' ), (int) getenv( 'BBAI_TTL' ) );
echo wp_json_encode( array( 'owner' => null === $h ? '' : $h->owner() ) ), "\n";
