<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Checks\CronCheck;
use BuddyBot\Advisor\Health\Checks\LogFailuresCheck;
use BuddyBot\Advisor\Health\Checks\RevisionsCheck;
use BuddyBot\Advisor\Health\Checks\StorageLogCheck;
use BuddyBot\Advisor\Health\Checks\TablesCheck;
use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Counting check double.
 */
class CountingCheck implements Check {
	public $runs = 0;
	public function id(): string {
		return 'counting';
	}
	public function run(): Result {
		++$this->runs;
		return new Result( 'counting', 'ok' );
	}
}

/**
 * @covers-req LOG-080
 */
class HealthCheckTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_transients']     = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		$GLOBALS['dpwap_test_next_scheduled'] = array();
		Clock::freeze( 1800000000 );
	}

	protected function tear_down() {
		Clock::freeze( null );
		parent::tear_down();
	}

	public function test_tables_skip_and_safe_mode() {
		$this->assertSame( 'skip', ( new TablesCheck() )->run()->status );
		$GLOBALS['dpwap_test_options'][ Options::DB_VERSION ] = '2';
		$GLOBALS['dpwap_test_options'][ Options::LAST_ERROR ] = array( 'code' => 'migration_failed' );
		$r = ( new TablesCheck() )->run();
		$this->assertSame( array( 'fail', 'AI-SYS-010' ), array( $r->status, $r->code ) );
	}

	public function test_cron_states() {
		$this->assertSame( 'skip', ( new CronCheck() )->run()->status );
		$GLOBALS['dpwap_test_next_scheduled']['dpwap_ai_daily'] = 1800000000 + 600;
		$ok = ( new CronCheck( function () { return 1800000000 - 3600; } ) )->run();
		$this->assertSame( 'ok', $ok->status );
		$this->assertArrayHasKey( 'disable_wp_cron', $ok->data );
		$late = ( new CronCheck( function () { return 1800000000 - 40 * 3600; } ) )->run();
		$this->assertSame( array( 'warn', 'AI-SYS-004' ), array( $late->status, $late->code ) );
		unset( $GLOBALS['dpwap_test_next_scheduled']['dpwap_ai_daily'] );
		$this->assertSame( 'warn', ( new CronCheck( function () { return 1800000000 - 60; } ) )->run()->status );
	}

	public function test_storage_log_states() {
		$this->assertSame( 'skip', ( new StorageLogCheck() )->run()->status );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_log_file_enabled'] = true;
		$GLOBALS['dpwap_test_options'][ Options::LOG_DIR_KEY ]             = '0123456789abcdef';
		$base = sys_get_temp_dir() . '/dpwap-health-' . bin2hex( random_bytes( 4 ) );
		$r    = ( new StorageLogCheck( $base ) )->run();
		$this->assertSame( array( 'fail', 'AI-SYS-006' ), array( $r->status, $r->code ) );
		$dir = $base . '/dpwap-ai/logs-0123456789abcdef/';
		mkdir( $dir, 0755, true );
		foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $f ) {
			touch( $dir . $f );
		}
		$this->assertSame( 'ok', ( new StorageLogCheck( $base ) )->run()->status );
		unlink( $dir . 'web.config' );
		$this->assertSame( 'fail', ( new StorageLogCheck( $base ) )->run()->status );
		array_map( 'unlink', glob( $dir . '{,.}[!.]*', GLOB_BRACE ) );
		rmdir( $dir );
		rmdir( $base . '/dpwap-ai' );
		rmdir( $base );
	}

	public function test_log_failures_and_revisions() {
		$this->assertSame( 'ok', ( new LogFailuresCheck() )->run()->status );
		$GLOBALS['dpwap_test_transients'][ Options::TRANSIENT_LOG_FAILURES ] = 3;
		$r = ( new LogFailuresCheck() )->run();
		$this->assertSame( array( 'warn', 'AI-SYS-007', array( 'count' => 3 ) ), array( $r->status, $r->code, $r->data ) );
		$this->assertSame( 'warn', ( new RevisionsCheck( false ) )->run()->status );
		$this->assertSame( 'AI-APL-011', ( new RevisionsCheck( 0 ) )->run()->code );
		$this->assertSame( 'ok', ( new RevisionsCheck( 5 ) )->run()->status );
		$this->assertSame( 'ok', ( new RevisionsCheck( true ) )->run()->status );
	}

	public function test_cache_force_and_filter() {
		$c     = new CountingCheck();
		$hc    = new HealthCheck( array( $c, 'not a check' ) );
		$first = $hc->run();
		$this->assertSame( 'ok', $first['counting']->status );
		$hc->run();
		$this->assertSame( 1, $c->runs, 'cached for 5 min' );
		$hc->run( true );
		$this->assertSame( 2, $c->runs );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_health_checks'] = function ( $checks ) use ( $c ) {
			$checks[] = $c;
			return $checks;
		};
		$ids = array_map(
			function ( $x ) {
				return $x->id();
			},
			HealthCheck::default_checks()
		);
		$this->assertSame( array( 'tables', 'cron', 'storage_log', 'log_failures', 'revisions', 'email', 'counting' ), $ids );
	}

	public function test_no_secret_reads_in_health() {
		foreach ( glob( dirname( __DIR__, 3 ) . '/app/Advisor/Health/{,Checks/}*.php', GLOB_BRACE ) as $f ) {
			$src = file_get_contents( $f );
			$this->assertStringNotContainsString( 'Secret_Store', $src, $f );
			$this->assertStringNotContainsString( "'secrets'", $src, $f );
		}
	}
}
