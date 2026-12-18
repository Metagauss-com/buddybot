<?php
/**
 * Concurrency helper for BudgetConcurrencyTest (dev only, not shipped): boots WordPress on the
 * test database in its own process (own MySQL connection), then admits one paid call through the
 * real Budget_Gate (lock + guard + reservation + confirmation). Prints one JSON line.
 * Env: WP_PHPUNIT__TESTS_CONFIG, DPWAP_RUN, DPWAP_JOB, DPWAP_COST, DPWAP_START (unix float barrier).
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

use BuddyBot\Advisor\Providers\Budget_Gate;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

$cost   = (int) getenv( 'DPWAP_COST' );
$repo   = new LedgerRepository();
$cat    = new Catalogue();
$gate   = new Budget_Gate( new Budget_Guard( $repo, $cat ), new Ledger_Writer( $repo, $cat ), new Budget_Lock() );
$model  = $cat->model( 'anthropic', 'claude-haiku-5-5' );
$req    = Request::from_array(
	array(
		'run_id' => (int) getenv( 'DPWAP_RUN' ),
		'job_id' => (int) getenv( 'DPWAP_JOB' ),
		'stage'  => 'digest',
		'tier'   => 'triage',
	)
);
$est    = function () use ( $cost ) {
	$e                  = new Cost_Estimate();
	$e->model           = 'claude-haiku-5-5';
	$e->low_micros      = $cost;
	$e->expected_micros = $cost;
	$e->max_micros      = $cost;
	$e->tokens_in       = 100;
	$e->tokens_out      = 10;
	return $e;
};
$start  = (float) getenv( 'DPWAP_START' );
$wait   = (int) max( 0, ( $start - microtime( true ) ) * 1000000 );
if ( $wait > 0 && $wait < 10000000 ) {
	usleep( $wait );
}
$out    = $gate->admit( $req, $model, 'anthropic', $est );
$err    = $out['error'];
echo wp_json_encode(
	array(
		'reservation' => $out['reservation'],
		'error'       => null === $err ? '' : $err->get_error_code(),
		'raw'         => null === $err ? '' : (string) ( $err->get_error_data()['raw_code'] ?? '' ),
	)
), "\n";
