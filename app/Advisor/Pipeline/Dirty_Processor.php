<?php
/**
 * Dirty digest rows after the debounce (SRS 08 JOB-040/041; DAT-034).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Pipeline\Stages\Digest_Stage;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills WP-12's dpwap_ai_dirty_processor seam (callable( float $budget_seconds )). Ineligible ->
 * `excluded`; unchanged hash and modified date -> `fresh` (no AI); changed -> a digest job in the
 * open `refresh` run, else in a micro refresh run `dirty:<Y-m-d>-<n>` (trigger `publish`). Stops at
 * the budget; the rest stays dirty for the next event.
 */
final class Dirty_Processor {

	public const SCAN = 100;

	/**
	 * Digests.
	 *
	 * @var DigestRepository
	 */
	private DigestRepository $digests;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Digest stage.
	 *
	 * @var Digest_Stage
	 */
	private Digest_Stage $stage;

	/**
	 * Run factory provider: fn(): ?Run_Factory.
	 *
	 * @var callable
	 */
	private $factory;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Clock seconds: fn(): float.
	 *
	 * @var callable
	 */
	private $seconds;

	/**
	 * Constructor.
	 *
	 * @param DigestRepository $digests Digests.
	 * @param RunRepository    $runs    Runs.
	 * @param Digest_Stage     $stage   Digest stage.
	 * @param callable         $factory fn(): ?Run_Factory.
	 * @param Logger           $logger  Logger.
	 * @param callable|null    $seconds Budget clock.
	 */
	public function __construct( DigestRepository $digests, RunRepository $runs, Digest_Stage $stage, callable $factory, Logger $logger, ?callable $seconds = null ) {
		$this->digests = $digests;
		$this->runs    = $runs;
		$this->stage   = $stage;
		$this->factory = $factory;
		$this->logger  = $logger;
		$this->seconds = null === $seconds ? static function () {
			return microtime( true );
		} : $seconds;
	}

	/**
	 * Processes due dirty rows within the budget.
	 *
	 * @param float $budget_seconds Budget.
	 * @return array{processed:int,fresh:int,queued:int,excluded:int,remaining:int}
	 */
	public function process( float $budget_seconds = 5.0 ): array {
		$t0    = (float) call_user_func( $this->seconds );
		$out   = array(
			'processed' => 0,
			'fresh'     => 0,
			'queued'    => 0,
			'excluded'  => 0,
			'remaining' => 0,
		);
		$due   = Clock::now() - CronQueue::debounce();
		$rows  = $this->digests->list_dirty( self::SCAN );
		$run   = null;
		$items = array();
		foreach ( $rows as $i => $row ) {
			if ( (float) call_user_func( $this->seconds ) - $t0 >= $budget_seconds ) {
				$out['remaining'] += count( $rows ) - $i;
				break;
			}
			if ( strtotime( (string) $row['dirty_gmt'] . ' UTC' ) > $due ) {
				++$out['remaining'];
				continue;
			}
			++$out['processed'];
			$pid = (int) $row['post_id'];
			if ( ! Eligibility::allowed( $pid ) ) {
				$this->digests->set_excluded( $pid );
				++$out['excluded'];
				continue;
			}
			$p = get_post( $pid );
			if ( $this->unchanged( $row, $p ) ) {
				$this->digests->save( $pid, array( 'status' => 'fresh' ) );
				++$out['fresh'];
				continue;
			}
			if ( null === $run ) {
				$run = $this->refresh_run();
				if ( null === $run ) {
					$out['remaining'] += count( $rows ) - $i;
					--$out['processed'];
					break;
				}
			}
			$item = $this->stage->item_for( $pid, $run );
			if ( null === $item ) {
				++$out['fresh'];
				continue;
			}
			$items[] = $item;
			++$out['queued'];
		}
		if ( null !== $run && array() !== $items ) {
			$this->stage->enqueue( (int) $run['id'], $items );
		}
		$this->logger->info(
			'Changed posts were checked for new digests.',
			array( 'channel' => 'pipeline' ) + $out
		);
		return $out;
	}

	/**
	 * Same content and modified date as the stored digest.
	 *
	 * @param array $row Digest row.
	 * @param mixed $p   Post.
	 * @return bool
	 */
	private function unchanged( array $row, $p ): bool {
		if ( ! $p instanceof \WP_Post || ! is_array( $row['digest_json'] ?? null ) || Stage_Registry::digest_version() !== (string) $row['digest_version'] ) {
			return false;
		}
		if ( (string) $row['post_modified_gmt'] === (string) $p->post_modified_gmt ) {
			return true; // DAT-034: no rehash when the modified date is unchanged.
		}
		return Hasher::content_hash( (string) $p->post_title, (string) $p->post_content ) === (string) $row['content_hash'];
	}

	/**
	 * The open refresh run, or a new micro refresh run; null when another run is active or the
	 * factory refuses.
	 *
	 * @return array|null
	 */
	private function refresh_run(): ?array {
		$active = $this->runs->active();
		if ( null !== $active ) {
			return 'refresh' === $active['mode'] ? $active : null;
		}
		$f = call_user_func( $this->factory );
		if ( ! $f instanceof Run_Factory ) {
			return null;
		}
		$day = gmdate( 'Y-m-d', Clock::now() );
		for ( $n = 1; $n <= 50; $n++ ) {
			$key = 'dirty:' . $day . '-' . $n;
			$old = $this->runs->find_by_key( $key );
			if ( null !== $old && ! in_array( $old['status'], RunRepository::ACTIVE, true ) ) {
				continue;
			}
			$run = $f->create( 'publish', 'refresh', array( 'key' => $key ) );
			return is_array( $run ) ? $run : null;
		}
		return null;
	}
}
