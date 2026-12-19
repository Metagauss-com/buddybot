<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Rest\Schema;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Status and setup routes (WP-17b): shapes, PHP-only estimate and consent preview, ui-state cap,
 * masked connections, onboarding.
 *
 * @covers-req UIX-027
 * @covers-req UIX-030
 * @covers-req UIX-033
 * @covers-req UIX-042
 * @covers-req PIP-204
 */
class StatusControllerTest extends RestTestCase {

	public function set_up() {
		parent::set_up();
		delete_transient( StatusController::INSIGHTS_KEY );
	}

	public function tear_down() {
		delete_option( 'bbai_consent' );
		delete_option( 'bbai_settings' );
		delete_option( 'bbai_budget' );
		delete_option( 'bbai_provider_keys' );
		delete_transient( StatusController::INSIGHTS_KEY );
		remove_all_filters( 'bbai_unread_count' );
		parent::tear_down();
	}

	private function consent() {
		update_option(
			'bbai_consent',
			array(
				'version'       => 1,
				'granted_gmt'   => gmdate( 'Y-m-d H:i:s' ),
				'granted_by'    => $this->admin,
				'providers'     => array( 'openai' ),
				'scopes'        => array( 'titles', 'excerpts', 'urls' ),
				'payload_level' => 'excerpts',
			)
		);
	}

	private function assert_shape( $name, array $data ) {
		$props = Schema::get( $name )['properties'];
		$this->assertNotEmpty( $props, $name );
		foreach ( array_keys( $data ) as $k ) {
			$this->assertArrayHasKey( $k, $props, "$name.$k" );
		}
	}

	public function test_each_route_answers_with_its_schema() {
		$map = array(
			'/status'          => 'Status',
			'/budget'          => 'Budget',
			'/entitlements'    => 'Entitlements',
			'/onboarding'      => 'Onboarding',
			'/consent/preview' => 'ConsentPreview',
			'/insights'        => 'Insights',
			'/dashboard'       => 'Dashboard',
			'/connections'     => 'Connections',
		);
		foreach ( $map as $path => $schema ) {
			$res = $this->req( 'GET', $path );
			$this->assertSame( 200, $res->get_status(), $path );
			$this->assert_shape( $schema, $res->get_data() );
		}
		add_filter(
			'bbai_unread_count',
			static function () {
				return 4;
			}
		);
		$status = $this->req( 'GET', '/status' )->get_data();
		$this->assertSame( 4, $status['unread_count'] );
		$this->assertArrayHasKey( 'cron_stale', $status['active_run'] );
		$this->assertSame( 7, $status['setup']['total'] );
		$budget = $this->req( 'GET', '/budget' )->get_data();
		$this->assertArrayHasKey( 'month_cap_micros', $budget['caps'] );
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertSame( '', $ent['upgrade_url'] );
		foreach ( array( 'usage', 'limits', 'week_pace' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $ent, 'no plan meters or limits (F-01)' );
		}
		$this->assertArrayNotHasKey( 'usage', $status );
		$ins = $this->req( 'GET', '/insights' )->get_data();
		$this->assertSame( array( 'close_to_page_one', 'losing_traffic', 'competing_pages', 'unmapped_with_impressions' ), array_keys( $ins['lists'] ) );
		$this->assertSame( array( 'kpis', 'opportunities', 'status' ), array_keys( $this->req( 'GET', '/dashboard' )->get_data() ) );
	}

	private function week_row( $source, $start, $clicks, $impr, $kind = 'page', $post = 5 ) {
		return array(
			'source'       => $source,
			'period_type'  => 'week',
			'period_start' => $start,
			'period_end'   => gmdate( 'Y-m-d', strtotime( $start . ' +6 days' ) ),
			'page_id'      => $post,
			'post_id'      => $post,
			'query_hash'   => 'query' === $kind ? sha1( 'q' ) : '',
			'query'        => 'query' === $kind ? 'q' : '',
			'row_kind'     => $kind,
			'clicks'       => $clicks,
			'impressions'  => $impr,
			'ctr'          => 0,
			'position'     => 5,
		);
	}

	public function test_kpis_carry_weekly_series_oldest_first_capped_at_12_per_role() {
		global $wpdb;
		$repo = new \BuddyBot\Advisor\Storage\Repository\SnapshotRepository();
		$rows = array();
		for ( $i = 0; $i < 14; $i++ ) { // 14 weeks, Mondays from 2026-01-05; only the newest 12 are kept.
			$start  = gmdate( 'Y-m-d', strtotime( '2026-01-05 +' . ( 7 * $i ) . ' days' ) );
			$rows[] = $this->week_row( 'gsc', $start, 10 + $i, 100 + $i );
			$rows[] = $this->week_row( 'gsc', $start, 1, 1, 'page', 6 ); // Second post adds up.
			$rows[] = $this->week_row( 'gsc', $start, 500, 500, 'query' ); // Query rows are not page totals.
		}
		$rows[] = $this->week_row( 'csv', '2026-01-19', 999, 999 ); // gsc wins over csv for the same week.
		$rows[] = $this->week_row( 'ga4', '2026-04-06', 777, 777 ); // Other sources are ignored.
		$repo->upsert_many( $rows );
		delete_transient( StatusController::INSIGHTS_KEY );
		$before = $wpdb->num_queries;
		$ins    = $this->req( 'GET', '/insights' )->get_data();
		$cold   = $wpdb->num_queries - $before;
		$k      = $ins['kpis'];
		$this->assertCount( 12, $k['clicks_weekly'] );
		$this->assertSame( 10 + 2 + 1, $k['clicks_weekly'][0], 'oldest of the newest 12 is week index 2 of 14; csv for the same week is ignored' );
		$this->assertSame( 10 + 13 + 1, $k['clicks_weekly'][11] );
		$this->assertSame( 100 + 2 + 1, $k['impressions_weekly'][0] );
		$this->assertSame( $k['clicks_weekly'], $this->req( 'GET', '/dashboard' )->get_data()['kpis']['clicks_weekly'] );
		$before = $wpdb->num_queries;
		$this->req( 'GET', '/insights' );
		$this->assertLessThan( $cold, $wpdb->num_queries - $before, 'the second read is served from the cache' );
		$this->assertSame( 12, count( $this->req( 'GET', '/insights' )->get_data()['kpis']['impressions_weekly'] ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/dashboard' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/dashboard' )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/dashboard', null, false )->get_status() );
	}

	/**
	 * H-03 / UIX-043: plan gating of decay and cannibalisation rows, per plan fixture.
	 */
	private function plan_fixture( $plan ) {
		$client = new \BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient(
			array(
				'plan'                 => $plan,
				'can_use_premium_code' => 'free' !== $plan,
				'license_id'           => 'free' === $plan ? 0 : 990010,
			)
		);
		$store  = new \BuddyBot\Advisor\Licensing\SnapshotStore();
		$cfg    = new \BuddyBot\Advisor\Licensing\LimitConfig();
		if ( 'free' !== $plan ) {
			( new \BuddyBot\Advisor\Licensing\FreemiusSource( $store, $client, $cfg ) )->refresh();
		}
		\BuddyBot\Advisor\Bootstrap::container()->set(
			'entitlements',
			fn() => new \BuddyBot\Advisor\Licensing\Entitlements( $store, $cfg, new \BuddyBot\Advisor\Licensing\Capability_Registry(), array( new \BuddyBot\Advisor\Licensing\FreemiusSource( $store, $client, $cfg ) ), null, null, fn() => array( null, false ) )
		);
	}

	private function seed_losing_and_competing() {
		$p1   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$p2   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$mon  = strtotime( 'monday this week 00:00:00 UTC' );
		$w0   = gmdate( 'Y-m-d', $mon - 14 * DAY_IN_SECONDS );
		$w1   = gmdate( 'Y-m-d', $mon - 42 * DAY_IN_SECONDS );
		$rows = array(
			$this->week_row( 'gsc', $w1, 10, 100, 'page', $p1 ),
			$this->week_row( 'gsc', $w0, 1, 100, 'page', $p1 ),
		);
		foreach ( array( $p1, $p2 ) as $pid ) {
			$q          = $this->week_row( 'gsc', $w0, 1, 50, 'query', $pid );
			$q['position'] = 12;
			$rows[]     = $q;
		}
		( new \BuddyBot\Advisor\Storage\Repository\SnapshotRepository() )->upsert_many( $rows );
		return array( $p1, $p2 );
	}

	public function test_h03_plan_gates_decay_and_cannibalisation_lists() {
		require_once dirname( __DIR__ ) . '/Doubles/FakeLicenseClient.php';
		$this->seed_losing_and_competing();
		$orig = \BuddyBot\Advisor\Bootstrap::container()->get( 'entitlements' );
		$seen = array();
		try {
			foreach ( array( 'free', 'plus', 'pro', 'agency' ) as $plan ) {
				add_action(
					'bbai_register_capabilities',
					function ( $reg ) {
						$reg->register( 'detector.content_decay', fn() => null );
						$reg->register( 'detector.cannibalisation', fn() => null );
					}
				);
				$this->plan_fixture( $plan );
				delete_transient( StatusController::INSIGHTS_KEY );
				$ins  = $this->req( 'GET', '/insights' )->get_data();
				$dash = $this->req( 'GET', '/dashboard' )->get_data();
				$seen[ $plan ] = array( $ins['locked'], $ins['lists'], $dash['opportunities'] );
				remove_all_actions( 'bbai_register_capabilities' );
			}
		} finally {
			\BuddyBot\Advisor\Bootstrap::container()->set( 'entitlements', fn() => $orig );
		}
		// Free (and a plan below the feature): empty rows, flagged locked, in both routes.
		foreach ( array( 'losing_traffic', 'competing_pages' ) as $name ) {
			$this->assertTrue( $seen['free'][0][ $name ], "free $name locked" );
			$this->assertSame( array(), $seen['free'][1][ $name ] );
			$this->assertSame( 0, $seen['free'][2][ $name ]['count'] );
			$this->assertTrue( $seen['free'][2][ $name ]['locked'] );
		}
		$this->assertTrue( $seen['plus'][0]['competing_pages'], 'plus has no cannibalisation' );
		$this->assertSame( array(), $seen['plus'][1]['competing_pages'] );
		// Open lists keep their shape for any plan; premium code is registered in the fixture only for the plan check.
		$this->assertArrayHasKey( 'close_to_page_one', $seen['free'][1] );
		$this->assertFalse( $seen['agency'][0]['competing_pages'] );
		$this->assertFalse( $seen['pro'][0]['competing_pages'] );
		$this->assertFalse( $seen['pro'][0]['losing_traffic'] );
		$this->assertFalse( $seen['plus'][0]['losing_traffic'] );
		$this->assertNotEmpty( $seen['plus'][1]['losing_traffic'], 'plus gets the decay rows' );
		$this->assertNotEmpty( $seen['pro'][1]['competing_pages'], 'pro gets the competing rows' );
		$this->assertNotEmpty( $seen['agency'][1]['competing_pages'] );
		$this->assertArrayNotHasKey( 'locked', $seen['free'][2]['close_to_page_one'] ?? array() );
	}

	public function test_wp21b_cli_instant_lists_follow_the_same_plan_gate_as_rest() {
		require_once dirname( __DIR__ ) . '/Doubles/FakeLicenseClient.php';
		$this->seed_losing_and_competing();
		$orig = \BuddyBot\Advisor\Bootstrap::container()->get( 'entitlements' );
		$seen = array();
		try {
			foreach ( array( 'free', 'plus', 'pro' ) as $plan ) {
				add_action(
					'bbai_register_capabilities',
					function ( $reg ) {
						$reg->register( 'detector.content_decay', fn() => null );
						$reg->register( 'detector.cannibalisation', fn() => null );
					}
				);
				$this->plan_fixture( $plan );
				$seen[ $plan ] = \BuddyBot\Advisor\Cli\Pipeline_Commands::instant_data( 10 );
				remove_all_actions( 'bbai_register_capabilities' );
			}
		} finally {
			\BuddyBot\Advisor\Bootstrap::container()->set( 'entitlements', fn() => $orig );
		}
		$this->assertSame( array( 'losing_traffic' => true, 'competing_pages' => true ), $seen['free']['locked'] );
		$this->assertSame( array(), $seen['free']['losing_traffic'] );
		$this->assertSame( array(), $seen['free']['competing_pages'] );
		$this->assertArrayHasKey( 'close_to_page_one', $seen['free'], 'open lists stay' );
		$this->assertFalse( $seen['plus']['locked']['losing_traffic'] );
		$this->assertTrue( $seen['plus']['locked']['competing_pages'], 'plus has no cannibalisation' );
		$this->assertNotEmpty( $seen['plus']['losing_traffic'] );
		$this->assertSame( array(), $seen['plus']['competing_pages'] );
		$this->assertNotEmpty( $seen['pro']['competing_pages'] );
	}

	public function test_h03_roles_still_blocked() {
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 403, $this->req( 'GET', '/insights' )->get_status(), $role );
		}
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/insights', null, false )->get_status() );
	}

	public function test_weekly_series_is_empty_without_snapshot_rows() {
		delete_transient( StatusController::INSIGHTS_KEY );
		$k = $this->req( 'GET', '/insights' )->get_data()['kpis'];
		$this->assertSame( array(), $k['clicks_weekly'] );
		$this->assertSame( array(), $k['impressions_weekly'] );
	}

	public function test_insights_rows_carry_clicks_and_potential_per_role() {
		delete_transient( StatusController::INSIGHTS_KEY );
		set_transient(
			StatusController::INSIGHTS_KEY,
			array(
				'lists'         => array(
					'close_to_page_one'         => array(
						array(
							'post_id'     => 0,
							'query'       => 'q',
							'position'    => 12.0,
							'impressions' => 100,
							'clicks'      => 2,
							'potential'   => 8,
						),
					),
					'losing_traffic'            => array(),
					'competing_pages'           => array(),
					'unmapped_with_impressions' => array(),
				),
				'kpis'          => array(),
				'generated_gmt' => '2026-01-01 00:00:00',
			),
			60
		);
		foreach ( array( '/insights', '/dashboard' ) as $route ) {
			$data = $this->req( 'GET', $route )->get_data();
			$row  = '/insights' === $route ? $data['lists']['close_to_page_one'][0] : $data['opportunities']['close_to_page_one']['top'][0];
			$this->assertSame( 2, $row['clicks'], $route );
			$this->assertSame( 8, $row['potential'], $route );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/insights' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/insights' )->get_status(), 'review cap defaults to the manage cap' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/insights', null, false )->get_status() );
		delete_transient( StatusController::INSIGHTS_KEY );
	}

	public function test_estimate_and_consent_preview_make_no_http_call_and_no_run_row() {
		$runs = new RunRepository();
		$pid  = self::factory()->post->create(
			array(
				'post_title'   => 'Widget care',
				'post_content' => 'Write to jane@example.com from 192.168.1.20 with card 4111 1111 1111 1111 please. ' . str_repeat( 'More words here. ', 40 ),
			)
		);
		NetworkGuard::reset();
		$res = $this->req( 'POST', '/estimate', array( 'quality' => 'economy' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'economy' ), array_keys( $res->get_data()['levels'] ) );
		$this->assertSame( 0, $res->get_data()['ai_calls'] );
		$this->assertSame( 400, $this->req( 'POST', '/estimate', array( 'quality' => 'ultra' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/estimate', array( 'other' => 1 ) )->get_status() );

		$prev = $this->req( 'GET', '/consent/preview' )->get_data();
		$this->assertTrue( $prev['sample'] );
		$this->assertFalse( $prev['external_request'] );
		$this->assertSame( $pid, $prev['post_id'] );
		$ex = $prev['payload']['excerpt'];
		$this->assertLessThanOrEqual( 300, mb_strlen( $ex ) );
		$this->assertStringNotContainsString( 'jane@example.com', $ex );
		$this->assertStringNotContainsString( '192.168.1.20', $ex );
		$this->assertStringNotContainsString( '4111 1111', $ex );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
		$this->assertSame( 0, $runs->count_rows() );
	}

	public function test_ui_state_merge_and_4kb_cap() {
		$this->assertSame( array( 'v' => 1 ), $this->req( 'GET', '/ui-state' )->get_data() );
		$res = $this->req( 'PUT', '/ui-state', array( 'tours' => array( 'overview' => 'done' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->req( 'PUT', '/ui-state', array( 'review' => array( 'shortcuts' => true ), 'tours' => array( 'review' => 'hidden' ) ) );
		$state = $this->req( 'GET', '/ui-state' )->get_data();
		$this->assertSame( 'done', $state['tours']['overview'] );
		$this->assertSame( 'hidden', $state['tours']['review'] );
		$this->assertTrue( $state['review']['shortcuts'] );
		$this->assertSame( 400, $this->req( 'PUT', '/ui-state', array( 'bogus' => 1 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'PUT', '/ui-state', array( 'tours' => array( 'overview' => 'maybe' ) ) )->get_status() );
		$big = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$big[ 'k' . $i ] = str_repeat( 'x', 150 );
		}
		$res = $this->req( 'PUT', '/ui-state', array( 'settings' => $big ) );
		$this->assertSame( 413, $res->get_status() );
		$this->assertSame( 'bbai_file_too_large', $this->code( $res ) );
		$this->assertArrayNotHasKey( 'settings', $this->req( 'GET', '/ui-state' )->get_data() );
		$this->assertSame( 'bbai_cookie_required', $this->code( $this->req( 'PUT', '/ui-state', array( 'v' => 1 ), false ) ) );
	}

	public function test_connections_are_masked() {
		$secrets = \BuddyBot\Advisor\Bootstrap::container()->get( 'secrets' );
		$secrets->set( 'provider:openai', 'sk-test-ABCDEFGHIJKL9876' );
		$json = wp_json_encode( $this->req( 'GET', '/connections' )->get_data() );
		$this->assertStringNotContainsString( 'ABCDEFGHIJKL', $json );
		$this->assertStringNotContainsString( 'sk-test', $json );
		$this->assertStringContainsString( '9876', $json );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_onboarding_tasks_and_locks() {
		$state = $this->req( 'GET', '/onboarding' )->get_data();
		$this->assertSame( StatusController::TASKS, array_column( $state['tasks'], 'id' ) );
		$this->assertFalse( $state['tasks'][0]['locked'] );
		$this->assertSame( 'locked_consent', $state['tasks'][1]['reason'] );
		$res = $this->req( 'POST', '/onboarding/voice', array() );
		$this->assertSame( 412, $res->get_status() );
		$this->assertSame( 'bbai_consent_required', $this->code( $res ) );

		$this->consent();
		$state = $this->req( 'POST', '/onboarding/voice', array() )->get_data();
		$this->assertTrue( $state['by_id']['voice'] );
		$state = $this->req( 'POST', '/onboarding/budget', array( 'month_cap_micros' => 7000000 ) )->get_data();
		$this->assertTrue( $state['by_id']['budget'] );
		$this->assertSame( 7000000, get_option( 'bbai_budget' )['month_cap_micros'] );
		$this->assertSame( 400, $this->req( 'POST', '/onboarding/budget', array( 'month_cap_micros' => 'lots' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/onboarding/voice', array( 'x' => 1 ) )->get_status() );
		$res = $this->req( 'POST', '/onboarding/finish', array( 'run_first' => true ) );
		$this->assertSame( 409, $res->get_status(), 'finish stays locked until Google and AI are connected' );
		$this->assertSame( 'locked_connect', $state['tasks'][6]['reason'] );
		$this->assertNotSame( 200, $this->req( 'POST', '/onboarding/consent', array() )->get_status() );
		$this->req( 'POST', '/estimate', array() );
		$this->assertTrue( $this->req( 'GET', '/onboarding' )->get_data()['by_id']['estimate'] );
	}
}
