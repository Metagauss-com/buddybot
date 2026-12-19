<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * Log and ledger routes (WP-17c).
 *
 * @covers-req LOG-042
 * @covers-req LOG-063
 * @covers-req JOB-416
 */
class LogsControllerTest extends RestTestCase {

	private function seed( array $row ): int {
		return ( new LogRepository() )->insert(
			$row + array(
				'created_gmt' => Clock::now_gmt(),
				'level'       => LogRepository::LEVELS['warning'],
				'channel'     => 'runner',
				'code'        => 'AI-SYS-003',
				'message'     => 'plain',
				'context'     => array(),
				'request_id'  => '',
			)
		);
	}

	public function tear_down() {
		delete_option( Options::DEBUG_UNTIL );
		parent::tear_down();
	}

	public function test_filters_detail_and_redaction() {
		$a = $this->seed( array( 'channel' => 'google', 'message' => 'Google down' ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['error'], 'channel' => 'provider', 'code' => 'AI-SYS-007', 'message' => 'key sk-abcdefghijklmnopqrstuvwxyz0123456789 leaked', 'context' => array( 'api_key' => 'sk-abcdefghijklmnopqrstuvwxyz0123456789' ) ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['info'], 'channel' => 'runner', 'code' => '', 'message' => 'info line', 'run_id' => 7 ) );

		$res = $this->req( 'GET', '/logs', null, false );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '3', $res->get_headers()['X-WP-Total'] );
		$body = wp_json_encode( $res->get_data() );
		$this->assertStringNotContainsString( 'sk-abcdefghijklmnop', $body, 'redaction holds' );

		$this->assertCount( 1, $this->req( 'GET', '/logs', null, false, array( 'channel' => 'google' ) )->get_data() );
		$this->assertCount( 1, $this->req( 'GET', '/logs', null, false, array( 'level' => 'error' ) )->get_data() );
		$this->assertCount( 2, $this->req( 'GET', '/logs', null, false, array( 'level' => 'warning' ) )->get_data() );
		$this->assertCount( 1, $this->req( 'GET', '/logs', null, false, array( 'code' => 'AI-SYS-007' ) )->get_data() );
		$this->assertCount( 1, $this->req( 'GET', '/logs', null, false, array( 'run_id' => 7 ) )->get_data() );
		$this->assertCount( 1, $this->req( 'GET', '/logs', null, false, array( 'search' => 'Google' ) )->get_data() );
		$this->assertCount( 0, $this->req( 'GET', '/logs', null, false, array( 'to' => '2000-01-01' ) )->get_data() );

		$one = $this->req( 'GET', '/logs/' . $a, null, false );
		$this->assertSame( 200, $one->get_status() );
		$this->assertNotSame( '', $one->get_data()['admin_message'] );
		$this->assertNotSame( '', $one->get_data()['fix_action'] );
		$this->assertSame( 404, $this->req( 'GET', '/logs/999999', null, false )->get_status() );
	}

	public function test_level_counts_ignore_the_level_filter_and_follow_other_filters() {
		$this->seed( array( 'level' => LogRepository::LEVELS['critical'], 'run_id' => 7, 'message' => 'boom' ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['error'], 'run_id' => 7 ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['warning'], 'run_id' => 7 ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['info'], 'run_id' => 7 ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['info'], 'run_id' => 8 ) );
		$this->seed( array( 'level' => LogRepository::LEVELS['debug'], 'run_id' => 8 ) );
		$counts = static function ( $res ) {
			return json_decode( $res->get_headers()['X-BBAI-Log-Counts'], true );
		};
		$all = array( 'error' => 2, 'warning' => 1, 'info' => 2, 'debug' => 1 );
		$this->assertSame( $all, $counts( $this->req( 'GET', '/logs', null, false ) ) );
		$res = $this->req( 'GET', '/logs', null, false, array( 'level' => 'error' ) );
		$this->assertCount( 2, $res->get_data(), 'rows follow the level filter' );
		$this->assertSame( $all, $counts( $res ), 'counts do not' );
		$this->assertSame( array( 'error' => 2, 'warning' => 1, 'info' => 1, 'debug' => 0 ), $counts( $this->req( 'GET', '/logs', null, false, array( 'run_id' => 7, 'level' => 'warning' ) ) ) );
		$this->assertSame( array( 'error' => 1, 'warning' => 0, 'info' => 0, 'debug' => 0 ), $counts( $this->req( 'GET', '/logs', null, false, array( 'search' => 'boom' ) ) ) );
		$this->assertSame( array( 'error' => 0, 'warning' => 0, 'info' => 0, 'debug' => 0 ), $counts( $this->req( 'GET', '/logs', null, false, array( 'to' => '2000-01-01' ) ) ) );
	}

	public function test_level_counts_per_role_and_anonymous() {
		$this->seed( array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $this->req( 'GET', '/logs', null, false );
		$this->assertSame( 403, $res->get_status() );
		$this->assertArrayNotHasKey( 'X-BBAI-Log-Counts', $res->get_headers() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$res = $this->req( 'GET', '/logs', null, false );
		$this->assertSame( 403, $res->get_status() );
		$this->assertArrayNotHasKey( 'X-BBAI-Log-Counts', $res->get_headers() );
		wp_set_current_user( 0 );
		$res = $this->req( 'GET', '/logs', null, false );
		$this->assertSame( 401, $res->get_status() );
		$this->assertArrayNotHasKey( 'X-BBAI-Log-Counts', $res->get_headers() );
		wp_set_current_user( $this->admin );
		$this->assertSame( 200, $this->req( 'GET', '/logs', null, false )->get_status() );
	}

	public function test_level_counts_cost_one_extra_query() {
		$this->seed( array() );
		$this->req( 'GET', '/logs', null, false ); // Warm caches.
		$sql = array();
		$cb  = static function ( $q ) use ( &$sql ) {
			$sql[] = $q;
			return $q;
		};
		add_filter( 'query', $cb );
		$this->req( 'GET', '/logs', null, false );
		remove_filter( 'query', $cb );
		$grouped = array_filter( $sql, static fn( $q ) => false !== strpos( $q, 'GROUP BY level' ) );
		$this->assertCount( 1, $grouped, 'one grouped query' );
	}

	public function test_purge_needs_confirm() {
		$this->seed( array( 'created_gmt' => Clock::now_gmt( -40 * DAY_IN_SECONDS ) ) );
		$this->seed( array() );
		$this->assertSame( 428, $this->req( 'DELETE', '/logs', array() )->get_status() );
		$this->assertSame( 400, $this->req( 'DELETE', '/logs', array( 'confirm' => true, 'older_than_days' => 0 ) )->get_status() );
		$res = $this->req( 'DELETE', '/logs', array( 'confirm' => true, 'older_than_days' => 30 ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1, $res->get_data()['deleted'] );
		$res = $this->req( 'DELETE', '/logs', array( 'confirm' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1, ( new LogRepository() )->count_rows(), 'clear keeps one "Logs cleared" row' );
	}

	/**
	 * H-49: the count behind "Delete old entries" uses the delete's own condition, so rows older
	 * than the viewer window (hidden from GET /logs) are counted and then really deleted.
	 */
	public function test_h49_older_count_matches_the_delete_including_rows_hidden_from_the_viewer() {
		$this->seed( array( 'created_gmt' => Clock::now_gmt( -90 * DAY_IN_SECONDS ) ) );
		$this->seed( array( 'created_gmt' => Clock::now_gmt( -45 * DAY_IN_SECONDS ), 'level' => LogRepository::LEVELS['error'] ) );
		$this->seed( array( 'created_gmt' => Clock::now_gmt( -10 * DAY_IN_SECONDS ) ) );
		$this->seed( array() );
		$viewer = $this->req( 'GET', '/logs', null, false );
		$this->assertSame( '2', $viewer->get_headers()['X-WP-Total'], 'the viewer hides rows past the retention window' );
		$this->assertSame( 3, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 7 ) )->get_data()['count'] );
		$this->assertSame( 2, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 30 ) )->get_data()['count'] );
		$this->assertSame( 1, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 60 ) )->get_data()['count'] );
		$this->assertSame( 0, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 365 ) )->get_data()['count'] );
		$res = $this->req( 'DELETE', '/logs', array( 'confirm' => true, 'older_than_days' => 30 ) );
		$this->assertSame( 2, $res->get_data()['deleted'], 'deletes what the count promised' );
		$this->assertSame( 0, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 30 ) )->get_data()['count'] );
	}

	public function test_h49_older_route_validates_days_and_is_manage_only() {
		$this->assertSame( 400, $this->req( 'GET', '/logs/older', null, false )->get_status(), 'days is required' );
		$this->assertSame( 400, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 0 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 5000 ) )->get_status() );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		$this->assertSame( 403, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 7 ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/logs/older', null, false, array( 'days' => 7 ) )->get_status() );
		wp_set_current_user( $this->admin );
	}

	public function test_h49_older_count_costs_one_count_query() {
		$this->seed( array() );
		$this->req( 'GET', '/logs/older', null, false, array( 'days' => 7 ) ); // Warm caches.
		$sql = array();
		$cb  = static function ( $q ) use ( &$sql ) {
			$sql[] = $q;
			return $q;
		};
		add_filter( 'query', $cb );
		$this->req( 'GET', '/logs/older', null, false, array( 'days' => 7 ) );
		remove_filter( 'query', $cb );
		$counts = array_filter( $sql, static fn( $q ) => false !== stripos( $q, 'COUNT(*)' ) );
		$this->assertCount( 1, $counts );
		$this->assertLessThanOrEqual( 3, count( $sql ), 'route total: one count plus the limiter' );
	}

	public function test_debug_window_auto_expiry() {
		$res = $this->req( 'POST', '/logs/debug', array( 'duration' => '1h' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( Clock::now() + 3600, $res->get_data()['until'] );
		$this->assertTrue( DebugWindow::active() );
		$this->clock->advance( 3601 );
		$this->assertFalse( DebugWindow::active(), 'expires by itself' );
		$this->assertSame( 400, $this->req( 'POST', '/logs/debug', array( 'duration' => '7d' ) )->get_status() );
		$this->req( 'POST', '/logs/debug', array( 'duration' => '15m' ) );
		$this->assertSame( 0, $this->req( 'POST', '/logs/debug', array( 'duration' => 'off' ) )->get_data()['until'] );
		$this->assertFalse( DebugWindow::active() );
	}

	public function test_client_log_cap_and_redaction() {
		$this->assertSame( 400, $this->req( 'POST', '/logs/client', array( 'message' => str_repeat( 'a', 301 ), 'screen' => 'review' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/logs/client', array( 'message' => 'x', 'screen' => 'review', 'stack' => 'y' ) )->get_status() );
		$res = $this->req( 'POST', '/logs/client', array( 'message' => "Failed with sk-abcdefghijklmnopqrstuvwxyz0123456789\n at foo (bar.js:1)", 'screen' => 'review', 'code' => 'AI-SYS-099' ) );
		$this->assertSame( 201, $res->get_status() );
		$rows = ( new LogRepository() )->search( array( 'channel' => 'rest', 'search' => 'Admin screen error' ), 10, 0 );
		$this->assertCount( 1, $rows );
		$this->assertStringNotContainsString( 'sk-abcdefghijklmnop', $rows[0]['message'] );
		$this->assertStringNotContainsString( 'bar.js', $rows[0]['message'], 'no stack text' );
		$this->assertSame( $this->admin, (int) $rows[0]['context']['user_id'] );
	}

	public function test_ledger_groups() {
		$repo = new LedgerRepository();
		$id   = $repo->reserve(
			array(
				'run_id'      => 3,
				'usage_date'  => gmdate( 'Y-m-d', Clock::now() ),
				'provider'    => 'openai',
				'model'       => 'gpt-x',
				'purpose'     => 'plan',
				'unit'        => 'usd_micros',
				'cost_micros' => 1500,
			)
		);
		$this->assertGreaterThan( 0, $id );
		foreach ( array( 'day', 'run', 'model' ) as $g ) {
			$res = $this->req( 'GET', '/ledger', null, false, array( 'group_by' => $g ) );
			$this->assertSame( 200, $res->get_status(), $g );
			$this->assertCount( 1, $res->get_data()['rows'], $g );
			$this->assertSame( 1500, $res->get_data()['rows'][0]['cost_micros'], $g );
		}
		$this->assertSame( '3', $this->req( 'GET', '/ledger', null, false, array( 'group_by' => 'run' ) )->get_data()['rows'][0]['key'] );
		$this->assertSame( 400, $this->req( 'GET', '/ledger', null, false, array( 'group_by' => 'user' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'GET', '/ledger', null, false, array( 'from' => 'yesterday' ) )->get_status() );
	}
}
