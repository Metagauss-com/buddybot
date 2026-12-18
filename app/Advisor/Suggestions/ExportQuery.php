<?php
/**
 * CSV exports for `/reports/export` kinds suggestions, outcomes and ledger (WP-17c, A-17c-2).
 * Every cell goes through HistoryQuery::csv_cell() (one escaper); no content, prompts or keys.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Suggestions;

use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only CSV builder. Max HistoryQuery::MAX_CSV_ROWS rows per export.
 */
final class ExportQuery {

	public const SUGGESTIONS_HEADER = array( 'id', 'created_gmt', 'type', 'status', 'post_id', 'title', 'ops_total', 'run_id' );
	public const OUTCOMES_HEADER    = array( 'suggestion_id', 'type', 'verdict', 'change_kind', 'site_trend_pct', 'measured_gmt' );
	public const LEDGER_HEADER      = array( 'usage_date', 'unit', 'calls', 'tokens_in', 'tokens_out', 'cost_micros' );

	/**
	 * Suggestions repository.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * Ledger repository.
	 *
	 * @var LedgerRepository
	 */
	private LedgerRepository $ledger;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo   Suggestions.
	 * @param LedgerRepository     $ledger Ledger.
	 */
	public function __construct( SuggestionRepository $repo, LedgerRepository $ledger ) {
		$this->repo   = $repo;
		$this->ledger = $ledger;
	}

	/**
	 * Suggestion rows created between from and to (GMT dates), newest first; summary columns only.
	 *
	 * @param string $from Y-m-d or ''.
	 * @param string $to   Y-m-d or ''.
	 * @return string
	 */
	public function suggestions( string $from, string $to ): string {
		$lines = array( self::line( self::SUGGESTIONS_HEADER ) );
		$n     = 0;
		for ( $offset = 0; $n < HistoryQuery::MAX_CSV_ROWS; $offset += 200 ) {
			$rows = $this->repo->search( array(), 'id', 'DESC', 200, $offset );
			foreach ( $rows as $r ) {
				$day = substr( (string) $r['created_gmt'], 0, 10 );
				if ( ( '' !== $from && $day < $from ) || ( '' !== $to && $day > $to ) || $n >= HistoryQuery::MAX_CSV_ROWS ) {
					continue;
				}
				++$n;
				$lines[] = self::line( array( (int) $r['id'], (string) $r['created_gmt'], (string) $r['type'], (string) $r['status'], (int) $r['post_id'], (string) $r['title'], (int) $r['ops_total'], (int) $r['run_id'] ) );
			}
			if ( count( $rows ) < 200 ) {
				break;
			}
		}
		return self::join( $lines );
	}

	/**
	 * Measured outcomes (not undone), measured between from and to.
	 *
	 * @param string $from Y-m-d or ''.
	 * @param string $to   Y-m-d or ''.
	 * @return string
	 */
	public function outcomes( string $from, string $to ): string {
		$lines = array( self::line( self::OUTCOMES_HEADER ) );
		foreach ( $this->repo->measured_outcomes( HistoryQuery::MAX_CSV_ROWS ) as $r ) {
			$o   = is_array( $r['outcome_json'] ) ? $r['outcome_json'] : array();
			$day = substr( (string) ( $o['measured_gmt'] ?? '' ), 0, 10 );
			if ( ( '' !== $from && $day < $from ) || ( '' !== $to && $day > $to ) ) {
				continue;
			}
			$lines[] = self::line( array( (int) $r['id'], (string) $r['type'], (string) ( $o['verdict'] ?? '' ), (string) ( $o['change_kind'] ?? '' ), (string) ( $o['site_trend_pct'] ?? '' ), (string) ( $o['measured_gmt'] ?? '' ) ) );
		}
		return self::join( $lines );
	}

	/**
	 * Counted ledger cost per day and unit between from and to.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return string
	 */
	public function ledger( string $from, string $to ): string {
		$lines = array( self::line( self::LEDGER_HEADER ) );
		foreach ( $this->ledger->sum_by( 'usage_date', $from, $to ) as $r ) {
			$lines[] = self::line( array( $r['key'], $r['unit'], $r['calls'], $r['tokens_in'], $r['tokens_out'], $r['cost_micros'] ) );
		}
		return self::join( $lines );
	}

	/**
	 * CSV line through the one guarded escaper.
	 *
	 * @param array $cells Cells.
	 * @return string
	 */
	private static function line( array $cells ): string {
		return implode( ',', array_map( array( HistoryQuery::class, 'csv_cell' ), $cells ) );
	}

	/**
	 * Lines joined like HistoryQuery::csv() (CRLF, trailing CRLF).
	 *
	 * @param string[] $lines Lines.
	 * @return string
	 */
	private static function join( array $lines ): string {
		return implode( "\r\n", $lines ) . "\r\n";
	}
}
