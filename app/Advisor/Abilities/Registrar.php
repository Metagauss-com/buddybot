<?php
/**
 * Read-only WordPress Abilities (SRS 08 section 7, JOB-450..456; WP-17d).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Abilities;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Rest\Permissions;
use BuddyBot\Advisor\Rest\RunsController;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Rest\SuggestionsController;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the `bbai` category and five read-only abilities. Hooked only when the module boots
 * and core has the Abilities API (WP 6.9+); silent on older cores. The callbacks call the same
 * services as the REST controllers (never REST itself) and return summaries only: no post
 * content, markup, prompts, keys or log rows.
 */
final class Registrar {

	public const CATEGORY = 'bbai';
	public const IDS      = array( 'bbai/list-suggestions', 'bbai/get-suggestion', 'bbai/get-run-status', 'bbai/get-opportunities', 'bbai/get-budget-status' );
	public const MAX_LIST = 50;

	private const REASONING_PARTS = array( 'why_this_post', 'what_changes', 'expected_benefit', 'risks' );
	private const REASONING_MAX   = 600;

	/**
	 * Adds the registry hooks (Bootstrap). No-op without the Abilities API.
	 *
	 * @return void
	 */
	public static function hook(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * Module on and the `bbai_register_abilities` filter (default true) allows it.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return Loader::is_enabled() && (bool) apply_filters( 'bbai_register_abilities', true );
	}

	/**
	 * Registers the category (on wp_abilities_api_categories_init).
	 *
	 * @return void
	 */
	public static function register_category(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		// Core 6.9+ only (guarded above); called by name because the module supports WP 6.6.
		call_user_func(
			'wp_register_ability_category',
			self::CATEGORY,
			array(
				'label'       => __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description' => __( 'Read-only BuddyBot content suggestions, run status and budget.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			)
		);
	}

	/**
	 * Registers the five abilities (on wp_abilities_api_init).
	 *
	 * @return void
	 */
	public static function register_abilities(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $id => $args ) {
			$args['category'] = self::CATEGORY;
			$args['meta']     = array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'show_in_rest' => (bool) apply_filters( 'bbai_ability_show_in_rest', false, $id ),
			);
			call_user_func( 'wp_register_ability', $id, $args ); // Core 6.9+ only (guarded above).
		}
	}

	/**
	 * Ability args without category and meta (id => args).
	 *
	 * @return array
	 */
	public static function definitions(): array {
		$review = array( self::class, 'can_review' );
		return array(
			'bbai/list-suggestions'  => array(
				'label'               => __( 'List suggestions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description'         => __( 'Lists BuddyBot suggestion summaries, filtered by status and type (at most 50).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'input_schema'        => Ability_Schemas::list_input(),
				'output_schema'       => Ability_Schemas::list_output(),
				'execute_callback'    => array( self::class, 'list_suggestions' ),
				'permission_callback' => $review,
			),
			'bbai/get-suggestion'    => array(
				'label'               => __( 'Get suggestion', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description'         => __( 'One suggestion: summary, reasoning summary and an overview of its operations (no markup).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'input_schema'        => Ability_Schemas::id_input(),
				'output_schema'       => Ability_Schemas::suggestion_output(),
				'execute_callback'    => array( self::class, 'get_suggestion' ),
				'permission_callback' => array( self::class, 'can_review_suggestion' ),
			),
			'bbai/get-run-status'    => array(
				'label'               => __( 'Get run status', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description'         => __( 'Status of the active BuddyBot run (or idle).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'input_schema'        => Ability_Schemas::empty_input(),
				'output_schema'       => Ability_Schemas::run_output(),
				'execute_callback'    => array( self::class, 'run_status' ),
				'permission_callback' => $review,
			),
			'bbai/get-opportunities' => array(
				'label'               => __( 'Get opportunities', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description'         => __( 'Dashboard KPIs and the number of opportunities per list.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'input_schema'        => Ability_Schemas::empty_input(),
				'output_schema'       => Ability_Schemas::opportunities_output(),
				'execute_callback'    => array( self::class, 'opportunities' ),
				'permission_callback' => $review,
			),
			'bbai/get-budget-status' => array(
				'label'               => __( 'Get budget status', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'description'         => __( 'Budget caps and amounts spent (run, day, month).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				'input_schema'        => Ability_Schemas::empty_input(),
				'output_schema'       => Ability_Schemas::budget_output(),
				'execute_callback'    => array( self::class, 'budget_status' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			),
		);
	}

	/**
	 * Permission: bbai_review (bool, never WP_Error: core reports its own error).
	 *
	 * @return bool
	 */
	public static function can_review(): bool {
		return Permissions::can( Capabilities::REVIEW );
	}

	/**
	 * Permission for the budget: bbai_manage, as GET /budget.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return Permissions::can( Capabilities::MANAGE );
	}

	/**
	 * Permission for one suggestion: bbai_review plus read_post and edit_post on the stored target.
	 *
	 * @param mixed $input Input.
	 * @return bool
	 */
	public static function can_review_suggestion( $input = null ): bool {
		if ( ! self::can_review() ) {
			return false;
		}
		$row = self::row( $input );
		return null !== $row && Permissions::read_post( $row ) && true === Permissions::review_post( $row );
	}

	/**
	 * Execute: bbai/list-suggestions.
	 *
	 * @param mixed $input Input.
	 * @return array
	 */
	public static function list_suggestions( $input = null ): array {
		$input    = is_array( $input ) ? $input : array();
		$per_page = max( 1, min( self::MAX_LIST, (int) ( $input['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$filters  = array();
		foreach ( array( 'status', 'type' ) as $f ) {
			if ( isset( $input[ $f ] ) && is_array( $input[ $f ] ) && array() !== $input[ $f ] ) {
				$filters[ $f ] = array_values( array_map( 'strval', $input[ $f ] ) );
			}
		}
		$repo  = self::repo();
		$items = array();
		foreach ( $repo->search( $filters, 'id', 'DESC', $per_page, ( $page - 1 ) * $per_page ) as $row ) {
			if ( Permissions::read_post( $row ) ) {
				$items[] = SuggestionsController::summary( $row );
			}
		}
		return array(
			'items' => array_slice( $items, 0, self::MAX_LIST ),
			'total' => (int) $repo->search_count( $filters ),
		);
	}

	/**
	 * Execute: bbai/get-suggestion.
	 *
	 * @param mixed $input Input.
	 * @return array|\WP_Error
	 */
	public static function get_suggestion( $input = null ) {
		$row = self::row( $input );
		if ( null === $row ) {
			return new \WP_Error( 'bbai_not_found', __( 'Suggestion not found.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		$ops     = array();
		foreach ( array_values( (array) ( $payload['ops'] ?? array() ) ) as $op ) {
			if ( ! is_array( $op ) ) {
				continue;
			}
			$ops[] = array(
				'op'               => sanitize_key( (string) ( $op['op'] ?? '' ) ),
				'block_count'      => self::block_count( $op ),
				'default_decision' => 'reject' === (string) ( $op['default_decision'] ?? '' ) ? 'reject' : 'accept',
			);
		}
		$labels = array();
		foreach ( (array) ( $row['needs_input'] ?? array() ) as $need ) {
			if ( is_array( $need ) && is_string( $need['label'] ?? null ) ) {
				$labels[] = sanitize_text_field( $need['label'] );
			}
		}
		$evidence = array();
		foreach ( (array) ( $row['evidence'] ?? array() ) as $e ) {
			if ( is_array( $e ) && isset( $e['key'] ) && is_scalar( $e['key'] ) ) {
				$evidence[] = sanitize_text_field( (string) $e['key'] );
			}
		}
		$s = SuggestionsController::summary( $row );
		return array(
			'id'          => $s['id'],
			'type'        => $s['type'],
			'status'      => $s['status'],
			'post_id'     => $s['post_id'],
			'title'       => $s['title'],
			'reasoning'   => self::reasoning( $row['reasoning'] ?? null ),
			'ops'         => $ops,
			'needs_input' => $labels,
			'evidence'    => $evidence,
		);
	}

	/**
	 * Execute: bbai/get-run-status (same shape as GET /runs/active).
	 *
	 * @return array
	 */
	public static function run_status(): array {
		return RunsController::active();
	}

	/**
	 * Execute: bbai/get-opportunities (GET /insights KPIs and list sizes; no list rows).
	 *
	 * @return array
	 */
	public static function opportunities(): array {
		$i    = StatusController::insights();
		$kpis = array();
		foreach ( (array) ( $i['kpis'] ?? array() ) as $k => $v ) {
			$kpis[ sanitize_key( (string) $k ) ] = (int) $v;
		}
		$counts = array();
		foreach ( (array) ( $i['lists'] ?? array() ) as $name => $rows ) {
			$counts[ sanitize_key( (string) $name ) ] = is_array( $rows ) ? count( $rows ) : 0;
		}
		return array(
			'kpis'          => $kpis,
			'opportunities' => $counts,
			'generated_gmt' => (string) ( $i['generated_gmt'] ?? '' ),
		);
	}

	/**
	 * Execute: bbai/get-budget-status (GET /budget caps and spent amounts only).
	 *
	 * @return array
	 */
	public static function budget_status(): array {
		$b    = StatusController::budget();
		$caps = is_array( $b['caps'] ?? null ) ? $b['caps'] : Budget_Guard::settings();
		return array(
			'currency'         => (string) ( $caps['currency'] ?? 'USD' ),
			'run_cap_micros'   => (int) ( $caps['run_cap_micros'] ?? 0 ),
			'day_cap_micros'   => (int) ( $caps['day_cap_micros'] ?? 0 ),
			'month_cap_micros' => (int) ( $caps['month_cap_micros'] ?? 0 ),
			'run_cap_tokens'   => (int) ( $caps['run_cap_tokens'] ?? 0 ),
			'warn_pct'         => (int) ( $caps['warn_pct'] ?? 0 ),
			'spent_run'        => (int) ( $b['spent_run'] ?? 0 ),
			'spent_day'        => (int) ( $b['spent_day'] ?? 0 ),
			'spent_month'      => (int) ( $b['spent_month'] ?? 0 ),
		);
	}

	/**
	 * Stored row for an `{id}` input.
	 *
	 * @param mixed $input Input.
	 * @return array|null
	 */
	private static function row( $input ): ?array {
		$id = is_array( $input ) && isset( $input['id'] ) && is_numeric( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id <= 0 ) {
			return null;
		}
		$row = self::repo()->find( $id );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Reasoning summary: the four text parts, trimmed and capped (evidence lines are ids only).
	 *
	 * @param mixed $raw Stored reasoning (JSON string or array).
	 * @return array
	 */
	private static function reasoning( $raw ): array {
		$note = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$note = is_array( $note ) ? $note : array();
		$out  = array();
		foreach ( self::REASONING_PARTS as $part ) {
			$text         = is_string( $note[ $part ] ?? null ) ? sanitize_text_field( $note[ $part ] ) : '';
			$out[ $part ] = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::REASONING_MAX ) : substr( $text, 0, self::REASONING_MAX );
		}
		return $out;
	}

	/**
	 * Blocks an op touches: 0 for meta and extra ops, else the parsed blocks of its new markup (at least 1).
	 *
	 * @param array $op Op.
	 * @return int
	 */
	private static function block_count( array $op ): int {
		$name = (string) ( $op['op'] ?? '' );
		if ( 1 !== preg_match( '/^(?:[a-z]+_block|insert_after)$/', $name ) ) {
			return 0; // Meta and extra ops touch no block.
		}
		$html = (string) ( $op['new_html'] ?? '' );
		if ( '' === trim( $html ) ) {
			return 1; // A removed block.
		}
		$n = 0;
		foreach ( parse_blocks( $html ) as $b ) {
			if ( null !== $b['blockName'] || '' !== trim( (string) $b['innerHTML'] ) ) {
				++$n;
			}
		}
		return max( 1, $n );
	}

	/**
	 * Suggestion repository (container `repo.suggestions`).
	 *
	 * @return SuggestionRepository
	 */
	private static function repo(): SuggestionRepository {
		$c = Bootstrap::container();
		$r = null !== $c && $c->has( 'repo.suggestions' ) ? $c->get( 'repo.suggestions' ) : null;
		return $r instanceof SuggestionRepository ? $r : new SuggestionRepository();
	}
}
