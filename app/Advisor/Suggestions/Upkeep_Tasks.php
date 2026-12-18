<?php
/**
 * Daily suggestion upkeep (SRS 07 SUG-072, SUG-080, SUG-005; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tasks added to filter bbai_daily_tasks: suggestions_expire (proposed/needs_input past TTL ->
 * expired), suggestions_unstick (accepted older than 5 minutes -> proposed with last_error),
 * suggestions_reasoning (open rows failing the reasoning gate -> failed). Every status change goes
 * through the state machine. Idempotent; each task stops after BATCHES batches or BUDGET seconds.
 */
final class Upkeep_Tasks {

	public const BATCH         = 200;
	public const BATCHES       = 10;
	public const BUDGET        = 5.0;
	public const STUCK_SECONDS = 300;

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * State machine.
	 *
	 * @var SuggestionStateMachine
	 */
	private SuggestionStateMachine $machine;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository   $repo    Suggestions.
	 * @param SuggestionStateMachine $machine State machine.
	 * @param Logger                 $logger  Logger.
	 */
	public function __construct( SuggestionRepository $repo, SuggestionStateMachine $machine, Logger $logger ) {
		$this->repo    = $repo;
		$this->machine = $machine;
		$this->logger  = $logger;
	}

	/**
	 * Filter bbai_daily_tasks: adds the three tasks (callables resolve the service lazily).
	 *
	 * @param mixed $tasks Tasks.
	 * @return mixed
	 */
	public static function add_tasks( $tasks ) {
		if ( ! is_array( $tasks ) || ! Migrator::is_installed() ) {
			return $tasks;
		}
		$tasks['suggestions_expire']    = array( self::class, 'run_expire' );
		$tasks['suggestions_unstick']   = array( self::class, 'run_unstick' );
		$tasks['suggestions_reasoning'] = array( self::class, 'run_reasoning' );
		return $tasks;
	}

	/**
	 * Task callable.
	 *
	 * @return string
	 */
	public static function run_expire(): string {
		$s = self::service();
		return null === $s ? 'skipped' : $s->expire();
	}

	/**
	 * Task callable.
	 *
	 * @return string
	 */
	public static function run_unstick(): string {
		$s = self::service();
		return null === $s ? 'skipped' : $s->unstick();
	}

	/**
	 * Task callable.
	 *
	 * @return string
	 */
	public static function run_reasoning(): string {
		$s = self::service();
		return null === $s ? 'skipped' : $s->reasoning();
	}

	/**
	 * Expiry (SUG-072; A-15-11: created_gmt + bbai_suggestion_ttl_days when expires_gmt is NULL).
	 *
	 * @return string
	 */
	public function expire(): string {
		$t0 = microtime( true );
		$n  = 0;
		for ( $b = 0; $b < self::BATCHES; $b++ ) {
			if ( microtime( true ) - $t0 >= self::BUDGET ) {
				break;
			}
			$rows = $this->repo->expired_candidates( Clock::now_gmt(), DiscardService::ttl_days(), self::BATCH );
			$done = 0;
			foreach ( $rows as $r ) {
				if ( is_array( $this->machine->transition( (int) $r['id'], 'expire', array() ) ) ) {
					++$done;
				}
			}
			$n += $done;
			if ( count( $rows ) < self::BATCH || 0 === $done ) {
				break;
			}
		}
		return 'expired:' . $n;
	}

	/**
	 * `accepted` older than 5 minutes back to `proposed` (SUG-080).
	 *
	 * @return string
	 */
	public function unstick(): string {
		$rows = $this->repo->stuck_accepted( Clock::now_gmt( -self::STUCK_SECONDS ), self::BATCH );
		$n    = 0;
		foreach ( $rows as $r ) {
			$res = $this->machine->transition( (int) $r['id'], 'unstick', array( 'set' => array( 'last_error' => 'accept_timeout' ) ) );
			if ( is_array( $res ) ) {
				++$n;
				$this->logger->warning(
					'An accepted suggestion was reset after the apply did not finish.',
					array(
						'channel'       => 'suggestion',
						'code'          => 'AI-APL-002',
						'suggestion_id' => (int) $r['id'],
					)
				);
			}
		}
		return 'unstuck:' . $n;
	}

	/**
	 * Open rows whose reasoning fails the gate -> failed (SUG-005).
	 *
	 * @return string
	 */
	public function reasoning(): string {
		$t0    = microtime( true );
		$after = 0;
		$n     = 0;
		for ( $b = 0; $b < self::BATCHES; $b++ ) {
			if ( microtime( true ) - $t0 >= self::BUDGET ) {
				break;
			}
			$rows = $this->repo->open_after( $after, self::BATCH );
			foreach ( $rows as $r ) {
				$after = (int) $r['id'];
				if ( ReasoningSchema::valid( $r['reasoning'] ?? null, is_array( $r['evidence'] ?? null ) ? $r['evidence'] : null ) ) {
					continue;
				}
				if ( is_array( $this->machine->transition( $after, 'fail', array( 'set' => array( 'last_error' => 'reasoning_invalid' ) ) ) ) ) {
					++$n;
				}
			}
			if ( count( $rows ) < self::BATCH ) {
				break;
			}
		}
		return 'failed:' . $n;
	}

	/**
	 * Container service, or null.
	 *
	 * @return self|null
	 */
	private static function service(): ?self {
		$c = Bootstrap::container();
		return null === $c ? null : $c->get( 'suggestions.upkeep' );
	}
}
