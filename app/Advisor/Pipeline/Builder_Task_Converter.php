<?php
/**
 * Builder posts: content edits become one copy-ready manual task (SRS 07 SUG-173, 06 PIP-200; WP-16d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Ops\PostTypeRules;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits a generated edit row of a builder-managed post into:
 * - a `manual_task` row "Edit in <Builder>" with per-section copy text (content ops), and
 * - the edit row with only the non-content ops (title, excerpt, meta, alt), when any exist.
 * The task never writes anything; "Mark as done" starts the outcome window (16c rule).
 * The table has UNIQUE (run_id, plan_item_key), so the task row of a split uses the key
 * `<key>~task` (the edit row keeps the plan item key).
 */
final class Builder_Task_Converter {

	public const MAX_SECTIONS = 12;
	public const KEY_SUFFIX   = '~task';
	public const NAMES        = array(
		'elementor' => 'Elementor',
		'divi'      => 'Divi',
		'wpbakery'  => 'WPBakery',
		'beaver'    => 'Beaver Builder',
		'bricks'    => 'Bricks',
		'oxygen'    => 'Oxygen',
	);

	/**
	 * Rows to store for one generated row (the row itself when nothing changes).
	 *
	 * @param array $row Edit row from Finalize_Stage::row().
	 * @return array[] One or two rows; the first keeps the plan item key.
	 */
	public static function split( array $row ): array {
		$post = (int) ( $row['post_id'] ?? 0 ) > 0 ? get_post( (int) $row['post_id'] ) : null;
		if ( 'edit_existing' !== (string) ( $row['type'] ?? '' ) || ! $post instanceof \WP_Post ) {
			return array( $row );
		}
		$builder = Builder_Detector::detect( $post );
		if ( '' === $builder ) {
			return array( $row );
		}
		$content = array();
		$surface = array();
		$map     = array();
		foreach ( array_values( (array) ( $row['payload']['ops'] ?? array() ) ) as $i => $op ) {
			if ( in_array( OpSchema::key( (array) $op ), PostTypeRules::CONTENT, true ) ) {
				$content[] = (array) $op;
			} else {
				$map[ $i ] = count( $surface );
				$surface[] = $op;
			}
		}
		if ( array() === $content ) {
			return array( $row );
		}
		$task = self::task( $row, $post, $builder, $content );
		if ( array() === $surface ) {
			return array( $task );
		}
		$claims = array();
		foreach ( (array) ( $row['payload']['claims_to_verify'] ?? array() ) as $c ) {
			$oi = isset( $c['op_index'] ) ? (int) $c['op_index'] : -1;
			if ( isset( $map[ $oi ] ) ) {
				$c['op_index'] = $map[ $oi ];
				$claims[]      = $c;
			}
		}
		$row['payload']['ops']              = $surface;
		$row['payload']['claims_to_verify'] = $claims;
		$row['ops_total']                   = count( $surface );
		$task['plan_item_key']              = substr( (string) $row['plan_item_key'], 0, 64 - strlen( self::KEY_SUFFIX ) ) . self::KEY_SUFFIX;
		return array( $row, $task );
	}

	/**
	 * The manual task row.
	 *
	 * @param array    $row     Source row.
	 * @param \WP_Post $post    Post.
	 * @param string   $builder Builder id.
	 * @param array[]  $ops     Content ops.
	 * @return array
	 */
	private static function task( array $row, \WP_Post $post, string $builder, array $ops ): array {
		$name = self::NAMES[ $builder ] ?? ucfirst( $builder );
		/* translators: %s: page builder name, e.g. Elementor. */
		$row['title']       = sprintf( __( 'Edit in %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $name );
		$row['type']        = 'manual_task';
		$row['status']      = 'proposed';
		$row['needs_input'] = array();
		$row['ops_total']   = 0;
		$row['payload']     = array(
			'schema_version'    => 1,
			'task_kind'         => 'other',
			'builder'           => $builder,
			'steps'             => self::steps( $post, $ops ),
			'why_not_automated' => (string) ErrorCatalogue::get( 'AI-SUG-012' )['admin_message'],
			'target_post_id'    => (int) $post->ID,
			'verify'            => array(
				'kind' => 'none',
				'url'  => '',
			),
			'change_summary'    => (string) ( $row['payload']['change_summary'] ?? '' ),
			'claims_to_verify'  => array(),
		);
		return $row;
	}

	/**
	 * Steps {n, heading, copy_text, action}: plain text, at most MAX_SECTIONS.
	 *
	 * @param \WP_Post $post Post.
	 * @param array[]  $ops  Content ops.
	 * @return array[]
	 */
	private static function steps( \WP_Post $post, array $ops ): array {
		$leaves = Block_Index::build( $post );
		$out    = array();
		foreach ( array_slice( $ops, 0, self::MAX_SECTIONS ) as $op ) {
			$kind  = (string) ( $op['op'] ?? '' );
			$leaf  = self::leaf( $leaves, (string) ( $op['path'] ?? '' ) );
			$text  = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $op['new_html'] ?? '' ) ) ) );
			$out[] = array(
				'n'         => count( $out ) + 1,
				'heading'   => self::heading( $leaves, (string) ( $op['path'] ?? '' ) ),
				'copy_text' => 'delete_block' === $kind ? '' : $text,
				'action'    => 'delete_block' === $kind ? 'remove' : ( 'insert_after' === $kind ? 'add' : 'replace' ),
				'old_text'  => null === $leaf ? '' : wp_strip_all_tags( (string) $leaf['text'] ),
			);
		}
		return $out;
	}

	/**
	 * Leaf by path.
	 *
	 * @param array  $leaves Index.
	 * @param string $path   Path.
	 * @return array|null
	 */
	private static function leaf( array $leaves, string $path ): ?array {
		foreach ( $leaves as $leaf ) {
			if ( '' !== $path && (string) $leaf['path'] === $path ) {
				return $leaf;
			}
		}
		return null;
	}

	/**
	 * Nearest heading before a path ('' = top of the page).
	 *
	 * @param array  $leaves Index.
	 * @param string $path   Path.
	 * @return string
	 */
	private static function heading( array $leaves, string $path ): string {
		$last = '';
		foreach ( $leaves as $leaf ) {
			if ( '' !== $path && (string) $leaf['path'] === $path ) {
				return $last;
			}
			if ( (int) ( $leaf['level'] ?? 0 ) > 0 && '' !== (string) $leaf['text'] ) {
				$last = wp_strip_all_tags( (string) $leaf['text'] );
			}
		}
		return '';
	}
}
