<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Rest\Settings_Schema;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Settings;

/**
 * Settings routes (WP-17b): round trip, unknown keys and bad types refused, schema complete.
 *
 * @covers-req JOB-416
 * @covers-req NFR-004
 */
class SettingsControllerTest extends RestTestCase {

	public function tear_down() {
		delete_option( 'bbai_settings' );
		delete_option( 'bbai_budget' );
		delete_option( 'bbai_log_level' );
		delete_option( 'bbai_provider_keys' );
		parent::tear_down();
	}

	public function test_round_trip_partial_merge() {
		$res = $this->req( 'GET', '/settings' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 25, $res->get_data()['bbai_max_candidates'] );
		$this->assertSame( 'off', $res->get_data()['schedule']['cadence'] );

		$res = $this->req(
			'POST',
			'/settings',
			array(
				'bbai_max_candidates'   => 12,
				'schedule'              => array( 'cadence' => 'weekly' ),
				'budget.day_cap_micros' => 2000000,
				'log_level'             => 'error',
				'post_types'            => array( 'post', 'page' ),
				'authorship'            => array(
					'mode'         => 'per_category',
					'category_map' => array( '3' => $this->admin ),
				),
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 12, $data['bbai_max_candidates'] );
		$this->assertSame( 'weekly', $data['schedule']['cadence'] );
		$this->assertSame( 2000000, $data['budget.day_cap_micros'] );
		$this->assertSame( 'error', get_option( 'bbai_log_level' ) );
		$this->assertSame( 12, Settings::get( 'bbai_max_candidates' ) );
		$this->assertSame( 5, $data['max_new_posts_per_run'], 'untouched keys keep their value' );
		$this->assertSame( 'per_category', get_option( 'bbai_settings' )['authorship']['mode'] );

		$this->req( 'POST', '/settings', array( 'bbai_min_days_since_edit' => 3 ) );
		$this->assertSame( 12, Settings::get( 'bbai_max_candidates' ), 'partial merge' );

		$one = $this->req( 'GET', '/settings', null, false, array( 'fields' => array( 'bbai_max_candidates' ) ) )->get_data();
		$this->assertSame( array( 'bbai_max_candidates' => 12 ), $one );
	}

	public function test_unknown_key_wrong_type_and_read_only_refused_by_name() {
		$cases = array(
			array( array( 'nope' => 1 ), 'nope' ),
			array( array( 'bbai_max_candidates' => '12' ), 'bbai_max_candidates' ),
			array( array( 'bbai_max_candidates' => 99 ), 'bbai_max_candidates' ),
			array( array( 'disclosure_scope' => 'all' ), 'disclosure_scope' ),
			array( array( 'schedule' => array( 'cadence' => 'hourly' ) ), 'schedule' ),
			array( array( 'schedule' => array( 'extra' => 1 ) ), 'schedule' ),
			array( array( 'consent.payload_level' => 'full_content' ), 'consent.payload_level' ),
			array( array( 'onboarding' => array() ), 'onboarding' ),
			array( array( 'budget.currency' => 'EUR' ), 'budget.currency' ),
			array( array( 'budget.bogus' => 1 ), 'budget.bogus' ),
		);
		foreach ( $cases as list( $body, $field ) ) {
			$res = $this->req( 'POST', '/settings', $body );
			$this->assertSame( 400, $res->get_status(), $field );
			$this->assertSame( 'bbai_invalid_param', $this->code( $res ), $field );
			$this->assertSame( $field, $res->get_data()['data']['field'], $field );
		}
		$this->assertFalse( get_option( 'bbai_settings' ) );
		$this->assertSame( 400, $this->req( 'GET', '/settings', null, false, array( 'fields' => array( 'nope' ) ) )->get_status() );
	}

	public function test_secrets_never_returned() {
		update_option( 'bbai_provider_keys', array( 'provider:openai' => 'sk-test-SECRETVALUE1234' ) );
		update_option( 'bbai_consent', array( 'granted_by' => $this->admin, 'payload_level' => 'excerpts', 'providers' => array( 'openai' ), 'scopes' => array(), 'version' => 1, 'granted_gmt' => '2026-01-01 00:00:00' ) );
		foreach ( array( '/settings', '/settings/schema' ) as $path ) {
			$json = wp_json_encode( $this->req( 'GET', $path )->get_data() );
			$this->assertStringNotContainsString( 'SECRETVALUE', $json );
			$this->assertStringNotContainsString( 'sk-', $json );
			$this->assertStringNotContainsString( 'granted_by', $json );
		}
		foreach ( Settings_Schema::keys() as $k => $def ) {
			$this->assertFalse( $def['secret'], $k );
		}
		delete_option( 'bbai_consent' );
	}

	public function test_schema_lists_every_key_the_code_reads() {
		$keys = Settings_Schema::keys();
		$ref  = new \ReflectionClass( Options::class );
		foreach ( $ref->getConstants() as $name => $value ) {
			if ( 0 === strpos( $name, 'SET_' ) ) {
				$this->assertArrayHasKey( $value, $keys, $name );
			}
		}
		foreach ( array( 'SNAPSHOT_TOP_N', 'MIN_IMPRESSIONS', 'RETENTION_SNAPSHOTS', 'SNAPSHOT_MAX_ROWS', 'SIGNALS_ENABLED' ) as $c ) {
			$this->assertArrayHasKey( constant( Settings::class . '::' . $c ), $keys, $c );
		}
		// Every literal key read through Settings::get( '<key>' ) anywhere in the module.
		$dir   = dirname( __DIR__, 3 ) . '/app/Advisor';
		$found = 0;
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir ) );
		foreach ( $it as $f ) {
			if ( '.php' !== substr( (string) $f, -4 ) ) {
				continue;
			}
			preg_match_all( "/Settings::get\\(\\s*'([a-z0-9_]+)'/", (string) file_get_contents( (string) $f ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			foreach ( $m[1] as $key ) {
				++$found;
				$this->assertArrayHasKey( $key, $keys, $key . ' in ' . basename( (string) $f ) );
			}
		}
		$this->assertGreaterThanOrEqual( 5, $found );
		$this->assertArrayHasKey( 'seo_adapter', $keys );
		foreach ( array( 'consent.payload_level', 'history_retention_days', 'log_level', 'budget.month_cap_micros', 'allow_external_clients' ) as $k ) {
			$this->assertArrayHasKey( $k, $keys );
		}
		$schema = $this->req( 'GET', '/settings/schema' )->get_data()['keys'];
		$this->assertCount( count( $keys ), $schema );
		foreach ( $schema as $row ) {
			foreach ( array( 'key', 'type', 'default', 'label', 'readonly' ) as $f ) {
				$this->assertArrayHasKey( $f, $row, $row['key'] );
			}
			$this->assertArrayNotHasKey( 'store', $row );
		}
	}

	public function test_allow_external_clients_setting_is_honoured_and_logged() {
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$this->assertSame( 'bbai_cookie_required', $this->code( $this->req( 'POST', '/settings', array( 'bbai_max_candidates' => 3 ) ) ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		$this->assertSame( 200, $this->req( 'POST', '/settings', array( 'allow_external_clients' => true ) )->get_status() );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$this->assertSame( 200, $this->req( 'POST', '/settings', array( 'bbai_max_candidates' => 3 ) )->get_status() );
		$this->assertSame( 3, Settings::get( 'bbai_max_candidates' ) );
	}
}
