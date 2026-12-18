<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Storage\Options;

/**
 * Kill switches, content type filter scope and recipients (WP-17f, SRS 10 NTF-101, NTF-108, NTF-109).
 *
 * @covers-req NTF-101
 * @covers-req NTF-108
 * @covers-req NTF-109
 */
class MailSwitchTest extends EmailTestCase {

	public function test_filter_false_sends_nothing() {
		add_filter( 'bbai_email_enabled', '__return_false' );
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ) );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_sends_nothing() {
		define( 'BBAI_NO_EMAIL', true );
		$this->assertFalse( Mailer::enabled() );
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_content_type_set_inside_call_and_removed_after() {
		$this->assertTrue( $this->mailer->send( get_userdata( $this->admin ), 'test', 'Subject', 'Body' ) );
		$this->assertSame( 'text/plain', $this->mails[0]['content_type'] );
		$this->assertSame( 'text/x-default', apply_filters( 'wp_mail_content_type', 'text/x-default' ), 'filter removed after the send' );
		$this->assertFalse( has_action( 'wp_mail_failed', array( $this->mailer, 'on_failed' ) ) );

		$this->set_setting( Options::SET_EMAIL_HTML, true );
		$this->assertTrue( $this->mailer->send( get_userdata( $this->admin ), 'test', 'Subject', "Line\nOpen: " . admin_url( 'admin.php?page=bbai' ) ) );
		$this->assertSame( 'text/html', $this->mails[1]['content_type'] );
		$this->assertStringContainsString( '>' . esc_html( admin_url( 'admin.php?page=bbai' ) ) . '</a>', $this->mails[1]['message'], 'link shows its URL' );
		$this->assertStringNotContainsString( '<img', $this->mails[1]['message'] );
		$this->assertSame( 'text/x-default', apply_filters( 'wp_mail_content_type', 'text/x-default' ) );
	}

	public function test_recipients_default_to_consenting_user_never_admin_email() {
		$this->set_setting( Options::SET_EMAIL_RECIPIENTS, array() );
		delete_option( Options::CONSENT );
		$this->assertSame( array(), $this->recipients->ids(), 'no consent, no recipient (no admin_email fallback)' );
		$other = $this->second_admin();
		update_option( Options::CONSENT, array( 'granted_by' => $other ) );
		$this->assertSame( array( $other ), $this->recipients->ids() );
		delete_option( Options::CONSENT );
	}

	public function test_recipients_must_hold_review_even_after_filter() {
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->set_setting( Options::SET_EMAIL_RECIPIENTS, array( $this->admin, $sub, 999999 ) );
		$this->assertSame( array( $this->admin ), $this->recipients->ids() );
		add_filter(
			'bbai_email_recipients',
			static function ( $ids ) use ( $sub ) {
				$ids[] = $sub;
				return $ids;
			}
		);
		$this->assertSame( array( $this->admin ), $this->recipients->ids() );
	}

	public function test_prefs_defaults_and_plan_clamp() {
		$p = $this->recipients->effective( $this->admin );
		$this->assertSame( 'weekly', $p['digest'] );
		$this->assertTrue( $p['critical'] );
		$this->assertSame( 9, $p['hour'] );
		$this->recipients->save_prefs( $this->admin, array( 'digest' => 'daily', 'hour' => 7, 'bogus' => 1 ) );
		$this->assertSame( 'daily', $this->recipients->effective( $this->admin )['effective_digest'] );
		$this->assertSame( 1, $this->recipients->period_days( $this->admin ) );
		$this->min_days = 7; // Free plan (D-007).
		$p              = $this->recipients->effective( $this->admin );
		$this->assertSame( 'daily', $p['digest'] );
		$this->assertSame( 'weekly', $p['effective_digest'] );
		$this->assertTrue( $p['clamped'] );
		$this->assertSame( 7, $this->recipients->period_days( $this->admin ) );
		$this->assertArrayNotHasKey( 'bogus', get_user_meta( $this->admin, Options::USER_META_EMAIL_PREFS, true ) );
	}

	public function test_container_plan_key_free_is_weekly() {
		$this->assertSame( 7, (int) \BuddyBot\Advisor\Bootstrap::container()->get( 'entitlements' )->limit( 'email_digest_min_interval_days' ) );
		$this->assertSame( 'email_digest_min_interval_days', \BuddyBot\Advisor\Notifications\Email\Recipients::PLAN_KEY );
	}

	public function test_settings_route_accepts_email_keys() {
		$res = $this->req( 'POST', '/settings', array( 'email_recipients' => array( $this->admin ), 'email_html' => true, 'email_hour' => 7 ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 7, $this->recipients->prefs( $this->admin )['hour'] );
		$this->assertSame( 400, $this->req( 'POST', '/settings', array( 'email_hour' => 24 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/settings', array( 'email_recipients' => array( 'x' ) ) )->get_status() );
	}
}
