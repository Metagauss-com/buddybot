<?php
/**
 * Hourly digest tick and email hook wiring (SRS 10 NTF-102..104, NTF-107; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications\Email;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron event `bbai_digest` (hourly; scheduled from `bbai_daily` and admin_init, cleared with the
 * module's other cron hooks through `Options::CRON_HOOKS`). Each tick sends a digest to every
 * recipient whose hour it is and whose period has passed, or who has one retry pending after a
 * failure. Rolling ceiling: 3 non-critical mails per 7 days; over it the digest waits (its content
 * stays unsent and is folded into the next one) and info AI-NTF-002 is logged once a day.
 */
final class Scheduler {

	public const MAX_PER_WEEK = 3;

	/**
	 * Adds the hooks (every context; cheap).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( Options::CRON_DIGEST, array( self::class, 'on_tick' ) );
		add_action( CronQueue::DAILY, array( self::class, 'ensure' ), 20 );
		add_action( 'admin_init', array( self::class, 'ensure' ) );
		add_action( 'bbai_notice_critical', array( self::class, 'on_critical' ), 10, 2 );
	}

	/**
	 * Schedules the hourly event once (next full hour); nothing before the module is installed (TST-048).
	 *
	 * @return bool Whether an event is scheduled.
	 */
	public static function ensure(): bool {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return false;
		}
		if ( ! Migrator::is_installed() ) {
			return false;
		}
		if ( false !== wp_next_scheduled( Options::CRON_DIGEST ) ) {
			return true;
		}
		$next = ( intdiv( Clock::now(), HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS;
		return true === wp_schedule_event( $next, 'hourly', Options::CRON_DIGEST, array(), true );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function on_tick(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		$c = Bootstrap::container();
		if ( null === $c || ! Migrator::is_installed() ) {
			return;
		}
		try {
			self::tick( $c->get( 'email.recipients' ), $c->get( 'email.digest' ), $c->get( 'email.mailer' ), $c->get( 'repo.notices' ), $c->get( 'logger' ) );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * `bbai_notice_critical` listener.
	 *
	 * @param mixed $notice Notice row.
	 * @param mixed $is_new Inserted (true) or merged (false); both are handled the same way.
	 * @return void
	 */
	public static function on_critical( $notice, $is_new = true ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		unset( $is_new );
		$c = Bootstrap::container();
		if ( null === $c || ! is_array( $notice ) ) {
			return;
		}
		try {
			$c->get( 'email.critical' )->handle( $notice );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * One tick. Returns the number of digests sent.
	 *
	 * @param Recipients       $recipients Recipients.
	 * @param DigestBuilder    $builder    Builder.
	 * @param Mailer           $mailer     Mailer.
	 * @param NoticeRepository $notices    Notices.
	 * @param object|null      $logger     Logger.
	 * @return int
	 */
	public static function tick( Recipients $recipients, DigestBuilder $builder, Mailer $mailer, NoticeRepository $notices, $logger = null ): int {
		if ( ! Mailer::enabled() || Mailer::muted() ) {
			return 0;
		}
		$now  = Clock::now();
		$hour = (int) wp_date( 'G', $now );
		$sent = 0;
		foreach ( $recipients->ids() as $uid ) {
			$period = $recipients->period_days( $uid );
			if ( 0 === $period ) {
				continue;
			}
			$st  = $recipients->state( $uid );
			$due = $hour === $recipients->prefs( $uid )['hour'] && ( 0 === $st['last_digest'] || $now - $st['last_digest'] >= $period * DAY_IN_SECONDS - HOUR_IN_SECONDS );
			if ( ! $due && ! $st['retry'] ) {
				continue;
			}
			$was_retry   = $st['retry'];
			$st['retry'] = false;
			if ( Recipients::within( $st['sent'], 7 * DAY_IN_SECONDS ) >= self::MAX_PER_WEEK ) {
				if ( $now - $st['fold_logged'] >= DAY_IN_SECONDS ) {
					$st['fold_logged'] = $now;
					self::log_fold( $logger, $uid );
				}
				$recipients->save_state( $uid, $st );
				continue;
			}
			$user   = get_userdata( $uid );
			$digest = $user instanceof \WP_User ? $builder->build( $user, $st['last_digest'], $st['folded'] ) : null;
			if ( null === $digest ) {
				if ( $due ) {
					$st['last_digest'] = $now; // Nothing to say: the period restarts, no mail.
				}
				$recipients->save_state( $uid, $st );
				continue;
			}
			if ( $mailer->send( $user, 'digest', $digest['subject'], $digest['body'] ) ) {
				$st['last_digest'] = $now;
				$st['sent'][]      = $now;
				$st['folded']      = 0;
				$notices->mark_emailed( $digest['notice_ids'], Clock::now_gmt() );
				++$sent;
			} else {
				$st['retry'] = ! $was_retry; // Retry once at the next tick, never more.
			}
			$recipients->save_state( $uid, $st );
		}
		return $sent;
	}

	/**
	 * Info AI-NTF-002.
	 *
	 * @param object|null $logger Logger.
	 * @param int         $uid    Recipient.
	 * @return void
	 */
	private static function log_fold( $logger, int $uid ): void {
		if ( is_object( $logger ) && method_exists( $logger, 'info' ) ) {
			$logger->info(
				'Some emails were combined to avoid sending too many.',
				array(
					'channel' => 'email',
					'code'    => 'AI-NTF-002',
					'kind'    => 'digest',
					'user_id' => $uid,
				)
			);
		}
	}
}
