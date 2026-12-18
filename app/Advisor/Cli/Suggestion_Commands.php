<?php
/**
 * WP-CLI `wp bbai suggestion show <id>`, `transitions` (WP-15a) and `preview <id>` (WP-15b). Read only.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Authoring\AuthorResolver;
use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Ops\BlockLocator;
use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Suggestions\ReasoningSchema;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints ids, codes and counts only: never post text, reasoning text or input values.
 */
final class Suggestion_Commands {

	/**
	 * `wp bbai suggestion show <id>`.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function show( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::show_data( (int) ( $args[0] ?? 0 ) ) ) );
	}

	/**
	 * Show body (testable).
	 *
	 * @param int $id Suggestion id.
	 * @return array
	 */
	public static function show_data( int $id ): array {
		$row = Bootstrap::container()->get( 'repo.suggestions' )->find( $id );
		if ( ! is_array( $row ) ) {
			return array(
				'suggestion_id' => $id,
				'error'         => 'not_found',
			);
		}
		$s = Suggestion::from_row( $row );
		return array(
			'suggestion_id'   => $s->id(),
			'status'          => $s->status(),
			'type'            => $s->type(),
			'run_id'          => $s->run_id(),
			'post_id'         => $s->post_id(),
			'related_post_id' => $s->related_post_id(),
			'parent_id'       => $s->parent_id(),
			'version'         => $s->version(),
			'ops'             => count( $s->ops() ),
			'ops_valid'       => array() === OpSchema::validate( $s->payload(), $s->type() ),
			'reasoning_valid' => ReasoningSchema::valid( $s->reasoning(), $s->evidence() ) ? 'yes' : 'no',
			'inputs_missing'  => count( $s->required_inputs_missing() ),
			'needs_recheck'   => (int) ( $row['needs_recheck'] ?? 0 ),
		);
	}

	/**
	 * `wp bbai suggestion transitions`: the SUG-081 table.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function transitions( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		foreach ( self::transitions_data() as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * Table lines (testable): "from  action  -> to[|alt]  code".
	 *
	 * @return string[]
	 */
	public static function transitions_data(): array {
		$out = array();
		foreach ( SuggestionStateMachine::TRANSITIONS as $from => $actions ) {
			foreach ( $actions as $action => $targets ) {
				$out[] = sprintf( '%-21s %-18s -> %-40s %s', $from, $action, implode( '|', $targets ), SuggestionStateMachine::AUDIT[ $action ] );
			}
		}
		return $out;
	}

	/**
	 * `wp bbai suggestion preview <id>`: per-op status table, no post text, no writes (WP-15b).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function preview( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		foreach ( self::preview_data( (int) ( $args[0] ?? 0 ) ) as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * Preview lines (testable): "op_id  op  status".
	 *
	 * @param int $id Suggestion id.
	 * @return string[]
	 */
	public static function preview_data( int $id ): array {
		$row = Bootstrap::container()->get( 'repo.suggestions' )->find( $id );
		if ( ! is_array( $row ) ) {
			return array( 'not_found' );
		}
		$s      = Suggestion::from_row( $row );
		$post   = $s->post_id() > 0 ? get_post( $s->post_id() ) : null;
		$leaves = $post instanceof \WP_Post ? Block_Index::build( $post ) : array();
		$out    = array( sprintf( '%-8s %-24s %s', 'op_id', 'op', 'status' ) );
		foreach ( array_values( array_filter( $s->ops(), 'is_array' ) ) as $i => $op ) {
			$status = 'unsupported';
			if ( 'ok' === OpSchema::support( $op ) && in_array( OpSchema::key( $op ), OpSchema::SUPPORTED, true ) ) {
				$status = $post instanceof \WP_Post ? BlockLocator::locate( $leaves, $op )['status'] : 'conflict';
			}
			$out[] = sprintf( '%-8s %-24s %s', OpSchema::id( $op, $i ), OpSchema::key( $op ), $status );
		}
		return $out;
	}

	/**
	 * `wp bbai authorship show`: mode and valid user ids only, read only (WP-16a).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function authorship_show( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		foreach ( self::authorship_data() as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * Authorship lines (testable).
	 *
	 * @return string[]
	 */
	public static function authorship_data(): array {
		$set   = AuthorResolver::setting();
		$valid = array_values( array_filter( $set['user_ids'], array( AuthorResolver::class, 'valid' ) ) );
		return array(
			'mode: ' . $set['mode'],
			'valid_user_ids: ' . ( array() === $valid ? '-' : implode( ',', $valid ) ),
		);
	}

	/**
	 * `wp bbai seo status`: active SEO adapter id and supported fields, no values (WP-16b).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function seo_status( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		foreach ( self::seo_status_data() as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * SEO status lines (testable, read only).
	 *
	 * @return string[]
	 */
	public static function seo_status_data(): array {
		$fields = \BuddyBot\Advisor\Seo\SeoRegistry::writable_fields();
		return array(
			'adapter: ' . \BuddyBot\Advisor\Seo\SeoRegistry::active()->id(),
			'fields: ' . ( array() === $fields ? '-' : implode( ',', $fields ) ),
		);
	}

	/**
	 * `wp bbai outcome show <id>`: verdict and numbers of a measured outcome (WP-16c). Read only.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function outcome_show( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::outcome_show_data( (int) ( $args[0] ?? 0 ) ) ) );
	}

	/**
	 * Outcome body (testable): numbers, verdict and confounders; no query text.
	 *
	 * @param int $id Suggestion id.
	 * @return array
	 */
	public static function outcome_show_data( int $id ): array {
		$row = Bootstrap::container()->get( 'repo.suggestions' )->find( $id );
		if ( ! is_array( $row ) ) {
			return array(
				'suggestion_id' => $id,
				'error'         => 'not_found',
			);
		}
		$o = is_array( $row['outcome_json'] ) ? $row['outcome_json'] : array();
		if ( array() === $o ) {
			return array(
				'suggestion_id'   => $id,
				'verdict'         => 'not_measured',
				'outcome_due_gmt' => (string) ( $row['outcome_due_gmt'] ?? '' ),
			);
		}
		return array(
			'suggestion_id'  => $id,
			'verdict'        => (string) ( $o['verdict'] ?? '' ),
			'change_kind'    => (string) ( $o['change_kind'] ?? '' ),
			'before'         => $o['before'] ?? array(),
			'after'          => $o['after'] ?? array(),
			'site_trend_pct' => $o['site_trend_pct'] ?? 0,
			'queries'        => count( (array) ( $o['queries'] ?? array() ) ),
			'confounders'    => $o['confounders'] ?? array(),
			'measured_gmt'   => (string) ( $o['measured_gmt'] ?? '' ),
		);
	}

	/**
	 * `wp bbai history export --format=csv [--from=] [--to=] [--user=] [--type=] [--verdict=] [--post=]`:
	 * the SUG-175 CSV on stdout (same rules as the service). Read only.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function history_export( array $args, array $assoc_args ): void {
		unset( $args );
		if ( 'csv' !== (string) ( $assoc_args['format'] ?? 'csv' ) ) {
			\WP_CLI::error( 'Only --format=csv is supported.' );
		}
		echo self::history_export_data( $assoc_args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI stdout CSV; cells are quoted and formula-guarded by HistoryQuery::csv_cell().
	}

	/**
	 * CSV body (testable).
	 *
	 * @param array $assoc_args Flags.
	 * @return string
	 */
	public static function history_export_data( array $assoc_args ): string {
		$filters = array(
			'from'    => (string) ( $assoc_args['from'] ?? '' ),
			'to'      => (string) ( $assoc_args['to'] ?? '' ),
			'user_id' => (int) ( $assoc_args['user'] ?? 0 ),
			'type'    => (string) ( $assoc_args['type'] ?? '' ),
			'verdict' => (string) ( $assoc_args['verdict'] ?? '' ),
			'post_id' => (int) ( $assoc_args['post'] ?? 0 ),
		);
		return Bootstrap::container()->get( 'history' )->csv( $filters );
	}
}
