<?php
/**
 * Canonical option, meta and transient names (SRS 03 section 4). Names only: no reads, no writes.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Key registry, so no second spelling of a module key is ever typed.
 */
final class Options {

	// Options (autoload no unless stated).
	public const DB_VERSION         = 'dpwap_ai_db_version'; // Autoload yes.
	public const SETTINGS           = 'dpwap_ai_settings';
	public const CONSENT            = 'dpwap_ai_consent';
	public const PROVIDER_KEYS      = 'dpwap_ai_provider_keys';
	public const PROVIDER_SETTINGS  = 'dpwap_ai_provider_settings';
	public const TIER_MODELS        = 'dpwap_ai_tier_models';
	public const QUALITY_PROFILE    = 'dpwap_ai_quality_profile';
	public const BUDGET             = 'dpwap_ai_budget';
	public const ECONOMY_MODE       = 'dpwap_ai_economy_mode';
	public const CATALOGUE_OVERRIDE = 'dpwap_ai_catalogue_override';
	public const CATALOGUE_REMOTE   = 'dpwap_ai_catalogue_remote';
	public const GOOGLE             = 'dpwap_ai_google';
	public const GOOGLE_SOURCES     = 'dpwap_ai_google_sources';
	public const GOOGLE_SA          = 'dpwap_ai_google_sa';
	public const GOOGLE_RELAY       = 'dpwap_ai_google_relay';
	public const SITEKIT_OWNER      = 'dpwap_ai_sitekit_owner_user_id';
	public const AUTHORSHIP         = 'dpwap_ai_authorship';
	public const MODULE_ENABLED     = 'dpwap_ai_module_enabled'; // Autoload yes; same as Loader::OPTION_ENABLED.
	public const DELETE_DATA        = 'dpwap_ai_delete_data_on_uninstall';
	public const HOST_PROFILE       = 'dpwap_ai_host_profile';
	public const LAST_ERROR         = 'dpwap_ai_last_error';
	public const DAILY_OFFSET       = 'dpwap_ai_daily_offset';
	public const PLAN_SNAPSHOT      = 'dpwap_ai_plan_snapshot';
	public const PRUNE_CURSOR       = 'dpwap_ai_prune_cursor';
	public const LOG_LEVEL          = 'dpwap_ai_log_level'; // error|warning|info, default warning (LOG-011).
	public const DEBUG_UNTIL        = 'dpwap_ai_debug_until'; // { until, by, prompt_text, file } (LOG-030).
	public const LOG_RETENTION      = 'dpwap_ai_log_retention'; // Level => days override (LOG-040).
	public const LOG_DIR_KEY        = 'dpwap_ai_log_dir_key'; // 16 hex, file sink folder (LOG-022).
	public const GOOGLE_FALLBACK    = 'dpwap_ai_google_fallback'; // csv|internal, GOO-016 (WP-09).
	public const LOG_SEARCHES       = 'dpwap_ai_log_searches'; // { search: bool, not_found: bool }, default off (04 7.2, WP-09).
	public const BUDGET_WARNED      = 'dpwap_ai_budget_warned'; // { "<cap>_<period>": true } warn dedupe (AIP-111 rule 4), WP-06.
	public const FETCH_STATE        = 'dpwap_ai_fetch_state'; // { weeks, last_fetch_gmt, cursor, attempts, requeues, wait_until, ga4_paused_until } (A-10-4), WP-10.
	public const RUNNER_STATE       = 'dpwap_ai_runner_state'; // { last_tick_gmt, last_daily_gmt, last_piggyback_gmt, last_trigger, ticks, last_slice_ms, deferred_until_gmt, deferred_reason, missing_seen }, WP-12.

	// Option name prefixes.
	public const LOCK_PREFIX    = 'dpwap_ai_lock_';
	public const CIRCUIT_PREFIX = 'dpwap_ai_circuit_';
	public const VOICE_PREFIX   = 'dpwap_ai_voice_';
	public const LOCK_FETCH     = 'dpwap_ai_lock_fetch'; // One Google fetch per site (GOO-084), WP-10.
	public const LOCK_NAMES     = array( 'runner', 'migrate', 'prune', 'google_refresh' ); // Plus budget_<run> (JOB-130), WP-12.

	// Transient prefix: last connection-test result per provider, 600 s (AIP-081, WP-07).
	public const CONN_TEST_PREFIX = 'dpwap_ai_conn_test_';

	// User meta.
	public const USER_META_UI_STATE     = 'dpwap_ai_ui_state';
	public const USER_META_NOTICE_STATE = 'dpwap_ai_notice_state';
	public const USER_META_PREFS        = 'dpwap_ai_prefs';

	// Post meta.
	public const POST_META_ASSISTED     = '_dpwap_ai_assisted';
	public const POST_META_QUARANTINE   = '_dpwap_ai_quarantine';
	public const POST_META_EXCLUDE      = '_dpwap_ai_exclude';
	public const POST_META_OPEN_INPUTS  = '_dpwap_ai_open_inputs';
	public const POST_META_IMAGE_BRIEFS = '_dpwap_ai_image_briefs';
	public const POST_META_BUILDER      = '_dpwap_ai_builder';
	public const POST_META_GUEST        = '_dpwap_ai_guest';

	// Transients.
	public const TRANSIENT_SA_TOKEN             = 'dpwap_ai_sa_token';
	public const TRANSIENT_SITEKIT_INCOMPATIBLE = 'dpwap_ai_sitekit_incompatible'; // { version, code, gmt } 24 h (GOO-013).
	public const TRANSIENT_GOOGLE_TEST_PREFIX   = 'dpwap_ai_google_test_'; // . method, 600 s.
	public const TRANSIENT_CSV_PREVIEW_PREFIX   = 'dpwap_ai_csv_preview_'; // . user id, 900 s, normalised rows only.
	public const TRANSIENT_RELAY_AT             = 'dpwap_ai_relay_at';
	public const TRANSIENT_RELAY_PREFIX         = 'dpwap_ai_relay_';
	public const TRANSIENT_SCHEMA_CHECKED       = 'dpwap_ai_schema_checked';
	public const TRANSIENT_LOG_FAILURES         = 'dpwap_ai_log_failures'; // 1 day (LOG-021).
	public const TRANSIENT_HEALTH               = 'dpwap_ai_health'; // 5 min (LOG-080).
	public const TRANSIENT_SNAPSHOT_WARNED      = 'dpwap_ai_snapshot_warned'; // 1 day, DAT-024 row-cap warning marker (WP-10).
	public const TRANSIENT_CIRCUIT_TTL          = 1800; // Seconds a provider circuit stays open (AIP-061); transient name CIRCUIT_PREFIX . provider.

	// Network (site) option written by a time-boxed multisite uninstall (A-03-9).
	public const SITE_UNINSTALL_INCOMPLETE = 'dpwap_ai_uninstall_incomplete';

	public const CRON_HOOKS = array( 'dpwap_ai_daily', 'dpwap_ai_tick', 'dpwap_ai_process_dirty', 'dpwap_ai_notify_digest' );

	// Always purged on uninstall (ARC-172), whatever the delete-data flag says.
	public const SECRET_OPTIONS        = array( self::PROVIDER_KEYS, self::GOOGLE_SA, self::GOOGLE_RELAY );
	public const ALWAYS_PURGED_OPTIONS = array( self::PROVIDER_KEYS, self::GOOGLE_SA, self::GOOGLE_RELAY, self::CONSENT );

	/*
	 * Consent record (option CONSENT, autoload no; A-03-3):
	 * array( 'version' => int, 'granted_gmt' => 'Y-m-d H:i:s', 'granted_by' => int user id,
	 *        'providers' => string[], 'scopes' => string[], 'payload_level' => one of PAYLOAD_LEVELS ).
	 */
	public const CONSENT_FIELDS = array( 'version', 'granted_gmt', 'granted_by', 'providers', 'scopes', 'payload_level' );
	public const PAYLOAD_LEVELS = array( 'titles_urls_metrics', 'excerpts', 'full_content' );
}
