<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Licensing\UsageRepository;

/**
 * In-memory usage counts for unit tests (the SQL rules are covered by UsageCountingTest).
 *
 * $suggestions: list of array( created_gmt, type ) already filtered to quota-bearing rows.
 * $runs: list of generating-run started_gmt values.
 */
final class FakeUsageRepository extends UsageRepository {

	/** @var array */
	public $suggestions = array();
	/** @var string[] */
	public $runs = array();
	/** @var int */
	public $queries = 0;

	public function __construct() {
	}

	public function suggestions_between( string $from_gmt, string $to_gmt ): int {
		return $this->count( $from_gmt, $to_gmt, null );
	}

	public function new_posts_between( string $from_gmt, string $to_gmt ): int {
		return $this->count( $from_gmt, $to_gmt, 'new_post' );
	}

	public function last_generating_run_started_gmt( ?string $before_gmt = null ): ?string {
		++$this->queries;
		$best = null;
		foreach ( $this->runs as $r ) {
			if ( null !== $before_gmt && $r >= $before_gmt ) {
				continue;
			}
			if ( null === $best || $r > $best ) {
				$best = $r;
			}
		}
		return $best;
	}

	public function add( string $created_gmt, string $type = 'edit_existing', int $n = 1 ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			$this->suggestions[] = array( $created_gmt, $type );
		}
	}

	private function count( string $from, string $to, ?string $type ): int {
		++$this->queries;
		$n = 0;
		foreach ( $this->suggestions as $s ) {
			if ( $s[0] >= $from && $s[0] < $to && ( null === $type || $type === $s[1] ) ) {
				++$n;
			}
		}
		return $n;
	}
}
