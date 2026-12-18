<?php
/**
 * URL to post resolution cache (SRS 03 section 3.1, section 10).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\Cache;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page map rows keyed by url_hash.
 */
final class PageMapRepository extends BaseRepository {

	protected const NAME = 'page_map';

	public const STATUSES  = array( 'pending', 'mapped', 'redirect', 'archive', 'unmapped', 'ambiguous', 'gone', 'external_canonical', 'foreign' );
	public const RESOLVERS = array( '', 'cache', 'url_to_postid', 'path', 'front_page', 'old_slug', 'redirect_plugin', 'canonical', 'filter' );
	public const GONE_DAYS = 30;

	protected const COLUMNS     = array( 'id', 'url_hash', 'url', 'post_id', 'status', 'resolver', 'redirect_hops', 'canonical_hash', 'lang', 'translation_group', 'first_seen_gmt', 'last_seen_gmt', 'resolved_gmt', 'recheck_after_gmt' );
	protected const INT_COLUMNS = array( 'id', 'post_id', 'redirect_hops' );

	/**
	 * Row by URL hash (cached 1 h, DAT-042).
	 *
	 * @param string $url_hash sha1 of the normalised URL.
	 * @return array|null
	 */
	public function find_by_hash( string $url_hash ): ?array {
		$cached = Cache::get( self::NAME, 'hash:' . $url_hash, $found );
		if ( $found ) {
			return is_array( $cached ) ? $cached : null;
		}
		$table = $this->table();
		$rows  = $this->rows( "SELECT * FROM {$table} WHERE url_hash = %s LIMIT 1", array( $url_hash ) );
		$row   = $rows ? $rows[0] : null;
		Cache::set( self::NAME, 'hash:' . $url_hash, null === $row ? 0 : $row, HOUR_IN_SECONDS );
		return $row;
	}

	/**
	 * Inserts or updates a row by url_hash. first_seen_gmt is set only on insert, last_seen_gmt always.
	 *
	 * @param array $row Column => value; url_hash and url required.
	 * @return int Row id.
	 * @throws \InvalidArgumentException On missing keys or bad status/resolver.
	 */
	public function upsert( array $row ): int {
		if ( empty( $row['url_hash'] ) || ! isset( $row['url'] ) ) {
			throw new \InvalidArgumentException( 'url_hash and url are required.' );
		}
		unset( $row['id'] );
		if ( isset( $row['status'] ) ) {
			self::must_be( (string) $row['status'], self::STATUSES );
		}
		if ( isset( $row['resolver'] ) ) {
			self::must_be( (string) $row['resolver'], self::RESOLVERS );
		}
		$now                   = Clock::now_gmt();
		$row['first_seen_gmt'] = $row['first_seen_gmt'] ?? $now;
		$row['last_seen_gmt']  = $now;
		$update                = array_diff( array_keys( $row ), array( 'url_hash', 'first_seen_gmt' ) );
		return $this->upsert_row( $row, $update );
	}

	/**
	 * Marks every row of a post for re-resolution now (DAT-086).
	 *
	 * @param int $post_id Post id.
	 * @return int Rows changed.
	 */
	public function mark_recheck_for_post( int $post_id ): int {
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET recheck_after_gmt = %s WHERE post_id = %d", array( Clock::now_gmt(), $post_id ) );
	}

	/**
	 * Marks the rows of a deleted post as gone (DAT-086).
	 *
	 * @param int $post_id Post id.
	 * @return int Rows changed.
	 */
	public function mark_gone( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		$table = $this->table();
		return $this->write( "UPDATE {$table} SET status = 'gone', post_id = 0, resolved_gmt = %s WHERE post_id = %d", array( Clock::now_gmt(), $post_id ) );
	}

	/**
	 * Rows to (re-)resolve: pending rows and rows whose recheck time has passed.
	 *
	 * @param int $limit Max rows (1..200).
	 * @return array[]
	 */
	public function due_for_recheck( int $limit ): array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE status NOT IN ('gone','foreign') AND (status = 'pending' OR (recheck_after_gmt IS NOT NULL AND recheck_after_gmt <= %s)) ORDER BY recheck_after_gmt ASC, id ASC LIMIT %d";
		return $this->rows( $sql, array( Clock::now_gmt(), self::limit( $limit ) ) );
	}

	/**
	 * Prune candidates (DAT-041): not seen since $before_gmt and not referenced by snapshots,
	 * plus gone rows resolved more than 30 days ago.
	 *
	 * @param string $before_gmt Last-seen cutoff.
	 * @param int    $limit      Max ids.
	 * @return int[]
	 */
	public function prune_ids( string $before_gmt, int $limit = 1000 ): array {
		$table = $this->table();
		$snaps = Schema::table( 'snapshots' );
		$where = "(last_seen_gmt < %s AND NOT EXISTS (SELECT 1 FROM {$snaps} s WHERE s.page_id = {$table}.id)) OR (status = 'gone' AND resolved_gmt IS NOT NULL AND resolved_gmt < %s)";
		return $this->select_ids( $where, array( $before_gmt, Clock::now_gmt( -self::GONE_DAYS * DAY_IN_SECONDS ) ), $limit );
	}

	/**
	 * Deletes rows by id (WP-10 Pruner; additive).
	 *
	 * @param int[] $ids Ids.
	 * @return int
	 */
	public function delete_by_ids( array $ids ): int {
		return $this->delete_ids( $ids );
	}

	/**
	 * Language per post from mapped rows (WP-10 signals; additive).
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array post_id => lang
	 */
	public function langs_for_posts( array $post_ids ): array {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $post_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$table = $this->table();
		$out   = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$sql = "SELECT post_id, MAX(lang) AS lang FROM {$table} WHERE post_id IN (" . $this->placeholders( $chunk, '%d' ) . ') GROUP BY post_id';
			foreach ( $this->rows( $sql, $chunk ) as $r ) {
				$out[ (int) $r['post_id'] ] = (string) $r['lang'];
			}
		}
		return $out;
	}
}
