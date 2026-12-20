<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Licensing\FreemiusClient;
use BuddyBot\Advisor\Licensing\FreemiusSdk;
use BuddyBot\Advisor\Licensing\Plans_Payload;
use BuddyBot\Advisor\Licensing\Refresh;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\FakeFreemiusSdk;

require_once dirname( __DIR__ ) . '/Doubles/FakeFreemiusSdk.php';
require_once __DIR__ . '/RestTestCase.php';

/**
 * Plans payload and licence refresh route (WP-20c): `plans[]`, trial, account link, masked key,
 * POST /entitlements/refresh guards, the once-per-user plan toast.
 *
 * @covers-req LIC-042
 * @covers-req LIC-043
 * @covers-req LIC-044
 * @covers-req LIC-070
 * @covers-req LIC-083
 */
class PlansRouteTest extends RestTestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	/** @var FakeFreemiusSdk */
	private $sdk;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( $this->admin );
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::T0 );
		$this->sdk = new FakeFreemiusSdk( 'free' );
		FreemiusClient::reset_for_tests();
		FreemiusSdk::reset_for_tests();
		FreemiusSdk::set_factory_for_tests( fn() => $this->sdk );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
	}

	public function tear_down() {
		FreemiusSdk::set_factory_for_tests( null );
		FreemiusSdk::reset_for_tests();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		delete_option( 'bbai_plan_snapshot' );
		delete_option( Refresh::TOAST_OPTION );
		parent::tear_down();
	}

	public function test_plans_come_from_plans_php_without_ids_or_prices() {
		$ent   = $this->req( 'GET', '/entitlements' )->get_data();
		$plans = $ent['plans'];
		$this->assertSame( array( 'free', 'plus', 'pro', 'agency' ), array_column( $plans, 'plan' ) );
		$this->assertSame( array( 'BuddyBot Free', 'BuddyBot Plus', 'BuddyBot Pro', 'BuddyBot Agency' ), array_column( $plans, 'label' ) );
		$this->assertSame( array( true, false, false, false ), array_column( $plans, 'current' ) );
		foreach ( $plans as $p ) {
			foreach ( array( 'suggestions_per_month', 'new_posts_per_month', 'scheduled_min_interval_hours', 'providers_connected', 'history_retention_days' ) as $gone ) {
				$this->assertArrayNotHasKey( $gone, $p, 'no numeric caps in the plan rows (F-01)' );
			}
		}
		$this->assertSame( array( 'basic', 'full', 'full', 'full' ), array_column( $plans, 'impact_estimates' ) );
		$this->assertFalse( $plans[0]['extras']['multi_provider'] );
		$this->assertTrue( $plans[2]['extras']['multi_provider'] );
		$this->assertFalse( $plans[2]['extras']['white_label'] );
		$this->assertTrue( $plans[3]['extras']['white_label'] );
		$this->assertSame( array( 'content_decay' => false, 'cannibalisation' => false, 'yoy' => false ), $plans[0]['detectors'] );
		$this->assertTrue( $plans[2]['detectors']['yoy'] );
		foreach ( array( 'limits', 'usage', 'week_pace' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $ent );
		}
		$json = wp_json_encode( $ent );
		$this->assertSame( 0, preg_match( '/\b(?:86342|86347|86349|86351)\b/', $json ), 'no plan ids' );
		$this->assertFalse( Plans_Payload::PRICES_APPROVED );
		foreach ( $plans as $p ) {
			$this->assertNull( $p['price_usd_year'], 'no price before the owner approves display prices' );
		}
	}

	public function test_trial_wording_stays_off_while_the_guard_is_false() {
		$this->assertFalse( Plans_Payload::TRIAL_APPROVED, 'trial wording needs Manvir approval' );
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertTrue( $this->sdk->has_trial_plan() && ! $this->sdk->is_trial_utilized(), 'the SDK would offer a trial' );
		$this->assertFalse( $ent['trial']['available'] );
		$this->assertSame( '', $ent['trial']['url'] );
		$this->assertSame( '', $ent['trial']['label'] );
		$this->assertSame( '', $ent['trial']['note'] );
		$this->assertStringNotContainsString( 'trial', strtolower( $ent['trial']['label'] . $ent['trial']['note'] ) );
	}

	public function test_trial_wording_shows_when_the_guard_is_flipped_through_the_seam() {
		$ctl    = new \ReflectionMethod( StatusController::class, 'trial' );
		$client = new \ReflectionMethod( StatusController::class, 'license_client' );
		$c      = $client->invoke( null );
		$this->assertNotNull( $c );
		$off = $ctl->invoke( null, $c, false );
		$this->assertFalse( $off['available'] );
		$this->assertSame( '', $off['label'] );
		$on = $ctl->invoke( null, $c, true );
		$this->assertTrue( $on['available'] );
		$this->assertStringContainsString( 'trial=true', $on['url'] );
		$this->assertNotSame( '', $on['label'] );
		$this->assertNotSame( '', $on['note'] );
	}

	public function test_account_url_and_licence_follow_the_sdk() {
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertStringContainsString( 'page=bbai-account', $ent['account_url'] );
		$this->assertNull( $ent['licence']['renews_gmt'], 'no licence on free' );

		$this->sdk->state = 'pro';
		$ent              = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertFalse( $ent['trial']['available'], 'paying site: no trial' );
		$this->assertSame( '', $ent['trial']['label'] );
		$this->assertArrayNotHasKey( 'key_masked', $ent['licence'], 'the key is never read' );
		$this->assertSame( '2027-12-31 00:00:00', $ent['licence']['renews_gmt'] );

		$this->sdk->state        = 'free';
		$this->sdk->trial_unused = false;
		$this->assertFalse( $this->req( 'GET', '/entitlements' )->get_data()['trial']['available'], 'trial already used' );
	}

	public function test_trial_and_sdk_absent() {
		FreemiusSdk::set_factory_for_tests( null );
		FreemiusSdk::reset_for_tests();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
		$ent = $this->req( 'GET', '/entitlements' )->get_data();
		$this->assertFalse( $ent['trial']['available'] );
		$this->assertSame( '', $ent['account_url'] );
		$this->assertCount( 4, $ent['plans'], 'the table still renders without the SDK' );
	}

	public function test_refresh_guards() {
		$res = $this->req( 'POST', '/entitlements/refresh', null, false );
		$this->assertSame( 403, $res->get_status(), 'no nonce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->req( 'POST', '/entitlements/refresh' )->get_status(), 'reviewer' );
		wp_set_current_user( 0 );
		$this->assertContains( $this->req( 'POST', '/entitlements/refresh', null, false )->get_status(), array( 401, 403 ) );
	}

	public function test_refresh_answers_plan_and_changed_and_limits_to_six_an_hour() {
		$res = $this->req( 'POST', '/entitlements/refresh' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'plan' => 'free', 'label' => 'BuddyBot Free', 'changed' => false ), $res->get_data() );

		$this->sdk->state = 'pro';
		$res              = $this->req( 'POST', '/entitlements/refresh' );
		$this->assertSame( array( 'plan' => 'pro', 'label' => 'BuddyBot Pro', 'changed' => true ), $res->get_data() );
		$this->assertNull( $this->req( 'GET', '/entitlements' )->get_data()['plan_toast'], 'the user who clicked does not get a second toast' );

		for ( $i = 3; $i <= 6; $i++ ) {
			$this->assertSame( 200, $this->req( 'POST', '/entitlements/refresh' )->get_status(), "call $i" );
		}
		$res = $this->req( 'POST', '/entitlements/refresh' );
		$this->assertSame( 429, $res->get_status(), '7th call in an hour' );
		$this->assertSame( 'bbai_rate_limited', $this->code( $res ) );
		$this->assertSame( array( 6, 3600 ), StatusController::ROUTES['ent_refresh'][4] );
		Clock::freeze( self::T0 + 3601 );
		$this->assertSame( 200, $this->req( 'POST', '/entitlements/refresh' )->get_status() );
	}

	public function test_plan_toast_shows_once_per_user() {
		$this->sdk->state = 'pro';
		Refresh::run();
		$first = $this->req( 'GET', '/entitlements' )->get_data()['plan_toast'];
		$this->assertSame( 'Plan updated to BuddyBot Pro', $first['message'] );
		$this->assertNull( $this->req( 'GET', '/entitlements' )->get_data()['plan_toast'], 'once for this user' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotNull( $this->req( 'GET', '/entitlements' )->get_data()['plan_toast'], 'another user still gets it' );
		$this->sdk->state = 'agency';
		Refresh::run();
		wp_set_current_user( $this->admin );
		$this->assertSame( 'Plan updated to BuddyBot Agency', $this->req( 'GET', '/entitlements' )->get_data()['plan_toast']['message'], 'a new change starts afresh' );
	}
}
