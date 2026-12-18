<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Logging\LogPruner;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__ ) . '/Doubles/FakeWpdb.php';

/**
 * @covers-req LOG-040
 * @covers-req LOG-042
 */
class LogPrunerTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options'] = array();
		$this->saved_wpdb              = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']               = new \wpdb();
	}

	private $saved_wpdb;

	protected function tear_down() {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tear_down();
	}

	public function test_cutoffs_with_frozen_clock() {
		$now = 1800000000;
		$p   = new LogPruner( new LogRepository(), function () use ( $now ) { return $now; } );
		$c   = $p->cutoffs();
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 86400 ), $c['debug'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 14 * 86400 ), $c['info'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 30 * 86400 ), $c['warning'] );
		$this->assertSame( $c['error'], $c['critical'] );
	}

	public function test_override_clamped() {
		$GLOBALS['dpwap_test_options'][ Options::LOG_RETENTION ] = array( 'debug' => 0, 'info' => 99, 'warning' => 3, 'error' => '60' );
		$this->assertSame( array( 'debug' => 1, 'info' => 30, 'warning' => 7, 'error' => 60 ), LogPruner::retention_days() );
		$GLOBALS['dpwap_test_options'][ Options::LOG_RETENTION ] = 'junk';
		$this->assertSame( LogPruner::DEFAULT_DAYS, LogPruner::retention_days() );
	}

	public function test_time_budget_stops_and_resumes() {
		$repo = new LogRepository();
		$t    = 0.0;
		$p    = new LogPruner(
			$repo,
			null,
			function () use ( &$t ) {
				$t += 3.0;
				return $t;
			}
		);
		$r = $p->prune();
		$this->assertFalse( $r['done'] );
		$this->assertSame( 2000, $r['deleted'], 'four batches of 500 (3 s each), then the 10 s budget stops it' );
		$deletes = array_filter(
			$GLOBALS['wpdb']->queries,
			function ( $q ) {
				return 0 === strpos( $q, 'DELETE' );
			}
		);
		$this->assertCount( 4, $deletes );
		$this->assertStringContainsString( '(level = %d AND created_gmt < %s) OR', $GLOBALS['wpdb']->queries[0] );
		$this->assertSame( 5, substr_count( $GLOBALS['wpdb']->queries[0], 'level = %d' ), 'debug, info, warning, error, critical' );
	}
}
