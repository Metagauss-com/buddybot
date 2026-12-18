<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Sitekit_Source;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Google\Ga4_Query;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\FakeSitekitRest;

/**
 * @covers-req GOO-010
 * @covers-req GOO-011
 * @covers-req GOO-012
 * @covers-req GOO-013
 * @covers-req GOO-014
 * @covers-req GOO-015
 * @covers-req GOO-016
 * @covers-req TST-017
 * @covers-req TST-181
 */
class SitekitSourceTest extends GoogleTestCase {

	private $owner;

	public function set_up() {
		parent::set_up();
		$this->owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Sitekit_Source::set_owner( $this->owner );
		Sitekit_Source::override_detection_for_tests( array( 'installed' => true, 'namespace' => true, 'version' => '1.170.0' ) );
	}

	private function w() {
		return new Window( '2026-11-01', '2026-11-28', 'W0' );
	}

	public function test_default_dispatcher_is_rest_do_request_but_never_used_here() {
		$ref = new \ReflectionProperty( Sitekit_Source::class, 'dispatch' );
		$ref->setAccessible( true );
		$this->assertSame( 'rest_do_request', $ref->getValue( new Sitekit_Source() ) );
	}

	public function test_detection_matrix() {
		Sitekit_Source::override_detection_for_tests( null );
		$this->assertFalse( Sitekit_Source::installed(), 'no Site Kit on the test site' );
		$this->assertSame( 'not_installed', ( new Sitekit_Source( new FakeSitekitRest() ) )->status()->state );
		Sitekit_Source::override_detection_for_tests( array( 'installed' => true, 'namespace' => true ) );
		foreach ( array( 'modules_list_connected' => 'connected', 'modules_list_no_gsc' => 'connected_no_gsc', 'modules_list_not_connected' => 'not_connected' ) as $f => $state ) {
			wp_cache_delete( 'sitekit_probe', 'dpwap_ai' );
			$s = new Sitekit_Source( FakeSitekitRest::load( $f ) );
			$this->assertSame( $state, $s->status()->state, $f );
			$this->assertSame( 'connected' === $state, $s->is_available() );
		}
	}

	public function test_consent_before_dispatch() {
		delete_option( Options::CONSENT );
		$fake = FakeSitekitRest::load( 'searchanalytics_ok' );
		$r    = ( new Sitekit_Source( $fake ) )->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'dpwap_ai_not_consented', $r->get_error_code() );
		$this->assertCount( 0, $fake->calls );
	}

	public function test_owner_switch_and_restore_also_on_exception() {
		$me = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $me );
		$fake = FakeSitekitRest::load( 'searchanalytics_ok' );
		$r    = ( new Sitekit_Source( $fake ) )->fetch_search_analytics( $this->w(), array( 'page', 'query' ), 10 );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertSame( $this->owner, $fake->calls[0][3] );
		$this->assertSame( $me, get_current_user_id() );
		$this->assertSame( array( 'startDate' => '2026-11-01', 'endDate' => '2026-11-28', 'dimensions' => 'page,query', 'limit' => 10 ), $fake->calls[0][2] );
		$this->assertSame( 'dummy query a', $r->rows[0]['query'] );
		$fake->throw = true;
		$r           = ( new Sitekit_Source( $fake ) )->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'dpwap_ai_google_internal', $r->get_error_code() );
		$this->assertSame( $me, get_current_user_id(), 'restored after exception' );
	}

	public function test_owner_missing_needs_reauth() {
		delete_option( Options::SITEKIT_OWNER );
		$fake = FakeSitekitRest::load( 'modules_list_connected' );
		$this->assertSame( 'needs_reauth', ( new Sitekit_Source( $fake ) )->status()->state );
		$this->assertCount( 0, $fake->calls );
		wp_cache_delete( 'sitekit_probe', 'dpwap_ai' );
		Sitekit_Source::set_owner( $this->owner );
		$r = ( new Sitekit_Source( FakeSitekitRest::load( 'searchanalytics_403_owner_lost' ) ) )->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'dpwap_ai_sitekit_permission', $r->get_error_code() );
	}

	public function test_incompatible_cooldown_and_manager_skips() {
		foreach ( array( 'searchanalytics_404', 'searchanalytics_unexpected_shape' ) as $f ) {
			delete_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE );
			$r = ( new Sitekit_Source( FakeSitekitRest::load( $f ) ) )->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
			$this->assertSame( 'dpwap_ai_sitekit_incompatible', $r->get_error_code(), $f );
			$t = get_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE );
			$this->assertSame( '1.170.0', $t['version'] );
			global $wpdb;
			$exp = (int) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '_transient_timeout_dpwap_ai_sitekit_incompatible'" );
			$this->assertGreaterThan( time() + DAY_IN_SECONDS - 60, $exp );
		}
		$fake = FakeSitekitRest::load( 'modules_list_connected', 'searchanalytics_ok' );
		$this->assertSame( 'incompatible', ( new Sitekit_Source( $fake ) )->status()->state );
		$m = new Source_Manager(
			function ( $class, $id ) use ( $fake ) {
				return 'sitekit' === $id ? new Sitekit_Source( $fake ) : new $class();
			}
		);
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'sitekit' ), false );
		$r = $m->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'internal', $r->get_error_data()['source'], 'fell back past sitekit' );
		$this->assertCount( 0, $fake->calls );
	}

	public function test_rest_blocked_and_no_pairs() {
		$r = ( new Sitekit_Source( FakeSitekitRest::load( 'rest_forbidden_security_plugin' ) ) )->fetch_search_analytics( $this->w(), array( 'page' ), 10 );
		$this->assertSame( 'dpwap_ai_rest_blocked', $r->get_error_code() );
		$r = ( new Sitekit_Source( FakeSitekitRest::load( 'searchanalytics_no_pairs' ) ) )->fetch_search_analytics( $this->w(), array( 'page', 'query' ), 10 );
		$this->assertInstanceOf( Row_Set::class, $r );
		$this->assertSame( 'no_pair_data', $r->meta['skipped'] );
		$this->assertCount( 0, $r );
	}

	public function test_properties_ga4_not_supported_and_disconnect() {
		$s = new Sitekit_Source( FakeSitekitRest::load( 'gsc_settings', 'ga4_settings' ) );
		$this->assertSame( array( 'sc-domain:example.test', '123456789' ), array_column( $s->list_properties(), 'id' ) );
		$this->assertSame( 'dpwap_ai_google_not_supported', $s->fetch_ga4_report( $this->w(), new Ga4_Query() )->get_error_code() );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'sitekit' ), false );
		$s->disconnect();
		$this->assertFalse( get_option( Options::SITEKIT_OWNER ) );
		$this->assertSame( array(), Source_Manager::active_map() );
	}
}
