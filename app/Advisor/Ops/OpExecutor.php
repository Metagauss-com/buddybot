<?php
/**
 * In-memory op executor (SRS 07 SUG-052 steps 6-8, SUG-011, SUG-026; WP-15a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Ops;

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies an accepted op set to a fresh copy of a post IN MEMORY and returns the new content and
 * excerpt; nothing is written (15b writes). All-or-nothing: every op is located first and any
 * conflict refuses the whole set. Block mutation is delegated to Op_Applier_Preview::apply(), the one
 * mutator, so the result equals the reviewed preview. Every leaf that no op targets must keep its
 * hash (KEEP leaves included), else the result is refused.
 */
final class OpExecutor {

	/**
	 * Input values with their kinds for execute() (id => {value, kind}).
	 *
	 * @param Suggestion $s Suggestion.
	 * @return array<string,array{value:string,kind:string}>
	 */
	public static function inputs_for( Suggestion $s ): array {
		$vals = $s->input_values();
		$out  = array();
		foreach ( $s->needs_input() as $def ) {
			$id = (string) ( $def['id'] ?? ( $def['key'] ?? '' ) );
			if ( '' !== $id && isset( $vals[ $id ] ) && ! SensitiveTopicRules::unpublished( (array) $def ) ) { // WP-16d: reviewer never published.
				$out[ $id ] = array(
					'value' => (string) $vals[ $id ],
					'kind'  => (string) ( $def['type'] ?? ( $def['kind'] ?? 'text' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Executes ops on a copy of the post.
	 *
	 * @param \WP_Post $fresh  Current post (re-read under the apply lock by the caller).
	 * @param array    $ops    Accepted ops (stored payload shape).
	 * @param array    $inputs Input id => value string or {value, kind}.
	 * @return array|\WP_Error {content, excerpt, changed_paths, relocated, conflicts}; WP_Error
	 *                        unsupported_op | conflict (data op_ids) | missing_input | apply_failed.
	 */
	public function execute( \WP_Post $fresh, array $ops, array $inputs ) {
		$ops = array_values( array_filter( $ops, 'is_array' ) );
		if ( array() === $ops ) {
			return SuggestionStateMachine::error( 'no_op_accepted' );
		}
		$ids = array();
		foreach ( $ops as $i => $op ) {
			$ids[ $i ] = OpSchema::id( $op, $i );
			if ( 'ok' !== OpSchema::support( $op ) || ! in_array( OpSchema::key( $op ), OpSchema::SUPPORTED, true ) ) {
				return SuggestionStateMachine::error( 'unsupported_op', array( 'op_ids' => array( $ids[ $i ] ) ) );
			}
		}
		$leaves    = Block_Index::build( $fresh );
		$conflicts = array();
		$relocated = array();
		$targeted  = array();
		foreach ( $ops as $i => $op ) {
			$loc = BlockLocator::locate( $leaves, $op );
			if ( 'conflict' === $loc['status'] ) {
				$conflicts[] = $ids[ $i ];
				continue;
			}
			if ( 'relocated' === $loc['status'] ) {
				$relocated[]       = $ids[ $i ];
				$ops[ $i ]['path'] = $loc['path'];
			}
			if ( in_array( (string) $op['op'], array( 'replace_block', 'delete_block' ), true ) ) {
				$targeted[ $loc['path'] ] = true;
			}
		}
		if ( array() !== $conflicts ) {
			return SuggestionStateMachine::error( 'conflict', array( 'op_ids' => $conflicts ) );
		}
		$missing = array();
		foreach ( $ops as $i => $op ) {
			foreach ( array( 'new_html', 'new_value' ) as $field ) {
				$text = self::fill( (string) ( $op[ $field ] ?? '' ), $inputs );
				if ( false !== strpos( $text, '[[INPUT:' ) || false !== strpos( $text, '[[NEEDS:' ) ) {
					$missing[] = $ids[ $i ];
				}
				$ops[ $i ][ $field ] = $text;
			}
		}
		if ( array() !== $missing ) {
			return SuggestionStateMachine::error( 'missing_input', array( 'op_ids' => array_values( array_unique( $missing ) ) ) );
		}
		$res = Op_Applier_Preview::apply( $leaves, $ops, $fresh );
		if ( $res instanceof \WP_Error ) {
			return SuggestionStateMachine::error(
				'conflict',
				array(
					'op_ids' => array_values( $ids ),
					'reason' => (string) $res->get_error_code(),
				)
			);
		}
		$copy               = clone $fresh;
		$copy->post_content = (string) $res['content'];
		if ( ! self::untouched_kept( $leaves, $targeted, Block_Index::build( $copy ) ) ) {
			return SuggestionStateMachine::error( 'apply_failed', array( 'reason' => 'untouched_changed' ) );
		}
		return array(
			'content'       => (string) $res['content'],
			'excerpt'       => array_key_exists( 'excerpt', $res['meta'] ) ? (string) $res['meta']['excerpt'] : (string) $fresh->post_excerpt,
			'changed_paths' => $res['changed_paths'],
			'relocated'     => $relocated,
			'conflicts'     => array(),
		);
	}

	/**
	 * Replaces [[INPUT:id]] / [[NEEDS:id]] with the escaped saved value (esc_url for url inputs).
	 *
	 * @param string $text   Text.
	 * @param array  $inputs Inputs.
	 * @return string
	 */
	private static function fill( string $text, array $inputs ): string {
		if ( false === strpos( $text, '[[' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[\[(INPUT|NEEDS):([A-Za-z0-9_-]{1,64})\]\]/',
			static function ( $m ) use ( $inputs ) {
				$in    = $inputs[ $m[2] ] ?? null;
				$value = is_array( $in ) ? (string) ( $in['value'] ?? '' ) : ( is_scalar( $in ) ? (string) $in : '' );
				if ( '' === trim( $value ) ) {
					return $m[0];
				}
				return is_array( $in ) && 'url' === ( $in['kind'] ?? '' ) ? esc_url( $value ) : esc_html( $value );
			},
			$text
		);
	}

	/**
	 * Every leaf not replaced or deleted is still present with the same hash (multiset).
	 *
	 * @param array $before   Leaves before.
	 * @param array $targeted Paths replaced or deleted.
	 * @param array $after    Leaves after.
	 * @return bool
	 */
	private static function untouched_kept( array $before, array $targeted, array $after ): bool {
		$have = array();
		foreach ( $after as $leaf ) {
			$h          = (string) $leaf['hash'];
			$have[ $h ] = ( $have[ $h ] ?? 0 ) + 1;
		}
		foreach ( $before as $leaf ) {
			if ( isset( $targeted[ (string) $leaf['path'] ] ) ) {
				continue;
			}
			$h = (string) $leaf['hash'];
			if ( empty( $have[ $h ] ) ) {
				return false;
			}
			--$have[ $h ];
		}
		return true;
	}
}
