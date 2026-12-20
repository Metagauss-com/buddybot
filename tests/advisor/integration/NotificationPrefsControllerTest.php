<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Storage\Options;

/**
 * Email preference and test-email routes (WP-17f).
 *
 * @covers-req NTF-101
 * @covers-req NTF-102
 */
class NotificationPrefsControllerTest extends EmailTestCase {

	public function test_get_and_put_own_prefs() {
		$res = $this->req( 'GET', '/notifications/prefs', null, false );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'weekly', $res->get_data()['digest'] );
		$this->assertTrue( $res->get_data()['recipient'] );
		$put = $this->req( 'PUT', '/notifications/prefs', array( 'digest' => 'daily', 'critical' => false, 'hour' => 6 ) );
		$this->assertSame( 200, $put->get_status() );
		$this->assertSame( 'daily', $put->get_data()['digest'] );
		$this->assertFalse( $put->get_data()['critical'] );
		$this->assertSame( 6, $put->get_data()['hour'] );
		$this->assertSame( 'daily', get_user_meta( $this->admin, Options::USER_META_EMAIL_PREFS, true )['digest'] );
		$this->assertSame( 400, $this->req( 'PUT', '/notifications/prefs', array( 'digest' => 'hourly' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'PUT', '/notifications/prefs', array( 'hour' => 30 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'PUT', '/notifications/prefs', array( 'email' => 'x@y.z' ) )->get_status() );
	}

	public function test_another_users_id_refused() {
		$other = $this->second_admin();
		$this->assertSame( 403, $this->req( 'GET', '/notifications/prefs', null, false, array( 'user_id' => $other ) )->get_status() );
		$this->assertSame( 403, $this->req( 'PUT', '/notifications/prefs', array( 'digest' => 'off', 'user_id' => $other ) )->get_status() );
		$this->assertSame( '', get_user_meta( $other, Options::USER_META_EMAIL_PREFS, true ) );
		$this->assertSame( 200, $this->req( 'GET', '/notifications/prefs', null, false, array( 'user_id' => $this->admin ) )->get_status() );
	}

	public function test_test_email_one_per_minute_to_current_user_only() {
		$res = $this->req( 'POST', '/notifications/test-email' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['sent'] );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( get_userdata( $this->admin )->user_email, $this->mails[0]['to'] );
		$this->assertStringContainsString( 'Test email from BuddyBot', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'emails from BuddyBot reach you', $this->mails[0]['message'] );
		$this->assertSame( 429, $this->req( 'POST', '/notifications/test-email' )->get_status() );
		$this->assertCount( 1, $this->mails );
		$this->clock_at( self::T0 + 61 );
		$this->assertSame( 200, $this->req( 'POST', '/notifications/test-email' )->get_status() );
		$this->clock_at( self::T0 + 200 );
		$this->assertSame( 400, $this->req( 'POST', '/notifications/test-email', array( 'to' => 'x@y.z' ) )->get_status() );
	}

	public function test_permissions() {
		$this->assertSame( 403, $this->req( 'POST', '/notifications/test-email', null, false )->get_status(), 'nonce needed' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/notifications/prefs', null, false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/notifications/prefs', null, false )->get_status() );
		$this->assertSame( 403, $this->req( 'POST', '/notifications/test-email' )->get_status() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_privacy_export_and_erase_cover_email_meta() {
		$this->recipients->save_prefs( $this->admin, array( 'digest' => 'daily' ) );
		$email = get_userdata( $this->admin )->user_email;
		$data  = wp_json_encode( \BuddyBot\Advisor\Support\Privacy::export( $email )['data'] );
		$this->assertStringContainsString( 'bbai_email_prefs', $data );
		\BuddyBot\Advisor\Support\Privacy::erase( $email );
		$this->assertSame( '', get_user_meta( $this->admin, Options::USER_META_EMAIL_PREFS, true ) );
		$this->assertSame( array(), get_option( Options::SETTINGS )[ Options::SET_EMAIL_RECIPIENTS ], 'erased user leaves the recipient list' );
	}
}
