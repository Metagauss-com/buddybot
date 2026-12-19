<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';
require_once __DIR__ . '/PremiumTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Notifications\Client_Digest;
use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Notifications\Webhook_Notifier;
use BuddyBot\Advisor\Rest\Settings_Schema;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;

/**
 * WP-20b: webhook notifier (notify.webhook) and client digest (digest.client), their settings keys
 * and their plan gating. Every send goes through a recorded fake transport or pre_wp_mail: nothing
 * leaves the machine.
 *
 * @covers-req LIC-036
 * @covers-req LIC-037
 * @covers-req LIC-071
 * @covers-req LIC-091
 * @covers-req NFR-011
 */
class PremiumNotifyTest extends NoticesTestCase {

	use PremiumFixtures;

	const URL = 'https://8.8.8.8/services/T000/B000/XXXXXXXX';

	/** @var array[] Requests the fake transport saw. */
	private $calls = array();

	/** @var int Status the fake transport answers. */
	private $status = 200;

	/** @var array[] Mails captured by pre_wp_mail. */
	private $mails = array();

	public function set_up() {
		parent::set_up();
		$this->premium_set_up();
		$this->calls  = array();
		$this->status = 200;
		$this->mails  = array();
		delete_option( 'bbai_settings' );
		delete_option( 'bbai_webhook_url' );
		delete_option( Client_Digest::STATE );
		add_filter(
			'pre_wp_mail',
			function ( $return, $atts ) {
				unset( $return );
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	public function tear_down() {
		remove_all_filters( 'pre_wp_mail' );
		Clock::freeze( null );
		delete_option( 'bbai_settings' );
		delete_option( 'bbai_webhook_url' );
		delete_option( Client_Digest::STATE );
		Bootstrap::container()->set( 'http', fn( $c ) => new Client( $c->get( 'redactor' ) ) );
		$this->premium_tear_down();
		parent::tear_down();
	}

	private function transport(): callable {
		return function ( $url, $args ) {
			$this->calls[] = array( 'url' => $url ) + $args;
			if ( 0 === $this->status ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 6: could not resolve ' . $url );
			}
			return array(
				'response' => array( 'code' => $this->status ),
				'headers'  => array(),
				'body'     => 'ok',
			);
		};
	}

	private function notifier( ?NullLogger $log = null ): Webhook_Notifier {
		return new Webhook_Notifier( new Client( null, $this->transport() ), $log );
	}

	private function notice( array $over = array() ): array {
		return $over + array(
			'type'  => 'run_failed',
			'level' => 'error',
			'title' => 'A run stopped',
			'body'  => 'POSTTEXT the full body of a post and sk-abcdefghijklmnop',
			'link'  => admin_url( 'admin.php?page=bbai&tab=logs' ),
		);
	}

	private function set_url( string $url = self::URL ): void {
		$store = new Secret_Store();
		if ( '' === $url ) {
			$store->delete( 'notify:webhook' );
			return;
		}
		$this->assertTrue( $store->set( 'notify:webhook', $url )->ok );
	}

	public function test_payload_is_closed_and_clean() {
		$p = Webhook_Notifier::payload( $this->notice( array( 'title' => 'See <b>https://evil.test/x</b> now sk-abcdefghijklmnop done' ) ) );
		$this->assertSame( array( 'type', 'level', 'title', 'link' ), array_keys( $p ) );
		$this->assertSame( 'See now done', $p['title'] );
		$this->assertSame( admin_url( 'admin.php?page=bbai&tab=logs' ), $p['link'] );
		$this->assertSame( '', Webhook_Notifier::payload( $this->notice( array( 'link' => 'https://evil.test/' ) ) )['link'], 'off-site link dropped' );
		$this->assertLessThanOrEqual( 120, strlen( Webhook_Notifier::payload( $this->notice( array( 'title' => str_repeat( 'a', 500 ) ) ) )['title'] ) );
	}

	public function test_posts_json_with_no_post_text_or_key() {
		$this->set_url();
		$this->assertTrue( $this->notifier()->send( $this->notice() ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( self::URL, $this->calls[0]['url'] );
		$this->assertSame( 'POST', $this->calls[0]['method'] );
		$body = json_decode( $this->calls[0]['body'], true );
		$this->assertSame( array( 'type', 'level', 'title', 'link' ), array_keys( $body ) );
		$this->assertStringNotContainsString( 'POSTTEXT', $this->calls[0]['body'] );
		$this->assertStringNotContainsString( 'sk-', $this->calls[0]['body'] );
		$this->assertSame( 0, $this->calls[0]['redirection'], 'no redirects followed' );
	}

	public function test_slack_shape() {
		$body = Webhook_Notifier::body( 'https://hooks.slack.com/services/T000/B000/XXXXXXXX', Webhook_Notifier::payload( $this->notice() ) );
		$this->assertSame( Webhook_Notifier::payload( $this->notice() ), Webhook_Notifier::body( self::URL, Webhook_Notifier::payload( $this->notice() ) ) );
		$this->assertSame( array( 'text' ), array_keys( $body ) );
		$this->assertStringContainsString( '*A run stopped*', $body['text'] );
		$this->assertStringNotContainsString( 'POSTTEXT', $body['text'] );
	}

	public function test_https_only_and_empty_means_off() {
		$this->set_url( 'http://8.8.8.8/x' );
		$this->assertFalse( $this->notifier()->send( $this->notice() ) );
		$this->set_url( '' );
		$this->assertFalse( $this->notifier()->send( $this->notice() ) );
		$this->assertSame( array(), $this->calls, 'no request' );
	}

	public function test_fails_closed_with_one_attempt_and_a_warning() {
		$this->set_url();
		foreach ( array( 404, 500, 0 ) as $status ) {
			$this->calls  = array();
			$this->status = $status;
			$log          = new NullLogger();
			$this->assertFalse( $this->notifier( $log )->send( $this->notice() ), (string) $status );
			$this->assertCount( 1, $this->calls, 'one attempt, no retry storm' );
			$this->assertCount( 1, $log->lines );
			$line = json_encode( $log->lines ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test.
			$this->assertStringContainsString( 'AI-NTF-003', $line );
			$this->assertStringNotContainsString( 'XXXXXXXX', $line, 'the address never reaches a log line' );
		}
	}

	public function test_settings_key_only_when_feature_allowed_and_masked() {
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys() );
		$this->load_premium( true );
		$this->entitle( 'plus' );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys(), 'plus has no webhook' );
		$this->entitle( 'pro' );
		$keys = Settings_Schema::keys();
		$this->assertArrayHasKey( Webhook_Notifier::SETTING, $keys );
		$this->assertArrayNotHasKey( Client_Digest::SETTING, $keys, 'client digest is agency' );
		$this->assertTrue( $keys[ Webhook_Notifier::SETTING ]['secret'] );
		$this->set_url();
		$this->assertSame( '8.8.8.8/...XXXX', Settings_Schema::read( array( Webhook_Notifier::SETTING ) )[ Webhook_Notifier::SETTING ], 'masked hint on read: host and the last 4 of the path' );
		$this->assertInstanceOf( \WP_Error::class, Settings_Schema::validate( array( Webhook_Notifier::SETTING => 'http://insecure.test/x' ) ), 'HTTPS only' );
		$this->assertIsArray( Settings_Schema::validate( array( Webhook_Notifier::SETTING => 'https://ok.test/hook' ) ) );
		$this->entitle( 'agency' );
		$this->assertArrayHasKey( Client_Digest::SETTING, Settings_Schema::keys() );
	}

	public function test_changing_the_address_needs_the_secrets_capability() {
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_filter(
			'bbai_capability',
			static function ( $cap, $ctx ) {
				return 'manage' === $ctx ? 'edit_others_posts' : $cap;
			},
			10,
			2
		);
		wp_set_current_user( $editor );
		$res = $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => 'https://ok.test/hook' ) );
		$this->assertSame( 403, $res->get_status() );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, (array) get_option( 'bbai_settings', array() ) );
		$this->assertFalse( get_option( 'bbai_webhook_url', false ), 'nothing stored by the refused save' );
		wp_set_current_user( $this->admin );
		$res = $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => 'https://ok.test/hook' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'ok.test/...hook', $res->get_data()[ Webhook_Notifier::SETTING ] );
		$this->assertSame( 'https://ok.test/hook', ( new Secret_Store() )->get( 'notify:webhook' ) );
	}

	public function test_get_settings_gives_the_hint_only_to_users_with_the_secrets_capability() {
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_filter(
			'bbai_capability',
			static function ( $cap, $ctx ) {
				return 'manage' === $ctx ? 'edit_others_posts' : $cap;
			},
			10,
			2
		);
		$key = Webhook_Notifier::SETTING;
		// Nothing stored: the administrator sees an empty hint, the manager-only user false.
		$this->set_url( '' );
		wp_set_current_user( $this->admin );
		$this->assertSame( '', $this->req( 'GET', '/settings' )->get_data()[ $key ] );
		wp_set_current_user( $editor );
		$res = $this->req( 'GET', '/settings' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()[ $key ] );
		// Stored: the administrator gets host plus the last 4 characters, the other user only true.
		$this->set_url();
		wp_set_current_user( $this->admin );
		$this->assertSame( '8.8.8.8/...XXXX', $this->req( 'GET', '/settings' )->get_data()[ $key ] );
		wp_set_current_user( $editor );
		$data = $this->req( 'GET', '/settings' )->get_data();
		$this->assertTrue( $data[ $key ] );
		$this->assertStringNotContainsString( '8.8.8.8', (string) wp_json_encode( $data ), 'no part of the address reaches a user without bbai_secrets' );
		$one = $this->req( 'GET', '/settings', null, true, array( 'fields' => $key ) )->get_data();
		$this->assertTrue( $one[ $key ] );
	}

	public function test_get_settings_and_schema_omit_the_webhook_without_the_premium_code_or_plan() {
		$key = Webhook_Notifier::SETTING;
		$this->set_url();
		wp_set_current_user( $this->admin );
		// Premium code absent (free zip), even on a paid plan: no key in settings or schema.
		$this->load_premium( false );
		$this->entitle( 'pro' );
		$this->assertArrayNotHasKey( $key, $this->req( 'GET', '/settings' )->get_data() );
		$this->assertNotContains( $key, array_column( $this->req( 'GET', '/settings/schema' )->get_data()['keys'], 'key' ) );
		// Code present, free plan: still no key.
		$this->unload_premium();
		$this->load_premium( true );
		$this->entitle( 'free' );
		$this->assertArrayNotHasKey( $key, $this->req( 'GET', '/settings' )->get_data() );
		// Code present, pro plan: the key is in both, and the schema never carries the address.
		$this->entitle( 'pro' );
		$this->assertArrayHasKey( $key, $this->req( 'GET', '/settings' )->get_data() );
		$schema = $this->req( 'GET', '/settings/schema' )->get_data()['keys'];
		$this->assertContains( $key, array_column( $schema, 'key' ) );
		$this->assertStringNotContainsString( '8.8.8.8', (string) wp_json_encode( $schema ) );
	}

	public function test_new_notice_reaches_the_webhook_only_with_plan_and_code() {
		$this->set_url();
		Bootstrap::container()->set( 'http', fn() => new Client( null, $this->transport() ) );
		$raise = function () {
			$this->svc->raise( 'run_failed', 'run_failed:' . wp_generate_password( 8, false ), array( 'link' => admin_url( 'admin.php?page=bbai' ) ) );
		};
		// Premium code present, pro plan: one POST.
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$raise();
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'run_failed', json_decode( $this->calls[0]['body'], true )['type'] );
		// Free plan with the code: nothing.
		$this->calls = array();
		$this->entitle( 'free' );
		$raise();
		$this->assertSame( array(), $this->calls );
		// Paid plan, premium code absent (free zip): nothing.
		$this->unload_premium();
		$this->load_premium( false );
		$this->entitle( 'pro' );
		$raise();
		$this->assertSame( array(), $this->calls );
	}

	public function test_downgrade_keeps_the_stored_address() {
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$this->set_url();
		$this->assertArrayHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys() );
		// Licence lapses: the premium code no longer loads.
		$this->unload_premium();
		$this->load_premium( false );
		$this->entitle( 'free' );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys() );
		$this->assertNotFalse( get_option( 'bbai_webhook_url', false ), 'stored value kept (LIC-071)' );
		$this->assertSame( self::URL, ( new Secret_Store() )->get( 'notify:webhook' ), 'stored value kept (LIC-071)' );
		$this->assertSame( self::URL, Webhook_Notifier::url() );
		// And it comes back with the plan.
		$this->unload_premium();
		$this->load_premium( true );
		$this->entitle( 'agency' );
		$this->assertArrayHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys() );
	}

	/* ---- H-51: the address is encrypted at rest ---- */

	private function pro_admin(): void {
		$this->load_premium( true );
		$this->entitle( 'pro' );
		wp_set_current_user( $this->admin );
	}

	public function test_h51_rest_never_returns_the_address_and_the_options_hold_no_plaintext() {
		$this->pro_admin();
		$res = $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '8.8.8.8/...XXXX', $res->get_data()[ Webhook_Notifier::SETTING ] );
		$get = $this->req( 'GET', '/settings' );
		$this->assertSame( 200, $get->get_status() );
		$this->assertStringNotContainsString( 'T000', wp_json_encode( $get->get_data() ) );
		$this->assertStringNotContainsString( 'B000', wp_json_encode( $get->get_data() ) );
		$schema = $this->req( 'GET', '/settings/schema' );
		$this->assertStringNotContainsString( 'secret_id', wp_json_encode( $schema->get_data() ) );
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'bbai\\_%'", ARRAY_A );
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertStringNotContainsString( 'T000', $row['option_value'], $row['option_name'] );
			$this->assertStringNotContainsString( 'XXXXXXXX', $row['option_value'], $row['option_name'] );
		}
		$this->assertTrue( \BuddyBot\Advisor\Support\Encryption::is_envelope( (string) get_option( 'bbai_webhook_url' ) ) );
		$this->assertContains( $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'bbai_webhook_url'" ), array( 'no', 'off' ) );
		$this->assertSame( self::URL, Webhook_Notifier::url(), 'the notifier reads the decrypted value' );
	}

	public function test_h51_clearing_removes_the_stored_address() {
		$this->pro_admin();
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$res = $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => '' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '', $res->get_data()[ Webhook_Notifier::SETTING ] );
		$this->assertFalse( get_option( 'bbai_webhook_url', false ) );
		$this->assertSame( '', Webhook_Notifier::url() );
	}

	public function test_h51_plaintext_from_an_earlier_build_is_migrated_on_first_read() {
		$this->pro_admin();
		update_option( 'bbai_settings', array( Webhook_Notifier::SETTING => self::URL, 'bbai_max_candidates' => 9 ) );
		$this->assertSame( '8.8.8.8/...XXXX', $this->req( 'GET', '/settings' )->get_data()[ Webhook_Notifier::SETTING ] );
		$settings = get_option( 'bbai_settings' );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, $settings, 'plaintext removed' );
		$this->assertSame( 9, $settings['bbai_max_candidates'], 'other settings untouched' );
		$this->assertSame( self::URL, ( new Secret_Store() )->get( 'notify:webhook' ) );
		// The notifier alone also migrates.
		delete_option( 'bbai_webhook_url' );
		update_option( 'bbai_settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$this->assertSame( self::URL, Webhook_Notifier::url() );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, (array) get_option( 'bbai_settings' ) );
	}

	public function test_h51_downgrade_keeps_the_encrypted_value_and_the_403_stays() {
		$this->pro_admin();
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$this->unload_premium();
		$this->load_premium( false );
		$this->entitle( 'free' );
		$this->assertArrayNotHasKey( Webhook_Notifier::SETTING, Settings_Schema::keys() );
		$this->assertSame( self::URL, ( new Secret_Store() )->get( 'notify:webhook' ) );
		$this->assertSame( 400, $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => 'https://ok.test/hook' ) )->get_status(), 'unknown key without the feature' );
		$this->unload_premium();
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$this->assertSame( '8.8.8.8/...XXXX', $this->req( 'GET', '/settings' )->get_data()[ Webhook_Notifier::SETTING ], 'back with the plan' );
	}

	public function test_h51_http_address_is_refused_and_h04_audit_rows_log_set_and_changed() {
		$this->pro_admin();
		$this->assertSame( 400, $this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => 'http://ok.test/hook' ) )->get_status() );
		$rows = function () {
			Bootstrap::container()->get( 'logger' )->flush();
			return $this->req( 'GET', '/logs', null, true, array( 'search' => 'widens access', 'per_page' => 100 ) )->get_data();
		};
		$base = count( $rows() );
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$after_set = $rows();
		$this->assertCount( $base + 1, $after_set );
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => self::URL ) );
		$this->assertCount( $base + 1, $rows(), 'the same address again writes no row' );
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => 'https://ok.test/other/path' ) );
		$after_change = $rows();
		$this->assertCount( $base + 2, $after_change );
		$this->req( 'POST', '/settings', array( Webhook_Notifier::SETTING => '' ) );
		$this->assertCount( $base + 2, $rows(), 'clearing widens nothing' );
		global $wpdb;
		$raw = (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}bbai_log", ARRAY_A ) );
		$this->assertStringContainsString( 'notify.webhook_url', $raw );
		$this->assertStringContainsString( '"change":"set"', str_replace( '\\', '', $raw ) );
		$this->assertStringContainsString( '"change":"changed"', str_replace( '\\', '', $raw ) );
		$this->assertStringNotContainsString( 'XXXXXXXX', $raw );
		$this->assertStringNotContainsString( 'ok.test', $raw );
	}

	/* ---- client digest ---- */

	private function digest(): Client_Digest {
		return new Client_Digest( new Mailer( new NullLogger() ), new SuggestionRepository() );
	}

	public function test_digest_text_is_plain_numbers_without_marketing_or_links() {
		$repo = new SnapshotRepository();
		Clock::freeze( 1797508800 );
		update_option( 'timezone_string', 'UTC' );
		$page = static function ( $week, $clicks, $impr ) {
			return array(
				'source'       => 'gsc',
				'period_type'  => 'week',
				'period_start' => $week,
				'period_end'   => gmdate( 'Y-m-d', strtotime( $week . ' +6 days' ) ),
				'page_id'      => 1,
				'post_id'      => 7,
				'query_hash'   => '',
				'query'        => '',
				'row_kind'     => 'page',
				'clicks'       => $clicks,
				'impressions'  => $impr,
				'ctr'          => $clicks / $impr,
				'position'     => 5,
			);
		};
		\BuddyBot\Advisor\Storage\Migrator::ensure();
		$repo->upsert_many( array( $page( '2026-10-19', 100, 1000 ), $page( '2026-11-16', 150, 800 ) ) );
		list( $subject, $body ) = ( new Client_Digest( new Mailer(), new SuggestionRepository(), fn() => new \BuddyBot\Advisor\Signals\Window_Aggregator( null, null, '2026-12-17' ) ) )->build();
		$this->assertStringContainsString( 'weekly search summary', $subject );
		$this->assertStringContainsString( 'clicked through from Google 150 times (up 50%)', $body );
		$this->assertStringContainsString( '800 times (down 20%)', $body );
		$this->assertDoesNotMatchRegularExpression( '#https?://|upgrade|unlock|buy|offer|discount|\bpro\b|sale#i', $subject . $body );
		$this->assertTrue( Mailer::assert_safe( $body ) );
		$this->assertStringNotContainsString( '!', $body );
	}

	public function test_digest_sends_weekly_at_the_hour_to_valid_addresses_only() {
		Clock::freeze( 1780304400 ); // Monday 2026-06-01 09:00 UTC.
		update_option( 'timezone_string', 'UTC' );
		update_option(
			'bbai_settings',
			array(
				Client_Digest::SETTING => array( 'client@example.test', 'Client@Example.test', 'not-an-address', 'second@example.test' ),
				Options::SET_EMAIL_HOUR => 9,
			)
		);
		$this->assertSame( array( 'client@example.test', 'second@example.test' ), Client_Digest::recipients() );
		$d = $this->digest();
		$this->assertSame( 2, $d->tick() );
		$this->assertCount( 2, $this->mails );
		$this->assertSame( array( 'client@example.test' ), (array) $this->mails[0]['to'] );
		$this->assertSame( 0, $d->tick(), 'same hour, nothing more' );
		Clock::freeze( 1780304400 + 6 * DAY_IN_SECONDS );
		$this->assertSame( 0, $d->tick(), 'not yet a week' );
		Clock::freeze( 1780304400 + 7 * DAY_IN_SECONDS );
		$this->assertSame( 2, $d->tick() );
		Clock::freeze( 1780304400 + 14 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		$this->assertSame( 0, $d->tick(), 'wrong hour' );
	}

	public function test_digest_respects_the_mail_switch_and_no_addresses() {
		Clock::freeze( 1780304400 );
		update_option( 'timezone_string', 'UTC' );
		$this->assertSame( 0, $this->digest()->tick(), 'no addresses' );
		update_option( 'bbai_settings', array( Client_Digest::SETTING => array( 'client@example.test' ) ) );
		add_filter( 'bbai_email_enabled', '__return_false' );
		$this->assertSame( 0, $this->digest()->tick() );
		remove_filter( 'bbai_email_enabled', '__return_false' );
		$this->assertSame( array(), $this->mails );
	}

	public function test_digest_runs_from_the_hourly_hook_only_on_agency_with_code() {
		Clock::freeze( 1780304400 );
		update_option( 'timezone_string', 'UTC' );
		update_option( 'bbai_settings', array( Client_Digest::SETTING => array( 'client@example.test' ) ) );
		$this->load_premium( true );
		$this->entitle( 'pro' );
		do_action( Options::CRON_DIGEST );
		$this->assertSame( array(), $this->mails, 'pro has no client reports' );
		$this->entitle( 'agency' );
		do_action( Options::CRON_DIGEST );
		$this->assertCount( 1, $this->mails );
		$this->unload_premium();
		delete_option( Client_Digest::STATE );
		$this->mails = array();
		$this->load_premium( false );
		$this->entitle( 'agency' );
		do_action( Options::CRON_DIGEST );
		$this->assertSame( array(), $this->mails, 'agency plan on the free zip' );
	}
}
