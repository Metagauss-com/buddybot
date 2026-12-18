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
}
