<?php
/**
 * Proposed changes (SRS 03 section 3.4, section 8.1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Cache;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suggestions with idempotent insert and compare-and-set status changes.
 */
final class SuggestionRepository extends BaseRepository {

	protected const NAME = 'suggestions';

	public const STATUSES        = array( 'proposed', 'needs_input', 'accepted', 'applied', 'discarded_idea', 'discarded_permanent', 'regenerate_requested', 'superseded', 'stale', 'expired', 'failed' );
	public const FINAL_STATUSES  = array( 'applied', 'discarded_idea', 'discarded_permanent', 'superseded', 'failed' );
	public const OPEN_STATUSES   = array( 'proposed', 'needs_input', 'accepted', 'regenerate_requested', 'stale', 'expired' );
	public const NULLED_STATUSES = array( 'discarded_idea', 'discarded_permanent', 'expired', 'superseded' );
	public const TYPES           = array( 'edit_existing', 'new_post', 'merge_redirect', 'manual_task', 'media_alt' );
	public const ORIGINS         = array( 'generation', 'regenerate', 'refine' );
	public const ORDERBY         = array( 'priority', 'created_gmt', 'updated_gmt', 'id' );

	protected const COLUMNS      = array( 'id', 'run_id', 'plan_item_key', 'origin', 'parent_id', 'version', 'post_id', 'related_post_id', 'type', 'status', 'priority', 'title', 'reasoning', 'evidence', 'payload', 'undo_snapshot', 'needs_input', 'input_values', 'verify_json', 'impact_estimate', 'outcome_json', 'regen_reasons', 'refine_state', 'base_hash', 'base_modified_gmt', 'fp_exact', 'fp_topic', 'simhash', 'provider', 'model', 'prompt_version', 'schema_version', 'tokens_in', 'tokens_out', 'cost_micros', 'regen_count', 'needs_recheck', 'discard_mode', 'discard_reason', 'last_error', 'ops_total', 'ops_applied', 'pre_apply_revision_id', 'applied_revision_id', 'applied_hash', 'created_post_id', 'created_gmt', 'updated_gmt', 'ready_gmt', 'opened_gmt', 'decided_gmt', 'decided_by', 'applied_gmt', 'undone_gmt', 'outcome_due_gmt', 'expires_gmt' );
	protected const JSON_COLUMNS = array( 'evidence', 'payload', 'undo_snapshot', 'needs_input', 'input_values', 'verify_json', 'impact_estimate', 'outcome_json', 'regen_reasons', 'refine_state' );
	protected const INT_COLUMNS  = array( 'id', 'run_id', 'parent_id', 'version', 'post_id', 'related_post_id', 'priority', 'schema_version', 'tokens_in', 'tokens_out', 'cost_micros', 'regen_count', 'needs_recheck', 'ops_total', 'ops_applied', 'pre_apply_revision_id', 'applied_revision_id', 'created_post_id', 'decided_by' );

	/**
	 * Inserts a suggestion; idempotent on (run_id, plan_item_key): a duplicate returns the existing id.
	 *
	 * @param array $row Column => value; type required.
	 * @return int Id.
	 */
	public function insert( array $row ): int {
		unset( $row['id'] );
		self::must_be( (string) ( $row['type'] ?? '' ), self::TYPES );
		$row['status'] = self::must_be( (string) ( $row['status'] ?? 'proposed' ), self::STATUSES );
		$row['origin'] = self::must_be( (string) ( $row['origin'] ?? 'generation' ), self::ORIGINS );
		$now           = Clock::now_gmt();
		$row          += array(
			'created_gmt' => $now,
			'updated_gmt' => $now,
		);
		return $this->upsert_row( $row, array() );
	}

	/**
	 * Compare-and-set status change (8.1 invariant d).
	 *
	 * @param int    $id   Suggestion id.
	 * @param string $from Expected status.
	 * @param string $to   New status.
	 * @param array  $set  Other columns.
	 * @return bool
	 */
	public function transition( int $id, string $from, string $to, array $set = array() ): bool {
		self::must_be( $from, self::STATUSES );
		$set['status']      = self::must_be( $to, self::STATUSES );
		$set['updated_gmt'] = Clock::now_gmt();
		return $this->cas_update( $id, $from, $set );
	}

	/**
	 * Whether a non-final suggestion exists for the post and fingerprint (8.1 invariant a).
	 *
	 * @param int    $post_id  Post id.
	 * @param string $fp_exact Exact fingerprint.
	 * @return bool
	 */
	public function has_open_for_fingerprint( int $post_id, string $fp_exact ): bool {
		$table = $this->table();
		$in    = $this->placeholders( self::OPEN_STATUSES, '%s' );
		$sql   = "SELECT id FROM {$table} WHERE post_id = %d AND fp_exact = %s AND status IN ({$in}) LIMIT 1";
		return null !== $this->value( $sql, array_merge( array( $post_id, $fp_exact ), self::OPEN_STATUSES ) );
	}

	/**
	 * Filtered, sorted page of suggestions.
	 *
	 * @param array  $filters status (string[]), post_id, run_id, type.
	 * @param string $orderby One of ORDERBY (else priority).
	 * @param string $order   ASC|DESC.
	 * @param int    $limit   Page size (1..200).
	 * @param int    $offset  Offset.
	 * @return array[]
	 */
	public function list( array $filters, string $orderby, string $order, int $limit, int $offset ): array {
		$table = $this->table();
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $filters['status'] ) ) {
			$statuses = array_values( array_intersect( (array) $filters['status'], self::STATUSES ) );
			if ( array() === $statuses ) {
				return array();
			}
			$where[] = 'status IN (' . $this->placeholders( $statuses, '%s' ) . ')';
			$args    = array_merge( $args, $statuses );
		}
		foreach ( array( 'post_id', 'run_id' ) as $col ) {
			if ( isset( $filters[ $col ] ) ) {
				$where[] = "{$col} = %d";
				$args[]  = (int) $filters[ $col ];
			}
		}
		if ( isset( $filters['type'] ) ) {
			$where[] = 'type = %s';
			$args[]  = self::must_be( (string) $filters['type'], self::TYPES );
		}
		$col    = self::orderby( $orderby, self::ORDERBY, 'priority' );
		$dir    = self::order( $order );
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		$sql    = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$col} {$dir}, id {$dir} LIMIT %d OFFSET %d";
		return $this->rows( $sql, $args );
	}

	/**
	 * Count per status (cached 60 s).
	 *
	 * @return array<string,int>
	 */
	public function count_by_status(): array {
		$cached = Cache::get( self::NAME, 'count_by_status', $found );
		if ( $found && is_array( $cached ) ) {
			return $cached;
		}
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", array() ) as $r ) {
			$out[ (string) $r['status'] ] = (int) $r['n'];
		}
		Cache::set( self::NAME, 'count_by_status', $out, MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Nulls bulky columns of old rows (DAT-041): payload/reasoning/verify_json of discarded, expired and
	 * superseded rows updated before the cutoff, and undo_snapshot of rows applied before the cutoff.
	 *
	 * @param string $before_gmt Cutoff.
	 * @param int    $limit      Max rows per statement.
	 * @return int Rows changed.
	 */
	public function null_old_payloads( string $before_gmt, int $limit = 1000 ): int {
		$table = $this->table();
		$limit = max( 1, min( self::MAX_BATCH, $limit ) );
		$in    = $this->placeholders( self::NULLED_STATUSES, '%s' );
		$sql   = "UPDATE {$table} SET payload = NULL, reasoning = NULL, verify_json = NULL WHERE status IN ({$in}) AND updated_gmt < %s AND (payload IS NOT NULL OR reasoning IS NOT NULL OR verify_json IS NOT NULL) LIMIT %d";
		$n     = $this->write( $sql, array_merge( self::NULLED_STATUSES, array( $before_gmt, $limit ) ) );
		$n    += $this->write( "UPDATE {$table} SET undo_snapshot = NULL WHERE applied_gmt IS NOT NULL AND applied_gmt < %s AND undo_snapshot IS NOT NULL LIMIT %d", array( $before_gmt, $limit ) );
		return $n;
	}

	/**
	 * Quota-bearing suggestions created in [from, to) (SRS 11 LIC-063..065, WP-11): every type except
	 * `manual_task`, not `failed`, and `superseded` only when it reached the queue (`ready_gmt` set).
	 * Regenerations are rows of their own and count 1 each.
	 *
	 * @param string      $from_gmt Window start (inclusive).
	 * @param string      $to_gmt   Window end (exclusive).
	 * @param string|null $type     Only this type (e.g. new_post).
	 * @return int
	 */
	public function count_quota_bearing( string $from_gmt, string $to_gmt, ?string $type = null ): int {
		$table = $this->table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE created_gmt >= %s AND created_gmt < %s AND type <> %s AND status <> %s AND (status <> %s OR ready_gmt IS NOT NULL)";
		$args  = array( $from_gmt, $to_gmt, 'manual_task', 'failed', 'superseded' );
		if ( null !== $type ) {
			$sql   .= ' AND type = %s';
			$args[] = self::must_be( $type, self::TYPES );
		}
		return (int) $this->value( $sql, $args );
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
		foreach ( $this->rows( "SELECT id, decided_gmt FROM {$table} WHERE decided_by = %d ORDER BY id ASC LIMIT %d OFFSET %d", array( $user_id, self::limit( $limit ), max( 0, $offset ) ) ) as $r ) {
			$out[] = array(
				'table'  => self::NAME,
				'id'     => (int) $r['id'],
				'column' => 'decided_by',
				'gmt'    => $r['decided_gmt'],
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
		return $this->write( "UPDATE {$table} SET decided_by = 0 WHERE decided_by = %d", array( $user_id ) );
	}

	/**
	 * Rows of a type created since a time, any status (PIP-218 (a) weekly ceiling, WP-13b).
	 *
	 * @param string $type      Type.
	 * @param string $since_gmt Start (inclusive).
	 * @return int
	 */
	public function count_type_since( string $type, string $since_gmt ): int {
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE type = %s AND created_gmt >= %s", array( self::must_be( $type, self::TYPES ), $since_gmt ) );
	}

	/**
	 * Applied rows of some types since a time, site-wide (WP-16d apply-rate note, SUG-177).
	 *
	 * @param string[] $types     Types.
	 * @param string   $since_gmt Start (inclusive).
	 * @return int
	 */
	public function count_applied_since( array $types, string $since_gmt ): int {
		$types = array_values( array_intersect( self::TYPES, $types ) );
		if ( array() === $types ) {
			return 0;
		}
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE status = 'applied' AND applied_gmt >= %s AND type IN (" . $this->placeholders( $types, '%s' ) . ')', array_merge( array( $since_gmt ), $types ) );
	}

	/**
	 * Post ids with an open suggestion of a type (06 6.2 rule 3).
	 *
	 * @param string $type Type (edit_existing by default).
	 * @return int[]
	 */
	public function open_post_ids( string $type = 'edit_existing' ): array {
		$table = $this->table();
		$open  = self::OPEN_STATUSES;
		$sql   = "SELECT DISTINCT post_id FROM {$table} WHERE type = %s AND post_id > 0 AND status IN (" . $this->placeholders( $open, '%s' ) . ') ORDER BY post_id ASC LIMIT 5000';
		$rows  = $this->rows( $sql, array_merge( array( self::must_be( $type, self::TYPES ) ), $open ) );
		return array_map( 'intval', array_column( $rows, 'post_id' ) );
	}

	/**
	 * Cluster keys of open new-post suggestions (read from payload.query_cluster_key in PHP; not a column).
	 *
	 * @return string[]
	 */
	public function open_cluster_keys(): array {
		$table = $this->table();
		$open  = self::OPEN_STATUSES;
		$sql   = "SELECT payload FROM {$table} WHERE type = 'new_post' AND status IN (" . $this->placeholders( $open, '%s' ) . ') ORDER BY id DESC LIMIT 1000';
		$out   = array();
		foreach ( $this->rows( $sql, $open ) as $row ) {
			$k = is_array( $row['payload'] ?? null ) ? (string) ( $row['payload']['query_cluster_key'] ?? '' ) : '';
			if ( '' !== $k ) {
				$out[ $k ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Recent new-post payload facts (archetype, headings, intro; PIP-171/172/218 c), newest first.
	 *
	 * @param int $limit Max rows (1..200).
	 * @return array[] {id, archetype, headings, intro}
	 */
	public function recent_new_post_payloads( int $limit = 20 ): array {
		$table = $this->table();
		$out   = array();
		foreach ( $this->rows( "SELECT id, payload FROM {$table} WHERE type = 'new_post' ORDER BY id DESC LIMIT %d", array( self::limit( $limit ) ) ) as $r ) {
			$p     = is_array( $r['payload'] ?? null ) ? $r['payload'] : array();
			$out[] = array(
				'id'        => (int) $r['id'],
				'archetype' => (string) ( $p['archetype'] ?? '' ),
				'headings'  => array_map( 'strval', (array) ( $p['headings'] ?? array() ) ),
				'intro'     => (string) ( $p['intro'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Row of a run's plan item (finalize idempotency).
	 *
	 * @param int    $run_id Run id.
	 * @param string $key    plan_item_key.
	 * @return array|null
	 */
	public function find_by_plan_item( int $run_id, string $key ): ?array {
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE run_id = %d AND plan_item_key = %s ORDER BY id ASC LIMIT 1", array( $run_id, $key ) );
		return $rows[0] ?? null;
	}

	/**
	 * Open rows of a post (stale watcher, SUG-071); index post_status (post_id, status).
	 *
	 * @param int $post_id Post id.
	 * @return array[] Rows with id, status.
	 */
	public function open_for_post( int $post_id ): array {
		$table = $this->table();
		$open  = self::OPEN_STATUSES;
		$sql   = "SELECT id, status FROM {$table} WHERE post_id = %d AND status IN (" . $this->placeholders( $open, '%s' ) . ') ORDER BY id ASC LIMIT 200';
		return $this->rows( $sql, array_merge( array( $post_id ), $open ) );
	}

	/**
	 * Sets needs_recheck on every open row of a post in one statement (SUG-071).
	 *
	 * @param int $post_id Post id.
	 * @return int Rows changed.
	 */
	public function flag_recheck( int $post_id ): int {
		$table = $this->table();
		$open  = self::OPEN_STATUSES;
		$sql   = "UPDATE {$table} SET needs_recheck = 1 WHERE post_id = %d AND needs_recheck = 0 AND status IN (" . $this->placeholders( $open, '%s' ) . ')';
		return $this->write( $sql, array_merge( array( $post_id ), $open ) );
	}

	/**
	 * `proposed`/`needs_input` rows past expiry (SUG-072): `expires_gmt` when set, else
	 * `created_gmt` + TTL (A-15-11; WP-14 rows have no expires_gmt). The status filter uses
	 * status_priority; the NULL-expiry branch filters created_gmt without an index.
	 *
	 * @param string $now_gmt  Now.
	 * @param int    $ttl_days TTL in days.
	 * @param int    $limit    Max rows (1..MAX_BATCH).
	 * @return array[] Rows with id, status.
	 */
	public function expired_candidates( string $now_gmt, int $ttl_days, int $limit ): array {
		$table  = $this->table();
		$cutoff = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now_gmt . ' UTC' ) - max( 1, $ttl_days ) * DAY_IN_SECONDS );
		$sql    = "SELECT id, status FROM {$table} WHERE status IN ('proposed', 'needs_input') AND ((expires_gmt IS NOT NULL AND expires_gmt <= %s) OR (expires_gmt IS NULL AND created_gmt <= %s)) ORDER BY id ASC LIMIT %d";
		return $this->rows( $sql, array( $now_gmt, $cutoff, max( 1, min( self::MAX_BATCH, $limit ) ) ) );
	}

	/**
	 * `accepted` rows not touched since a time (SUG-080 unstick); status_priority index.
	 *
	 * @param string $before_gmt Cutoff.
	 * @param int    $limit      Max rows.
	 * @return array[] Rows with id, status.
	 */
	public function stuck_accepted( string $before_gmt, int $limit ): array {
		$table = $this->table();
		return $this->rows( "SELECT id, status FROM {$table} WHERE status = 'accepted' AND updated_gmt < %s ORDER BY id ASC LIMIT %d", array( $before_gmt, max( 1, min( self::MAX_BATCH, $limit ) ) ) );
	}

	/**
	 * Open rows after an id, with reasoning and evidence (reasoning gate task).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Max rows (1..MAX_LIMIT).
	 * @return array[] Rows with id, status, reasoning, evidence.
	 */
	public function open_after( int $after_id, int $limit ): array {
		$table = $this->table();
		$open  = array( 'proposed', 'needs_input', 'stale', 'expired' );
		$sql   = "SELECT id, status, reasoning, evidence FROM {$table} WHERE id > %d AND status IN (" . $this->placeholders( $open, '%s' ) . ') ORDER BY id ASC LIMIT %d';
		return $this->rows( $sql, array_merge( array( $after_id ), $open, array( self::limit( $limit ) ) ) );
	}

	/**
	 * Updates columns other than status (the state machine is the only status writer, SUG-082).
	 *
	 * @param int   $id  Suggestion id.
	 * @param array $set Column => value; `status` and `id` are refused.
	 * @return bool True when the row exists after the write.
	 */
	public function set_fields( int $id, array $set ): bool {
		unset( $set['id'] );
		if ( array_key_exists( 'status', $set ) || array() === $set ) {
			return false;
		}
		$set['updated_gmt']     = Clock::now_gmt();
		list( $sql_set, $args ) = $this->set_clause( $this->dehydrate( $set ) );
		$table                  = $this->table();
		$args[]                 = $id;
		$this->write( "UPDATE {$table} SET {$sql_set} WHERE id = %d", $args );
		return null !== $this->value( "SELECT id FROM {$table} WHERE id = %d", array( $id ) );
	}

	/**
	 * Deletes rows by id (WP-QA-b demo clear; additive).
	 *
	 * @param int[] $ids Ids.
	 * @return int Rows deleted.
	 */
	public function delete_by_ids( array $ids ): int {
		return $this->delete_ids( $ids );
	}

	/**
	 * Child versions of a row (parent_id index).
	 *
	 * @param int $parent_id Parent id.
	 * @return array[]
	 */
	public function children( int $parent_id ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE parent_id = %d ORDER BY version ASC, id ASC LIMIT 50", array( $parent_id ) );
	}

	/**
	 * Applied rows due for outcome measurement (WP-16c, SUG-170; additive): not undone, no outcome,
	 * `outcome_due_gmt` passed, or a manual task marked done before $task_before (SUG-173).
	 *
	 * @param string $now_gmt     Now.
	 * @param string $task_before Manual-task "Done" cutoff.
	 * @param int    $after_id    Cursor.
	 * @param int    $limit       Batch size.
	 * @return array[]
	 */
	public function outcome_due( string $now_gmt, string $task_before, int $after_id, int $limit ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE status = 'applied' AND undone_gmt IS NULL AND ( outcome_json IS NULL OR outcome_json = '' ) AND id > %d"
			. " AND ( ( outcome_due_gmt IS NOT NULL AND outcome_due_gmt <= %s ) OR ( type = 'manual_task' AND outcome_due_gmt IS NULL AND decided_gmt IS NOT NULL AND decided_gmt <= %s ) )"
			. ' ORDER BY id ASC LIMIT %d';
		return $this->rows( $sql, array( $after_id, $now_gmt, $task_before, self::limit( $limit ) ) );
	}

	/**
	 * Stores a measured outcome (WP-16c; not a status change).
	 *
	 * @param int   $id      Suggestion id.
	 * @param array $outcome Outcome record.
	 * @return bool
	 */
	public function set_outcome( int $id, array $outcome ): bool {
		return $this->set_fields( $id, array( 'outcome_json' => $outcome ) );
	}

	/**
	 * Measured, not undone outcomes, newest first (WP-16c summary and calibration; additive).
	 *
	 * @param int $limit Max rows.
	 * @return array[] {id, type, post_id, created_post_id, outcome_json, impact_estimate}
	 */
	public function measured_outcomes( int $limit = 1000 ): array {
		$table = $this->table();
		$sql   = "SELECT id, type, post_id, created_post_id, outcome_json, impact_estimate FROM {$table} WHERE outcome_json IS NOT NULL AND outcome_json <> '' AND undone_gmt IS NULL ORDER BY id DESC LIMIT %d";
		return $this->rows( $sql, array( max( 1, min( 5000, $limit ) ) ) );
	}

	/**
	 * Distinct target post ids of the rows search() would match, ignoring any exclusion (WP-21d, F-11:
	 * the REST layer asks which of them the current user cannot read, then excludes them from list and count).
	 *
	 * @param array $filters Same filters as search().
	 * @param int   $limit   Max ids (1..5000).
	 * @return int[]
	 */
	public function search_post_ids( array $filters, int $limit = 2000 ): array {
		unset( $filters['exclude_post_ids'] );
		$where = $this->search_where( $filters );
		if ( null === $where ) {
			return array();
		}
		$table  = $this->table();
		$args   = $where[1];
		$args[] = max( 1, min( 5000, $limit ) );
		return array_map( 'intval', array_column( $this->rows( "SELECT DISTINCT post_id FROM {$table} WHERE {$where[0]} AND post_id > 0 LIMIT %d", $args ), 'post_id' ) );
	}

	/**
	 * Distinct target post ids of the rows history() would return (the created post for a new post), ignoring any exclusion.
	 *
	 * @param array  $filters   Same filters as history().
	 * @param string $since_gmt Retention start.
	 * @param int    $limit     Max ids (1..5000).
	 * @return int[]
	 */
	public function history_post_ids( array $filters, string $since_gmt, int $limit = 2000 ): array {
		unset( $filters['exclude_post_ids'] );
		list( $where, $args ) = $this->history_where( $filters, $since_gmt );
		$table                = $this->table();
		$args[]               = max( 1, min( 5000, $limit ) );
		$rows                 = $this->rows( "SELECT DISTINCT COALESCE( NULLIF( post_id, 0 ), created_post_id, 0 ) AS pid FROM {$table} WHERE {$where} LIMIT %d", $args );
		return array_values( array_filter( array_map( 'intval', array_column( $rows, 'pid' ) ) ) );
	}

	/**
	 * Positive unique ints.
	 *
	 * @param mixed $values Values.
	 * @return int[]
	 */
	private static function ids( $values ): array {
		return is_array( $values ) ? array_values( array_unique( array_filter( array_map( 'intval', $values ), static fn( $v ) => $v > 0 ) ) ) : array();
	}

	/**
	 * Decided rows for the history list (WP-16c, SUG-175; additive). Filters: from, to (decided_gmt),
	 * user_id, type, verdict, post_id.
	 *
	 * @param array  $filters   Filters.
	 * @param string $since_gmt Retention start.
	 * @param int    $limit     Page size (1..5000).
	 * @param int    $offset    Offset.
	 * @return array[]
	 */
	public function history( array $filters, string $since_gmt, int $limit, int $offset ): array {
		list( $where, $args ) = $this->history_where( $filters, $since_gmt );
		$table                = $this->table();
		$cols                 = 'id, type, status, post_id, created_post_id, decided_by, decided_gmt, applied_gmt, undone_gmt, ops_total, ops_applied, discard_mode, discard_reason, outcome_json';
		$args[]               = max( 1, min( 5000, $limit ) );
		$args[]               = max( 0, $offset );
		return $this->rows( "SELECT {$cols} FROM {$table} WHERE {$where} ORDER BY decided_gmt DESC, id DESC LIMIT %d OFFSET %d", $args );
	}

	/**
	 * History row count (same filters).
	 *
	 * @param array  $filters   Filters.
	 * @param string $since_gmt Retention start.
	 * @return int
	 */
	public function history_count( array $filters, string $since_gmt ): int {
		list( $where, $args ) = $this->history_where( $filters, $since_gmt );
		$table                = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args );
	}

	/**
	 * History WHERE clause.
	 *
	 * @param array  $filters   Filters.
	 * @param string $since_gmt Retention start.
	 * @return array{0:string,1:array}
	 */
	private function history_where( array $filters, string $since_gmt ): array {
		$decided = array( 'applied', 'discarded_idea', 'discarded_permanent', 'superseded', 'regenerate_requested' );
		$where   = array( 'decided_gmt IS NOT NULL', 'decided_gmt >= %s', '( status IN (' . $this->placeholders( $decided, '%s' ) . ') OR undone_gmt IS NOT NULL )' );
		$args    = array_merge( array( $since_gmt ), $decided );
		if ( ! empty( $filters['from'] ) ) {
			$where[] = 'decided_gmt >= %s';
			$args[]  = (string) $filters['from'];
		}
		if ( ! empty( $filters['to'] ) ) {
			$where[] = 'decided_gmt <= %s';
			$args[]  = (string) $filters['to'];
		}
		foreach ( array(
			'user_id' => 'decided_by',
			'post_id' => 'post_id',
		) as $key => $col ) {
			if ( isset( $filters[ $key ] ) && (int) $filters[ $key ] > 0 ) {
				$where[] = "{$col} = %d";
				$args[]  = (int) $filters[ $key ];
			}
		}
		$exclude = self::ids( $filters['exclude_post_ids'] ?? array() );
		if ( array() !== $exclude ) {
			$where[] = 'COALESCE( NULLIF( post_id, 0 ), created_post_id, 0 ) NOT IN (' . $this->placeholders( $exclude, '%d' ) . ')'; // Posts the current user cannot read (WP-21d, F-11).
			$args    = array_merge( $args, $exclude );
		}
		if ( ! empty( $filters['type'] ) ) {
			$where[] = 'type = %s';
			$args[]  = self::must_be( (string) $filters['type'], self::TYPES );
		}
		if ( ! empty( $filters['verdict'] ) ) {
			$where[] = 'outcome_json LIKE %s';
			$args[]  = '%' . $this->db->esc_like( '"verdict":"' . self::must_be( (string) $filters['verdict'], array( 'improved', 'flat', 'declined', 'insufficient_data' ) ) . '"' ) . '%';
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * Rows in regenerate_requested decided by a user (WP-15b queue limit).
	 *
	 * @param int $user_id User.
	 * @return array[]
	 */
	public function regenerating_by( int $user_id ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE status = 'regenerate_requested' AND decided_by = %d ORDER BY id DESC LIMIT 50", array( $user_id ) );
	}

	/**
	 * Summary columns of the REST list (no payload, WP-17a).
	 */
	public const SUMMARY_COLUMNS = array( 'id', 'run_id', 'post_id', 'related_post_id', 'parent_id', 'version', 'origin', 'type', 'status', 'priority', 'title', 'ops_total', 'needs_recheck', 'created_gmt', 'updated_gmt', 'expires_gmt' );

	/**
	 * REST list page (WP-17a): filters status[], type[], post_id, run_id, search (title); summary columns only.
	 *
	 * @param array  $filters Filters.
	 * @param string $orderby One of ORDERBY.
	 * @param string $order   ASC|DESC.
	 * @param int    $limit   Page size.
	 * @param int    $offset  Offset.
	 * @param bool   $with_evidence Also select the evidence column (WP-QA-d7b: list rows show the primary query and impressions; no extra query).
	 * @return array[]
	 */
	public function search( array $filters, string $orderby, string $order, int $limit, int $offset, bool $with_evidence = false ): array {
		$where = $this->search_where( $filters );
		if ( null === $where ) {
			return array();
		}
		$table  = $this->table();
		$cols   = implode( ', ', $with_evidence ? array_merge( self::SUMMARY_COLUMNS, array( 'evidence' ) ) : self::SUMMARY_COLUMNS );
		$col    = self::orderby( $orderby, self::ORDERBY, 'priority' );
		$dir    = self::order( $order );
		$args   = $where[1];
		$args[] = self::limit( $limit );
		$args[] = max( 0, $offset );
		return $this->rows( "SELECT {$cols} FROM {$table} WHERE {$where[0]} ORDER BY {$col} {$dir}, id {$dir} LIMIT %d OFFSET %d", $args );
	}

	/**
	 * Row count for search() filters.
	 *
	 * @param array $filters Filters.
	 * @return int
	 */
	public function search_count( array $filters ): int {
		$where = $this->search_where( $filters );
		if ( null === $where ) {
			return 0;
		}
		$table = $this->table();
		return (int) $this->value( "SELECT COUNT(*) FROM {$table} WHERE {$where[0]}", $where[1] );
	}

	/**
	 * WHERE clause and values for search(); null when a filter can match nothing.
	 *
	 * @param array $filters Filters.
	 * @return array{0:string,1:array}|null
	 */
	private function search_where( array $filters ): ?array {
		$where = array( '1=1' );
		$args  = array();
		foreach ( array(
			'status' => self::STATUSES,
			'type'   => self::TYPES,
		) as $col => $allowed ) {
			if ( empty( $filters[ $col ] ) ) {
				continue;
			}
			$values = array_values( array_intersect( (array) $filters[ $col ], $allowed ) );
			if ( array() === $values ) {
				return null;
			}
			$where[] = "{$col} IN (" . $this->placeholders( $values, '%s' ) . ')';
			$args    = array_merge( $args, $values );
		}
		foreach ( array( 'post_id', 'run_id' ) as $col ) {
			if ( isset( $filters[ $col ] ) ) {
				$where[] = "{$col} = %d";
				$args[]  = (int) $filters[ $col ];
			}
		}
		$exclude = self::ids( $filters['exclude_post_ids'] ?? array() );
		if ( array() !== $exclude ) {
			$where[] = 'post_id NOT IN (' . $this->placeholders( $exclude, '%d' ) . ')'; // Posts the current user cannot read (WP-21d, F-11).
			$args    = array_merge( $args, $exclude );
		}
		if ( isset( $filters['search'] ) && '' !== (string) $filters['search'] ) {
			$where[] = 'title LIKE %s';
			$args[]  = '%' . $this->db->esc_like( (string) $filters['search'] ) . '%';
		}
		return array( implode( ' AND ', $where ), $args );
	}
}
