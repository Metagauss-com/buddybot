<?php
/**
 * Detector context (SRS 06 PIP-223; A-10-1: carries what `Run` will carry in WP-13).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

use BuddyBot\Advisor\Google\Internal_Signals;
use BuddyBot\Advisor\Google\Page_Mapper;
use BuddyBot\Advisor\Signals\Post_Index;
use BuddyBot\Advisor\Signals\Thresholds;
use BuddyBot\Advisor\Signals\Window_Aggregator;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only inputs for one detector pass in one language (DAT-069/088).
 */
final class Detector_Context {

	/**
	 * Run id (0 outside a run).
	 *
	 * @var int
	 */
	public int $run_id;

	/**
	 * Window aggregator.
	 *
	 * @var Window_Aggregator
	 */
	public Window_Aggregator $windows;

	/**
	 * Thresholds.
	 *
	 * @var Thresholds
	 */
	public Thresholds $thresholds;

	/**
	 * Page mapper (optional).
	 *
	 * @var Page_Mapper|null
	 */
	public ?Page_Mapper $mapper;

	/**
	 * WordPress signals collector.
	 *
	 * @var Internal_Signals
	 */
	public Internal_Signals $internal;

	/**
	 * Post token index.
	 *
	 * @var Post_Index
	 */
	public Post_Index $index;

	/**
	 * Language ('' = any).
	 *
	 * @var string
	 */
	public string $lang;

	/**
	 * Post-id scope (null = all).
	 *
	 * @var int[]|null
	 */
	private ?array $scope;

	/**
	 * Post id => lang cache.
	 *
	 * @var array
	 */
	private array $langs = array();

	/**
	 * Constructor.
	 *
	 * @param Window_Aggregator     $windows    Aggregator.
	 * @param Thresholds|null       $thresholds Thresholds.
	 * @param Page_Mapper|null      $mapper     Mapper.
	 * @param Internal_Signals|null $internal   WP signals.
	 * @param string                $lang       Language.
	 * @param int[]|null            $scope      Post ids.
	 * @param int                   $run_id     Run id.
	 * @param Post_Index|null       $index      Post index.
	 */
	public function __construct( Window_Aggregator $windows, ?Thresholds $thresholds = null, ?Page_Mapper $mapper = null, ?Internal_Signals $internal = null, string $lang = '', ?array $scope = null, int $run_id = 0, ?Post_Index $index = null ) {
		$this->windows    = $windows;
		$this->thresholds = null === $thresholds ? new Thresholds() : $thresholds;
		$this->mapper     = $mapper;
		$this->internal   = null === $internal ? new Internal_Signals() : $internal;
		$this->lang       = $lang;
		$this->scope      = null === $scope ? null : array_values( array_map( 'intval', $scope ) );
		$this->run_id     = $run_id;
		$this->index      = null === $index ? new Post_Index() : $index;
	}

	/**
	 * Post-id scope.
	 *
	 * @return int[]|null
	 */
	public function scope(): ?array {
		return $this->scope;
	}

	/**
	 * Filters post ids to the scope and language (posts with no recorded language match any).
	 *
	 * @param int[] $post_ids Post ids.
	 * @return int[]
	 */
	public function allowed( array $post_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( null !== $this->scope ) {
			$ids = array_values( array_intersect( $ids, $this->scope ) );
		}
		if ( '' === $this->lang || array() === $ids ) {
			return $ids;
		}
		$missing = array_diff( $ids, array_keys( $this->langs ) );
		if ( array() !== $missing ) {
			$this->langs += $this->windows->langs_for_posts( $missing ) + array_fill_keys( $missing, '' );
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( '' === $this->langs[ $id ] || $this->lang === $this->langs[ $id ] ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Skip result (GOO-093 `skipped:<reason>`).
	 *
	 * @param string $reason Reason slug.
	 * @return \WP_Error
	 */
	public static function skip( string $reason ): \WP_Error {
		return new \WP_Error( 'dpwap_ai_signal_skipped', $reason, array( 'reason' => $reason ) );
	}
}
