<?php
/**
 * Outcome of one runner slice (SRS 08 JOB-170 RunStatus fields).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable. No secrets or prompt text: ids, counts, codes and timings only.
 */
final class Tick_Result {

	public const FIELDS = array(
		'status'       => 'idle',
		'run_id'       => 0,
		'stage'        => '',
		'jobs_done'    => 0,
		'jobs_total'   => 0,
		'jobs_failed'  => 0,
		'spent_micros' => 0,
		'pause_reason' => '',
		'cron_stale'   => false,
		'lock_held'    => false,
		'slice_ms'     => 0,
		'handled'      => 0,
	);

	/**
	 * Fields.
	 *
	 * @var array
	 */
	private array $f;

	/**
	 * Constructor.
	 *
	 * @param array $f Fields.
	 */
	private function __construct( array $f ) {
		$this->f = array_intersect_key( $f, self::FIELDS ) + self::FIELDS;
	}

	/**
	 * Builds a result.
	 *
	 * @param array $f Fields (unknown keys dropped).
	 * @return self
	 */
	public static function make( array $f ): self {
		return new self( $f );
	}

	/**
	 * Status: idle|disabled|blocked|locked|running|waiting|paused|completed|completed_with_errors|failed|cancelled|queued.
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) $this->f['status'];
	}

	/**
	 * Run id.
	 *
	 * @return int
	 */
	public function run_id(): int {
		return (int) $this->f['run_id'];
	}

	/**
	 * Stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return (string) $this->f['stage'];
	}

	/**
	 * Jobs done.
	 *
	 * @return int
	 */
	public function jobs_done(): int {
		return (int) $this->f['jobs_done'];
	}

	/**
	 * Jobs total.
	 *
	 * @return int
	 */
	public function jobs_total(): int {
		return (int) $this->f['jobs_total'];
	}

	/**
	 * Spent micros.
	 *
	 * @return int
	 */
	public function spent_micros(): int {
		return (int) $this->f['spent_micros'];
	}

	/**
	 * Pause reason.
	 *
	 * @return string
	 */
	public function pause_reason(): string {
		return (string) $this->f['pause_reason'];
	}

	/**
	 * Cron stale flag.
	 *
	 * @return bool
	 */
	public function cron_stale(): bool {
		return (bool) $this->f['cron_stale'];
	}

	/**
	 * Lock held by another process.
	 *
	 * @return bool
	 */
	public function lock_held(): bool {
		return (bool) $this->f['lock_held'];
	}

	/**
	 * Slice duration.
	 *
	 * @return int
	 */
	public function slice_ms(): int {
		return (int) $this->f['slice_ms'];
	}

	/**
	 * Jobs handled in this slice.
	 *
	 * @return int
	 */
	public function handled(): int {
		return (int) $this->f['handled'];
	}

	/**
	 * Array view (REST answer).
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->f;
	}
}
