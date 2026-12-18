<?php
/**
 * Detector registry (SRS 06 PIP-223, TST-188 free part).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Signals\Detectors\Ctr_Gap;
use BuddyBot\Advisor\Signals\Detectors\Download_Demand;
use BuddyBot\Advisor\Signals\Detectors\New_Query_Cluster;
use BuddyBot\Advisor\Signals\Detectors\Orphan_Thin;
use BuddyBot\Advisor\Signals\Detectors\Search_Gap;
use BuddyBot\Advisor\Signals\Detectors\Striking_Distance;
use BuddyBot\Advisor\Signals\Detectors\Zero_Click;

defined( 'ABSPATH' ) || exit;

/**
 * Ordered set of detectors; duplicate id -> first wins (logged).
 */
final class Registry {

	/**
	 * Detectors by id.
	 *
	 * @var Detector[]
	 */
	private array $detectors = array();

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger|null $logger Logger.
	 */
	public function __construct( ?Logger $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * The seven free detectors, then the `dpwap_ai_detectors` filter (premium adds in WP-20).
	 *
	 * @param Logger|null $logger Logger.
	 * @return self
	 */
	public static function defaults( ?Logger $logger = null ): self {
		$r = new self( $logger );
		foreach ( array( new Striking_Distance(), new Ctr_Gap(), new Zero_Click(), new New_Query_Cluster(), new Orphan_Thin(), new Search_Gap(), new Download_Demand() ) as $d ) {
			$r->register( $d );
		}
		$filtered = apply_filters( 'dpwap_ai_detectors', $r->all() );
		$out      = new self( $logger );
		foreach ( is_array( $filtered ) ? $filtered : array() as $d ) {
			if ( $d instanceof Detector ) {
				$out->register( $d );
			}
		}
		return $out;
	}

	/**
	 * Registers a detector; an id already present is ignored.
	 *
	 * @param Detector $d Detector.
	 * @return bool Whether it was added.
	 */
	public function register( Detector $d ): bool {
		$id = $d->id();
		if ( isset( $this->detectors[ $id ] ) ) {
			if ( null !== $this->logger ) {
				$this->logger->log( 'warning', 'Duplicate detector id ignored.', array( 'detector' => $id ) );
			}
			return false;
		}
		$this->detectors[ $id ] = $d;
		return true;
	}

	/**
	 * All detectors by id.
	 *
	 * @return Detector[]
	 */
	public function all(): array {
		return $this->detectors;
	}

	/**
	 * One detector.
	 *
	 * @param string $id Id.
	 * @return Detector|null
	 */
	public function get( string $id ): ?Detector {
		return $this->detectors[ $id ] ?? null;
	}
}
