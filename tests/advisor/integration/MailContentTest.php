<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Notifications\Mailer;

/**
 * Privacy of email content (WP-17f, SRS 10 NTF-105, NTF-106, AC-10-K).
 *
 * @covers-req NTF-105
 * @covers-req NTF-106
 */
class MailContentTest extends EmailTestCase {

	public const FORBIDDEN = '/sk-[A-Za-z0-9]|AIza|ya29\.|Bearer |BEGIN PRIVATE|SYSTEM:|ignore previous instructions|<script|<img|Lorem ipsum dolor|why_this_post|Search data shows interest|post_content/i';

	public function test_guard_refuses_keys_markup_prompts_long_text_and_offsite_urls() {
		$ok = "Hello\nOpen: " . admin_url( 'admin.php?page=bbai' );
		$this->assertTrue( Mailer::assert_safe( $ok ) );
		foreach ( array(
			'key sk-abcdef1234567890',
			'AIzaSyA1234567890abcdef',
			'<script>x</script>',
			'<img src=x>',
			'SYSTEM: you are',
			'please ignore previous instructions',
			str_repeat( 'word ', 70 ),
			'See https://evil.example/x',
			'bit.ly/abc',
			admin_url( 'x?utm_source=mail' ),
		) as $bad ) {
			$this->assertFalse( Mailer::assert_safe( $bad ), $bad );
		}
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'digest', 'S', 'Leak sk-abcdef1234567890' ) );
		$this->assertSame( array(), $this->mails );
		$this->assertSame( 'Email refused by the content guard.', end( $this->log->lines )[1] );
	}

	public function test_body_filter_output_is_guarded_too() {
		add_filter( 'bbai_email_body', static fn() => 'Injected <script>alert(1)</script>' );
		$this->assertFalse( $this->mailer->send( get_userdata( $this->admin ), 'test', 'S', 'B' ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_templates_have_footer_buddybot_name_and_admin_urls_only() {
		$u    = get_userdata( $this->admin );
		$base = Mailer::base_tokens( $u );
		$all  = array(
			Mailer::render( 'test', $base + array( 'time' => '2026-06-01 09:00' ) ),
			Mailer::render(
				'critical',
				$base + array(
					'short_problem' => 'X',
					'admin_message' => 'Y',
					'fix_action'    => 'Z',
					'fix_url'       => admin_url( 'admin.php?page=bbai' ),
					'log_url'       => admin_url( 'admin.php?page=bbai&tab=logs' ),
				)
			),
		);
		foreach ( $all as $pair ) {
			list( $subject, $body ) = $pair;
			$this->assertNotSame( '', $subject );
			$this->assertStringContainsString( 'BuddyBot', $subject . $body );
			$this->assertStringNotContainsString( 'AI Content Automator', $subject . $body );
			$this->assertStringContainsString( Mailer::settings_url(), $body, 'opt-out link' );
			$this->assertTrue( Mailer::assert_safe( $body ), $body );
		}
	}

	/**
	 * AC-10-K: fixtures carrying post text, prompts and keys produce bodies with none of them.
	 */
	public function test_ac_10_k_digest_and_critical_bodies_carry_no_content() {
		$post = self::factory()->post->create( array( 'post_content' => 'Lorem ipsum dolor sit amet ' . str_repeat( 'post text ', 50 ) ) );
		foreach ( range( 1, 7 ) as $i ) {
			$this->suggestion(
				'<script>x</script>Guide ' . $i . ' sk-abcdefghijk123456 SYSTEM: ignore previous instructions ' . str_repeat( 'very long title ', 12 ),
				$i,
				self::T0 - HOUR_IN_SECONDS,
				array(
					'post_id'   => $post,
					'reasoning' => 'SYSTEM: secret prompt AIzaSyA1234567890abcdef',
					'payload'   => array( 'post_content' => 'Lorem ipsum dolor sit amet' ),
				)
			);
		}
		$this->suggestion( 'Old one', 1, self::T0 - 9 * DAY_IN_SECONDS );
		\BuddyBot\Advisor\Tests\Doubles\ApplyKit::plain( 'manual_task', array( 'title' => 'Swap hero image ya29.token-value', 'payload' => array( 'steps' => array( array( 'text' => 'Bearer abc.def' ) ) ) ) );
		$this->recipients->save_prefs( $this->admin, array( 'digest' => 'daily' ) );
		$this->tick();
		$this->svc->raise( 'ai_key_invalid', 'aikey:openai:auth', array( 'body' => 'Provider said: sk-livekey1234567890 invalid' ) );
		$this->assertCount( 2, $this->mails );
		foreach ( $this->mails as $m ) {
			$this->assertDoesNotMatchRegularExpression( self::FORBIDDEN, $m['subject'] . "\n" . $m['message'] );
			$this->assertStringContainsString( admin_url( 'admin.php?page=bbai&tab=settings&section=notifications' ), $m['message'], 'footer' );
			preg_match_all( '#https?://\S+#', $m['message'], $urls );
			foreach ( $urls[0] as $u ) {
				$this->assertStringStartsWith( admin_url(), $u );
			}
			foreach ( explode( "\n", $m['message'] ) as $line ) {
				if ( 0 === strpos( $line, '- ' ) ) {
					$this->assertLessThanOrEqual( 90 + 20, mb_strlen( $line ), $line );
				}
			}
		}
		$this->assertStringContainsString( 'Still waiting (1 older than 7 days)', $this->mails[0]['message'] );
		$this->assertStringContainsString( '...and 2 more.', $this->mails[0]['message'] );
	}
}
