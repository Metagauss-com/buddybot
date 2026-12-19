<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Notifications\Center;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Center listeners and the daily watch (WP-17e): each source raises the right type and dedupe
 * key, fixing the cause resolves it.
 *
 * @covers-req NTF-002
 * @covers-req NTF-021
 * @covers-req NTF-022
 * @covers-req SUG-041
 */
class NoticeCenterTest extends NoticesTestCase {

	public function tear_down() {
		$c = Bootstrap::container();
		$c->set( 'health', fn() => new HealthCheck( HealthCheck::default_checks() ) );
		$c->set( 'budget', fn( $c ) => new Budget_Guard( $c->get( 'repo.ledger' ), $c->get( 'catalogue.models' ) ) );
		delete_option( Options::BUDGET );
		delete_transient( Options::TRANSIENT_HEALTH );
		parent::tear_down();
	}

	private function mkrun( array $over = array() ) {
		return ( new RunRepository() )->create(
			$over + array(
				'trigger_type' => 'manual',
				'mode'         => 'analysis',
				'status'       => 'completed',
			)
		);
	}

	private function open( $key ) {
		return $this->notices->find_open_by_key( $key );
	}

	public function test_review_ready_one_notice_per_run_with_count() {
		$run = $this->mkrun();
		$rid = (int) $run['id'];
		for ( $i = 0; $i < 3; $i++ ) {
			$sid = ApplyKit::plain( 'new_post', array( 'run_id' => $rid ) );
			do_action( 'bbai_suggestion_ready', $this->repo->find( $sid ) );
		}
		do_action( 'bbai_run_completed', $run );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'review_ready', $rows[0]['type'] );
		$this->assertSame( 'review_ready:' . $rid, $rows[0]['dedupe_key'] );
		$this->assertSame( 3, json_decode( $rows[0]['payload'], true )['count'] );
		$this->assertStringStartsWith( '3 new suggestions', $rows[0]['title'] );

		do_action( 'bbai_run_completed', $this->mkrun( array( 'mode' => 'refresh' ) ) );
		$this->assertCount( 1, $this->rows(), 'refresh runs raise nothing' );
	}

	public function test_empty_run_completed_and_failed_run_resolved_by_clean_run() {
		$fail = $this->mkrun( array( 'status' => 'failed' ) );
		do_action( 'bbai_run_status_changed', (int) $fail['id'], 'failed', 'running' );
		$failed = $this->rows();
		$this->assertSame( 'run_failed', $failed[0]['type'] );
		$this->assertStringStartsWith( 'run_failed:failed:', $failed[0]['dedupe_key'] );

		$ok = $this->mkrun();
		do_action( 'bbai_run_completed', $ok );
		$this->assertNotNull( $this->open( 'run_completed:' . $ok['id'] ) );
		$this->assertNotNull( $this->notices->find( (int) $failed[0]['id'] )['dismissed_gmt'], 'clean run resolves run_failed' );
	}

	public function test_budget_paused_and_host_limit_resolve_on_resume() {
		$run = $this->mkrun(
			array(
				'status'       => 'paused',
				'pause_reason' => 'host_time_limit',
			)
		);
		$id  = (int) $run['id'];
		do_action( 'bbai_budget_paused', $id, 'month' );
		do_action( 'bbai_run_status_changed', $id, 'paused', 'running' );
		$ym = gmdate( 'Y-m', \BuddyBot\Advisor\Support\Clock::now() );
		$this->assertNotNull( $this->open( 'budget_paused:' . $ym ) );
		$this->assertNotNull( $this->open( 'hostlimit:' . $id ) );
		do_action( 'bbai_run_status_changed', $id, 'running', 'paused' );
		$this->assertNull( $this->open( 'budget_paused:' . $ym ) );
		$this->assertNull( $this->open( 'hostlimit:' . $id ) );
	}

	public function test_circuit_auth_raises_and_close_resolves() {
		do_action( 'bbai_circuit_opened', 'openai', array( 'kind' => 'timed' ) );
		$this->assertSame( array(), $this->rows(), 'timed circuits are not notices' );
		do_action( 'bbai_circuit_opened', 'openai', array( 'kind' => 'auth' ) );
		do_action( 'bbai_circuit_opened', 'google', array( 'kind' => 'auth' ) );
		$this->assertSame( 'ai_key_invalid', $this->open( 'aikey:openai:auth' )['type'] );
		$this->assertSame( 'connection_problem', $this->open( 'conn:google:auth' )['type'] );
		do_action( 'bbai_circuit_closed', 'openai' );
		do_action( 'bbai_circuit_closed', 'google' );
		$this->assertNull( $this->open( 'aikey:openai:auth' ) );
		$this->assertNull( $this->open( 'conn:google:auth' ) );
	}

	public function test_manual_task_mirror_done_and_discard() {
		$sid = ApplyKit::plain(
			'manual_task',
			array(
				'payload' => array(
					'steps'             => array(
						array(
							'n'    => 1,
							'text' => 'Open Search Console > Sitemaps.',
						),
						array(
							'n'         => 2,
							'copy_text' => 'Secret post body paragraph.',
							'old_text'  => 'Old post body text.',
						),
					),
					'why_not_automated' => 'It needs your Google login.',
				),
			)
		);
		do_action( 'bbai_suggestion_ready', $this->repo->find( $sid ) );
		$n = $this->open( 'manual_task:' . $sid );
		$this->assertSame( array( 'Open Search Console > Sitemaps.' ), $n['payload']['steps'] );
		$this->assertStringNotContainsString( 'post body', wp_json_encode( $n ) );
		$this->assertIsArray( Bootstrap::container()->get( 'apply' )->complete_task( $sid, $this->admin ) );
		$done = $this->notices->find( (int) $n['id'] );
		$this->assertNotNull( $done['done_gmt'], 'done in the suggestion -> done on the notice' );

		$other = ApplyKit::plain( 'manual_task' );
		do_action( 'bbai_suggestion_ready', $this->repo->find( $other ) );
		do_action( 'bbai_suggestion_status_changed', $other, 'discarded_idea', 'proposed' );
		$this->assertNull( $this->open( 'manual_task:' . $other ) );
	}

	public function test_quarantine_raised_and_resolved_when_cleared() {
		$pid = self::factory()->post->create();
		update_post_meta( $pid, Options::POST_META_QUARANTINE, array( 'stage' => 'digest' ) );
		do_action( 'bbai_post_quarantined', $pid, 'digest', 4 );
		$n = $this->open( 'quarantine:' . $pid );
		$this->assertSame( 'quarantine', $n['type'] );
		$this->assertSame( 0, Center::watch_quarantine( $this->svc ) );
		delete_post_meta( $pid, Options::POST_META_QUARANTINE );
		$this->assertSame( 1, Center::watch_quarantine( $this->svc ) );
		$this->assertNull( $this->open( 'quarantine:' . $pid ) );
	}

	public function test_watch_stale_and_pending() {
		$old = gmdate( 'Y-m-d H:i:s', \BuddyBot\Advisor\Support\Clock::now() - 8 * DAY_IN_SECONDS );
		ApplyKit::plain( 'new_post', array( 'created_gmt' => $old ) );
		for ( $i = 0; $i < 3; $i++ ) {
			ApplyKit::plain( 'new_post', array( 'status' => 'stale' ) );
		}
		$this->assertSame( 1, Center::watch_stale( $this->svc ) );
		$this->assertSame( 1, Center::watch_pending( $this->svc ) );
		$types = array_column( $this->rows(), 'type' );
		$this->assertContains( 'stale_suggestions', $types );
		$this->assertContains( 'review_pending', $types );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . $this->repo->table() . ' SET status = %s', 'applied' ) ); // phpcs:ignore
		$this->assertSame( 0, Center::watch_stale( $this->svc ) );
		$this->assertSame( 0, Center::watch_pending( $this->svc ) );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ), 'both resolved' );
	}

	public function test_watch_budget_warning_at_80_percent() {
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000 ) );
		$spent = 700000;
		Bootstrap::container()->set(
			'budget',
			function () use ( &$spent ) {
				return new class( $spent ) {
				public $m;
				public function __construct( &$m ) {
					$this->m = &$m;
				}
				public function spent( $run, $unit ) {
					return array(
						'run'   => 0,
						'day'   => 0,
						'month' => $this->m,
					);
				}
				};
			}
		);
		$this->assertSame( 0, Center::watch_budget( $this->svc ) );
		$spent = 850000;
		$this->assertSame( 1, Center::watch_budget( $this->svc ) );
		$this->assertSame( 'budget_warning', $this->rows()[0]['type'] );
		$spent = 100000;
		Center::watch_budget( $this->svc );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ) );
	}

	private function spend( int $micros ): void {
		Bootstrap::container()->set(
			'budget',
			static function () use ( $micros ) {
				return new class( $micros ) {
					private $m;
					public function __construct( $m ) {
						$this->m = $m;
					}
					public function spent( $run, $unit ) {
						return array(
							'run'   => 0,
							'day'   => 0,
							'month' => $this->m,
						);
					}
				};
			}
		);
	}

	/**
	 * H-50: trigger and text use the configured "Warn me at" percentage.
	 *
	 * @dataProvider warn_levels
	 */
	public function test_h50_budget_warning_uses_the_configured_percentage( int $pct, int $below, int $at ) {
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000, 'warn_pct' => $pct ) );
		$this->spend( $below );
		$this->assertSame( 0, Center::watch_budget( $this->svc ), 'below the threshold' );
		$this->spend( $at );
		$this->assertSame( 1, Center::watch_budget( $this->svc ) );
		$row = $this->rows()[0];
		$this->assertSame( 'budget_warning', $row['type'] );
		$this->assertStringContainsString( $pct . '% or more of this month', $row['body'] );
		$this->assertStringNotContainsString( 'More than 80%', $row['body'] );
	}

	public function warn_levels() {
		return array(
			'50' => array( 50, 490000, 500000 ),
			'80' => array( 80, 790000, 800000 ),
			'95' => array( 95, 940000, 950000 ),
		);
	}

	public function test_h50_changing_the_setting_rewrites_the_open_notice_text() {
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000, 'warn_pct' => 80 ) );
		$this->spend( 900000 );
		Center::watch_budget( $this->svc );
		$this->assertStringContainsString( '80% or more', $this->rows()[0]['body'] );
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000, 'warn_pct' => 90 ) );
		Center::watch_budget( $this->svc );
		$rows = $this->rows();
		$this->assertCount( 1, $rows, 'same notice, not a second one' );
		$this->assertStringContainsString( '90% or more', $rows[0]['body'] );
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000, 'warn_pct' => 95 ) );
		Center::watch_budget( $this->svc );
		$this->assertSame( 0, $this->svc->unread_count( $this->admin ), 'spend is below the new threshold: resolved' );
	}

	public function test_h50_percentage_is_clamped_to_1_to_99_and_defaults_to_80_in_text() {
		update_option( Options::BUDGET, array( 'month_cap_micros' => 1000000, 'warn_pct' => 100 ) );
		$this->spend( 990000 );
		$this->assertSame( 1, Center::watch_budget( $this->svc ) );
		$this->assertStringContainsString( '99% or more', $this->rows()[0]['body'] );
		$this->assertStringContainsString( '80% or more', \BuddyBot\Advisor\Notifications\Types::text( 'budget_warning' )[1] );
		$this->assertStringContainsString( '80% or more', \BuddyBot\Advisor\Notifications\Types::text( 'budget_warning', 250 )[1] );
	}

	public function test_h50_critical_email_carries_the_same_percentage() {
		$tokens = \BuddyBot\Advisor\Notifications\Email\CriticalMailer::tokens( array( 'type' => 'budget_warning', 'payload' => array( 'count' => 65 ) ) );
		$this->assertStringContainsString( '65% or more', wp_json_encode( $tokens ) );
	}

	public function test_watch_health_fail_raises_ok_resolves() {
		$status = array(
			'cron'   => 'fail',
			'google' => 'fail',
		);
		$make   = static function ( $id ) use ( &$status ) {
			return new class( $id, $status ) implements Check {
				private $id;
				private $s;
				public function __construct( $id, &$s ) {
					$this->id = $id;
					$this->s  = &$s;
				}
				public function id(): string {
					return $this->id;
				}
				public function run(): Result {
					return new Result( $this->id, $this->s[ $this->id ], 'fail' === $this->s[ $this->id ] ? 'AI-SYS-004' : '' );
				}
			};
		};
		Bootstrap::container()->set( 'health', fn() => new HealthCheck( array( $make( 'cron' ), $make( 'google' ) ) ) );
		$this->assertSame( 2, Center::watch_health( $this->svc ) );
		$this->assertSame( 'health_issue', $this->open( 'health:cron' )['type'] );
		$this->assertSame( 'connection_problem', $this->open( 'conn:google:ai-sys-004' )['type'] );
		$status = array(
			'cron'   => 'ok',
			'google' => 'ok',
		);
		$this->assertSame( 0, Center::watch_health( $this->svc ) );
		$this->assertNull( $this->open( 'health:cron' ) );
		$this->assertNull( $this->open( 'conn:google:ai-sys-004' ) );
	}

	public function test_daily_tasks_and_status_seam() {
		$tasks = apply_filters( 'bbai_daily_tasks', array() );
		$this->assertArrayHasKey( 'notices_watch', $tasks );
		$this->assertArrayHasKey( 'notices_prune', $tasks );
		$this->svc->raise( 'review_ready', 'review_ready:77', array( 'count' => 1 ) );
		$this->assertSame( 1, apply_filters( 'bbai_unread_count', 0, $this->admin ) );
	}
}
