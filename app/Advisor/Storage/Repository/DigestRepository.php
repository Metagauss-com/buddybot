<?php
/**
 * Per-post digest and dirty state (SRS 03 section 3.3, section 6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage\Repository;

use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Digest rows keyed by post_id.
 */
final class DigestRepository extends BaseRepository {

	protected const NAME = 'digests';
	protected const PK   = 'post_id';

	public const STATUSES      = array( 'dirty', 'fresh', 'stale', 'failed', 'excluded' );
	public const DIRTY_REASONS = array( 'new', 'updated', 'status_change', 'slug_change', 'automator_apply', 'prompt_version', 'manual' );

	protected const COLUMNS      = array( 'post_id', 'status', 'content_hash', 'meta_hash', 'digest_version', 'digest_json', 'keywords_text', 'links_out', 'word_count', 'post_modified_gmt', 'dirty_gmt', 'dirty_reason', 'analysed_gmt', 'tokens_in', 'tokens_out', 'attempts', 'last_error' );
	protected const JSON_COLUMNS = array( 'digest_json' );
	protected const INT_COLUMNS  = array( 'post_id', 'word_count', 'tokens_in', 'tokens_out', 'attempts' );

	/**
	 * Marks a post dirty (insert or update).
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  One of DIRTY_REASONS.
	 * @return void
	 */
	public function mark_dirty( int $post_id, string $reason ): void {
		$this->upsert_row(
			array(
				'post_id'      => $post_id,
				'status'       => 'dirty',
				'dirty_gmt'    => Clock::now_gmt(),
				'dirty_reason' => self::must_be( $reason, self::DIRTY_REASONS ),
			),
			array( 'status', 'dirty_gmt', 'dirty_reason' )
		);
	}

	/**
	 * Saves digest data for a post (insert or update of the given columns).
	 *
	 * @param int   $post_id Post id.
	 * @param array $data    Column => value.
	 * @return void
	 */
	public function save( int $post_id, array $data ): void {
		unset( $data['post_id'] );
		if ( isset( $data['status'] ) ) {
			self::must_be( (string) $data['status'], self::STATUSES );
		}
		if ( isset( $data['dirty_reason'] ) && '' !== $data['dirty_reason'] ) {
			self::must_be( (string) $data['dirty_reason'], self::DIRTY_REASONS );
		}
		$this->upsert_row( array( 'post_id' => $post_id ) + $data, array_keys( $data ) );
	}

	/**
	 * A usable digest of another post with the same content (DAT-033).
	 *
	 * @param string $content_hash    Content hash.
	 * @param string $digest_version  Digest version.
	 * @param int    $exclude_post_id Post to exclude.
	 * @return array|null
	 */
	public function find_by_content_key( string $content_hash, string $digest_version, int $exclude_post_id ): ?array {
		$table = $this->table();
		$sql   = "SELECT * FROM {$table} WHERE content_hash = %s AND digest_version = %s AND post_id <> %d AND status IN ('fresh','stale') ORDER BY analysed_gmt DESC LIMIT 1";
		$rows  = $this->rows( $sql, array( $content_hash, $digest_version, $exclude_post_id ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Dirty rows, oldest first.
	 *
	 * @param int $limit Max rows (1..200).
	 * @return array[]
	 */
	public function list_dirty( int $limit ): array {
		$table = $this->table();
		return $this->rows( "SELECT * FROM {$table} WHERE status = 'dirty' ORDER BY dirty_gmt ASC, post_id ASC LIMIT %d", array( self::limit( $limit ) ) );
	}

	/**
	 * Marks a post excluded and clears its digest (DAT-041).
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function set_excluded( int $post_id ): void {
		$this->upsert_row(
			array(
				'post_id'     => $post_id,
				'status'      => 'excluded',
				'digest_json' => null,
			),
			array( 'status', 'digest_json' ),
			array( 'keywords_text = NULL', 'links_out = NULL' )
		);
	}

	/**
	 * Deletes a post's digest row.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function delete( int $post_id ): void {
		$this->delete_ids( array( $post_id ) );
	}

	/**
	 * Whether the post has a fresh digest for this content key (06 PIP-040; DAT-030..032).
	 *
	 * @param int    $post_id        Post id.
	 * @param string $content_hash   Content hash.
	 * @param string $digest_version Digest version.
	 * @return bool
	 */
	public function fresh_for_key( int $post_id, string $content_hash, string $digest_version ): bool {
		$table = $this->table();
		return null !== $this->value( "SELECT post_id FROM {$table} WHERE post_id = %d AND content_hash = %s AND digest_version = %s AND status = 'fresh'", array( $post_id, $content_hash, $digest_version ) );
	}

	/**
	 * Voice sample candidates: fresh digests of published posts older than the cutoff with enough
	 * words (06 PIP-050). The language lives in digest_json, so the caller filters it in PHP.
	 *
	 * @param string $lang          Language ('' or 'default' = all; filtered by the caller).
	 * @param string $older_than_gmt Cutoff (post_date_gmt).
	 * @param int    $min_words     Minimum word count.
	 * @param int    $limit         Max rows (1..200).
	 * @return array[] Rows with post_id, word_count, content_hash, digest_json.
	 */
	public function sample_candidates( string $lang, string $older_than_gmt, int $min_words, int $limit ): array {
		unset( $lang );
		$table = $this->table();
		$posts = $this->db->posts;
		return $this->rows( "SELECT d.post_id, d.word_count, d.content_hash, d.digest_json FROM {$table} d INNER JOIN {$posts} p ON p.ID = d.post_id WHERE d.status = 'fresh' AND d.word_count >= %d AND p.post_status = 'publish' AND p.post_date_gmt <= %s ORDER BY d.post_id ASC LIMIT %d", array( $min_words, $older_than_gmt, self::limit( $limit ) ) );
	}

	/**
	 * Published post ids of the given types after an id, in id order (collect paging, 06 PIP-030).
	 *
	 * @param string[] $types    Post types.
	 * @param int      $after_id Exclusive lower bound.
	 * @param int      $limit    Max ids (1..200).
	 * @return int[]
	 */
	public function post_ids_after( array $types, int $after_id, int $limit ): array {
		$types = array_values( array_filter( array_map( 'strval', $types ) ) );
		if ( array() === $types ) {
			return array();
		}
		$posts = $this->db->posts;
		$sql   = "SELECT ID AS post_id FROM {$posts} WHERE post_status = 'publish' AND ID > %d AND post_type IN (" . $this->placeholders( $types, '%s' ) . ') ORDER BY ID ASC LIMIT %d';
		$rows  = $this->rows( $sql, array_merge( array( $after_id ), $types, array( self::limit( $limit ) ) ) );
		return array_map( 'intval', array_column( $rows, 'post_id' ) );
	}

	/**
	 * Digest rows of published posts with a usable digest (fresh/stale), for BM25 (WP-13b PIP-063).
	 *
	 * @param int[] $post_ids Post ids (at most 200 per call).
	 * @return array[] Rows with post_id, post_title, status, digest_json, keywords_text, word_count, links_out.
	 */
	public function corpus_rows( array $post_ids ): array {
		$ids = array_slice( array_values( array_filter( array_map( 'intval', $post_ids ) ) ), 0, 200 );
		if ( array() === $ids ) {
			return array();
		}
		$table = $this->table();
		$posts = $this->db->posts;
		$sql   = "SELECT d.post_id, p.post_title, d.status, d.digest_json, d.keywords_text, d.word_count, d.links_out FROM {$table} d INNER JOIN {$posts} p ON p.ID = d.post_id WHERE d.status IN ('fresh', 'stale') AND p.post_status = 'publish' AND d.post_id IN (" . $this->placeholders( $ids, '%d' ) . ') ORDER BY d.post_id ASC';
		return $this->rows( $sql, $ids );
	}

	/**
	 * Post ids with a usable digest (fresh/stale), paged by id (candidate eligibility join, 06 6.2 rule 1).
	 *
	 * @param int $after_id Exclusive lower bound.
	 * @param int $limit    Max ids (1..200).
	 * @return array[] Rows with post_id, status, word_count.
	 */
	public function usable_after( int $after_id, int $limit ): array {
		$table = $this->table();
		$posts = $this->db->posts;
		return $this->rows( "SELECT d.post_id, d.status, d.word_count FROM {$table} d INNER JOIN {$posts} p ON p.ID = d.post_id WHERE d.status IN ('fresh', 'stale') AND p.post_status = 'publish' AND d.post_id > %d ORDER BY d.post_id ASC LIMIT %d", array( $after_id, self::limit( $limit ) ) );
	}
}
