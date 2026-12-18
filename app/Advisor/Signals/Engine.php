<?php
/**
 * Signals engine (SRS 04 GOO-093..095, SRS 06 PIP-223).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the enabled detectors, removes discarded signals BEFORE scoring (GOO-095; WP-13 passes the
 * matcher, A-10-10), then scores. A detector error or exception is recorded as skipped, never thrown.
 */
final class Engine {

	/**
	 * Registry.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Scorer.
	 *
	 * @var Scorer
	 */
	private Scorer $scorer;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Registry|null $registry Registry.
	 * @param Scorer|null   $scorer   Scorer.
	 * @param Logger|null   $logger   Logger.
	 */
	public function __construct( ?Registry $registry = null, ?Scorer $scorer = null, ?Logger $logger = null ) {
		$this->registry = null === $registry ? Registry::defaults( $logger ) : $registry;
		$this->scorer   = null === $scorer ? new Scorer() : $scorer;
		$this->logger   = $logger;
	}

	/**
	 * One pass.
	 *
	 * @param Detector_Context $ctx          Context.
	 * @param callable|null    $is_discarded fn( Signal ): bool.
	 * @return array{signals: Signal[], skipped: array, stats: array}
	 */
	public function run( Detector_Context $ctx, ?callable $is_discarded = null ): array {
		$signals = array();
		$skipped = array();
		$stats   = array(
			'run'       => array(),
			'counts'    => array(),
			'discarded' => 0,
		);
		foreach ( $this->registry->all() as $id => $d ) {
			if ( ! $ctx->thresholds->enabled( $id ) ) {
				$skipped[ $id ] = 'skipped:disabled';
				continue;
			}
			try {
				$got = $d->detect( $ctx );
			} catch ( \Throwable $e ) {
				$got = Detector_Context::skip( 'error' );
				$this->log( 'error', 'Detector failed.', array( 'detector' => $id ) );
			}
			if ( $got instanceof \WP_Error ) {
				$data           = $got->get_error_data();
				$skipped[ $id ] = 'skipped:' . ( is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : $got->get_error_code() );
				continue;
			}
			$stats['run'][]         = $id;
			$stats['counts'][ $id ] = 0;
			foreach ( (array) $got as $s ) {
				if ( ! $s instanceof Signal ) {
					continue;
				}
				if ( null !== $is_discarded && $is_discarded( $s ) ) {
					++$stats['discarded'];
					continue;
				}
				++$stats['counts'][ $id ];
				$signals[] = $s;
			}
		}
		$signals          = $this->scorer->score( $signals );
		$stats['signals'] = count( $signals );
		$this->log( 'info', 'Signals computed.', array( 'signals' => $stats['signals'] ) );
		return array(
			'signals' => $signals,
			'skipped' => $skipped,
			'stats'   => $stats,
		);
	}

	/**
	 * Logs.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function log( string $level, string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->log( $level, $message, array( 'channel' => 'signals' ) + $context );
		}
	}
}
