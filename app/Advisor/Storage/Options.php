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
	public const DB_VERSION         = 'bbai_db_version'; // Autoload yes.
	public const SETTINGS           = 'bbai_settings';
	public const CONSENT            = 'bbai_consent';
	public const PROVIDER_KEYS      = 'bbai_provider_keys';
	public const PROVIDER_SETTINGS  = 'bbai_provider_settings';
	public const TIER_MODELS        = 'bbai_tier_models';
	public const QUALITY_PROFILE    = 'bbai_quality_profile';
	public const BUDGET             = 'bbai_budget';
	public const ECONOMY_MODE       = 'bbai_economy_mode';
	public const CATALOGUE_OVERRIDE = 'bbai_catalogue_override';
	public const CATALOGUE_REMOTE   = 'bbai_catalogue_remote';
	public const GOOGLE             = 'bbai_google';
	public const GOOGLE_SOURCES     = 'bbai_google_sources';
	public const GOOGLE_SA          = 'bbai_google_sa';
	public const GOOGLE_RELAY       = 'bbai_google_relay';
	public const WEBHOOK_URL        = 'bbai_webhook_url'; // Encrypted envelope of the notification webhook address (H-51).
	public const SITEKIT_OWNER      = 'bbai_sitekit_owner_user_id';
	public const AUTHORSHIP         = 'bbai_authorship';
	public const MODULE_ENABLED     = 'bbai_module_enabled'; // Autoload yes; same as Loader::OPTION_ENABLED.
	public const DELETE_DATA        = 'bbai_delete_data_on_uninstall';
	public const HOST_PROFILE       = 'bbai_host_profile';
	public const LAST_ERROR         = 'bbai_last_error';
	public const DAILY_OFFSET       = 'bbai_daily_offset';
	public const PLAN_SNAPSHOT      = 'bbai_plan_snapshot';
	public const PRUNE_CURSOR       = 'bbai_prune_cursor';
	public const LOG_LEVEL          = 'bbai_log_level'; // error|warning|info, default warning (LOG-011).
	public const DEBUG_UNTIL        = 'bbai_debug_until'; // { until, by, prompt_text, file } (LOG-030).
	public const LOG_RETENTION      = 'bbai_log_retention'; // Level => days override (LOG-040).
	public const LOG_DIR_KEY        = 'bbai_log_dir_key'; // 16 hex, file sink folder (LOG-022).
	public const GOOGLE_FALLBACK    = 'bbai_google_fallback'; // csv|internal, GOO-016 (WP-09).
	public const LOGGER_CAPS        = 'bbai_logger_caps'; // { day, day_n, week, week_n } new distinct search/404 terms counted (WP-21d, F-05), autoload no.
	public const LOG_SEARCHES       = 'bbai_log_searches'; // { search: bool, not_found: bool }, default off (04 7.2, WP-09).
	public const BUDGET_WARNED      = 'bbai_budget_warned'; // { "<cap>_<period>": true } warn dedupe (AIP-111 rule 4), WP-06.
	public const FETCH_STATE        = 'bbai_fetch_state'; // { weeks, last_fetch_gmt, cursor, attempts, requeues, wait_until, ga4_paused_until } (A-10-4), WP-10.
	public const RUNNER_STATE       = 'bbai_runner_state'; // { last_tick_gmt, last_daily_gmt, last_piggyback_gmt, last_trigger, ticks, last_slice_ms, missing_seen }, WP-12.
	public const BANNED_PHRASES     = 'bbai_banned_phrases'; // { lang: { add: [], remove: [] } }, autoload no, read only in WP-14 (PIP-176).

	// Option name prefixes.
	public const LOCK_PREFIX    = 'bbai_lock_';
	public const CIRCUIT_PREFIX = 'bbai_circuit_';
	public const VOICE_PREFIX   = 'bbai_voice_';
	public const LOCK_FETCH     = 'bbai_lock_fetch'; // One Google fetch per site (GOO-084), WP-10.
	public const LOCK_NAMES     = array( 'runner', 'migrate', 'prune', 'google_refresh' ); // Plus budget_<run> (JOB-130), WP-12.

	// Transient prefix: last connection-test result per provider, 600 s (AIP-081, WP-07).
	public const CONN_TEST_PREFIX = 'bbai_conn_test_';

	// Transient prefix: 10 s discard undo state per suggestion (07 SUG-083, WP-15a).
	public const DISCARD_UNDO_PREFIX = 'bbai_discard_undo_';

	// User meta.
	public const USER_META_UI_STATE     = 'bbai_ui_state';
	public const USER_META_NOTICE_STATE = 'bbai_notice_state';
	public const USER_META_PREFS        = 'bbai_prefs';
	public const USER_META_EMAIL_PREFS  = 'bbai_email_prefs'; // WP-17f: {digest: off|daily|weekly, critical: bool, hour?: 0..23} (NTF-101).
	public const USER_META_EMAIL_STATE  = 'bbai_email_state'; // WP-17f: send history per recipient (caps, last digest, retry).

	// Email (WP-17f, SRS 10 NTF-100..110).
	public const EMAIL_MUTED_UNTIL    = 'bbai_email_muted_until'; // Unix time; set after 3 consecutive failures (NTF-107).
	public const EMAIL_FAILURES       = 'bbai_email_failures'; // Consecutive wp_mail failures.
	public const SET_EMAIL_RECIPIENTS = 'email_recipients'; // Settings key: user ids holding bbai_review.
	public const SET_EMAIL_HTML       = 'email_html'; // Settings key: HTML alternative, default off.
	public const SET_EMAIL_HOUR       = 'email_hour'; // Settings key: digest hour (site time), default 9.
	public const CRON_DIGEST          = 'bbai_digest'; // Hourly digest check (NTF-102).

	// Post meta.
	public const POST_META_ASSISTED     = '_bbai_assisted';
	public const POST_META_QUARANTINE   = '_bbai_quarantine';
	public const POST_META_EXCLUDE      = '_bbai_exclude';
	public const POST_META_OPEN_INPUTS  = '_bbai_open_inputs';
	public const POST_META_IMAGE_BRIEFS = '_bbai_image_briefs';
	public const POST_META_BUILDER      = '_bbai_builder';
	public const POST_META_GUEST        = '_bbai_guest';
	public const POST_META_ALLOW_BODY   = '_bbai_allow_body'; // '1' = body changes allowed on a protected page (PIP-222), WP-13b.

	// WP-13b settings keys inside bbai_settings (read through Support\Settings::get).
	public const SET_MAX_CANDIDATES      = 'bbai_max_candidates'; // 25, clamp 1..30.
	public const SET_MAX_NEW_POSTS       = 'max_new_posts_per_run'; // 5, clamp 0..10; same key Run_Factory reads (WP-12).
	public const SET_MAX_EDITS           = 'max_edits_per_run'; // 25, clamp 1..50 (F-01: a setting, not plan data).
	public const SET_HISTORY_RETENTION   = 'history_retention_days'; // 90, clamp 7..730 (F-01: a setting, not plan data).
	public const SET_MIN_DAYS_SINCE_EDIT = 'bbai_min_days_since_edit'; // 14.

	// WP-16a settings keys inside bbai_settings (no new option; A-16a-2).
	public const SET_AUTHORSHIP         = 'authorship'; // Mode, user ids, category map, fallback user id and round-robin cursor (SUG-121).
	public const SET_ALLOW_NEW_TAGS     = 'allow_new_tags'; // Off by default.
	public const SET_DISCLOSURE_ENABLED = 'disclosure_enabled'; // Off by default.
	public const SET_DISCLOSURE_TEXT    = 'disclosure_text'; // Note text (SUG-131).
	public const SET_DISCLOSURE_SCOPE   = 'disclosure_scope'; // Values new_only (default) or new_and_edited.

	// WP-16d settings key inside bbai_settings.
	public const SET_ALLOW_SENSITIVE_NEW_POSTS = 'allow_sensitive_new_posts'; // Off by default (WP-16d, SUG-178).

	// Transients.
	public const TRANSIENT_SA_TOKEN             = 'bbai_sa_token';
	public const TRANSIENT_SITEKIT_INCOMPATIBLE = 'bbai_sitekit_incompatible'; // { version, code, gmt } 24 h (GOO-013).
	public const TRANSIENT_GOOGLE_TEST_PREFIX   = 'bbai_google_test_'; // . method, 600 s.
	public const TRANSIENT_CSV_PREVIEW_PREFIX   = 'bbai_csv_preview_'; // . user id, 900 s, normalised rows only.
	public const TRANSIENT_RELAY_AT             = 'bbai_relay_at';
	public const TRANSIENT_RELAY_PREFIX         = 'bbai_relay_';
	public const TRANSIENT_SCHEMA_CHECKED       = 'bbai_schema_checked';
	public const TRANSIENT_LOG_FAILURES         = 'bbai_log_failures'; // 1 day (LOG-021).
	public const TRANSIENT_HEALTH               = 'bbai_health'; // 5 min (LOG-080).
	public const TRANSIENT_SNAPSHOT_WARNED      = 'bbai_snapshot_warned'; // 1 day, DAT-024 row-cap warning marker (WP-10).
	public const TRANSIENT_CIRCUIT_TTL          = 1800; // Seconds a provider circuit stays open (AIP-061); transient name CIRCUIT_PREFIX . provider.

	// Network (site) option written by a time-boxed multisite uninstall (A-03-9).
	public const SITE_UNINSTALL_INCOMPLETE = 'bbai_uninstall_incomplete';

	public const CRON_HOOKS = array( 'bbai_daily', 'bbai_tick', 'bbai_process_dirty', 'bbai_notify_digest', 'bbai_digest' );

	// Always purged on uninstall (ARC-172), whatever the delete-data flag says.
	public const SECRET_OPTIONS        = array( self::PROVIDER_KEYS, self::GOOGLE_SA, self::GOOGLE_RELAY, self::WEBHOOK_URL );
	public const ALWAYS_PURGED_OPTIONS = array( self::PROVIDER_KEYS, self::GOOGLE_SA, self::GOOGLE_RELAY, self::WEBHOOK_URL, self::CONSENT );

	/*
	 * Consent record (option CONSENT, autoload no; A-03-3):
	 * array( 'version' => int, 'granted_gmt' => 'Y-m-d H:i:s', 'granted_by' => int user id,
	 *        'providers' => string[], 'scopes' => string[], 'payload_level' => one of PAYLOAD_LEVELS ).
	 */
	public const CONSENT_FIELDS = array( 'version', 'granted_gmt', 'granted_by', 'providers', 'scopes', 'payload_level' );
	public const PAYLOAD_LEVELS = array( 'titles_urls_metrics', 'excerpts', 'full_content' );
}
