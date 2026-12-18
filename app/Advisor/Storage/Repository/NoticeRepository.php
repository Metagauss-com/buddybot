<?php
/**
 * Notices (SRS 03 section 3.9; 10 NTF-002/011/020/030/031).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notice rows with dedupe merge.
 */
final class NoticeRepository extends BaseRepository {

	protected const NAME = 'notices';

	public const LEVELS = array( 'info', 'success', 'warning', 'error' );
	public const TYPES  = array( 'review_ready', 'review_pending', 'manual_task', 'run_completed', 'run_failed', 'budget_warning', 'budget_paused', 'connection_problem', 'ai_key_invalid', 'throttle_info', 'stale_suggestions', 'health_issue', 'trial_ending', 'update_notes', 'outcomes_ready', 'quarantine', 'host_limit' );

	// Retention defaults in days (03 section 7, 10 NTF-030/031).
	public const KEEP_READ_DAYS      = 30;
	public const KEEP_DISMISSED_DAYS = 7;
	public const KEEP_INFO_DAYS      = 90;
	public const KEEP_WARNING_DAYS   = 180;

	protected const COLUMNS      = array( 'id', 'user_id', 'type', 'level', 'code', 'dedupe_key', 'occurrences', 'title', 'body', 'link', 'actions', 'payload', 'suggestion_id', 'run_id', 'created_gmt', 'updated_gmt', 'read_gmt', 'dismissed_gmt', 'done_gmt', 'done_by', 'emailed_gmt', 'expires_gmt' );
	protected const JSON_COLUMNS = array( 'actions', 'payload' );
	protected const INT_COLUMNS  = array( 'id', 'user_id', 'occurrences', 'suggestion_id', 'run_id', 'done_by' );

	/**
	 * Inserts a notice, or merges it into the open row with the same dedupe key.
	 *
	 * @param array $row dedupe_key required.
	 * @return int Id of the new or merged row.
	 * @throws \InvalidArgumentException On an empty dedupe key or bad level/type.
	 */
	public function insert_or_merge( array $row ): int {
		$key = (string) ( $row['dedupe_key'] ?? '' );
		if ( '' === $key ) {
			throw new \InvalidArgumentException( 'dedupe_key is required.' );
		}
		unset( $row['id'] );
		$row['level'] = self::must_be( (string) ( $row['level'] ?? 'info' ), self::LEVELS );
		if ( isset( $row['type'] ) && '' !== $row['type'] ) {
			self::must_be( (string) $row['type'], self::TYPES );
		}
		$now   = Clock::now_gmt();
		$table = $this->table();
		$sql   = "SELECT id FROM {$table} WHERE dedupe_key = %s AND done_gmt IS NULL AND dismissed_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) ORDER BY id DESC LIMIT 1";
		$id    = (int) $this->value( $sql, array( $key, $now ) );
		if ( $id > 0 && 1 === $this->write( "UPDATE {$table} SET occurrences = occurrences + 1, updated_gmt = %s WHERE id = %d AND done_gmt IS NULL", array( $now, $id ) ) ) {
			return $id;
		}
		$row += array(
			'created_gmt' => $now,
			'updated_gmt' => $now,
		);
		return $this->insert_row( $row );
	}

	/**
	 * Notices visible to a user (broadcast rows and the user's own rows), newest first.
	 *
	 * @param int  $user_id     User id.
	 * @param bool $unread_only Only rows without read_gmt.
	 * @param int  $limit       Page size (1..200).
	 * @param int  $offset      Offset.
	 * @return array[]
	 */
	public function list_for_user( int $user_id, bool $unread_only, int $limit, int $offset ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE user_id IN (0, %d) AND (expires_gmt IS NULL OR expires_gmt > %s)";
		if ( $unread_only ) {
			$sql .= ' AND read_gmt IS NULL';
		}
		return $this->rows( $sql . ' ORDER BY id DESC LIMIT %d OFFSET %d', array( $user_id, Clock::now_gmt(), self::limit( $limit ), max( 0, $offset ) ) );
	}

	/**
	 * Marks a single-user notice read (broadcast read state lives in user meta, NTF-011).
	 *
	 * @param int $id Notice id.
	 * @return bool
	 */
	public function mark_read( int $id ): bool {
		$table = $this->table();
		return 1 === $this->write( "UPDATE {$table} SET read_gmt = %s WHERE id = %d AND user_id <> 0 AND read_gmt IS NULL", array( Clock::now_gmt(), $id ) );
	}

	/**
	 * Prune candidates (NTF-030/031): read 30 d, dismissed 7 d, unread info 90 d, unread warning/error 180 d,
	 * expired rows; open manual tasks never.
	 *
	 * @param string $now_gmt Current time.
	 * @param int    $limit   Max ids.
	 * @return int[]
	 */
	public function prune_ids( string $now_gmt, int $limit = 1000 ): array {
		$ts    = (int) strtotime( $now_gmt . ' UTC' );
		$ago   = static function ( int $days ) use ( $ts ): string {
			return gmdate( 'Y-m-d H:i:s', $ts - $days * DAY_IN_SECONDS );
		};
		$where = "NOT (type = 'manual_task' AND done_gmt IS NULL) AND ("
			. '(read_gmt IS NOT NULL AND read_gmt < %s)'
			. ' OR (dismissed_gmt IS NOT NULL AND dismissed_gmt < %s)'
			. " OR (read_gmt IS NULL AND dismissed_gmt IS NULL AND level IN ('info','success') AND created_gmt < %s)"
			. " OR (read_gmt IS NULL AND dismissed_gmt IS NULL AND level IN ('warning','error') AND created_gmt < %s)"
			. ' OR (expires_gmt IS NOT NULL AND expires_gmt <= %s))';
		$args  = array( $ago( self::KEEP_READ_DAYS ), $ago( self::KEEP_DISMISSED_DAYS ), $ago( self::KEEP_INFO_DAYS ), $ago( self::KEEP_WARNING_DAYS ), $now_gmt );
		return $this->select_ids( $where, $args, $limit );
	}

	/**
	 * Deletes rows by id (prune primitive for WP-10's Pruner).
	 *
	 * @param int[] $ids Ids.
	 * @return int
	 */
	public function delete_by_ids( array $ids ): int {
		return $this->delete_ids( $ids );
	}

	// WP-17e additions (NoticeService, SRS 10 NTF-020/030/031/051). Additive; insert_or_merge() unchanged.

	/**
	 * Open (not done, not dismissed, unexpired) row with a dedupe key, newest first.
	 *
	 * @param string $key Dedupe key.
	 * @return array|null
	 */
	public function find_open_by_key( string $key ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE dedupe_key = %s AND done_gmt IS NULL AND dismissed_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) ORDER BY id DESC LIMIT 1", array( $key, Clock::now_gmt() ) );
		return $rows[0] ?? null;
	}

	/**
	 * Open row of a type created at or after a time (NTF-120 one-new-error-per-hour rule).
	 *
	 * @param string $type      Type.
	 * @param string $level     Level.
	 * @param string $since_gmt Earliest created_gmt.
	 * @return array|null
	 */
	public function latest_open_of_type( string $type, string $level, string $since_gmt ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE type = %s AND level = %s AND created_gmt >= %s AND done_gmt IS NULL AND dismissed_gmt IS NULL ORDER BY id DESC LIMIT 1", array( $type, $level, $since_gmt ) );
		return $rows[0] ?? null;
	}

	/**
	 * Updates columns of one row (allow-listed).
	 *
	 * @param int   $id  Id.
	 * @param array $set Column => value (null allowed).
	 * @return bool True when the statement ran on an existing row.
	 */
	public function update_fields( int $id, array $set ): bool {
		$set = array_intersect_key( $set, array_flip( array_diff( self::COLUMNS, array( 'id' ) ) ) );
		if ( array() === $set ) {
			return false;
		}
		list( $sql, $args ) = $this->set_clause( $this->dehydrate( $set ) );
		$args[]             = $id;
		$table              = $this->table();
		$this->write( "UPDATE {$table} SET {$sql} WHERE id = %d", $args );
		return null !== $this->find( $id );
	}

	/**
	 * Open rows whose dedupe key starts with a prefix: id => dedupe_key.
	 *
	 * @param string $prefix Key prefix (code-built).
	 * @param int    $limit  Max rows.
	 * @return array<int,string>
	 */
	public function open_keys_with_prefix( string $prefix, int $limit = 200 ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT id, dedupe_key FROM {$table} WHERE dedupe_key LIKE %s AND done_gmt IS NULL AND dismissed_gmt IS NULL ORDER BY id ASC LIMIT %d", array( $this->db->esc_like( $prefix ) . '%', self::limit( $limit ) ) ) as $r ) {
			$out[ (int) $r['id'] ] = (string) $r['dedupe_key'];
		}
		return $out;
	}

	/**
	 * Visible-to-user condition. Filters: unread_only (bool), types (string[]), read_ids and
	 * dismissed_ids (the user's broadcast state, NTF-011).
	 *
	 * @param int   $user_id User.
	 * @param array $f       Filters.
	 * @return array{0:string,1:array}
	 */
	private function visible_where( int $user_id, array $f ): array {
		$where = array( 'user_id IN (0, %d)', 'dismissed_gmt IS NULL', '(expires_gmt IS NULL OR expires_gmt > %s)' );
		$args  = array( $user_id, Clock::now_gmt() );
		$gone  = array_values( array_filter( array_map( 'intval', (array) ( $f['dismissed_ids'] ?? array() ) ) ) );
		if ( array() !== $gone ) {
			$where[] = 'NOT (user_id = 0 AND id IN (' . $this->placeholders( $gone, '%d' ) . '))';
			$args    = array_merge( $args, $gone );
		}
		if ( ! empty( $f['types'] ) ) {
			$types = array_values( array_intersect( (array) $f['types'], self::TYPES ) );
			if ( array() === $types ) {
				$types = array( '' );
			}
			$where[] = 'type IN (' . $this->placeholders( $types, '%s' ) . ')';
			$args    = array_merge( $args, $types );
		}
		if ( ! empty( $f['unread_only'] ) ) {
			$read  = array_values( array_filter( array_map( 'intval', (array) ( $f['read_ids'] ?? array() ) ) ) );
			$bcast = array() === $read ? 'user_id = 0' : 'user_id = 0 AND id NOT IN (' . $this->placeholders( $read, '%d' ) . ')';
			// Done manual tasks never count as unread.
			$where[] = "done_gmt IS NULL AND ((user_id <> 0 AND read_gmt IS NULL) OR ({$bcast}))";
			$args    = array_merge( $args, $read );
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Page of rows visible to a user, newest first (NTF-051 list).
	 *
	 * @param int   $user_id User.
	 * @param array $f       Filters (see visible_where()); before_id for cursor paging.
	 * @param int   $limit   Page size.
	 * @param int   $offset  Offset.
	 * @return array[]
	 */
	public function list_visible( int $user_id, array $f, int $limit, int $offset ): array {
		list( $where, $args ) = $this->visible_where( $user_id, $f );
		if ( ! empty( $f['before_id'] ) ) {
			$where .= ' AND id < %d';
			$args[] = (int) $f['before_id'];
		}
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		$table  = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $args );
	}

	/**
	 * Count of rows visible to a user (one indexed COUNT; NTF-040 unread count when unread_only).
	 *
	 * @param int   $user_id User.
	 * @param array $f       Filters (see visible_where()).
	 * @return int
	 */
	public function count_visible( int $user_id, array $f ): int {
		list( $where, $args ) = $this->visible_where( $user_id, $f );
		$table                = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args );
	}

	/**
	 * Marks the user's own unread rows read (read-all for addressed rows).
	 *
	 * @param int $user_id User.
	 * @return int Rows changed.
	 */
	public function mark_user_rows_read( int $user_id ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET read_gmt = %s WHERE user_id = %d AND user_id <> 0 AND read_gmt IS NULL", array( Clock::now_gmt(), $user_id ) );
	}

	/**
	 * Ids of open broadcast rows (read-all for broadcast rows), newest first.
	 *
	 * @param int $limit Max ids.
	 * @return int[]
	 */
	public function open_broadcast_ids( int $limit = 500 ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT id FROM {$table} WHERE user_id = 0 AND dismissed_gmt IS NULL ORDER BY id DESC LIMIT %d", array( max( 1, min( 1000, $limit ) ) ) ) as $r ) {
			$out[] = (int) $r['id'];
		}
		return $out;
	}

	/**
	 * NTF-031 cap: ids to delete so at most $cap rows remain; read/dismissed/done rows first,
	 * then oldest; open manual tasks are never chosen.
	 *
	 * @param int $cap   Rows to keep.
	 * @param int $limit Max ids per call.
	 * @return int[]
	 */
	public function over_cap_ids( int $cap, int $limit = 500 ): array {
		$excess = $this->count_rows() - max( 0, $cap );
		if ( $excess <= 0 ) {
			return array();
		}
		$table = $this->table();
		$sql   = "SELECT id FROM {$table} WHERE NOT (type = 'manual_task' AND done_gmt IS NULL) ORDER BY (read_gmt IS NULL AND dismissed_gmt IS NULL AND done_gmt IS NULL) ASC, id ASC LIMIT %d";
		$out   = array();
		foreach ( $this->rows( $sql, array( max( 1, min( $excess, $limit, self::MAX_BATCH ) ) ) ) as $r ) {
			$out[] = (int) $r['id'];
		}
		return $out;
	}

	// WP-17f additions (email digest, SRS 10 NTF-102): additive.

	/**
	 * Open rows of the given types never emailed (emailed_gmt NULL), broadcast or addressed to the user, oldest first.
	 *
	 * @param string[] $types   Types (code-built).
	 * @param int      $user_id Recipient.
	 * @param int      $limit   Max rows.
	 * @return array[]
	 */
	public function digest_unsent( array $types, int $user_id, int $limit = 50 ): array {
		$types = array_values( array_filter( array_map( 'strval', $types ) ) );
		if ( array() === $types ) {
			return array();
		}
		$table = $this->table();
		$sql   = "SELECT id, type, title, user_id, created_gmt FROM {$table} WHERE emailed_gmt IS NULL AND done_gmt IS NULL AND dismissed_gmt IS NULL AND (user_id = 0 OR user_id = %d) AND type IN (" . $this->placeholders( $types, '%s' ) . ') ORDER BY id ASC LIMIT %d';
		return $this->rows( $sql, array_merge( array( $user_id ), $types, array( self::limit( $limit ) ) ) );
	}

	/**
	 * Sets emailed_gmt on rows not yet emailed (a notice is mailed once).
	 *
	 * @param int[]  $ids Ids.
	 * @param string $gmt Time.
	 * @return int Rows changed.
	 */
	public function mark_emailed( array $ids, string $gmt ): int {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		$table = $this->table();
		return (int) $this->write( "UPDATE {$table} SET emailed_gmt = %s WHERE emailed_gmt IS NULL AND id IN (" . $this->placeholders( $ids, '%d' ) . ')', array_merge( array( $gmt ), $ids ) );
	}

	/**
	 * Rows referencing a user (privacy exporter, WP-04): addressed rows and completed tasks.
	 *
	 * @param int $user_id User id.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return array[]
	 */
	public function user_refs( int $user_id, int $limit, int $offset ): array {
		$table = $this->table();
		$sql   = "SELECT id, user_id, done_by, created_gmt, done_gmt FROM {$table} WHERE user_id = %d OR done_by = %d ORDER BY id ASC LIMIT %d OFFSET %d";
		$out   = array();
		foreach ( $this->rows( $sql, array( $user_id, $user_id, self::limit( $limit ), max( 0, $offset ) ) ) as $r ) {
			$by_user = (int) $r['user_id'] === $user_id;
			$out[]   = array(
				'table'  => self::NAME,
				'id'     => (int) $r['id'],
				'column' => $by_user ? 'user_id' : 'done_by',
				'gmt'    => $by_user ? $r['created_gmt'] : $r['done_gmt'],
			);
		}
		return $out;
	}

	/**
	 * Privacy eraser: rows addressed to the user are deleted; done_by is blanked.
	 *
	 * @param int $user_id User id.
	 * @return int Rows changed or deleted.
	 */
	public function anonymise_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$table = $this->table();
		$n     = $this->write( "DELETE FROM {$table} WHERE user_id = %d", array( $user_id ) );
		return $n + $this->write( "UPDATE {$table} SET done_by = 0 WHERE done_by = %d", array( $user_id ) );
	}
}
