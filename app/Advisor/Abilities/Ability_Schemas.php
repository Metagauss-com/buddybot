<?php
/**
 * Input and output JSON schemas of the read-only abilities (WP-17d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Abilities;

use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Explicit types everywhere; counts and amounts are integers (never `number`).
 */
final class Ability_Schemas {

	/**
	 * No input (null allowed through the default).
	 *
	 * @return array
	 */
	public static function empty_input(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Input of bbai/list-suggestions.
	 *
	 * @return array
	 */
	public static function list_input(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'status'   => array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
						'enum' => SuggestionRepository::STATUSES,
					),
				),
				'type'     => array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
						'enum' => SuggestionRepository::TYPES,
					),
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => Registrar::MAX_LIST,
					'default' => 20,
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Input `{id}`.
	 *
	 * @return array
	 */
	public static function id_input(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * One suggestion summary (SuggestionsController::summary()).
	 *
	 * @return array
	 */
	public static function summary(): array {
		$int  = array( 'type' => 'integer' );
		$str  = array( 'type' => 'string' );
		$date = array( 'type' => array( 'string', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'              => $int,
				'run_id'          => $int,
				'post_id'         => $int,
				'related_post_id' => $int,
				'parent_id'       => $int,
				'version'         => $int,
				'origin'          => $str,
				'type'            => $str,
				'status'          => $str,
				'priority'        => $int,
				'title'           => $str,
				'ops_total'       => $int,
				'needs_recheck'   => array( 'type' => 'boolean' ),
				'created_gmt'     => $date,
				'updated_gmt'     => $date,
				'expires_gmt'     => $date,
			),
			'required'   => array( 'id', 'type', 'status', 'post_id', 'title' ),
		);
	}

	/**
	 * Output of bbai/list-suggestions.
	 *
	 * @return array
	 */
	public static function list_output(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'items' => array(
					'type'     => 'array',
					'items'    => self::summary(),
					'maxItems' => Registrar::MAX_LIST,
				),
				'total' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'items', 'total' ),
		);
	}

	/**
	 * Output of bbai/get-suggestion.
	 *
	 * @return array
	 */
	public static function suggestion_output(): array {
		$str = array( 'type' => 'string' );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer' ),
				'type'        => $str,
				'status'      => $str,
				'post_id'     => array( 'type' => 'integer' ),
				'title'       => $str,
				'reasoning'   => array(
					'type'                 => 'object',
					'properties'           => array(
						'why_this_post'    => $str,
						'what_changes'     => $str,
						'expected_benefit' => $str,
						'risks'            => $str,
					),
					'additionalProperties' => false,
				),
				'ops'         => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'op'               => $str,
							'block_count'      => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'default_decision' => array(
								'type' => 'string',
								'enum' => array( 'accept', 'reject' ),
							),
						),
						'required'             => array( 'op', 'block_count', 'default_decision' ),
						'additionalProperties' => false,
					),
				),
				'needs_input' => array(
					'type'  => 'array',
					'items' => $str,
				),
				'evidence'    => array(
					'type'  => 'array',
					'items' => $str,
				),
			),
			'required'             => array( 'id', 'type', 'status', 'post_id', 'title', 'reasoning', 'ops', 'needs_input', 'evidence' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output of bbai/get-run-status (RunStatus).
	 *
	 * @return array
	 */
	public static function run_output(): array {
		$int = array( 'type' => 'integer' );
		$str = array( 'type' => 'string' );
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'                 => $int,
				'status'             => $str,
				'stage'              => $str,
				'pause_reason'       => $str,
				'jobs_total'         => $int,
				'jobs_done'          => $int,
				'jobs_failed'        => $int,
				'spent_micros'       => $int,
				'budget_cap_micros'  => $int,
				'cron_stale'         => array( 'type' => 'boolean' ),
				'lock_held'          => array( 'type' => 'boolean' ),
				'next_scheduled_gmt' => array( 'type' => array( 'string', 'null' ) ),
				'message_key'        => $str,
			),
			'required'   => array( 'id', 'status', 'jobs_total', 'jobs_done', 'message_key' ),
		);
	}

	/**
	 * Output of bbai/get-opportunities.
	 *
	 * @return array
	 */
	public static function opportunities_output(): array {
		$counts = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'integer' ),
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'kpis'          => $counts,
				'opportunities' => $counts,
				'generated_gmt' => array( 'type' => 'string' ),
			),
			'required'             => array( 'kpis', 'opportunities' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output of bbai/get-budget-status.
	 *
	 * @return array
	 */
	public static function budget_output(): array {
		$props = array( 'currency' => array( 'type' => 'string' ) );
		foreach ( array( 'run_cap_micros', 'day_cap_micros', 'month_cap_micros', 'run_cap_tokens', 'warn_pct', 'spent_run', 'spent_day', 'spent_month' ) as $k ) {
			$props[ $k ] = array( 'type' => 'integer' );
		}
		return array(
			'type'                 => 'object',
			'properties'           => $props,
			'required'             => array_keys( $props ),
			'additionalProperties' => false,
		);
	}
}
