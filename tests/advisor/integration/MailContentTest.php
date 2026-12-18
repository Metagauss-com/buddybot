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
}
