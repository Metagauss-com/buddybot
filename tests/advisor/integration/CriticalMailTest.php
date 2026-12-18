<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Notifications\Email\Recipients;

/**
 * Critical emails (WP-17f, SRS 10 NTF-102, NTF-104, NTF-120, AC-10-I).
 *
 * @covers-req NTF-102
 * @covers-req NTF-120
 */
class CriticalMailTest extends EmailTestCase {

	public function test_ac_10_i_revoked_google_token_one_mail_per_seven_days_resolve_in_app_only() {
		$id = $this->svc->raise( 'connection_problem', 'conn:google:auth' ); // Fires bbai_notice_critical -> CriticalMailer.
		$this->assertCount( 1, $this->mails );
		$m = $this->mails[0];
		$this->assertStringContainsString( 'Action needed: A Google connection needs attention', $m['subject'] );
		$this->assertStringContainsString( 'WHAT HAPPENED', $m['message'] );
		$this->assertStringContainsString( 'We will not send another message about this for 7 days.', $m['message'] );
		$this->assertStringContainsString( admin_url( 'admin.php?page=bbai&tab=settings&section=notifications' ), $m['message'] );
		$this->assertNotNull( $this->notices->find( $id )['emailed_gmt'] );

		for ( $d = 0; $d < 7; $d++ ) {
			$this->clock_at( self::T0 + $d * DAY_IN_SECONDS + 3600 );
			$this->svc->raise( 'connection_problem', 'conn:google:auth' );
		}
		$this->assertCount( 1, $this->mails, 'no repeat within 7 days' );

		$this->svc->resolve( 'conn:google:auth' );
		$this->assertCount( 1, $this->mails, 'resolved: in-app only' );

		$this->clock_at( self::T0 + 8 * DAY_IN_SECONDS );
		$this->svc->raise( 'connection_problem', 'conn:google:auth' );
		$this->assertCount( 2, $this->mails, 'after the cooldown a new incident mails again' );
	}

	public function test_three_per_24h_cap_folds_into_next_digest() {
		$keys = array( 'aikey:openai:auth', 'conn:google:auth', 'budget_paused:2026-06', 'run_failed:x:2026-06-01' );
		$types = array( 'ai_key_invalid', 'connection_problem', 'budget_paused', 'run_failed' );
		foreach ( $keys as $i => $k ) {
			$this->svc->raise( $types[ $i ], $k );
		}
		$this->assertCount( 3, $this->mails );
		$st = $this->recipients->state( $this->admin );
		$this->assertSame( 1, $st['folded'] );

		// The next digest carries the held-back alert.
		$this->recipients->save_prefs( $this->admin, array( 'digest' => 'daily' ) );
		$this->clock_at( self::T0 + DAY_IN_SECONDS );
		$this->tick();
		$this->assertCount( 4, $this->mails );
		$this->assertStringContainsString( '1 alert was held back to avoid too many emails', $this->mails[3]['message'] );
		$this->assertSame( 0, $this->recipients->state( $this->admin )['folded'] );
	}

	public function test_critical_pref_off_and_non_recipient_get_nothing() {
		$this->recipients->save_prefs( $this->admin, array( 'critical' => false ) );
		$other = $this->second_admin();
		$this->svc->raise( 'ai_key_invalid', 'aikey:openai:auth' );
		$this->assertSame( array(), $this->mails );
		$this->assertSame( array( $this->admin ), $this->recipients->ids(), 'the other admin is not selected' );
		unset( $other );
	}

	public function test_digest_class_raise_sends_no_critical_mail() {
		$this->svc->raise( 'review_ready', 'review_ready:1', array( 'count' => 3 ) );
		$this->assertSame( array(), $this->mails );
		$this->assertSame( 0, Recipients::within( $this->recipients->state( $this->admin )['crit'], DAY_IN_SECONDS ) );
	}
}
