<?php
/**
 * `collect` stage: the WP-12 fetch item plus post enumeration (SRS 06 PIP-030/031; A-13a-8).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Collector;
use BuddyBot\Advisor\Providers\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces WP-12's `collect` registration and delegates `fetch:<n>` items to the original
 * Collect_Handler (same result). Items `posts:<n>` enumerate one page each and spawn the next.
 */
final class Collect_Stage implements StepHandler {

	public const EXPECTED = 10;

	/**
	 * WP-12 collect handler (null = none).
	 *
	 * @var StepHandler|null
	 */
	private ?StepHandler $fetch;

	/**
	 * Collector.
	 *
	 * @var Collector
	 */
	private Collector $collector;

	/**
	 * Constructor.
	 *
	 * @param StepHandler|null $fetch     WP-12 Collect_Handler.
	 * @param Collector        $collector Collector.
	 */
	public function __construct( ?StepHandler $fetch, Collector $collector ) {
		$this->fetch     = $fetch;
		$this->collector = $collector;
	}

	/**
	 * Stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return 'collect';
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return $this->is_fetch( $job ) && null !== $this->fetch ? $this->fetch->expected_seconds( $job, $ctx ) : self::EXPECTED;
	}

	/**
	 * One fetch step or one page of posts.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		if ( $this->is_fetch( $job ) ) {
			return null === $this->fetch ? Step_Result::skipped( 'no_fetch' ) : $this->fetch->handle( $job, $ctx );
		}
		try {
			$run    = $ctx->run();
			$in     = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
			$after  = (int) ( $in['after'] ?? 0 );
			$page   = $this->collector->enumerate( $run, $after, Collector::PAGE );
			$counts = array(
				'eligible' => 0,
				'excluded' => 0,
			);
			foreach ( $page['ids'] as $id ) {
				$r = $this->collector->record( (int) $id, $run );
				if ( isset( $counts[ $r ] ) ) {
					++$counts[ $r ];
				}
			}
			$stats = $this->collector->stats( $run, $counts );
			if ( $page['next'] > 0 ) {
				$n = (int) preg_replace( '/\D/', '', (string) ( $job['item_key'] ?? '' ) );
				return Step_Result::spawn(
					'collect',
					array(
						array(
							'item_key'   => 'posts:' . ( $n + 1 ),
							'item_type'  => 'posts',
							'input_json' => array( 'after' => $page['next'] ),
						),
					)
				);
			}
			return Step_Result::succeeded(
				array(
					'eligible' => (int) ( $stats['eligible'] ?? 0 ),
					'note'     => 0 === (int) ( $stats['eligible'] ?? 0 ) ? 'no_eligible_content' : '',
				)
			);
		} catch ( \Throwable $e ) {
			return Step_Result::failed( 'internal', get_class( $e ) );
		}
	}

	/**
	 * Not splittable.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * First items: WP-12's fetch item (refresh runs) and `posts:1`.
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		$items = array();
		if ( '' === $cursor ) {
			if ( null !== $this->fetch ) {
				$inner = $this->fetch->next_items( $run, '', $limit );
				$items = is_array( $inner['items'] ?? null ) ? $inner['items'] : array();
			}
			$items[] = array(
				'item_key'   => 'posts:1',
				'item_type'  => 'posts',
				'priority'   => 5,
				'input_json' => array( 'after' => 0 ),
			);
		}
		return array(
			'items'  => $items,
			'cursor' => '',
		);
	}

	/**
	 * Not batchable.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}

	/**
	 * Whether the job is a WP-12 fetch item.
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private function is_fetch( array $job ): bool {
		return 0 === strpos( (string) ( $job['item_key'] ?? '' ), 'fetch:' );
	}
}
