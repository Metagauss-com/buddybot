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
