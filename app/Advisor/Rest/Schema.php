<?php
/**
 * Response / request schemas for bbai/v1 (SRS 08 5.3; WP-17a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema registry: `Schema::get( 'Suggestion' )` returns a JSON schema (draft-04 as core uses)
 * for a route's `schema` callback; later parts add theirs with `Schema::add()`.
 */
final class Schema {

	/**
	 * Schemas added at runtime (later parts).
	 *
	 * @var array<string,array>
	 */
	private static array $extra = array();

	/**
	 * Adds or replaces a schema by name (title).
	 *
	 * @param string $name       Name.
	 * @param array  $properties Properties.
	 * @return void
	 */
	public static function add( string $name, array $properties ): void {
		self::$extra[ $name ] = $properties;
	}

	/**
	 * Names of every schema.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array_keys( self::$extra + self::builtin() );
	}

	/**
	 * Full schema for a name.
	 *
	 * @param string $name Schema name.
	 * @return array
	 */
	public static function get( string $name ): array {
		$all = self::$extra + self::builtin();
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'bbai_' . strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '_$0', $name ) ),
			'type'       => 'object',
			'properties' => $all[ $name ] ?? array(),
		);
	}

	/**
	 * Built-in schemas of WP-17a.
	 *
	 * @return array<string,array>
	 */
	private static function builtin(): array {
		$int     = array( 'type' => 'integer' );
		$str     = array( 'type' => 'string' );
		$strnull = array( 'type' => array( 'string', 'null' ) );
		$obj     = array( 'type' => array( 'object', 'array', 'null' ) );
		$summary = array(
			'id'              => $int,
			'run_id'          => $int,
			'post_id'         => $int,
			'related_post_id' => $int,
			'parent_id'       => $int,
			'version'         => $int,
			'origin'          => array(
				'type' => 'string',
				'enum' => SuggestionRepository::ORIGINS,
			),
			'type'            => array(
				'type' => 'string',
				'enum' => SuggestionRepository::TYPES,
			),
			'status'          => array(
				'type' => 'string',
				'enum' => SuggestionRepository::STATUSES,
			),
			'priority'        => $int,
			'title'           => $str,
			'ops_total'       => $int,
			'needs_recheck'   => array( 'type' => 'boolean' ),
			'created_gmt'     => $strnull,
			'updated_gmt'     => $strnull,
			'expires_gmt'     => $strnull,
		);
		return array(
			'SuggestionSummary' => $summary,
			'Suggestion'        => $summary + array(
				'reasoning'           => $obj,
				'evidence'            => $obj,
				'payload'             => $obj,
				'needs_input'         => $obj,
				'input_values'        => $obj,
				'verify'              => $obj,
				'op_decisions'        => $obj,
				'steps'               => array( 'type' => 'array' ),
				'base_hash'           => $str,
				'last_error'          => $strnull,
				'applied_gmt'         => $strnull,
				'decided_gmt'         => $strnull,
				'applied_revision_id' => $int,
				'created_post_id'     => $int,
				'can_undo'            => array(
					'type'       => 'object',
					'properties' => array(
						'ok'   => array( 'type' => 'boolean' ),
						'code' => $str,
					),
				),
			),
			'SuggestionPreview' => array(
				'id'              => $int,
				'status'          => $str,
				'ops'             => array( 'type' => 'array' ),
				'after_content'   => $str,
				'accept_blockers' => array( 'type' => 'array' ),
				'rate_note'       => $strnull,
				'diff'            => $str,
			),
			'ApplyRequest'      => array(
				'base_hash'            => array(
					'type'      => 'string',
					'maxLength' => 64,
				),
				'accept_ops'           => array( 'type' => 'array' ),
				'input_values'         => array( 'type' => 'object' ),
				'publish_status'       => array(
					'type' => 'string',
					'enum' => array( 'draft', 'pending', 'keep' ),
				),
				'confirm_no_revisions' => array( 'type' => 'boolean' ),
			),
			'ApplyResult'       => array(
				'status'                => $str,
				'post_id'               => $int,
				'revision_id'           => $int,
				'pre_apply_revision_id' => $int,
				'ops_applied'           => $int,
				'edit_link'             => $str,
				'revisions_link'        => $strnull,
				'undo_hint'             => $str,
				'warnings'              => array( 'type' => 'array' ),
				'cache_note'            => $strnull,
				'new_post'              => $obj,
			),
			'UndoResult'        => array(
				'status'         => $str,
				'post_id'        => $int,
				'restored_from'  => $str,
				'warnings'       => array( 'type' => 'array' ),
				'edit_link'      => $str,
				'revisions_link' => $strnull,
			),
			'DiscardRequest'    => array(
				'mode'        => array(
					'type' => 'string',
					'enum' => array( 'regenerate', 'idea', 'permanent' ),
				),
				'reason_code' => array(
					'type' => 'string',
					'enum' => DiscardService::REASONS,
				),
				'note'        => array(
					'type'      => 'string',
					'maxLength' => 300,
				),
				'confirm'     => array( 'type' => 'boolean' ),
			),
			'DiscardResult'     => array(
				'suggestion' => array( 'type' => 'object' ),
				'discard_id' => $int,
				'undo_token' => $str,
				'undo_until' => $str,
			),
			'BulkDiscardResult' => array(
				'done'   => array( 'type' => 'array' ),
				'failed' => array( 'type' => 'array' ),
			),
			'RegenerateResult'  => array(
				'suggestion_id' => $int,
				'run_id'        => $int,
				'status'        => $str,
			),
		);
	}
}
