<?php
/**
 * Discard memory (SRS 03 section 3.5, section 8.3, D-036).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discard rows. Active permanent rows are never pruned.
 */
final class DiscardRepository extends BaseRepository {

	protected const NAME = 'discards';

	public const SCOPES        = array( 'variant', 'idea', 'permanent' );
	public const VARIANT_DAYS  = 90;
	public const IDEA_DAYS     = 365;
	public const RESTORED_DAYS = 30;

	protected const COLUMNS     = array( 'id', 'scope', 'post_id', 'type', 'fp_exact', 'fp_topic', 'fp_content', 'simhash', 'tokens', 'title', 'reason_code', 'reason_note', 'suggestion_id', 'created_by', 'created_gmt', 'expires_gmt', 'restored_gmt' );
	protected const INT_COLUMNS = array( 'id', 'post_id', 'suggestion_id', 'created_by' );

	/**
	 * Inserts a discard; expiry follows the scope (variant 90 d, idea 365 d, permanent never).
	 * A duplicate (scope, post_id, fp_exact) refreshes the expiry and returns the existing id.
	 *
	 * @param array $row Column => value; scope required.
	 * @return int Id.
	 */
	public function insert( array $row ): int {
		unset( $row['id'], $row['restored_gmt'] );
		$scope              = self::must_be( (string) ( $row['scope'] ?? '' ), self::SCOPES );
		$row['created_gmt'] = $row['created_gmt'] ?? Clock::now_gmt();
		$row['expires_gmt'] = self::expiry( $scope );
		return $this->upsert_row( $row, array( 'expires_gmt', 'created_gmt', 'reason_code', 'reason_note', 'suggestion_id', 'created_by' ), array( 'restored_gmt = NULL' ) );
	}

	/**
	 * Active (not expired, not restored) discards of a post.
	 *
	 * @param int $post_id Post id.
	 * @return array[]
	 */
	public function active_for_post( int $post_id ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE post_id = %d AND restored_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) ORDER BY id ASC";
		return $this->rows( $sql, array( $post_id, Clock::now_gmt() ) );
	}

	/**
	 * Exact-key matches of DAT-066 (similarity matching is the Fingerprinter's job).
	 *
	 * @param int    $post_id  Target post (0 for new posts).
	 * @param string $type     Suggestion type.
	 * @param string $fp_exact Exact fingerprint.
	 * @param string $fp_topic Topic fingerprint.
	 * @return array[]
	 */
	public function find_matches( int $post_id, string $type, string $fp_exact, string $fp_topic ): array {
		$table = $this->table();
		$or    = array();
		$args  = array( Clock::now_gmt() );
		if ( '' !== $fp_exact ) {
			$or[]   = '(post_id = %d AND fp_exact = %s)';
			$args[] = $post_id;
			$args[] = $fp_exact;
		}
		if ( '' !== $fp_topic ) {
			$or[]   = "(fp_topic = %s AND (type = %s OR scope = 'permanent'))";
			$args[] = $fp_topic;
			$args[] = $type;
		}
		if ( array() === $or ) {
			return array();
		}
		$sql = "SELECT * FROM {$table} WHERE restored_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) AND (" . implode( ' OR ', $or ) . ') ORDER BY id ASC';
		return $this->rows( $sql, $args );
	}

	/**
	 * Restores a discard (admin "Restore"); purged 30 days later.
	 *
	 * @param int $id Discard id.
	 * @return bool
	 */
	public function restore( int $id ): bool {
		$table = $this->table();
		return 1 === $this->write( "UPDATE {$table} SET restored_gmt = %s WHERE id = %d AND restored_gmt IS NULL", array( Clock::now_gmt(), $id ) );
	}

	/**
	 * Deletes every discard of a deleted post (the only automatic removal of permanent rows).
	 *
	 * @param int $post_id Post id (> 0).
	 * @return int Rows deleted.
	 */
	public function delete_for_post( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		$table = $this->table();
		return $this->write( "DELETE FROM {$table} WHERE post_id = %d", array( $post_id ) );
	}

	/**
	 * Purge candidates: expired rows, and restored rows older than 30 days. Never an active permanent row.
	 *
	 * @param string $now_gmt Current time.
	 * @param int    $limit   Max ids.
	 * @return int[]
	 */
	public function purge_ids( string $now_gmt, int $limit = 1000 ): array {
		$restored_before = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now_gmt . ' UTC' ) - self::RESTORED_DAYS * DAY_IN_SECONDS );
		$where           = "((expires_gmt IS NOT NULL AND expires_gmt <= %s AND restored_gmt IS NULL) OR (restored_gmt IS NOT NULL AND restored_gmt < %s)) AND NOT (scope = 'permanent' AND restored_gmt IS NULL)";
		return $this->select_ids( $where, array( $now_gmt, $restored_before ), $limit );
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
	 * Rows referencing a user (privacy exporter, WP-04).
	 *
	 * @param int $user_id User id.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return array[]
	 */
	public function user_refs( int $user_id, int $limit, int $offset ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT id, created_gmt FROM {$table} WHERE created_by = %d ORDER BY id ASC LIMIT %d OFFSET %d", array( $user_id, self::limit( $limit ), max( 0, $offset ) ) ) as $r ) {
			$out[] = array(
				'table'  => self::NAME,
				'id'     => (int) $r['id'],
				'column' => 'created_by',
				'gmt'    => $r['created_gmt'],
			);
		}
		return $out;
	}

	/**
	 * Blanks a user's id (privacy eraser, D-067(4)); rows are kept.
	 *
	 * @param int $user_id User id.
	 * @return int Rows changed.
	 */
	public function anonymise_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET created_by = 0 WHERE created_by = %d", array( $user_id ) );
	}

	/**
	 * Expiry for a scope.
	 *
	 * @param string $scope Scope.
	 * @return string|null
	 */
	private static function expiry( string $scope ): ?string {
		if ( 'variant' === $scope ) {
			return Clock::now_gmt( self::VARIANT_DAYS * DAY_IN_SECONDS );
		}
		if ( 'idea' === $scope ) {
			return Clock::now_gmt( self::IDEA_DAYS * DAY_IN_SECONDS );
		}
		return null;
	}

	/**
	 * Active rows of a type, plus every active permanent/idea row, for similarity checks (WP-13b DAT-066).
	 *
	 * @param string $type  Suggestion type.
	 * @param int    $limit Max rows (1..2000).
	 * @return array[] Rows with id, scope, post_id, type, tokens, simhash, title, reason_code.
	 */
	public function active_for_type( string $type, int $limit = 2000 ): array {
		$table = $this->table();
		$sql   = "SELECT id, scope, post_id, type, tokens, simhash, title, reason_code FROM {$table} WHERE restored_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) AND (type = %s OR scope IN ('permanent', 'idea')) ORDER BY id DESC LIMIT %d";
		return $this->rows( $sql, array( Clock::now_gmt(), $type, max( 1, min( 2000, $limit ) ) ) );
	}

	/**
	 * Active idea/permanent discards for prompt feedback (DAT-068): title and reason code only.
	 *
	 * @param int[]    $post_ids  Candidate targets.
	 * @param string[] $fp_topics Candidate topic fingerprints.
	 * @param int      $limit     Max rows (1..20).
	 * @return array[] Rows with title, reason_code.
	 */
	public function recent_for_prompt( array $post_ids, array $fp_topics, int $limit = 20 ): array {
		$ids    = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		$topics = array_values( array_filter( array_map( 'strval', $fp_topics ) ) );
		$or     = array();
		$args   = array( Clock::now_gmt() );
		if ( array() !== $ids ) {
			$or[] = 'post_id IN (' . $this->placeholders( $ids, '%d' ) . ')';
			$args = array_merge( $args, $ids );
		}
		if ( array() !== $topics ) {
			$or[] = 'fp_topic IN (' . $this->placeholders( $topics, '%s' ) . ')';
			$args = array_merge( $args, $topics );
		}
		if ( array() === $or ) {
			return array();
		}
		$args[] = max( 1, min( 20, $limit ) );
		$table  = $this->table();
		$sql    = "SELECT title, reason_code FROM {$table} WHERE restored_gmt IS NULL AND (expires_gmt IS NULL OR expires_gmt > %s) AND scope IN ('idea', 'permanent') AND (" . implode( ' OR ', $or ) . ') ORDER BY id DESC LIMIT %d';
		return $this->rows( $sql, $args );
	}

	/**
	 * How many of the last N discards have reason `low_quality` (PIP-175 slow-down).
	 *
	 * @param int $last Window (1..100).
	 * @return int
	 */
	public function low_quality_share( int $last = 10 ): int {
		$table = $this->table();
		$rows  = $this->rows( "SELECT reason_code FROM {$table} ORDER BY id DESC LIMIT %d", array( max( 1, min( 100, $last ) ) ) );
		return count(
			array_filter(
				array_column( $rows, 'reason_code' ),
				static function ( $c ) {
					return 'low_quality' === $c;
				}
			)
		);
	}

	/**
	 * Runs work in one transaction (DAT-124) so a discard row and its suggestion transition commit
	 * together (WP-15a DiscardService).
	 *
	 * @param callable $work Work.
	 * @return mixed
	 * @throws \Throwable Rethrown after ROLLBACK.
	 */
	public function atomic( callable $work ) {
		return $this->transaction( $work );
	}

	/**
	 * Deletes a row created at or after a time (10 s discard undo, SUG-083).
	 *
	 * @param int    $id        Discard id.
	 * @param string $after_gmt Earliest created_gmt.
	 * @return bool
	 */
	public function delete_by_id_if_recent( int $id, string $after_gmt ): bool {
		$table = $this->table();
		return 1 === $this->write( "DELETE FROM {$table} WHERE id = %d AND created_gmt >= %s AND restored_gmt IS NULL", array( $id, $after_gmt ) );
	}

	/**
	 * Active idea/permanent rows for the "Discarded ideas" list (SUG-105).
	 *
	 * @param array $filters scope (idea|permanent), post_id, type.
	 * @param int   $limit   Page size (1..MAX_LIMIT).
	 * @param int   $offset  Offset.
	 * @return array[]
	 */
	public function active_list( array $filters, int $limit, int $offset ): array {
		$table  = $this->table();
		$scopes = array( 'idea', 'permanent' );
		if ( isset( $filters['scope'] ) ) {
			$scopes = array( self::must_be( (string) $filters['scope'], $scopes ) );
		}
		$where = array( 'restored_gmt IS NULL', '(expires_gmt IS NULL OR expires_gmt > %s)', 'scope IN (' . $this->placeholders( $scopes, '%s' ) . ')' );
		$args  = array_merge( array( Clock::now_gmt() ), $scopes );
		if ( isset( $filters['post_id'] ) ) {
			$where[] = 'post_id = %d';
			$args[]  = (int) $filters['post_id'];
		}
		if ( isset( $filters['type'] ) ) {
			$where[] = 'type = %s';
			$args[]  = (string) $filters['type'];
		}
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		$sql    = "SELECT id, scope, post_id, type, title, reason_code, reason_note, suggestion_id, created_by, created_gmt, expires_gmt FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		return $this->rows( $sql, $args );
	}

	/**
	 * Restores every active row ("Clear all discards", SUG-105).
	 *
	 * @param int $user_id Acting user (logged by the caller).
	 * @return int Rows restored.
	 */
	public function restore_all( int $user_id ): int {
		unset( $user_id );
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET restored_gmt = %s WHERE restored_gmt IS NULL", array( Clock::now_gmt() ) );
	}
}
