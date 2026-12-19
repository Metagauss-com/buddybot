<?php
/**
 * Decision history list data and CSV export (SRS 07 SUG-175). Read only; served by WP-17, shown by WP-19.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who, what, when, post, scope and outcome verdict for decided rows inside the plan's
 * `history_retention_days`. Never post content, input values or reasoning text.
 */
final class HistoryQuery {

	public const MAX_CSV_ROWS = 5000;
	public const MAX_PAGE     = 200;
	public const CSV_HEADER   = array( 'id', 'decided_gmt', 'action', 'type', 'user_id', 'user', 'post_id', 'post_title', 'scope', 'verdict' );

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * Retention days resolver: fn(): int.
	 *
	 * @var callable
	 */
	private $retention;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo      Suggestions.
	 * @param callable             $retention fn(): int (Entitlements limit history_retention_days).
	 */
	public function __construct( SuggestionRepository $repo, callable $retention ) {
		$this->repo      = $repo;
		$this->retention = $retention;
	}

	/**
	 * One page of history rows.
	 *
	 * @param array $filters  from, to (GMT), user_id, type, verdict, post_id.
	 * @param int   $page     1-based page.
	 * @param int   $per_page Page size (1..200).
	 * @return array{rows: array[], total: int}
	 */
	public function list( array $filters, int $page, int $per_page ): array {
		$per   = max( 1, min( self::MAX_PAGE, $per_page ) );
		$since = $this->since();
		$f     = self::clean( $filters );
		$rows  = array();
		foreach ( $this->repo->history( $f, $since, $per, ( max( 1, $page ) - 1 ) * $per ) as $r ) {
			$rows[] = $this->shape( $r );
		}
		return array(
			'rows'  => $rows,
			'total' => $this->repo->history_count( $f, $since ),
		);
	}

	/**
	 * Distinct target post ids of the rows list() would return (before any exclusion).
	 *
	 * @param array $filters Filters.
	 * @return int[]
	 */
	public function post_ids( array $filters ): array {
		return $this->repo->history_post_ids( self::clean( $filters ), $this->since() );
	}

	/**
	 * CSV export (max 5,000 rows, fixed header, formula-injection guard).
	 *
	 * @param array $filters Filters.
	 * @return string
	 */
	public function csv( array $filters ): string {
		$lines = array( self::csv_line( self::CSV_HEADER ) );
		foreach ( $this->repo->history( self::clean( $filters ), $this->since(), self::MAX_CSV_ROWS, 0 ) as $r ) {
			$s       = $this->shape( $r );
			$lines[] = self::csv_line(
				array(
					$s['id'],
					$s['decided_gmt'],
					$s['action'],
					$s['type'],
					$s['user_id'],
					$s['user'],
					$s['post_id'],
					$s['post_title'],
					$s['scope'],
					$s['verdict'],
				)
			);
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Guarded CSV cell: a leading =, +, -, @, tab or CR gets a single quote; always quoted.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function csv_cell( $value ): string {
		$v = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $value );
		if ( '' !== $v && false !== strpos( "=+-@\t", $v[0] ) ) {
			$v = "'" . $v;
		}
		return '"' . str_replace( '"', '""', $v ) . '"';
	}

	/**
	 * CSV line.
	 *
	 * @param array $cells Cells.
	 * @return string
	 */
	private static function csv_line( array $cells ): string {
		return implode( ',', array_map( array( self::class, 'csv_cell' ), $cells ) );
	}

	/**
	 * Retention start (GMT).
	 *
	 * @return string
	 */
	private function since(): string {
		$days = max( 1, (int) call_user_func( $this->retention ) );
		return Clock::now_gmt( -$days * DAY_IN_SECONDS );
	}

	/**
	 * Known filters only.
	 *
	 * @param array $f Filters.
	 * @return array
	 */
	private static function clean( array $f ): array {
		$out = array();
		foreach ( array( 'from', 'to' ) as $k ) {
			if ( ! empty( $f[ $k ] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', (string) $f[ $k ] ) ) {
				$out[ $k ] = (string) $f[ $k ];
			}
		}
		if ( isset( $out['to'] ) && 10 === strlen( $out['to'] ) ) {
			$out['to'] .= ' 23:59:59';
		}
		foreach ( array( 'user_id', 'post_id' ) as $k ) {
			if ( ! empty( $f[ $k ] ) ) {
				$out[ $k ] = absint( $f[ $k ] );
			}
		}
		if ( ! empty( $f['type'] ) && in_array( (string) $f['type'], SuggestionRepository::TYPES, true ) ) {
			$out['type'] = (string) $f['type'];
		}
		if ( ! empty( $f['exclude_post_ids'] ) && is_array( $f['exclude_post_ids'] ) ) {
			$out['exclude_post_ids'] = array_map( 'absint', $f['exclude_post_ids'] ); // Set by the REST layer for posts the user cannot read (WP-21d, F-11).
		}
		if ( ! empty( $f['verdict'] ) && in_array( (string) $f['verdict'], array( 'improved', 'flat', 'declined', 'insufficient_data' ), true ) ) {
			$out['verdict'] = (string) $f['verdict'];
		}
		return $out;
	}

	/**
	 * Row shape (no content, inputs or reasoning).
	 *
	 * @param array $r Repository row.
	 * @return array
	 */
	private function shape( array $r ): array {
		$pid  = (int) $r['post_id'] > 0 ? (int) $r['post_id'] : (int) ( $r['created_post_id'] ?? 0 );
		$uid  = (int) $r['decided_by'];
		$user = $uid > 0 ? get_userdata( $uid ) : false;
		$o    = is_array( $r['outcome_json'] ?? null ) ? $r['outcome_json'] : array();
		return array(
			'id'          => (int) $r['id'],
			'decided_gmt' => (string) $r['decided_gmt'],
			'action'      => self::action( $r ),
			'type'        => (string) $r['type'],
			'user_id'     => $uid,
			'user'        => $user instanceof \WP_User ? (string) $user->display_name : '',
			'post_id'     => $pid,
			'post_title'  => $pid > 0 ? (string) get_post_field( 'post_title', $pid, 'raw' ) : '',
			'scope'       => self::scope( $r ),
			'verdict'     => (string) ( $o['verdict'] ?? '' ),
		);
	}

	/**
	 * Decision label.
	 *
	 * @param array $r Row.
	 * @return string
	 */
	private static function action( array $r ): string {
		if ( ! empty( $r['undone_gmt'] ) ) {
			return 'undone';
		}
		switch ( (string) $r['status'] ) {
			case 'applied':
				if ( 'manual_task' === (string) $r['type'] ) {
					return 'task_done';
				}
				return (int) $r['ops_total'] > 0 && (int) $r['ops_applied'] < (int) $r['ops_total'] ? 'partial' : 'applied';
			case 'discarded_idea':
			case 'discarded_permanent':
				return 'discarded';
			case 'superseded':
			case 'regenerate_requested':
				return 'regenerated';
		}
		return (string) $r['status'];
	}

	/**
	 * Scope: applied ops count, or the discard scope and reason code.
	 *
	 * @param array $r Row.
	 * @return string
	 */
	private static function scope( array $r ): string {
		if ( 'applied' === (string) $r['status'] && (int) $r['ops_total'] > 0 ) {
			return (int) $r['ops_applied'] . '/' . (int) $r['ops_total'];
		}
		if ( 0 === strpos( (string) $r['status'], 'discarded_' ) ) {
			return trim( sanitize_key( (string) $r['discard_mode'] ) . ':' . sanitize_key( (string) $r['discard_reason'] ), ':' );
		}
		return '';
	}
}
