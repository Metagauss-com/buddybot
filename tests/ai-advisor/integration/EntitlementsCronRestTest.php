<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Licensing\UsageRepository;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient;

require_once dirname( __DIR__ ) . '/Doubles/FakeLicenseClient.php';

/**
 * Plan resolution inside cron and REST with the licence client throwing (AC-11-C), real rows for the
 * throttle (AC-11-B), container wiring and the plan CLI bodies.
 *
 * @covers-req LIC-035
 * @covers-req LIC-051
 * @covers-req LIC-064
 * @covers-req LIC-065
 * @covers-req AC-11-B
 * @covers-req AC-11-C
 */
class EntitlementsCronRestTest extends RealTablesTestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::T0 );
	}

	private function ent( FakeLicenseClient $client ): Entitlements {
		$store = new SnapshotStore();
		$cfg   = new LimitConfig();
		return new Entitlements( $store, $cfg, new UsageRepository( new SuggestionRepository(), new RunRepository() ), new Capability_Registry(), array( new FreemiusSource( $store, $client, $cfg ) ), null, null, fn() => array( null, false ) );
	}

	private function seed_pro(): void {
		$ok = ( new FreemiusSource( new SnapshotStore(), new FakeLicenseClient( array( 'plan' => 'pro', 'can_use_premium_code' => true, 'license_id' => 990004 ) ) ) )->refresh();
		$this->assertIsArray( $ok );
	}

	public function test_cron_and_rest_resolve_with_throwing_client() {
		$this->seed_pro();
		$hits = 0;
		$cb   = function ( $pre ) use ( &$hits ) {
			++$hits;
			return $pre;
		};
		add_filter( 'pre_http_request', $cb );
		Clock::freeze( self::T0 + 2 * DAY_IN_SECONDS ); // Stale, within grace.
		$throwing = new FakeLicenseClient( array(), 'throw' );
		add_filter( 'wp_doing_cron', '__return_true' );
		$e = $this->ent( $throwing );
		$e->refresh();
		$this->assertSame( 'pro', $e->plan_key() );
		$this->assertTrue( $e->snapshot()['refresh_due'] );
		remove_filter( 'wp_doing_cron', '__return_true' );

		$e = null;
		add_action(
			'rest_api_init',
			function () use ( $throwing, &$e ) {
				$e = $this->ent( $throwing );
				$e->refresh();
			}
		);
		do_action( 'rest_api_init' );
		$this->assertSame( 'pro', $e->plan_key() );

		Clock::freeze( self::T0 + SnapshotStore::GRACE_SECONDS );
		$this->assertSame( 'free', $this->ent( $throwing )->plan_key(), 'past grace: free, never disabled' );
		$this->assertSame( 0, $hits );
		remove_filter( 'pre_http_request', $cb );
	}

	public function test_real_rows_free_month_and_regenerations() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$repo = new SuggestionRepository();
		$e    = $this->ent( new FakeLicenseClient() );
		for ( $i = 0; $i < 9; $i++ ) {
			$repo->insert( array( 'run_id' => 1, 'plan_item_key' => 'a' . $i, 'type' => 'edit_existing', 'origin' => 0 === $i ? 'regenerate' : 'generation', 'created_gmt' => '2026-12-31 23:30:00' ) ); // Jan 1 local.
		}
		$repo->insert( array( 'run_id' => 1, 'plan_item_key' => 'm', 'type' => 'manual_task', 'created_gmt' => '2026-12-31 23:30:00' ) );
		$repo->insert( array( 'run_id' => 1, 'plan_item_key' => 'f', 'type' => 'edit_existing', 'status' => 'failed', 'created_gmt' => '2026-12-31 23:30:00' ) );
		$this->assertSame( 9, $e->usage( 'suggestions' )->used() );
		$this->assertTrue( $e->usage( 'suggestions' )->crossed_80() );
		update_option( 'timezone_string', '' );
	}

	public function test_container_and_cli_bodies() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'cli' );
		$c = Bootstrap::container();
		$this->assertNull( $c->get( 'license.client' ) );
		$this->assertInstanceOf( Entitlements::class, $c->get( 'entitlements' ) );
		$this->assertSame( 'free', Commands::plan_data()['plan'] );
		$this->assertSame( 'default', Commands::plan_data()['source']['type'] );
		$this->assertSame( 10, Commands::plan_limits_data( '' )['limits']['suggestions_per_month'] );
		$this->assertSame( 250, Commands::plan_limits_data( 'agency' )['limits']['new_posts_per_month'] );
		$this->assertNull( Commands::plan_limits_data( 'enterprise' ) );
		$this->assertSame( array( 'suggestions', 'new_posts', 'runs' ), array_keys( Commands::plan_usage_data() ) );
		$d = Commands::plan_reserve_data( 'suggestions', 5, 2 );
		$this->assertSame( 3, $d['granted'] );
		$this->assertSame( 'license client unavailable', Commands::plan_refresh_data() );
		$this->assertFalse( get_option( 'dpwap_ai_plan_snapshot' ) );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
	}
}
