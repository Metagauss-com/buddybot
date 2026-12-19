<?php
/**
 * Notification centre service (SRS 10 NTF-010/011/020/022/030/031/050/051/052, NTF-120; WP-17e).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raise / resolve / per-user read state / manual task completion / unread count / list.
 * Broadcast rows (user_id 0) keep per-user read and dismiss state in user meta
 * `bbai_notice_state` `{read:[ids], dismissed:[ids]}` (each capped at 500, oldest dropped).
 * Notices carry catalogue text, counts and ids only (NTF-052); email is WP-17f.
 */
final class NoticeService {

	public const STATE_CAP       = 500;
	public const ROW_CAP         = 500;
	public const PRUNE_BATCH     = 500;
	public const TITLE_MAX       = 120;
	public const BODY_MAX        = 500;
	public const ACTIONS_MAX     = 3;
	public const STEPS_MAX       = 10;
	public const STEP_MAX        = 300;
	public const UNREAD_TTL      = 60;
	public const LOCK_TTL        = 5;
	public const ERROR_WINDOW    = 3600;
	public const TRANSIENT       = 'bbai_unread_';
	public const GENERATION      = 'bbai_notice_gen';
	public const SECRET_PATTERNS = '/(sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{10,}|-----BEGIN[^-]*-----|ya29\.[0-9A-Za-z_-]+|Bearer\s+\S+)/';

	/**
	 * Notices.
	 *
	 * @var NoticeRepository
	 */
	private NoticeRepository $repo;

	/**
	 * Lock service.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Lazy ApplyService resolver (manual task done mirror, SUG-041).
	 *
	 * @var callable|null
	 */
	private $apply;

	/**
	 * Suggestion row lookup by id (D-122 step-text gate); null = SuggestionRepository::find().
	 *
	 * @var callable|null
	 */
	private $suggestion;

	/**
	 * Constructor.
	 *
	 * @param NoticeRepository $repo       Notices.
	 * @param Lock             $lock       Lock.
	 * @param callable|null    $apply      Returns the ApplyService (or null).
	 * @param callable|null    $suggestion Returns the stored suggestion row for an id (or null).
	 */
	public function __construct( NoticeRepository $repo, Lock $lock, ?callable $apply = null, ?callable $suggestion = null ) {
		$this->repo       = $repo;
		$this->lock       = $lock;
		$this->apply      = $apply;
		$this->suggestion = $suggestion;
	}

	/**
	 * Raises a notice or merges it into the open row with the same dedupe key (NTF-020).
	 *
	 * Fields: level, title, body, link, actions, count, steps, why, user_id, suggestion_id, run_id,
	 * expires_gmt. Title/body default to the catalogue text. Fires `bbai_notice_created( $notice )`
	 * after an insert and `bbai_notice_critical( $notice, $is_new )` on every raise of a
	 * critical-email type (WP-17f).
	 *
	 * @param string $type       Catalogue type.
	 * @param string $dedupe_key Dedupe key (<= 120 chars).
	 * @param array  $fields     Fields.
	 * @return int|\WP_Error Row id.
	 */
	public function raise( string $type, string $dedupe_key, array $fields = array() ) {
		if ( ! Types::exists( $type ) ) {
			return new \WP_Error( 'invalid_param', '', array( 'field' => 'type' ) );
		}
		$dedupe_key = substr( trim( $dedupe_key ), 0, 120 );
		if ( '' === $dedupe_key ) {
			return new \WP_Error( 'invalid_param', '', array( 'field' => 'dedupe_key' ) );
		}
		$row = $this->build( $type, $dedupe_key, $fields );
		if ( $row instanceof \WP_Error ) {
			return $row;
		}
		$handle = $this->lock->acquire( 'notice_' . md5( $dedupe_key ), self::LOCK_TTL, 2000 );
		if ( null === $handle ) {
			return new \WP_Error( 'locked', '', array() );
		}
		try {
			$open = $this->repo->find_open_by_key( $dedupe_key );
			if ( null === $open && 'error' === $row['level'] ) {
				// NTF-120: one new error notice per type per hour; further ones increment it.
				$open = $this->repo->latest_open_of_type( $type, 'error', gmdate( 'Y-m-d H:i:s', Clock::now() - self::ERROR_WINDOW ) );
			}
			$is_new = null === $open;
			if ( $is_new ) {
				$id = $this->repo->insert_or_merge( $row );
			} else {
				$id = (int) $open['id'];
				$n  = (int) $open['occurrences'] + 1;
				$this->repo->update_fields(
					$id,
					array(
						'occurrences' => $n,
						'updated_gmt' => Clock::now_gmt(),
						'title'       => $row['title'],
						'body'        => $row['body'],
					)
				);
				if ( 'error' === $row['level'] || self::is_power_of_two( $n ) ) {
					$this->flip_unread( $open );
				}
			}
		} finally {
			$this->lock->release( $handle );
		}
		if ( $id <= 0 ) {
			return new \WP_Error( 'internal', '', array() );
		}
		$this->bump();
		$stored = $this->repo->find( $id );
		if ( is_array( $stored ) ) {
			if ( $is_new ) {
				do_action( 'bbai_notice_created', $stored );
			}
			if ( Types::EMAIL_CRITICAL === Types::email_class( $type ) ) {
				do_action( 'bbai_notice_critical', $stored, $is_new );
			}
		}
		return $id;
	}

	/**
	 * Auto-resolve (NTF-022): open rows with the key are dismissed and get "Resolved." in the body.
	 *
	 * @param string $dedupe_key Key.
	 * @return int Rows resolved.
	 */
	public function resolve( string $dedupe_key ): int {
		$n = 0;
		for ( $i = 0; $i < 5; $i++ ) {
			$row = $this->repo->find_open_by_key( $dedupe_key );
			if ( null === $row ) {
				break;
			}
			$n += $this->resolve_row( $row ) ? 1 : 0;
		}
		if ( $n > 0 ) {
			$this->bump();
		}
		return $n;
	}

	/**
	 * Resolves every open row whose key starts with a prefix, except the keys to keep.
	 *
	 * @param string   $prefix Key prefix (Types::prefix()).
	 * @param string[] $keep   Keys still current.
	 * @return int
	 */
	public function resolve_prefix( string $prefix, array $keep = array() ): int {
		if ( '' === $prefix ) {
			return 0;
		}
		$n = 0;
		foreach ( $this->repo->open_keys_with_prefix( $prefix ) as $id => $key ) {
			if ( in_array( $key, $keep, true ) ) {
				continue;
			}
			$row = $this->repo->find( (int) $id );
			$n  += is_array( $row ) && $this->resolve_row( $row ) ? 1 : 0;
		}
		if ( $n > 0 ) {
			$this->bump();
		}
		return $n;
	}

	/**
	 * Open row by key (listeners use it to mirror state).
	 *
	 * @param string $dedupe_key Key.
	 * @return array|null
	 */
	public function find_open( string $dedupe_key ): ?array {
		return $this->repo->find_open_by_key( $dedupe_key );
	}

	/**
	 * Marks notices read for one user (NTF-050: explicit action only).
	 *
	 * @param int[] $ids     Ids.
	 * @param int   $user_id User.
	 * @return int Notices changed.
	 */
	public function mark_read( array $ids, int $user_id ): int {
		return $this->set_read( $ids, $user_id, true );
	}

	/**
	 * Marks notices unread for one user.
	 *
	 * @param int[] $ids     Ids.
	 * @param int   $user_id User.
	 * @return int Notices changed.
	 */
	public function mark_unread( array $ids, int $user_id ): int {
		return $this->set_read( $ids, $user_id, false );
	}

	/**
	 * Marks everything visible as read for one user.
	 *
	 * @param int $user_id User.
	 * @return int Notices that were unread.
	 */
	public function mark_all_read( int $user_id ): int {
		$state  = $this->state( $user_id );
		$before = $this->repo->count_visible( $user_id, $this->filters( $state, array( 'unread_only' => true ) ) );
		$this->repo->mark_user_rows_read( $user_id );
		$ids           = $this->repo->open_broadcast_ids( self::STATE_CAP );
		$state['read'] = array_merge( array_diff( $state['read'], $ids ), array_reverse( $ids ) );
		$this->save_state( $user_id, $state );
		return $before;
	}

	/**
	 * Dismisses a notice for one user (broadcast: per user; addressed: the row).
	 *
	 * @param int $id      Id.
	 * @param int $user_id User.
	 * @return bool|\WP_Error
	 */
	public function dismiss( int $id, int $user_id ) {
		$row = $this->visible( $id, $user_id );
		if ( null === $row ) {
			return new \WP_Error( 'not_found', '', array( 'id' => $id ) );
		}
		if ( 0 === (int) $row['user_id'] ) {
			$state = $this->state( $user_id );
			if ( ! in_array( $id, $state['dismissed'], true ) ) {
				$state['dismissed'][] = $id;
			}
			$this->save_state( $user_id, $state );
			return true;
		}
		$this->repo->update_fields( $id, array( 'dismissed_gmt' => Clock::now_gmt() ) );
		$this->forget_unread( $user_id );
		return true;
	}

	/**
	 * Manual task done (NTF-011 global; AC-10-F): the suggestion goes to `applied` through
	 * ApplyService::complete_task() and the notice gets done_gmt/done_by in the same request.
	 *
	 * @param int $id      Notice id.
	 * @param int $user_id User.
	 * @return array|\WP_Error Shaped notice.
	 */
	public function complete( int $id, int $user_id ) {
		$row = $this->visible( $id, $user_id );
		if ( null === $row ) {
			return new \WP_Error( 'not_found', '', array( 'id' => $id ) );
		}
		if ( 'manual_task' !== (string) $row['type'] || null !== $row['done_gmt'] ) {
			return new \WP_Error( 'invalid_transition', '', array( 'id' => $id ) );
		}
		$sid = (int) $row['suggestion_id'];
		if ( $sid > 0 ) {
			$apply = null === $this->apply ? null : call_user_func( $this->apply );
			if ( ! is_object( $apply ) || ! method_exists( $apply, 'complete_task' ) ) {
				return new \WP_Error( 'not_available', '', array() );
			}
			$done = $apply->complete_task( $sid, $user_id );
			if ( $done instanceof \WP_Error ) {
				return $done;
			}
		}
		$this->mark_done( $id, $user_id );
		return $this->item( (array) $this->repo->find( $id ), $this->state( $user_id ), $user_id );
	}

	/**
	 * Sets done_gmt/done_by once (also used by the suggestion-status listener).
	 *
	 * @param int $id      Notice id.
	 * @param int $user_id User.
	 * @return void
	 */
	public function mark_done( int $id, int $user_id ): void {
		$row = $this->repo->find( $id );
		if ( ! is_array( $row ) || null !== $row['done_gmt'] ) {
			return;
		}
		$now = Clock::now_gmt();
		$this->repo->update_fields(
			$id,
			array(
				'done_gmt'    => $now,
				'done_by'     => max( 0, $user_id ),
				'updated_gmt' => $now,
			)
		);
		$this->bump();
	}

	/**
	 * Unread count (NTF-040): transient `bbai_unread_<user>` for 60 s, one COUNT on a miss.
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public function unread_count( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$gen    = (int) get_option( self::GENERATION, 0 );
		$cached = get_transient( self::TRANSIENT . $user_id );
		if ( is_array( $cached ) && isset( $cached['n'], $cached['g'] ) && (int) $cached['g'] === $gen ) {
			return (int) $cached['n'];
		}
		$n = $this->repo->count_visible( $user_id, $this->filters( $this->state( $user_id ), array( 'unread_only' => true ) ) );
		set_transient(
			self::TRANSIENT . $user_id,
			array(
				'n' => $n,
				'g' => $gen,
			),
			self::UNREAD_TTL
		);
		return $n;
	}

	/**
	 * Page of shaped notices for one user. Filters: group (all|unread|needs_you|fyi),
	 * unread_only, before_id (cursor), per_page, page.
	 *
	 * @param array $filters Filters.
	 * @param int   $user_id User.
	 * @return array{items:array[],total:int}
	 */
	public function list( array $filters, int $user_id ): array {
		$state = $this->state( $user_id );
		$f     = array( 'unread_only' => ! empty( $filters['unread_only'] ) );
		$group = (string) ( $filters['group'] ?? 'all' );
		if ( 'unread' === $group ) {
			$f['unread_only'] = true;
		} elseif ( 'needs_you' === $group ) {
			$f['types'] = Types::needs_you();
		} elseif ( 'fyi' === $group ) {
			$f['types'] = array_values( array_diff( array_keys( Types::CATALOGUE ), Types::needs_you() ) );
		}
		$f        = $this->filters( $state, $f );
		$per_page = max( 1, min( 50, (int) ( $filters['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$before   = max( 0, (int) ( $filters['before_id'] ?? 0 ) );
		$offset   = $before > 0 ? 0 : ( $page - 1 ) * $per_page;
		$rows     = $this->repo->list_visible( $user_id, $f + array( 'before_id' => $before ), $per_page, $offset );
		$items    = array();
		foreach ( $rows as $r ) {
			$items[] = $this->item( $r, $state, $user_id );
		}
		return array(
			'items' => $items,
			'total' => $this->repo->count_visible( $user_id, $f ),
		);
	}

	/**
	 * One shaped notice visible to the user, or null.
	 *
	 * @param int $id      Id.
	 * @param int $user_id User.
	 * @return array|null
	 */
	public function get( int $id, int $user_id ): ?array {
		$row = $this->visible( $id, $user_id );
		return null === $row ? null : $this->item( $row, $this->state( $user_id ), $user_id );
	}

	/**
	 * Prune (NTF-030 ages, NTF-031 row cap), in batches of 500; open manual tasks kept.
	 *
	 * @return array{aged:int,capped:int}
	 */
	public function prune(): array {
		$aged = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$ids = $this->repo->prune_ids( Clock::now_gmt(), self::PRUNE_BATCH );
			if ( array() === $ids ) {
				break;
			}
			$aged += $this->repo->delete_by_ids( $ids );
		}
		$capped = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$ids = $this->repo->over_cap_ids( self::ROW_CAP, self::PRUNE_BATCH );
			if ( array() === $ids ) {
				break;
			}
			$capped += $this->repo->delete_by_ids( $ids );
		}
		if ( $aged + $capped > 0 ) {
			$this->bump();
		}
		return array(
			'aged'   => $aged,
			'capped' => $capped,
		);
	}

	/**
	 * Per-user broadcast state, normalised.
	 *
	 * @param int $user_id User.
	 * @return array{read:int[],dismissed:int[]}
	 */
	public function state( int $user_id ): array {
		$raw = $user_id > 0 ? get_user_meta( $user_id, Options::USER_META_NOTICE_STATE, true ) : array();
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( array( 'read', 'dismissed' ) as $k ) {
			$out[ $k ] = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $raw[ $k ] ?? array() ) ) ) ) );
		}
		return $out;
	}

	/**
	 * Builds the row to store (validation and NTF-052 clean-up).
	 *
	 * @param string $type   Type.
	 * @param string $key    Key.
	 * @param array  $fields Fields.
	 * @return array|\WP_Error
	 */
	private function build( string $type, string $key, array $fields ) {
		$count = max( 0, (int) ( $fields['count'] ?? 0 ) );
		$text  = Types::text( $type, $count );
		$level = in_array( (string) ( $fields['level'] ?? '' ), NoticeRepository::LEVELS, true ) ? (string) $fields['level'] : Types::level( $type );
		$link  = '';
		if ( isset( $fields['link'] ) && '' !== (string) $fields['link'] ) {
			$link = (string) wp_validate_redirect( esc_url_raw( (string) $fields['link'] ), '' );
			if ( '' === $link ) {
				return new \WP_Error( 'invalid_param', '', array( 'field' => 'link' ) );
			}
		}
		$allowed = Types::actions( $type );
		$actions = isset( $fields['actions'] ) ? array_values( array_intersect( array_map( 'strval', (array) $fields['actions'] ), $allowed ) ) : $allowed;
		$payload = array( 'count' => $count );
		if ( 'manual_task' === $type ) {
			$steps = array();
			foreach ( array_slice( (array) ( $fields['steps'] ?? array() ), 0, self::STEPS_MAX ) as $s ) {
				$s = self::clean( is_scalar( $s ) ? (string) $s : '', self::STEP_MAX );
				if ( '' !== $s ) {
					$steps[] = $s;
				}
			}
			$payload['steps'] = $steps;
			$payload['why']   = self::clean( is_scalar( $fields['why'] ?? '' ) ? (string) ( $fields['why'] ?? '' ) : '', self::STEP_MAX );
		}
		return array(
			'user_id'       => max( 0, (int) ( $fields['user_id'] ?? 0 ) ),
			'type'          => $type,
			'level'         => $level,
			'code'          => substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $fields['code'] ?? '' ) ), 0, 40 ),
			'dedupe_key'    => $key,
			'title'         => self::clean( isset( $fields['title'] ) ? (string) $fields['title'] : $text[0], self::TITLE_MAX ),
			'body'          => self::clean( isset( $fields['body'] ) ? (string) $fields['body'] : $text[1], self::BODY_MAX ),
			'link'          => $link,
			'actions'       => array_slice( $actions, 0, self::ACTIONS_MAX ),
			'payload'       => $payload,
			'suggestion_id' => max( 0, (int) ( $fields['suggestion_id'] ?? 0 ) ),
			'run_id'        => max( 0, (int) ( $fields['run_id'] ?? 0 ) ),
			'expires_gmt'   => isset( $fields['expires_gmt'] ) ? (string) $fields['expires_gmt'] : null,
		);
	}

	/**
	 * Plain text, secrets masked, length capped (NTF-010, NTF-052).
	 *
	 * @param string $s   Text.
	 * @param int    $max Max chars.
	 * @return string
	 */
	public static function clean( string $s, int $max ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $s ) ) );
		$s = (string) preg_replace( self::SECRET_PATTERNS, '[redacted]', $s );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	/**
	 * Icon category of a notice for the screens (WP-QA-d7b): one of error, warning, info, success.
	 * The stored level already uses these four words; anything else falls back to info.
	 *
	 * @param string $level Stored level.
	 * @return string
	 */
	public static function category( string $level ): string {
		return in_array( $level, array( 'error', 'warning', 'info', 'success' ), true ) ? $level : 'info';
	}

	/**
	 * Shaped notice for REST (per-user read flag; payload only for manual tasks). Step text and
	 * `why` of a post-bound manual task only for users who can edit_post the target (D-122).
	 *
	 * @param array    $r       Row.
	 * @param array    $state   User state.
	 * @param int|null $user_id Viewer (null = current user).
	 * @return array
	 */
	public function item( array $r, array $state, ?int $user_id = null ): array {
		$id      = (int) ( $r['id'] ?? 0 );
		$bcast   = 0 === (int) ( $r['user_id'] ?? 0 );
		$payload = is_array( $r['payload'] ?? null ) ? $r['payload'] : array();
		$type    = (string) ( $r['type'] ?? '' );
		$steps   = 'manual_task' === $type && $this->may_see_steps( $r, null === $user_id ? get_current_user_id() : $user_id );
		return array(
			'id'            => $id,
			'type'          => $type,
			'level'         => (string) ( $r['level'] ?? 'info' ),
			'category'      => self::category( (string) ( $r['level'] ?? 'info' ) ),
			'group'         => in_array( $type, Types::needs_you(), true ) ? 'needs_you' : 'fyi',
			'title'         => (string) ( $r['title'] ?? '' ),
			'body'          => (string) ( $r['body'] ?? '' ),
			'link'          => (string) ( $r['link'] ?? '' ),
			'actions'       => array_values( array_intersect( (array) ( $r['actions'] ?? array() ), Types::actions( $type ) ) ),
			'occurrences'   => (int) ( $r['occurrences'] ?? 1 ),
			'count'         => (int) ( $payload['count'] ?? 0 ),
			'steps'         => $steps ? array_values( (array) ( $payload['steps'] ?? array() ) ) : array(),
			'why'           => $steps ? (string) ( $payload['why'] ?? '' ) : '',
			'suggestion_id' => (int) ( $r['suggestion_id'] ?? 0 ),
			'run_id'        => (int) ( $r['run_id'] ?? 0 ),
			'read'          => $bcast ? in_array( $id, $state['read'], true ) : null !== ( $r['read_gmt'] ?? null ),
			'done'          => null !== ( $r['done_gmt'] ?? null ),
			'done_gmt'      => $r['done_gmt'] ?? null,
			'created_gmt'   => (string) ( $r['created_gmt'] ?? '' ),
			'updated_gmt'   => (string) ( $r['updated_gmt'] ?? '' ),
		);
	}

	/**
	 * D-122: steps of a task bound to a post need edit_post on that post; fails closed when the
	 * suggestion row is gone. Site-level tasks (no post) show steps to every reviewer.
	 *
	 * @param array $r       Notice row.
	 * @param int   $user_id Viewer.
	 * @return bool
	 */
	private function may_see_steps( array $r, int $user_id ): bool {
		$sid = (int) ( $r['suggestion_id'] ?? 0 );
		if ( $sid <= 0 ) {
			return true;
		}
		$row = null === $this->suggestion
			? ( new SuggestionRepository() )->find( $sid )
			: call_user_func( $this->suggestion, $sid );
		if ( ! is_array( $row ) ) {
			return false;
		}
		$pid = (int) ( $row['post_id'] ?? 0 );
		return $pid <= 0 || ( $user_id > 0 && user_can( $user_id, 'edit_post', $pid ) );
	}

	/**
	 * Row visible to the user (broadcast or addressed to them, not dismissed for them).
	 *
	 * @param int $id      Id.
	 * @param int $user_id User.
	 * @return array|null
	 */
	private function visible( int $id, int $user_id ): ?array {
		$row = $id > 0 ? $this->repo->find( $id ) : null;
		if ( ! is_array( $row ) || null !== $row['dismissed_gmt'] ) {
			return null;
		}
		$owner = (int) $row['user_id'];
		if ( 0 !== $owner && $owner !== $user_id ) {
			return null;
		}
		if ( 0 === $owner && in_array( $id, $this->state( $user_id )['dismissed'], true ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Read flag for ids.
	 *
	 * @param int[] $ids     Ids.
	 * @param int   $user_id User.
	 * @param bool  $read    Read or unread.
	 * @return int
	 */
	private function set_read( array $ids, int $user_id, bool $read ): int {
		$state   = $this->state( $user_id );
		$changed = 0;
		$dirty   = false;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$row = $this->visible( $id, $user_id );
			if ( null === $row ) {
				continue;
			}
			if ( 0 === (int) $row['user_id'] ) {
				$has = in_array( $id, $state['read'], true );
				if ( $read && ! $has ) {
					$state['read'][] = $id;
				} elseif ( ! $read && $has ) {
					$state['read'] = array_values( array_diff( $state['read'], array( $id ) ) );
				} else {
					continue;
				}
				$dirty = true;
				++$changed;
				continue;
			}
			if ( ( null !== $row['read_gmt'] ) === $read ) {
				continue;
			}
			$this->repo->update_fields( $id, array( 'read_gmt' => $read ? Clock::now_gmt() : null ) );
			++$changed;
		}
		if ( $dirty ) {
			$this->save_state( $user_id, $state );
		} elseif ( $changed > 0 ) {
			$this->forget_unread( $user_id );
		}
		return $changed;
	}

	/**
	 * Saves state with the 500 cap (oldest dropped) and drops the user's unread cache.
	 *
	 * @param int   $user_id User.
	 * @param array $state   State.
	 * @return void
	 */
	private function save_state( int $user_id, array $state ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$out = array();
		foreach ( array( 'read', 'dismissed' ) as $k ) {
			$list      = array_values( array_unique( array_map( 'intval', (array) ( $state[ $k ] ?? array() ) ) ) );
			$out[ $k ] = array_slice( $list, max( 0, count( $list ) - self::STATE_CAP ) );
		}
		update_user_meta( $user_id, Options::USER_META_NOTICE_STATE, $out );
		$this->forget_unread( $user_id );
	}

	/**
	 * Unread flip of a merged row (NTF-020): addressed rows lose read_gmt; broadcast rows leave
	 * every user's read list.
	 *
	 * @param array $row Row.
	 * @return void
	 */
	private function flip_unread( array $row ): void {
		$id = (int) $row['id'];
		if ( 0 !== (int) $row['user_id'] ) {
			$this->repo->update_fields( $id, array( 'read_gmt' => null ) );
			return;
		}
		$users = get_users(
			array(
				'meta_key' => Options::USER_META_NOTICE_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- rare (error or power-of-two merge), admins with notice state only
				'fields'   => 'ID',
				'number'   => 200,
			)
		);
		foreach ( (array) $users as $uid ) {
			$state = $this->state( (int) $uid );
			if ( in_array( $id, $state['read'], true ) ) {
				$state['read'] = array_values( array_diff( $state['read'], array( $id ) ) );
				$this->save_state( (int) $uid, $state );
			}
		}
	}

	/**
	 * Resolves one row.
	 *
	 * @param array $row Row.
	 * @return bool
	 */
	private function resolve_row( array $row ): bool {
		$suffix = __( 'Resolved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		$body   = trim( (string) $row['body'] );
		$body   = self::clean( '' === $body ? $suffix : $body . ' ' . $suffix, self::BODY_MAX + 20 );
		$now    = Clock::now_gmt();
		return $this->repo->update_fields(
			(int) $row['id'],
			array(
				'dismissed_gmt' => $now,
				'updated_gmt'   => $now,
				'body'          => $body,
			)
		);
	}

	/**
	 * Repository filters with the user's broadcast state.
	 *
	 * @param array $state State.
	 * @param array $f     Filters.
	 * @return array
	 */
	private function filters( array $state, array $f ): array {
		return $f + array(
			'read_ids'      => $state['read'],
			'dismissed_ids' => $state['dismissed'],
		);
	}

	/**
	 * Invalidates every user's unread cache (one small option, not autoloaded).
	 *
	 * @return void
	 */
	private function bump(): void {
		update_option( self::GENERATION, (int) get_option( self::GENERATION, 0 ) + 1, false );
	}

	/**
	 * Drops one user's unread cache.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	private function forget_unread( int $user_id ): void {
		delete_transient( self::TRANSIENT . $user_id );
	}

	/**
	 * Whether n is 2, 4, 8, ...
	 *
	 * @param int $n N.
	 * @return bool
	 */
	private static function is_power_of_two( int $n ): bool {
		return $n >= 2 && 0 === ( $n & ( $n - 1 ) );
	}
}
