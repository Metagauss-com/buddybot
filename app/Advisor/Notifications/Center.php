<?php
/**
 * Notification centre listeners (SRS 10 NTF-002 sources, NTF-021, NTF-022, NTF-030; WP-17e).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps module actions to notices and clears them when the cause clears. register() only adds
 * hooks (no query, no service built); every callback resolves NoticeService lazily, checks the
 * install flag and never lets a notice failure reach the source.
 * Sources with no event (health, Google status, budget 80 %, review pending, stale, outcomes,
 * quarantine cleared) are checked by the daily task `notices_watch`; `notices_prune` prunes.
 */
final class Center {

	public const STALE_MIN    = 3;
	public const PENDING_DAYS = 7;
	public const RUN_MODES    = array( 'analysis', 'post' );
	public const CONN_CHECKS  = array( 'google', 'sitekit' );
	public const ENDED_TASK   = array( 'discarded_idea', 'discarded_permanent', 'superseded', 'failed', 'expired' );

	/**
	 * Adds the hooks (every context; cheap).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'bbai_run_completed', array( self::class, 'on_run_completed' ), 20 ); // After Finalize (priority 10).
		add_action( 'bbai_run_status_changed', array( self::class, 'on_run_status' ), 10, 3 );
		add_action( 'bbai_budget_paused', array( self::class, 'on_budget_paused' ), 10, 2 );
		add_action( 'bbai_circuit_opened', array( self::class, 'on_circuit_opened' ), 10, 2 );
		add_action( 'bbai_circuit_closed', array( self::class, 'on_circuit_closed' ), 10, 1 );
		add_action( 'bbai_suggestion_ready', array( self::class, 'on_suggestion_ready' ), 20 );
		add_action( 'bbai_suggestion_status_changed', array( self::class, 'on_suggestion_status' ), 10, 2 );
		add_action( 'bbai_post_quarantined', array( self::class, 'on_quarantined' ), 10, 3 );
		add_filter( 'bbai_daily_tasks', array( self::class, 'add_tasks' ), 20 ); // After upkeep and measure_outcomes.
		add_filter( 'bbai_unread_count', array( self::class, 'unread_count' ), 10, 2 );
	}

	/**
	 * `bbai_unread_count` seam of GET /status (WP-17b).
	 *
	 * @param mixed $count   Count so far.
	 * @param mixed $user_id User.
	 * @return mixed
	 */
	public static function unread_count( $count, $user_id = 0 ) {
		$svc = self::svc();
		return null === $svc ? $count : $svc->unread_count( (int) $user_id );
	}

	/**
	 * Run finished: one review_ready per run with the count (NTF-021) or run_completed; a partial
	 * result set by Finalize after the status event becomes run_failed.
	 *
	 * @param mixed $run Run row.
	 * @return void
	 */
	public static function on_run_completed( $run ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $run ) {
				if ( ! is_array( $run ) || ! in_array( (string) ( $run['mode'] ?? '' ), self::RUN_MODES, true ) ) {
					return;
				}
				$c      = Bootstrap::container();
				$id     = (int) ( $run['id'] ?? 0 );
				$row    = $c->get( 'repo.runs' )->find( $id ) ?? $run;
				$status = (string) ( $row['status'] ?? '' );
				$count  = (int) $c->get( 'repo.suggestions' )->search_count(
					array(
						'run_id' => $id,
						'status' => array( 'proposed', 'needs_input' ),
					)
				);
				$link   = admin_url( 'admin.php?page=bbai' );
				if ( $count > 0 ) {
					$svc->raise(
						'review_ready',
						Types::key( 'review_ready', array( $id ) ),
						array(
							'count'  => $count,
							'run_id' => $id,
							'link'   => $link,
						)
					);
				} elseif ( 'completed' === $status ) {
					$svc->raise(
						'run_completed',
						Types::key( 'run_completed', array( $id ) ),
						array(
							'run_id' => $id,
							'link'   => $link,
						)
					);
				}
				if ( 'completed' === $status ) {
					$svc->resolve_prefix( Types::prefix( 'run_failed' ) );
				} elseif ( 'completed_with_errors' === $status && 'completed' === (string) ( $run['status'] ?? '' ) ) {
					self::run_failed( $svc, $row );
				}
			}
		);
	}

	/**
	 * Status events: failed/partial -> run_failed; paused at the host limit -> host_limit; resumed
	 * -> host_limit and budget_paused resolved.
	 *
	 * @param mixed $id   Run id.
	 * @param mixed $to   New status.
	 * @param mixed $from Old status.
	 * @return void
	 */
	public static function on_run_status( $id, $to, $from = '' ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $id, $to, $from ) {
				$id  = (int) $id;
				$to  = (string) $to;
				$row = Bootstrap::container()->get( 'repo.runs' )->find( $id );
				if ( ! is_array( $row ) ) {
					return;
				}
				if ( in_array( $to, array( 'failed', 'completed_with_errors' ), true ) ) {
					self::run_failed( $svc, $row );
				} elseif ( 'paused' === $to && 'host_time_limit' === (string) $row['pause_reason'] ) {
					$svc->raise(
						'host_limit',
						Types::key( 'host_limit', array( $id ) ),
						array(
							'run_id' => $id,
							'link'   => admin_url( 'admin.php?page=bbai' ),
						)
					);
				}
				if ( 'paused' === (string) $from && in_array( $to, array( 'running', 'cancelled' ), true ) ) {
					$svc->resolve( Types::key( 'host_limit', array( $id ) ) );
					$svc->resolve_prefix( Types::prefix( 'budget_paused' ) );
				}
			}
		);
	}

	/**
	 * Budget guard paused a run (05).
	 *
	 * @param mixed $run_id Run id.
	 * @param mixed $scope  run|day|month.
	 * @return void
	 */
	public static function on_budget_paused( $run_id, $scope = '' ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $run_id, $scope ) {
				$svc->raise(
					'budget_paused',
					Types::key( 'budget_paused', array( gmdate( 'Y-m', Clock::now() ) ) ),
					array(
						'run_id' => (int) $run_id,
						'code'   => sanitize_key( (string) $scope ),
						'link'   => admin_url( 'admin.php?page=bbai' ),
					)
				);
			}
		);
	}

	/**
	 * Circuit opened for an auth failure: provider -> ai_key_invalid, google -> connection_problem.
	 * Timed (rate/outage) circuits are not notices (they self-heal).
	 *
	 * @param mixed $id    Provider id.
	 * @param mixed $state Public state.
	 * @return void
	 */
	public static function on_circuit_opened( $id, $state = array() ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $id, $state ) {
				if ( ! is_array( $state ) || 'auth' !== (string) ( $state['kind'] ?? '' ) ) {
					return;
				}
				$id   = sanitize_key( (string) $id );
				$type = 'google' === $id ? 'connection_problem' : 'ai_key_invalid';
				$svc->raise(
					$type,
					self::auth_key( $id ),
					array(
						'code' => 'auth',
						'link' => admin_url( 'admin.php?page=bbai' ),
					)
				);
			}
		);
	}

	/**
	 * Circuit closed: the auth notice resolves (NTF-022).
	 *
	 * @param mixed $id Provider id.
	 * @return void
	 */
	public static function on_circuit_closed( $id ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $id ) {
				$svc->resolve( self::auth_key( sanitize_key( (string) $id ) ) );
			}
		);
	}

	/**
	 * A manual_task suggestion gets its mirrored notice (SUG-041). Only the instruction `text` of
	 * each step is copied (builder copy/old text stays on the suggestion, NTF-052).
	 *
	 * @param mixed $row Stored suggestion row.
	 * @return void
	 */
	public static function on_suggestion_ready( $row ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		if ( ! is_array( $row ) || 'manual_task' !== (string) ( $row['type'] ?? '' ) ) {
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $row ) {
				$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
				$steps   = array();
				foreach ( (array) ( $payload['steps'] ?? array() ) as $s ) {
					if ( is_array( $s ) && isset( $s['text'] ) && is_string( $s['text'] ) ) {
						$steps[] = $s['text'];
					}
				}
				$sid = (int) ( $row['id'] ?? 0 );
				$svc->raise(
					'manual_task',
					Types::key( 'manual_task', array( $sid ) ),
					array(
						'suggestion_id' => $sid,
						'run_id'        => (int) ( $row['run_id'] ?? 0 ),
						'steps'         => $steps,
						'why'           => is_string( $payload['why_not_automated'] ?? null ) ? $payload['why_not_automated'] : '',
						'link'          => admin_url( 'admin.php?page=bbai' ),
					)
				);
			}
		);
	}

	/**
	 * Mirror of the suggestion state on its task notice: applied -> done, ended -> resolved.
	 *
	 * @param mixed $id Suggestion id.
	 * @param mixed $to New status.
	 * @return void
	 */
	public static function on_suggestion_status( $id, $to ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $id, $to ) {
				$key = Types::key( 'manual_task', array( (int) $id ) );
				$row = $svc->find_open( $key );
				if ( null === $row ) {
					return;
				}
				if ( 'applied' === (string) $to ) {
					$svc->mark_done( (int) $row['id'], get_current_user_id() );
				} elseif ( in_array( (string) $to, self::ENDED_TASK, true ) ) {
					$svc->resolve( $key );
				}
			}
		);
	}

	/**
	 * A post was skipped for prompt-injection text (PIP-013). No post text in the notice.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $stage   Stage.
	 * @param mixed $run_id  Run id.
	 * @return void
	 */
	public static function on_quarantined( $post_id, $stage = '', $run_id = 0 ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::guarded(
			static function ( NoticeService $svc ) use ( $post_id, $run_id ) {
				$pid = (int) $post_id;
				if ( $pid <= 0 ) {
					return;
				}
				$svc->raise(
					'quarantine',
					Types::key( 'quarantine', array( $pid ) ),
					array(
						'run_id' => (int) $run_id,
						'link'   => admin_url( 'post.php?post=' . $pid . '&action=edit' ),
					)
				);
			}
		);
	}

	/**
	 * Filter bbai_daily_tasks: notices_watch and notices_prune.
	 *
	 * @param mixed $tasks Tasks.
	 * @return mixed
	 */
	public static function add_tasks( $tasks ) {
		if ( ! is_array( $tasks ) || ! Migrator::is_installed() ) {
			return $tasks;
		}
		$tasks['notices_watch'] = array( self::class, 'run_watch' );
		$tasks['notices_prune'] = array( self::class, 'run_prune' );
		return $tasks;
	}

	/**
	 * Daily prune task.
	 *
	 * @return array|string
	 */
	public static function run_prune() {
		$svc = self::svc();
		return null === $svc ? 'skipped' : $svc->prune();
	}

	/**
	 * Daily watch task: health, Google status, budget 80 %, review pending, stale, outcomes,
	 * quarantine cleared. Each part raises or resolves.
	 *
	 * @return array|string
	 */
	public static function run_watch() {
		$svc = self::svc();
		if ( null === $svc ) {
			return 'skipped';
		}
		$out = array();
		foreach ( array( 'health', 'budget', 'pending', 'stale', 'outcomes', 'quarantine' ) as $part ) {
			try {
				$out[ $part ] = call_user_func( array( self::class, 'watch_' . $part ), $svc );
			} catch ( \Throwable $e ) {
				$out[ $part ] = 'error';
			}
		}
		return $out;
	}

	/**
	 * Health results (cached checks re-run): fail -> health_issue (Google/Site Kit fail ->
	 * connection_problem); ok -> resolved.
	 *
	 * @param NoticeService $svc Service.
	 * @return int Raised.
	 */
	public static function watch_health( NoticeService $svc ): int {
		$n    = 0;
		$link = admin_url( 'admin.php?page=bbai' );
		foreach ( Bootstrap::container()->get( 'health' )->run( true ) as $id => $r ) {
			$id   = sanitize_key( (string) $id );
			$code = (string) $r->code;
			$bad  = 'fail' === $r->status;
			if ( in_array( $id, self::CONN_CHECKS, true ) ) {
				$key = Types::key( 'connection_problem', array( $id, '' === $code ? 'fail' : $code ) );
				if ( $bad ) {
					$n += is_int( $svc->raise( 'connection_problem', $key, compact( 'code', 'link' ) ) ) ? 1 : 0;
				} elseif ( 'ok' === $r->status ) {
					$svc->resolve_prefix( Types::prefix( 'connection_problem' ) . $id . ':' );
				}
				continue;
			}
			$key = Types::key( 'health_issue', array( $id ) );
			if ( $bad ) {
				$n += is_int( $svc->raise( 'health_issue', $key, compact( 'code', 'link' ) ) ) ? 1 : 0;
			} elseif ( in_array( $r->status, array( 'ok', 'skip' ), true ) ) {
				$svc->resolve( $key );
			}
		}
		return $n;
	}

	/**
	 * Month spend >= warn percent (default 80, clamped to 1..99) of a set month cap -> budget_warning
	 * (A-17e-2). The notice text carries that percentage (H-50); when the setting changes while a
	 * notice is open, the next watch re-raises the same key, which rewrites the open notice text.
	 *
	 * @param NoticeService $svc Service.
	 * @return int
	 */
	public static function watch_budget( NoticeService $svc ): int {
		$caps = Budget_Guard::settings();
		$cap  = (int) $caps['month_cap_micros'];
		$pct  = max( 1, min( 99, (int) $caps['warn_pct'] ) );
		$key  = Types::key( 'budget_warning', array( gmdate( 'Y-m', Clock::now() ) ) );
		if ( $cap > 0 ) {
			$spent = (int) Bootstrap::container()->get( 'budget' )->spent( 0, 'usd_micros' )['month'];
			if ( $spent * 100 >= $cap * $pct ) {
				return is_int(
					$svc->raise(
						'budget_warning',
						$key,
						array(
							'link'  => admin_url( 'admin.php?page=bbai' ),
							'count' => $pct,
						)
					)
				) ? 1 : 0;
			}
		}
		$svc->resolve_prefix( Types::prefix( 'budget_warning' ) );
		return 0;
	}

	/**
	 * Proposed/needs_input waiting >= 7 days -> review_pending per ISO week (A-17e-3).
	 *
	 * @param NoticeService $svc Service.
	 * @return int
	 */
	public static function watch_pending( NoticeService $svc ): int {
		$repo   = Bootstrap::container()->get( 'repo.suggestions' );
		$filter = array( 'status' => array( 'proposed', 'needs_input' ) );
		$oldest = $repo->search( $filter, 'created_gmt', 'ASC', 1, 0 );
		$cut    = gmdate( 'Y-m-d H:i:s', Clock::now() - self::PENDING_DAYS * DAY_IN_SECONDS );
		if ( isset( $oldest[0]['created_gmt'] ) && (string) $oldest[0]['created_gmt'] <= $cut ) {
			$key = Types::key( 'review_pending', array( self::week() ) );
			$svc->resolve_prefix( Types::prefix( 'review_pending' ), array( $key ) );
			return is_int(
				$svc->raise(
					'review_pending',
					$key,
					array(
						'count' => (int) $repo->search_count( $filter ),
						'link'  => admin_url( 'admin.php?page=bbai' ),
					)
				)
			) ? 1 : 0;
		}
		$svc->resolve_prefix( Types::prefix( 'review_pending' ) );
		return 0;
	}

	/**
	 * >= 3 stale/expired suggestions -> stale_suggestions per ISO week (A-17e-3).
	 *
	 * @param NoticeService $svc Service.
	 * @return int
	 */
	public static function watch_stale( NoticeService $svc ): int {
		$n = (int) Bootstrap::container()->get( 'repo.suggestions' )->search_count( array( 'status' => array( 'stale', 'expired' ) ) );
		if ( $n >= self::STALE_MIN ) {
			$key = Types::key( 'stale_suggestions', array( self::week() ) );
			$svc->resolve_prefix( Types::prefix( 'stale_suggestions' ), array( $key ) );
			return is_int(
				$svc->raise(
					'stale_suggestions',
					$key,
					array(
						'count' => $n,
						'link'  => admin_url( 'admin.php?page=bbai' ),
					)
				)
			) ? 1 : 0;
		}
		$svc->resolve_prefix( Types::prefix( 'stale_suggestions' ) );
		return 0;
	}

	/**
	 * Applied changes measured in the last 7 days -> outcomes_ready per ISO week.
	 *
	 * @param NoticeService $svc Service.
	 * @return int
	 */
	public static function watch_outcomes( NoticeService $svc ): int {
		$since = gmdate( 'Y-m-d H:i:s', Clock::now() - 7 * DAY_IN_SECONDS );
		$n     = 0;
		foreach ( Bootstrap::container()->get( 'repo.suggestions' )->measured_outcomes( 500 ) as $r ) {
			$o = is_array( $r['outcome_json'] ?? null ) ? $r['outcome_json'] : json_decode( (string) ( $r['outcome_json'] ?? '' ), true );
			if ( is_array( $o ) && (string) ( $o['measured_gmt'] ?? '' ) >= $since ) {
				++$n;
			}
		}
		if ( 0 === $n ) {
			return 0;
		}
		return is_int(
			$svc->raise(
				'outcomes_ready',
				Types::key( 'outcomes_ready', array( self::week() ) ),
				array(
					'count' => $n,
					'link'  => admin_url( 'admin.php?page=bbai' ),
				)
			)
		) ? 1 : 0;
	}

	/**
	 * Quarantine notices resolve once the post's quarantine mark is cleared.
	 *
	 * @param NoticeService $svc Service.
	 * @return int Resolved.
	 */
	public static function watch_quarantine( NoticeService $svc ): int {
		$n      = 0;
		$prefix = Types::prefix( 'quarantine' );
		foreach ( Bootstrap::container()->get( 'repo.notices' )->open_keys_with_prefix( $prefix ) as $key ) {
			$pid = (int) substr( $key, strlen( $prefix ) );
			if ( $pid > 0 && '' === get_post_meta( $pid, Options::POST_META_QUARANTINE, true ) ) {
				$n += $svc->resolve( $key );
			}
		}
		return $n;
	}

	/**
	 * Raises run_failed, one key per error code per day.
	 *
	 * @param NoticeService $svc Service.
	 * @param array         $row Run row.
	 * @return void
	 */
	private static function run_failed( NoticeService $svc, array $row ): void {
		$code = (string) ( $row['error_code'] ?? '' );
		$code = '' === $code ? ( 'failed' === (string) $row['status'] ? 'failed' : 'partial' ) : $code;
		$svc->raise(
			'run_failed',
			Types::key( 'run_failed', array( $code, gmdate( 'Y-m-d', Clock::now() ) ) ),
			array(
				'run_id' => (int) $row['id'],
				'code'   => $code,
				'link'   => admin_url( 'admin.php?page=bbai' ),
			)
		);
	}

	/**
	 * Auth notice key for a provider or google.
	 *
	 * @param string $id Id.
	 * @return string
	 */
	private static function auth_key( string $id ): string {
		return 'google' === $id ? Types::key( 'connection_problem', array( 'google', 'auth' ) ) : Types::key( 'ai_key_invalid', array( $id, 'auth' ) );
	}

	/**
	 * ISO week, e.g. 2027-w03.
	 *
	 * @return string
	 */
	private static function week(): string {
		return gmdate( 'o-\wW', Clock::now() );
	}

	/**
	 * Runs a callback with the service; failures are swallowed (a notice never breaks a source).
	 *
	 * @param callable $work Callback.
	 * @return void
	 */
	private static function guarded( callable $work ): void {
		$svc = self::svc();
		if ( null === $svc ) {
			return;
		}
		try {
			$work( $svc );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Service when the module is installed and booted.
	 *
	 * @return NoticeService|null
	 */
	private static function svc(): ?NoticeService {
		$c = Bootstrap::container();
		if ( null === $c || ! Migrator::is_installed() ) {
			return null;
		}
		$svc = $c->get( 'notifications' );
		return $svc instanceof NoticeService ? $svc : null;
	}
}
