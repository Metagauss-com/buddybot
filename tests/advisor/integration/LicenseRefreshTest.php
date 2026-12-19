<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Licensing\FreemiusSdk;
use BuddyBot\Advisor\Licensing\FreemiusClient;
use BuddyBot\Advisor\Licensing\Refresh;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\FakeFreemiusSdk;

require_once dirname( __DIR__ ) . '/Doubles/FakeFreemiusSdk.php';

/**
 * Snapshot refresh from the SDK (WP-20a): SDK events, daily `license` task, CLI, plan change toast,
 * trial notices (`trial_ending`, AI-LIC-003, no email), `/entitlements` additive keys, and cron/REST
 * resolution with the SDK throwing (AC-11-C).
 *
 * @covers-req LIC-043
 * @covers-req LIC-044
 * @covers-req LIC-070
 * @covers-req LIC-091
 * @covers-req NTF-002
 * @covers-req AC-11-C
 */
class LicenseRefreshTest extends RestTestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	/** @var FakeFreemiusSdk */
	private $sdk;

	/** @var int */
	private $mails = 0;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( $this->admin );
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::T0 );
		$this->sdk   = new FakeFreemiusSdk( 'anonymous' );
		$this->mails = 0;
		add_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		FreemiusClient::reset_for_tests();
		FreemiusSdk::reset_for_tests();
		FreemiusSdk::set_factory_for_tests( fn() => $this->sdk );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		FreemiusSdk::set_factory_for_tests( null );
		FreemiusSdk::reset_for_tests();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		delete_option( 'bbai_plan_snapshot' );
		delete_option( Refresh::TRIAL_OPTION );
		delete_option( Refresh::TOAST_OPTION );
		parent::tear_down();
	}

	public function count_mail( $pre ) {
		++$this->mails;
		return true;
	}

	private function open_trial_rows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bbai_notices WHERE type = %s AND dismissed_gmt IS NULL ORDER BY id", 'trial_ending' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
	}

	public function test_sdk_event_daily_task_cli_and_toast() {
		$this->assertArrayHasKey( 'after_license_change', $this->sdk->actions );
		$this->assertSame( Refresh::EVENTS, array_keys( $this->sdk->actions ) );
		$changes = array();
		add_action(
			'bbai_plan_changed',
			function ( $old, $new ) use ( &$changes ) {
				$changes[] = array( $old, $new );
			},
			20,
			2
		);
		$this->sdk->state = 'pro';
		$this->sdk->fire( 'after_license_change' );
		$this->assertSame( 'pro', ( new SnapshotStore() )->get()['plan'] );
		$this->assertSame( array( array( 'free', 'pro' ) ), $changes );
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertSame( 'pro', $ent['plan'] );
		$this->assertSame( array( 'plan' => 'pro', 'message' => 'Plan updated to BuddyBot Pro' ), $ent['plan_toast'] );
		$this->assertFalse( $ent['premium_missing'] );

		$this->sdk->state = 'agency';
		$tasks            = apply_filters( 'bbai_daily_tasks', array() );
		$this->assertArrayHasKey( 'license', $tasks );
		$this->assertSame( 'plan: agency', call_user_func( $tasks['license'] ) );
		$this->sdk->state = 'plus';
		$this->assertSame( 'plan: plus', Commands::plan_refresh_data(), 'CLI uses the same path' );
		Clock::freeze( self::T0 + DAY_IN_SECONDS + 1 );
		$this->assertNull( $this->req( 'GET', '/entitlements' )->get_data()['plan_toast'], 'toast lasts 24 h' );
	}

	public function test_trial_ending_once_then_ai_lic_003_without_email() {
		$this->sdk->state      = 'trial_active';
		$this->sdk->trial_ends = gmdate( 'Y-m-d H:i:s', self::T0 + 3 * DAY_IN_SECONDS );
		$this->assertSame( 'plan: pro', Refresh::run() );
		$this->assertSame( array(), $this->open_trial_rows(), 'more than 2 days left: nothing' );
		Clock::freeze( self::T0 + 2 * DAY_IN_SECONDS );
		Refresh::run();
		Refresh::run();
		$rows = $this->open_trial_rows();
		$this->assertCount( 1, $rows, 'raised once, deduped' );
		$this->assertSame( 'info', $rows[0]['level'] );
		$this->assertSame( 1, (int) $rows[0]['occurrences'] );
		$this->assertStringStartsWith( 'trial:', $rows[0]['dedupe_key'] );
		$this->assertSame( Types::EMAIL_NONE, Types::email_class( 'trial_ending' ) );

		$this->sdk->state = 'trial_ended';
		Clock::freeze( self::T0 + 3 * DAY_IN_SECONDS + 1 );
		$this->assertSame( 'plan: free', Refresh::run() );
		$rows = $this->open_trial_rows();
		$this->assertCount( 1, $rows, 'ending notice resolved, ended notice raised' );
		$this->assertSame( 'AI-LIC-003', $rows[0]['code'] );
		$this->assertStringContainsString( 'BuddyBot continues with the free plan allowances', $rows[0]['body'] );
		Refresh::run();
		$this->assertCount( 1, $this->open_trial_rows(), 'AI-LIC-003 once' );
		$this->assertSame( 0, $this->mails, 'no email for either (LIC-091)' );
	}

	public function test_trial_converted_raises_nothing_on_expiry() {
		$this->sdk->state      = 'trial_active';
		$this->sdk->trial_ends = gmdate( 'Y-m-d H:i:s', self::T0 + DAY_IN_SECONDS );
		Refresh::run();
		$this->assertCount( 1, $this->open_trial_rows() );
		$this->sdk->state = 'pro';
		Clock::freeze( self::T0 + 2 * DAY_IN_SECONDS );
		$this->assertSame( 'plan: pro', Refresh::run() );
		$this->assertSame( array(), $this->open_trial_rows() );
	}

	public function test_premium_missing_only_for_paid_without_premium_code() {
		foreach ( array( 'anonymous' => false, 'free' => false, 'pro' => false, 'trial_active' => false, 'paid_without_premium_code' => true ) as $state => $want ) {
			$this->sdk->state = $state;
			$this->assertSame( $want, $this->req( 'GET', '/entitlements' )->get_data()['premium_missing'], $state );
		}
		$this->sdk->state = 'paid_without_premium_code';
		Refresh::run();
		$this->assertSame( 'free', ( new SnapshotStore() )->get()['plan'], 'resolver: plan flag AND premium code (D-127)' );
		FreemiusSdk::set_factory_for_tests( null );
		FreemiusSdk::reset_for_tests();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertFalse( $ent['premium_missing'] );
		$this->assertSame( '', $ent['upgrade_url'], 'no SDK: empty upgrade URL' );
	}

	public function test_cron_and_rest_resolve_with_sdk_throwing() {
		$this->sdk->state = 'pro';
		Refresh::run();
		$this->sdk->state = 'throws';
		Clock::freeze( self::T0 + 2 * DAY_IN_SECONDS );
		add_filter( 'wp_doing_cron', '__return_true' );
		$tasks = apply_filters( 'bbai_daily_tasks', array() );
		$this->assertSame( 'plan: pro', call_user_func( $tasks['license'] ) );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 'pro', $this->req( 'GET', '/entitlements' )->get_data()['plan'] );
		$this->assertFalse( $this->req( 'GET', '/entitlements' )->get_data()['premium_missing'] );
		Clock::freeze( self::T0 + SnapshotStore::GRACE_SECONDS + 1 );
		Bootstrap::container()->get( 'entitlements' )->reset_cache();
		$this->assertSame( 'free', $this->req( 'GET', '/entitlements' )->get_data()['plan'], 'past grace: free' );
	}
}
