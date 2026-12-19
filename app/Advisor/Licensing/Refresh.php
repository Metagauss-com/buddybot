<?php
/**
 * Plan snapshot refresh from the Freemius SDK (SRS 11 LIC-043, LIC-044, LIC-070; NTF-002; WP-20a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One refresh path for SDK events, the daily `license` task and `wp bbai plan refresh`:
 * Entitlements::refresh() (FreemiusSource -> SnapshotStore; fires `bbai_plan_changed( $old, $new )`),
 * then the trial notices: `trial_ending` (in-app only) once when the trial ends within 2 days, and the
 * AI-LIC-003 notice once when a trial ended on the free plan. No email for either (LIC-091).
 */
final class Refresh {

	/**
	 * SDK events that change the licence, plan, trial or account (names checked in SDK 2.13.5).
	 */
	public const EVENTS = array(
		'after_license_change',
		'after_account_plan_sync',
		'after_premium_version_activation',
		'after_account_connection',
		'after_license_activation',
		'after_license_deactivation',
		'after_account_delete',
	);

	public const TRIAL_OPTION = 'bbai_trial_watch';
	public const TOAST_OPTION = 'bbai_plan_toast';
	public const TRIAL_WINDOW = 172800;
	public const TOAST_TTL    = 86400;

	/**
	 * Hooks (every context; nothing is constructed here).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'bbai_fs_loaded', array( self::class, 'hook_sdk' ) );
		add_filter( 'bbai_daily_tasks', array( self::class, 'add_task' ), 15 );
		add_action( 'bbai_plan_changed', array( self::class, 'on_plan_changed' ), 10, 2 );
	}

	/**
	 * `bbai_fs_loaded`: listens to the SDK licence/plan/account events.
	 *
	 * @return void
	 */
	public static function hook_sdk(): void {
		$fs = function_exists( 'bbai_fs' ) ? bbai_fs() : null;
		if ( ! is_object( $fs ) || ! is_callable( array( $fs, 'add_action' ) ) ) {
			return;
		}
		foreach ( self::EVENTS as $event ) {
			$fs->add_action( $event, array( self::class, 'on_sdk_event' ), 10, 0 );
		}
	}

	/**
	 * SDK event callback.
	 *
	 * @return void
	 */
	public static function on_sdk_event(): void {
		self::run();
	}

	/**
	 * Filter bbai_daily_tasks: adds `license`.
	 *
	 * @param mixed $tasks Tasks.
	 * @return mixed
	 */
	public static function add_task( $tasks ) {
		if ( ! is_array( $tasks ) ) {
			return $tasks;
		}
		$tasks['license'] = array( self::class, 'run' );
		return $tasks;
	}

	/**
	 * Refreshes the snapshot through the licence client, then checks the trial notices.
	 *
	 * @return string `license client unavailable` or `plan: <key>`.
	 */
	public static function run(): string {
		$c = Bootstrap::container();
		if ( null === $c || null === $c->get( 'license.client' ) ) {
			return 'license client unavailable';
		}
		$e = $c->get( 'entitlements' );
		$e->refresh();
		self::check_trial( $c->get( 'plan.snapshot' )->get(), self::notices(), Clock::now() );
		return 'plan: ' . $e->plan_key();
	}

	/**
	 * Raises `trial_ending` (once, <= 2 days left) and the AI-LIC-003 notice (once, trial over on free).
	 *
	 * @param array              $snap Stored snapshot.
	 * @param NoticeService|null $svc  Notice service (null: nothing raised).
	 * @param int                $now  Unix time.
	 * @return string What happened: none|watching|trial_ending|trial_ended|converted.
	 */
	public static function check_trial( array $snap, ?NoticeService $svc, int $now ): string {
		$watch = get_option( self::TRIAL_OPTION, array() );
		$watch = is_array( $watch ) ? $watch : array();
		$ends  = SnapshotStore::ts( $snap['trial_ends_gmt'] ?? null );
		$hash  = '' !== (string) ( $snap['license_hash'] ?? '' ) ? substr( (string) $snap['license_hash'], 0, 12 ) : 'site';
		$key   = Types::key( 'trial_ending', array( $hash ) );
		if ( 'freemius' === ( $snap['source'] ?? '' ) && ! empty( $snap['is_trial'] ) && null !== $ends && $now < $ends ) {
			$raised = ! empty( $watch['raised'] ) && ( $watch['key'] ?? '' ) === $key;
			$out    = 'watching';
			if ( ! $raised && $ends - $now <= self::TRIAL_WINDOW && null !== $svc ) {
				$id     = $svc->raise( 'trial_ending', $key, array( 'actions' => array( 'compare_plans' ) ) );
				$raised = is_int( $id ) && $id > 0;
				$out    = $raised ? 'trial_ending' : $out;
			}
			update_option(
				self::TRIAL_OPTION,
				array(
					'key'    => $key,
					'ends'   => gmdate( 'Y-m-d H:i:s', $ends ),
					'raised' => $raised,
				),
				false
			);
			return $out;
		}
		if ( empty( $watch['key'] ) ) {
			return 'none';
		}
		// The watched trial is over (expired, or the snapshot no longer shows it).
		$watched_ends = SnapshotStore::ts( $watch['ends'] ?? null );
		if ( null !== $watched_ends && $now < $watched_ends && ! empty( $snap['is_trial'] ) ) {
			return 'watching';
		}
		if ( null !== $svc ) {
			$svc->resolve( (string) $watch['key'] );
		}
		delete_option( self::TRIAL_OPTION );
		if ( 'free' !== ( $snap['plan'] ?? 'free' ) && empty( $snap['is_trial'] ) ) {
			return 'converted';
		}
		if ( null !== $svc ) {
			$entry = ErrorCatalogue::get( 'AI-LIC-003' );
			$svc->raise(
				'trial_ending',
				(string) $watch['key'] . ':ended',
				array(
					'code'    => 'AI-LIC-003',
					'title'   => __( 'Your trial has ended', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'body'    => is_array( $entry ) ? (string) $entry['admin_message'] : '',
					'actions' => array( 'compare_plans' ),
				)
			);
		}
		return 'trial_ended';
	}

	/**
	 * `bbai_plan_changed( $old, $new )`: stores the success toast source (LIC-070; shown by 20c).
	 *
	 * @param mixed $from Old plan key.
	 * @param mixed $to   New plan key.
	 * @return void
	 */
	public static function on_plan_changed( $from, $to ): void {
		update_option(
			self::TOAST_OPTION,
			array(
				'from' => is_string( $from ) ? $from : '',
				'to'   => is_string( $to ) ? $to : '',
				'gmt'  => Clock::now_gmt(),
			),
			false
		);
	}

	/**
	 * The toast for /entitlements: `{plan, message}` for 24 h after a plan change, else null.
	 *
	 * @param string $label Plan label of the new plan (e.g. "BuddyBot Pro").
	 * @return array|null
	 */
	public static function toast( string $label ): ?array {
		$t = get_option( self::TOAST_OPTION, array() );
		if ( ! is_array( $t ) || empty( $t['to'] ) ) {
			return null;
		}
		$ts = SnapshotStore::ts( $t['gmt'] ?? null );
		if ( null === $ts || Clock::now() - $ts > self::TOAST_TTL ) {
			return null;
		}
		return array(
			'plan'    => (string) $t['to'],
			/* translators: %s: plan name, e.g. "BuddyBot Pro". */
			'message' => sprintf( __( 'Plan updated to %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $label ),
		);
	}

	/**
	 * The plan-change toast once per user (LIC-070: one toast on the next BuddyBot page load, no polling).
	 * The users who were shown it are kept inside the toast option, so a new plan change starts afresh and
	 * uninstall already removes it.
	 *
	 * @param string $label   Plan label of the new plan.
	 * @param int    $user_id User id.
	 * @return array|null
	 */
	public static function toast_once( string $label, int $user_id ): ?array {
		$toast = self::toast( $label );
		if ( null === $toast || $user_id <= 0 ) {
			return null;
		}
		$t    = get_option( self::TOAST_OPTION, array() );
		$seen = is_array( $t ) && isset( $t['seen'] ) && is_array( $t['seen'] ) ? array_map( 'intval', $t['seen'] ) : array();
		if ( in_array( $user_id, $seen, true ) ) {
			return null;
		}
		self::mark_toast_seen( $user_id );
		return $toast;
	}

	/**
	 * Records that a user has seen (or caused) the current plan-change toast.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function mark_toast_seen( int $user_id ): void {
		$t = get_option( self::TOAST_OPTION, array() );
		if ( ! is_array( $t ) || empty( $t['to'] ) || $user_id <= 0 ) {
			return;
		}
		$seen      = isset( $t['seen'] ) && is_array( $t['seen'] ) ? array_map( 'intval', $t['seen'] ) : array();
		$seen[]    = $user_id;
		$t['seen'] = array_values( array_unique( $seen ) );
		update_option( self::TOAST_OPTION, $t, false );
	}

	/**
	 * Whether a paid licence is registered without premium code (free zip buyers; LIC-039).
	 *
	 * @return bool
	 */
	public static function premium_missing(): bool {
		$c      = Bootstrap::container();
		$client = null === $c ? null : $c->get( 'license.client' );
		return $client instanceof FreemiusClient && $client->premium_missing();
	}

	/**
	 * Notice service when installed.
	 *
	 * @return NoticeService|null
	 */
	private static function notices(): ?NoticeService {
		$c = Bootstrap::container();
		if ( null === $c || ! Migrator::is_installed() ) {
			return null;
		}
		$svc = $c->get( 'notifications' );
		return $svc instanceof NoticeService ? $svc : null;
	}
}
