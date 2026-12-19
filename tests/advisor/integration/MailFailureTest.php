<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Storage\Options;

/**
 * Failure handling (WP-17f, SRS 10 NTF-107, AC-10-J).
 *
 * @covers-req NTF-107
 */
class MailFailureTest extends EmailTestCase {

	public function test_three_failures_mute_for_seven_days_and_raise_one_health_notice() {
		$this->mail_result = false;
		$u                 = get_userdata( $this->admin );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertFalse( $this->mailer->send( $u, 'digest', 'S', 'B' ) );
		}
		$this->assertCount( 3, $this->mails );
		$this->assertTrue( Mailer::muted() );
		$this->assertSame( self::T0 + 7 * DAY_IN_SECONDS, (int) get_option( Options::EMAIL_MUTED_UNTIL ) );
		$this->assertCount( 3, $this->lines_with_code( 'AI-NTF-001' ) );
		foreach ( $this->lines_with_code( 'AI-NTF-001' ) as $l ) {
			$this->assertSame( 'warning', $l[0] );
		}
		$health = array_values( array_filter( $this->rows(), static fn( $r ) => 'health:email' === $r['dedupe_key'] ) );
		$this->assertCount( 1, $health );
		$this->assertSame( 'Emails aren\'t leaving this site', $health[0]['title'] );

		// Muted: further sends do not even try (no loop), no second notice.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( $this->mailer->send( $u, 'digest', 'S', 'B' ) );
		}
		$this->assertCount( 3, $this->mails );
		$this->assertCount( 1, array_filter( $this->rows(), static fn( $r ) => 'health:email' === $r['dedupe_key'] ) );

		// After 7 days mail flows again; a success resets the failure count.
		$this->clock_at( self::T0 + 7 * DAY_IN_SECONDS + 1 );
		$this->mail_result = true;
		$this->assertTrue( $this->mailer->send( $u, 'digest', 'S', 'B' ) );
		$this->assertFalse( get_option( Options::EMAIL_FAILURES ) );
	}

	public function test_wp_mail_failed_counts_as_failure() {
		$this->mail_result = null; // Let wp_mail run; PHPMailer is replaced by the test mock.
		remove_all_filters( 'pre_wp_mail' );
		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP said sk-secret123456789 no' ) );
				return false;
			}
		);
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ) );
		$l = $this->lines_with_code( 'AI-NTF-001' );
		$this->assertCount( 1, $l );
		$this->assertSame( 'wp_mail_failed', $l[0][2]['error'] );
		$this->assertStringNotContainsString( 'sk-secret', (string) wp_json_encode( $this->log->lines ), 'no verbatim error text' );
		$this->assertSame( 1, (int) get_option( Options::EMAIL_FAILURES ) );
	}

	public function test_test_email_ignores_mute_and_success_clears_it() {
		update_option( Options::EMAIL_MUTED_UNTIL, self::T0 + 3600 );
		$u = get_userdata( $this->admin );
		$this->assertFalse( $this->mailer->send( $u, 'digest', 'S', 'B' ) );
		$this->assertTrue( $this->mailer->send( $u, 'test', 'S', 'B', true ) );
		$this->assertFalse( Mailer::muted() );
	}
}
