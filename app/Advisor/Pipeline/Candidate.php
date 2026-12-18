<?php
/**
 * Candidate value object (SRS 06 6.1, WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Providers\Errors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable candidate record produced by Candidate_Builder.
 */
final class Candidate {

	public const KINDS     = array( 'edit', 'new_post', 'merge', 'meta' );
	public const PROTECTED = array( 'none', 'recent_edit', 'top_pages' );

	/**
	 * Signal type => candidate kind (04 8.4 action class).
	 */
	public const KIND_OF = array(
		'ctr_gap'           => 'meta',
		'zero_click'        => 'meta',
		'striking_distance' => 'edit',
		'orphan_thin'       => 'edit',
		'content_decay'     => 'edit',
		'new_query_cluster' => 'new_post',
		'search_gap'        => 'new_post',
		'download_demand'   => 'new_post',
		'cannibalisation'   => 'merge',
	);

	public const METRIC_KEYS = array( 'clicks_w0', 'clicks_w1', 'impressions_w0', 'impr_w90', 'position', 'ctr', 'expected_ctr' );

	/**
	 * Data.
	 *
	 * @var array
	 */
	private array $d;

	/**
	 * Use make().
	 *
	 * @param array $d Validated data.
	 */
	private function __construct( array $d ) {
		$this->d = $d;
	}

	/**
	 * Builds a candidate.
	 *
	 * @param array $a Fields (6.1).
	 * @return Candidate|\WP_Error
	 */
	public static function make( array $a ) {
		$id   = (string) ( $a['candidate_id'] ?? '' );
		$kind = (string) ( $a['kind'] ?? '' );
		if ( 1 !== preg_match( '/^c\d+-\d+$/', $id ) || ! in_array( $kind, self::KINDS, true ) ) {
			return Errors::make( Errors::INTERNAL, '', array( 'raw_code' => 'candidate_invalid' ) );
		}
		$metrics = array();
		foreach ( self::METRIC_KEYS as $k ) {
			$metrics[ $k ] = isset( $a['metrics'][ $k ] ) && is_numeric( $a['metrics'][ $k ] ) ? $a['metrics'][ $k ] + 0 : null;
		}
		$prot = (string) ( $a['protected'] ?? 'none' );
		$q    = isset( $a['primary_query'] ) && '' !== (string) $a['primary_query'] ? (string) $a['primary_query'] : null;
		return new self(
			array(
				'candidate_id'  => $id,
				'kind'          => $kind,
				'post_id'       => 'new_post' === $kind ? 0 : max( 0, (int) ( $a['post_id'] ?? 0 ) ),
				'primary_query' => $q,
				'signals'       => array_values( array_unique( array_map( 'strval', (array) ( $a['signals'] ?? array() ) ) ) ),
				'metrics'       => $metrics,
				'evidence_keys' => array_values( array_map( 'strval', (array) ( $a['evidence_keys'] ?? array() ) ) ),
				'score'         => round( max( 0.0, min( 1.0, (float) ( $a['score'] ?? 0 ) ) ), 6 ),
				'digest_ref'    => (int) ( $a['digest_ref'] ?? ( $a['post_id'] ?? 0 ) ),
				'neighbours'    => array_values( array_map( 'intval', (array) ( $a['neighbours'] ?? array() ) ) ),
				'query_cluster' => isset( $a['query_cluster'] ) && is_array( $a['query_cluster'] ) ? array_values( array_map( 'strval', $a['query_cluster'] ) ) : null,
				'lang'          => (string) ( $a['lang'] ?? '' ),
				'protected'     => in_array( $prot, self::PROTECTED, true ) ? $prot : 'none',
				'allow_body'    => ! empty( $a['allow_body'] ),
				'involved'      => array_values( array_map( 'intval', (array) ( $a['involved'] ?? array() ) ) ),
			)
		);
	}

	/**
	 * Kind for a signal type.
	 *
	 * @param string $type Signal type.
	 * @return string
	 */
	public static function kind_for( string $type ): string {
		return self::KIND_OF[ $type ] ?? 'edit';
	}

	/**
	 * Getter.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->d['candidate_id'];
	}

	/**
	 * Getter.
	 *
	 * @return string
	 */
	public function kind(): string {
		return $this->d['kind'];
	}

	/**
	 * Getter.
	 *
	 * @return int
	 */
	public function post_id(): int {
		return $this->d['post_id'];
	}

	/**
	 * Getter.
	 *
	 * @return string|null
	 */
	public function primary_query(): ?string {
		return $this->d['primary_query'];
	}

	/**
	 * Getter.
	 *
	 * @return string[]
	 */
	public function signals(): array {
		return $this->d['signals'];
	}

	/**
	 * Getter.
	 *
	 * @return array
	 */
	public function metrics(): array {
		return $this->d['metrics'];
	}

	/**
	 * Getter.
	 *
	 * @return string[]
	 */
	public function evidence_keys(): array {
		return $this->d['evidence_keys'];
	}

	/**
	 * Getter.
	 *
	 * @return float
	 */
	public function score(): float {
		return $this->d['score'];
	}

	/**
	 * Getter.
	 *
	 * @return int[]
	 */
	public function neighbours(): array {
		return $this->d['neighbours'];
	}

	/**
	 * Queries of the candidate (primary + cluster), for plan validation.
	 *
	 * @return string[]
	 */
	public function queries(): array {
		$q = (array) $this->d['query_cluster'];
		if ( null !== $this->d['primary_query'] ) {
			array_unshift( $q, $this->d['primary_query'] );
		}
		return array_values( array_unique( $q ) );
	}

	/**
	 * Getter.
	 *
	 * @return string
	 */
	public function lang(): string {
		return $this->d['lang'];
	}

	/**
	 * Getter.
	 *
	 * @return string
	 */
	public function protection(): string {
		return $this->d['protected'];
	}

	/**
	 * Involved post ids (merge candidates and conversions).
	 *
	 * @return int[]
	 */
	public function involved(): array {
		$ids = $this->d['involved'];
		if ( $this->d['post_id'] > 0 ) {
			$ids[] = $this->d['post_id'];
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Copy with another kind (and target post when converting).
	 *
	 * @param string $kind    Kind.
	 * @param int    $post_id Target post.
	 * @param int[]  $also    Extra involved posts.
	 * @return Candidate
	 */
	public function with_kind( string $kind, int $post_id = -1, array $also = array() ): Candidate {
		$d         = $this->d;
		$d['kind'] = in_array( $kind, self::KINDS, true ) ? $kind : $d['kind'];
		if ( $post_id >= 0 ) {
			$d['post_id']    = $post_id;
			$d['digest_ref'] = $post_id;
		}
		$d['involved'] = array_values( array_unique( array_merge( $d['involved'], array_map( 'intval', $also ) ) ) );
		return new self( $d );
	}

	/**
	 * Copy with neighbours.
	 *
	 * @param int[] $ids Post ids.
	 * @return Candidate
	 */
	public function with_neighbours( array $ids ): Candidate {
		$d               = $this->d;
		$d['neighbours'] = array_values( array_map( 'intval', $ids ) );
		return new self( $d );
	}

	/**
	 * Copy with other fields (evidence keys, protection, allow_body).
	 *
	 * @param array $set Fields.
	 * @return Candidate
	 */
	public function with( array $set ): Candidate {
		$d = $this->d;
		foreach ( array( 'evidence_keys', 'protected', 'allow_body', 'score', 'candidate_id' ) as $k ) {
			if ( array_key_exists( $k, $set ) ) {
				$d[ $k ] = $set[ $k ];
			}
		}
		return new self( $d );
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->d;
	}
}
