<?php
/**
 * Per-post digest and dirty state (SRS 03 section 3.3, section 6).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Storage\Repository;

use DPWAP\AIAdvisor\Support\Clock;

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
}
