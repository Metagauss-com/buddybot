<?php
/**
 * WP-CLI `wp bbai suggestion show <id>` and `wp bbai suggestion transitions` (WP-15a). Read only.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Ops\OpSchema;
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
}
