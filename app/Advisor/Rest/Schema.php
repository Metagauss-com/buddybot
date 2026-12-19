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
		$list    = $summary + array(
			'primary_query' => $strnull,
			'impressions'   => array( 'type' => array( 'integer', 'null' ) ),
		);
		return array(
			'SuggestionSummary' => $list,
			'Suggestion'        => $summary + array(
				'reasoning'           => $obj,
				'evidence'            => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'lines'   => array( 'type' => 'array' ),
						'metrics' => array(
							'type'       => array( 'object', 'null' ),
							'properties' => array(
								'impressions' => array( 'type' => array( 'integer', 'null' ) ),
								'clicks'      => array( 'type' => array( 'integer', 'null' ) ),
								'position'    => array( 'type' => array( 'number', 'null' ) ),
								'ctr'         => array( 'type' => array( 'number', 'null' ) ),
							),
						),
						'trend'   => array( 'type' => array( 'array', 'null' ) ),
					),
				),
				'post_permalink'      => $strnull,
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
				'can_edit'            => array( 'type' => 'boolean' ),
			),
			'SuggestionPreview' => array(
				'id'              => $int,
				'status'          => $str,
				'ops'             => array( 'type' => 'array' ),
				'after_content'   => $str,
				'accept_blockers' => array( 'type' => 'array' ),
				'rate_note'       => $strnull,
				'diff'            => $str,
				'can_edit'        => array( 'type' => 'boolean' ),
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
		) + self::wp17b();
	}

	/**
	 * Schemas added by WP-17b (runs, settings, status and setup routes).
	 *
	 * @return array<string,array>
	 */
	private static function wp17b(): array {
		$int     = array( 'type' => 'integer' );
		$str     = array( 'type' => 'string' );
		$strnull = array( 'type' => array( 'string', 'null' ) );
		$obj     = array( 'type' => array( 'object', 'array', 'null' ) );
		$bool    = array( 'type' => 'boolean' );
		$arr     = array( 'type' => 'array' );
		$state   = array(
			'type' => 'string',
			'enum' => array_merge( array( '' ), \BuddyBot\Advisor\Storage\Repository\RunRepository::STATUSES ),
		);
		return array(
			'Run'            => array(
				'id'                => $int,
				'trigger_type'      => $str,
				'mode'              => $str,
				'status'            => $state,
				'stage'             => $str,
				'pause_reason'      => $strnull,
				'jobs_total'        => $int,
				'jobs_done'         => $int,
				'jobs_failed'       => $int,
				'spent_micros'      => $int,
				'budget_cap_micros' => $int,
				'error_code'        => $strnull,
				'created_by'        => $int,
				'created_gmt'       => $strnull,
				'started_gmt'       => $strnull,
				'finished_gmt'      => $strnull,
				'scope'             => $obj,
				'counts'            => $obj,
				'stage_counts'      => $obj,
			),
			'RunCreate'      => array(
				'mode'              => array(
					'type' => 'string',
					'enum' => array( 'dry_run', 'analysis' ),
				),
				'scope'             => $obj,
				'estimate_id'       => $strnull,
				'budget_cap_micros' => $int,
				'quality'           => $str,
			),
			'RunStatus'      => array(
				'id'                 => $int,
				'status'             => $state,
				'stage'              => $str,
				'pause_reason'       => $str,
				'jobs_total'         => $int,
				'jobs_done'          => $int,
				'jobs_failed'        => $int,
				'spent_micros'       => $int,
				'budget_cap_micros'  => $int,
				'cron_stale'         => $bool,
				'lock_held'          => $bool,
				'next_scheduled_gmt' => $strnull,
				'message_key'        => $str,
			),
			'Estimate'       => array(
				'estimate_id'         => $str,
				'posts'               => $int,
				'levels'              => $obj,
				'price_table_version' => $str,
				'ai_calls'            => $int,
			),
			'Settings'       => array(
				'settings' => $obj,
			),
			'SettingsSchema' => array(
				'keys' => $arr,
			),
			'Status'         => array(
				'plan'           => $obj,
				'usage'          => $obj,
				'active_run'     => $obj,
				'unread_count'   => $int,
				'pending_review' => $int,
				'setup'          => $obj,
			),
			'Budget'         => array(
				'caps'                => $obj,
				'spent_day'           => $int,
				'spent_month'         => $int,
				'spent_run'           => $int,
				'by_provider'         => $arr,
				'price_table_version' => $str,
			),
			'Entitlements'   => array(
				'plan'            => $str,
				'label'           => $str,
				'is_trial'        => $bool,
				'trial_ends_gmt'  => $strnull,
				'limits'          => $obj,
				'usage'           => $obj,
				'upgrade_url'     => $str,
				'premium_missing' => $bool,
				'plan_toast'      => $obj,
				'source'          => $str,
				'week_pace'       => $obj,
				'plans'           => $arr,
				'trial'           => $obj,
				'account_url'     => $str,
				'licence'         => $obj,
			),
			'EntRefresh'     => array(
				'plan'    => $str,
				'label'   => $str,
				'changed' => $bool,
			),
			'Onboarding'     => array(
				'tasks'          => $arr,
				'done'           => $int,
				'total'          => $int,
				'setup_complete' => $bool,
				'run_first'      => $bool,
				'by_id'          => $obj,
			),
			'ConsentPreview' => array(
				'sample'           => $bool,
				'post_id'          => $int,
				'payload'          => $obj,
				'external_request' => $bool,
			),
			'Insights'       => array(
				'lists'         => $obj,
				'locked'        => $obj,
				'kpis'          => $obj,
				'generated_gmt' => $str,
			),
			'Dashboard'      => array(
				'kpis'          => $obj,
				'opportunities' => $obj,
				'status'        => $obj,
			),
			'OutcomeRow'     => array(
				'suggestion_id'  => $int,
				'verdict'        => $str,
				'change_kind'    => $str,
				'before'         => $obj,
				'after'          => $obj,
				'site_trend_pct' => array( 'type' => 'number' ),
				'queries'        => $int,
				'confounders'    => $obj,
				'measured_gmt'   => $str,
				'type'           => $str,
				'post_id'        => $int,
				'post_title'     => $str,
				'edit_link'      => $strnull,
			),
			'HistoryRow'     => array(
				'id'          => $int,
				'decided_gmt' => $str,
				'action'      => $str,
				'type'        => $str,
				'user_id'     => $int,
				'user'        => $str,
				'post_id'     => $int,
				'post_title'  => $str,
				'scope'       => $str,
				'verdict'     => $str,
				'edit_link'   => $strnull,
			),
			'DiscardRow'     => array(
				'id'            => $int,
				'scope'         => $str,
				'post_id'       => $int,
				'type'          => $str,
				'title'         => $str,
				'reason_code'   => $str,
				'reason_note'   => $str,
				'suggestion_id' => $int,
				'created_by'    => $int,
				'created_gmt'   => $str,
				'expires_gmt'   => $strnull,
				'edit_link'     => $strnull,
			),
			'InsightRow'     => array(
				'post_id'            => $int,
				'query'              => $str,
				'position'           => array( 'type' => 'number' ),
				'impressions'        => $int,
				'clicks'             => $int,
				'potential'          => $int,
				'post_ids'           => array( 'type' => 'array' ),
				'post_title'         => $str,
				'edit_link'          => $strnull,
				'related_post_title' => $str,
				'related_edit_link'  => $strnull,
			),
			'Connections'    => array(
				'ai'     => $arr,
				'google' => $arr,
			),
			'UiState'        => array(
				'state' => $obj,
			),
		);
	}
}
