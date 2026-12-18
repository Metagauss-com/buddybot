<?php
/**
 * Signal record (SRS 04 8.4).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

defined( 'ABSPATH' ) || exit;

/**
 * `{type, post_id, query, metrics, evidence_refs, score}`. Scoring terms live in `metrics`:
 * impressions, position_gap, gap (decay or ctr gap), business_boost, effort_inverse.
 */
final class Signal {

	/**
	 * Signal id (GOO-093).
	 *
	 * @var string
	 */
	public string $type;

	/**
	 * Post id (0 = no existing post, e.g. a new-post candidate).
	 *
	 * @var int
	 */
	public int $post_id;

	/**
	 * Query text ('' when page level).
	 *
	 * @var string
	 */
	public string $query;

	/**
	 * Metrics.
	 *
	 * @var array
	 */
	public array $metrics;

	/**
	 * Evidence refs `<source>:<window>:<post_id>[:<query_hash>]`.
	 *
	 * @var string[]
	 */
	public array $evidence_refs;

	/**
	 * Priority score 0..1 (GOO-094).
	 *
	 * @var float
	 */
	public float $score = 0.0;

	/**
	 * Constructor.
	 *
	 * @param string   $type          Type.
	 * @param int      $post_id       Post id.
	 * @param string   $query         Query.
	 * @param array    $metrics       Metrics.
	 * @param string[] $evidence_refs Refs.
	 */
	public function __construct( string $type, int $post_id, string $query, array $metrics, array $evidence_refs ) {
		$this->type          = $type;
		$this->post_id       = $post_id;
		$this->query         = $query;
		$this->metrics       = $metrics;
		$this->evidence_refs = array_values( $evidence_refs );
	}

	/**
	 * Evidence ref.
	 *
	 * @param string $source     Source.
	 * @param string $window     Window label.
	 * @param int    $post_id    Post id.
	 * @param string $query_hash Query hash ('' for page level).
	 * @return string
	 */
	public static function ref( string $source, string $window, int $post_id, string $query_hash = '' ): string {
		return $source . ':' . $window . ':' . $post_id . ( '' === $query_hash ? '' : ':' . $query_hash );
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'type'          => $this->type,
			'post_id'       => $this->post_id,
			'query'         => $this->query,
			'metrics'       => $this->metrics,
			'evidence_refs' => $this->evidence_refs,
			'score'         => $this->score,
		);
	}
}
