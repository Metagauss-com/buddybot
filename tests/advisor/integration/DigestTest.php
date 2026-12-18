<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EmailTestCase.php';

use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Notifications\Email\DigestBuilder;
use BuddyBot\Advisor\Notifications\Email\Scheduler;
use BuddyBot\Advisor\Storage\Options;

/**
 * Email digest (WP-17f, SRS 10 NTF-102..104, NTF-120, AC-10-G, AC-10-H).
 *
 * @covers-req NTF-102
 * @covers-req NTF-103
 * @covers-req NTF-104
 */
class DigestTest extends EmailTestCase {

	private function prefs( $digest, $hour = null ) {
		$this->recipients->save_prefs( $this->admin, array( 'digest' => $digest, 'hour' => $hour ) );
	}

	private function last_digest( $ts ) {
		$st                = $this->recipients->state( $this->admin );
		$st['last_digest'] = $ts;
		$this->recipients->save_state( $this->admin, $st );
	}

	/** Ticks every hour from $from (inclusive) for $hours hours. */
	private function run_hours( $from, $hours, ?callable $each = null ) {
		for ( $h = 0; $h < $hours; $h++ ) {
			$this->clock_at( $from + $h * HOUR_IN_SECONDS );
			if ( $each ) {
				$each( $from + $h * HOUR_IN_SECONDS );
			}
			$this->tick();
		}
	}

	public function test_ac_10_g_no_news_no_mail_for_30_days() {
		foreach ( array( 'daily', 'weekly' ) as $freq ) {
			$this->prefs( $freq );
			$this->run_hours( self::T0, 30 * 24 );
		}
		$this->assertSame( array(), $this->mails );
	}

	public function test_ac_10_h_ten_suggestions_three_runs_one_weekly_digest_top_five() {
		$this->prefs( 'weekly' );
		$this->last_digest( self::T0 );
		$plan = array( 1 => array( 1, 2, 3, 4 ), 3 => array( 5, 6, 7 ), 5 => array( 8, 9, 10 ) );
		$this->run_hours(
			self::T0 + HOUR_IN_SECONDS,
			7 * 24 + 23,
			function ( $now ) use ( $plan ) {
				foreach ( $plan as $day => $prios ) {
					if ( self::T0 + $day * DAY_IN_SECONDS === $now ) {
						foreach ( $prios as $p ) {
							$this->suggestion( 'Suggestion P' . $p, $p, $now );
						}
					}
				}
			}
		);
		$this->assertCount( 1, $this->mails );
		$m = $this->mails[0];
		$this->assertStringContainsString( '10 new suggestions are ready to review', $m['subject'] );
		$this->assertStringContainsString( 'NEW SUGGESTIONS READY (10)', $m['message'] );
		foreach ( array( 10, 9, 8, 7, 6 ) as $p ) {
			$this->assertStringContainsString( '- Suggestion P' . $p . ' ', $m['message'] );
		}
		$this->assertStringNotContainsString( 'Suggestion P5 ', $m['message'] );
		$this->assertStringContainsString( '...and 5 more.', $m['message'] );
		$this->assertSame( self::T0 + 7 * DAY_IN_SECONDS, $this->recipients->state( $this->admin )['last_digest'] );
	}

	public function test_daily_vs_weekly_and_free_plan_clamp() {
		$this->prefs( 'daily' );
		$this->last_digest( self::T0 );
		$add = function ( $now ) {
			if ( 1 === (int) gmdate( 'G', $now ) ) {
				$this->suggestion( 'Daily item ' . $now, 1, $now );
			}
		};
		$this->run_hours( self::T0 + HOUR_IN_SECONDS, 3 * 24, $add );
		$this->assertCount( 3, $this->mails, 'daily: one per day' );

		$this->mails    = array();
		$this->min_days = 7; // Free plan: daily clamped to weekly (D-007).
		$this->last_digest( self::T0 + 3 * DAY_IN_SECONDS );
		$this->run_hours( self::T0 + 3 * DAY_IN_SECONDS + HOUR_IN_SECONDS, 7 * 24, $add );
		$this->assertCount( 1, $this->mails, 'clamped: one in 7 days' );
		$this->assertSame( self::T0 + 10 * DAY_IN_SECONDS, $this->recipients->state( $this->admin )['last_digest'] );
	}

	public function test_recipient_hour_respected() {
		$this->prefs( 'daily', 15 );
		$this->suggestion( 'Afternoon item', 1, self::T0 - HOUR_IN_SECONDS );
		$this->tick();
		$this->assertSame( array(), $this->mails, '09:00 is not the hour' );
		$this->run_hours( self::T0 + HOUR_IN_SECONDS, 6 );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 15, (int) gmdate( 'G', $this->recipients->state( $this->admin )['last_digest'] ) );
	}

	public function test_ceiling_folds_excess_and_logs_ai_ntf_002() {
		$this->prefs( 'daily' );
		$this->last_digest( self::T0 );
		$this->run_hours(
			self::T0 + HOUR_IN_SECONDS,
			8 * 24,
			function ( $now ) {
				if ( 1 === (int) gmdate( 'G', $now ) ) {
					$this->suggestion( 'Day item ' . gmdate( 'md', $now ), 1, $now );
				}
			}
		);
		// Sent days 1, 2, 3; days 4..7 held (3 per rolling 7 days); day 8 sends again with the folded items.
		$this->assertCount( 4, $this->mails );
		$last = end( $this->mails )['message'];
		foreach ( array( '0605', '0606', '0607', '0608', '0609' ) as $md ) {
			$this->assertStringContainsString( 'Day item ' . $md, $last, $md );
		}
		$fold = $this->lines_with_code( 'AI-NTF-002' );
		$this->assertCount( 4, $fold, 'logged once per held day' );
		$this->assertSame( 'info', $fold[0][0] );
	}

	public function test_notice_mailed_once_and_footer() {
		$this->prefs( 'daily' );
		$this->last_digest( self::T0 - DAY_IN_SECONDS );
		$id = $this->svc->raise( 'outcomes_ready', 'outcomes:2026-W23', array( 'count' => 2 ) );
		$this->tick();
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'OTHER UPDATES (1)', $this->mails[0]['message'] );
		$this->assertStringContainsString( '2 applied changes have results', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Change how often you get these: ' . admin_url( 'admin.php?page=bbai&tab=settings&section=notifications' ), $this->mails[0]['message'] );
		$this->assertNotNull( $this->notices->find( $id )['emailed_gmt'] );
		$this->clock_at( self::T0 + DAY_IN_SECONDS );
		$this->tick();
		$this->assertCount( 1, $this->mails, 'the notice is never mailed twice' );
	}

	public function test_failed_digest_retried_once_at_next_tick() {
		$this->prefs( 'daily' );
		$this->suggestion( 'Retry item', 1, self::T0 - HOUR_IN_SECONDS );
		$this->mail_result = false;
		$this->run_hours( self::T0, 5 );
		$this->assertCount( 2, $this->mails, 'first try + one retry, no loop' );
		$this->mail_result = true;
		$this->run_hours( self::T0 + DAY_IN_SECONDS, 1 );
		$this->assertCount( 3, $this->mails, 'next slot sends' );
	}

	public function test_off_and_post_permissions() {
		$this->prefs( 'off' );
		$this->suggestion( 'Hidden', 1, self::T0 - HOUR_IN_SECONDS );
		$this->tick();
		$this->assertSame( array(), $this->mails );

		$this->prefs( 'daily' );
		$private = self::factory()->post->create( array( 'post_status' => 'private', 'post_author' => $this->admin ) );
		$this->suggestion( 'Private post item', 2, self::T0 - HOUR_IN_SECONDS, array( 'post_id' => $private ) );
		$deny = static function ( $caps, $cap, $uid, $args ) use ( $private ) {
			return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $private ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		$this->tick();
		remove_filter( 'map_meta_cap', $deny, 10 );
		$this->assertCount( 1, $this->mails );
		$this->assertStringNotContainsString( 'Private post item', $this->mails[0]['message'] );
	}

	public function test_hourly_event_scheduled_and_cleared_with_module_hooks() {
		wp_clear_scheduled_hook( Options::CRON_DIGEST );
		$this->assertTrue( Scheduler::ensure() );
		$this->assertSame( 'hourly', wp_get_schedule( Options::CRON_DIGEST ) );
		$this->assertTrue( Scheduler::ensure(), 'idempotent' );
		$this->assertContains( 'bbai_digest', Options::CRON_HOOKS );
		$this->assertContains( 'bbai_digest', \BuddyBot\Advisor\Uninstaller::CRON_HOOKS );
		( new CronQueue() )->clear_all();
		$this->assertFalse( wp_next_scheduled( Options::CRON_DIGEST ) );
		$this->assertSame( 10, has_action( Options::CRON_DIGEST, array( Scheduler::class, 'on_tick' ) ) );
	}

	public function test_title_trimmed_to_90_single_line_no_tags() {
		$t = DigestBuilder::title( "<b>Bold</b>\n" . str_repeat( 'Long title ', 20 ) );
		$this->assertLessThanOrEqual( 90, mb_strlen( $t ) );
		$this->assertStringNotContainsString( "\n", $t );
		$this->assertStringNotContainsString( '<b>', $t );
		$this->assertSame( 'Fix this', DigestBuilder::title( 'Fix this sk-abcdef1234567890' ) );
	}
}
