<?php
/**
 * Plain-language error catalogue and code map (SRS 10 LOG-100..104).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for module error codes.
 *
 * Strings are translated when read (all() / get()), never at class load. `developer_detail` is
 * technical English and is not translated (LOG-101: shown only under "Technical details").
 */
final class ErrorCatalogue {

	public const UNKNOWN = 'AI-SYS-099';
	public const PATTERN = '/^AI-(SYS|GOO|AIP|RUN|SUG|APL|NTF|LIC|SET)-\d{3}$/';

	/**
	 * Code set cache (codes do not depend on the locale).
	 *
	 * @var array<string,bool>|null
	 */
	private static ?array $codes = null;

	/**
	 * Every catalogue entry, code => entry.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		$none = __( 'No action needed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		return array(
			// LOG-102.
			'AI-SYS-001' => self::e( __( 'BuddyBot is switched off on this site.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`BBAI_DISABLE` true or `bbai_enabled` filter returned false.', __( 'Remove the setting that switches it off.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'g.err.unavailable' ),
			'AI-SYS-002' => self::e( __( 'Your WordPress or PHP version is too old for BuddyBot. The rest of the plugin works normally.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Gate failed: need PHP >= 7.4 and WP >= 6.6 (D-004).', __( 'Ask your host to upgrade PHP or WordPress.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-SYS-003' => self::e( __( 'BuddyBot\'s database tables are missing or out of date.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`db_version` mismatch or table absent.', __( 'Repair tables', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, 'health_issue' ),
			'AI-SYS-004' => self::e( __( 'Scheduled runs aren\'t starting on time.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'WP-Cron late > 36 h or `DISABLE_WP_CRON` without external trigger.', __( 'Use Run now, or ask your host to set up a server cron job.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, 'health_issue', 'e.cron_late' ),
			'AI-SYS-005' => self::e( __( 'The same task is already running.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Run lock held by token `{token}` age `{s}`.', __( 'Wait a minute, then try again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-SYS-006' => self::e( __( 'BuddyBot couldn\'t write its log safely, so detailed file logging was turned off.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'File sink dir not writable/protected.', __( 'Turn off file logging', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, 'health_issue' ),
			'AI-SYS-007' => self::e( __( 'BuddyBot couldn\'t write some log entries. Nothing else is affected.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'DB/file log sink failed `{count}` times today (LOG-021).', __( 'Open Health', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, 'health_issue' ),
			'AI-SYS-008' => self::e( __( 'Too many log entries in one request, so some detail was skipped.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Per-request cap 200 (LOG-041).', $none, 'info' ),
			'AI-SYS-009' => self::e( __( 'The diagnostics file wasn\'t created because private data couldn\'t be removed from it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Redaction re-check changed output.', __( 'Try again. If it keeps happening, copy a single log entry instead.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', true ),
			'AI-SYS-010' => self::e( __( 'BuddyBot is in safe mode because its database needs attention. Nothing changes until it\'s repaired.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Safe mode (03 DAT-102/104).', __( 'Repair tables', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, 'health_issue' ),
			'AI-SYS-011' => self::e( __( 'Too many requests. Wait a moment, then try again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Route rate limit (08 JOB-303).', $none, 'warning', true, '', 'g.err.rate' ),
			'AI-SYS-012' => self::e( __( 'Do this from the WordPress admin screens.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Cookie + nonce required (08 JOB-410).', $none, 'warning' ),
			'AI-SYS-013' => self::e( __( 'This feature isn\'t available in this version.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Reserved route (refine).', $none, 'info' ),
			'AI-SYS-014' => self::e( __( 'You don\'t have permission to do this.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Capability check failed (D-035).', __( 'Ask an administrator', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'g.err.forbidden' ),
			'AI-SYS-015' => self::e( __( 'Confirm this action first.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`confirm:true` missing (08 JOB-412).', $none, 'info' ),
			'AI-SYS-016' => self::e( __( 'Your PHP is missing a security component BuddyBot needs for Google sign-in.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`openssl` extension missing.', __( 'Ask your host to enable OpenSSL', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-SYS-017' => self::e( __( 'Another plugin tried to change who can use BuddyBot, so BuddyBot ignored it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`bbai_capability` filter returned an invalid value; fell back to `manage_options`.', __( 'Check custom code', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-SYS-018' => self::e( __( 'BuddyBot refused to send a request that wasn\'t safe.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`Http_Error` `bad_method`, `bad_url`, `insecure_url`, `forbidden_tools` (NFR-011, NFR-026).', $none, 'error' ),
			'AI-SYS-099' => self::e( __( 'Something went wrong.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Unknown code.', __( 'Open the log', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, '', 'g.err.generic' ),
			'AI-GOO-001' => self::e( __( 'Google isn\'t connected yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'No credential path configured.', __( 'Connect Google', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-GOO-002' => self::e( __( 'Your Google connection expired. Connect again to get fresh search data.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Refresh token invalid_grant / Site Kit not authenticated.', __( 'Reconnect', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, '', 'e.google_auth' ),
			'AI-GOO-003' => self::e( __( 'Google didn\'t allow access to this website\'s data.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '403 on property; account lacks permission.', __( 'Choose a property you own', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, '', 'e.google_perm' ),
			'AI-GOO-004' => self::e( __( 'Google is limiting requests right now. BuddyBot will try again later.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '429 / quotaExceeded; retry-after `{s}`.', $none, 'warning', true, '', 'e.google_quota' ),
			'AI-GOO-005' => self::e( __( 'Search Console has no data for this site yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Empty rows for window (new property or < 3 days).', __( 'Check back in a few days, or upload a Search Console CSV', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-GOO-006' => self::e( __( 'Site Kit isn\'t active, so BuddyBot can\'t use its Google connection.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Site Kit REST route unavailable/403.', __( 'Open Site Kit or use another method', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-GOO-007' => self::e( __( 'This file isn\'t a valid Search Console export.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'CSV header mismatch/size.', __( 'Download the example file', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'e.csv_bad' ),
			'AI-GOO-008' => self::e( __( 'The Google sign-in service didn\'t answer. BuddyBot will try again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Relay timeout/5xx (04 GOO-047).', $none, 'warning', true ),
			'AI-GOO-009' => self::e( __( 'BuddyBot couldn\'t confirm the Google connection. Connect again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Relay state/handoff mismatch.', __( 'Connect again', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-GOO-010' => self::e( __( 'A required Google API is switched off in your Google Cloud project.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'API not enabled (`google_api_disabled`).', __( 'Learn how to turn it on', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-GOO-011' => self::e( __( 'Site Kit changed in a way BuddyBot doesn\'t support yet. It\'s using another method for now.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Site Kit route/shape mismatch (24 h cooldown).', __( 'Use another connection method', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-GOO-012' => self::e( __( 'A security plugin is blocking your site\'s REST API, so BuddyBot can\'t read Site Kit data.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'REST blocked.', __( 'Learn more', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-GOO-013' => self::e( __( 'One-click Google sign-in isn\'t available yet. Use Site Kit, a service account or a CSV file.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Relay not approved (`relay_unavailable`, D-047); the UI normally hides the option.', __( 'Choose another method', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-AIP-001' => self::e( __( 'No AI service connected yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'No provider configured.', __( 'Connect an AI service', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-AIP-002' => self::e( __( 'The AI service refused your key. Check you copied all of it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'HTTP 401/403 authentication.', __( 'Fix connection', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, '', 'e.ai_key' ),
			'AI-AIP-003' => self::e( __( 'Your AI account is out of credit or has reached its spending limit.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '402/insufficient_quota/billing error (provider-specific).', __( 'Open your provider\'s billing page', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', false, '', 'e.ai_quota' ),
			'AI-AIP-004' => self::e( __( 'The AI service is busy. BuddyBot will retry automatically.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '429/5xx, backoff attempt `{n}`.', $none, 'warning', true, '', 'e.ai_rate' ),
			'AI-AIP-005' => self::e( __( 'The AI service answered in a form BuddyBot can\'t use, so it skipped that item.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Validation failed after one repair retry.', __( 'Retry failed items', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true, '', 'e.ai_invalid' ),
			'AI-AIP-006' => self::e( __( 'The AI service stopped before finishing because the answer was too long. BuddyBot split or skipped that item.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`max_tokens`/`length`; split not possible.', __( 'Retry failed items', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true, '', 'e.ai_truncated' ),
			'AI-AIP-007' => self::e( __( 'The AI service declined to answer this item.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'refusal / safety stop.', __( 'Skip this item', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-AIP-008' => self::e( __( 'The model you chose isn\'t available for your key.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '404 model_not_found.', __( 'Choose another model', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-AIP-009' => self::e( __( 'The AI service didn\'t respond in time.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'wp_remote timeout `{s}`.', __( 'Try again', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true, '', 'e.ai_down' ),
			'AI-AIP-010' => self::e( __( 'This item was too long for the AI service, so BuddyBot split it into smaller parts.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`context_too_long` (05).', $none, 'info' ),
			'AI-AIP-011' => self::e( __( 'Your site couldn\'t reach the AI service. It may be a network or security certificate problem.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'DNS/TLS/cURL error `{code}`.', __( 'Ask your host about outgoing HTTPS (TLS 1.2 or newer)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', true ),
			'AI-AIP-012' => self::e( __( 'The WordPress AI connector answered with a model BuddyBot doesn\'t allow.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'WP client model not allow-listed (05).', __( 'Use your own AI connection', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-AIP-013' => self::e( __( 'Another plugin blocked this AI request.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`wp_ai_client_prevent_prompt` (05).', __( 'Check your AI plugins', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-AIP-014' => self::e( __( 'The AI service\'s safety filter blocked this item.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Provider safety block (`filtered`).', __( 'Skip this item', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-AIP-015' => self::e( __( 'The AI service rejected the request, so BuddyBot skipped the item.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`bad_request` / `encode_failed` / `internal` / `not_supported`; see the request id (A-06-10).', __( 'Retry failed items', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-RUN-001' => self::e( __( 'The run stopped because it would go over your spending limit.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Budget guard abort: est `{x}` > cap.', __( 'Raise the limit or run a smaller set of posts', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'e.budget_cap' ),
			'AI-RUN-002' => self::e( __( 'Part of the run failed. The rest finished normally.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Items failed `{n}/{m}`.', __( 'Retry failed items', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-RUN-003' => self::e( __( 'No pages had enough search data to suggest anything useful.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Zero candidates.', __( 'Lower the minimum impressions or wait for more data', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info', false, '', 'e.pending_posts' ),
			'AI-RUN-004' => self::e( __( 'The run is waiting because of your plan\'s limit.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Throttle decision `{window}` (11).', __( 'See plan limits', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-RUN-005' => self::e( __( 'A run was interrupted and has resumed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Stale lock takeover.', $none, 'info' ),
			'AI-RUN-006' => self::e( __( 'Your host stops long requests early, so the run paused.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`host_time_limit` (08 JOB-122/124).', __( 'Open Health', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-RUN-007' => self::e( __( 'Waiting for your AI provider to finish a batch.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Jobs `awaiting_batch` (08 JOB-125).', $none, 'info' ),
			'AI-RUN-008' => self::e( __( 'Finish the data-use step first.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'No consent (`consent_required`, `not_consented`).', __( 'Open setup', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-RUN-009' => self::e( __( 'Another run is already in progress.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`run_active`.', __( 'Open the run', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-RUN-010' => self::e( __( 'No search data source is connected yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`no_data_source`.', __( 'Connect Google or upload a CSV', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-RUN-011' => self::e( __( 'BuddyBot skipped a post that contained instructions aimed at AI.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`injection_suspected` (06 PIP-013).', __( 'Review post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-RUN-012' => self::e( __( 'The run reached your plan\'s limit, so BuddyBot kept the most valuable items.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Throttle trimmed the plan (11).', __( 'See plan limits', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			// WP-21a (H-01): POST /runs without a valid estimate.
			'AI-RUN-013' => self::e( __( 'Get a fresh estimate first. An estimate is valid for 60 minutes and covers one run.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Missing, unknown, expired or other-user `estimate_id` (JOB-051).', __( 'Get a new estimate', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-SUG-001' => self::e( __( 'BuddyBot dropped a suggestion that had no explanation.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Validation: reasoning missing.', $none, 'info' ),
			'AI-SUG-002' => self::e( __( 'BuddyBot dropped a suggestion that referred to text that doesn\'t exist.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Op target hash not issued.', $none, 'info' ),
			'AI-SUG-003' => self::e( __( 'A suggestion was hidden because you discarded the same one before.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Fingerprint matches discard.', __( 'Review discarded suggestions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-SUG-004' => self::e( __( 'BuddyBot dropped a new-article suggestion because an existing post already covers it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Similarity >= threshold.', $none, 'info' ),
			'AI-SUG-005' => self::e( __( 'BuddyBot didn\'t propose a web-address change because redirects wouldn\'t work with your permalink settings.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Permalink lacks %postname%.', $none, 'info' ),
			'AI-SUG-006' => self::e( __( 'BuddyBot dropped a suggestion with unsafe markup.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Validator rejected `<script>/<svg>`.', $none, 'warning' ),
			'AI-SUG-010' => self::e( __( 'You\'ve used all retries for this suggestion.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'regen_count >= 2.', __( 'Discard it and wait for new suggestions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-SUG-011' => self::e( __( 'BuddyBot dropped a new-article suggestion that was too close to an existing post.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Differentiation gate `duplicate_topic` (06b PIP-131).', $none, 'info' ),
			'AI-SUG-012' => self::e( __( 'This page uses a page builder, so BuddyBot gives you text to copy instead of editing the layout.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`builder_managed` (06 PIP-200).', $none, 'info' ),
			'AI-SUG-013' => self::e( __( 'This kind of change can\'t be applied yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Op without an executor (`unsupported_op`, D-109).', __( 'Apply it by hand or discard it', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-SUG-014' => self::e( __( 'New-article suggestions are paused until you review the AI drafts already waiting.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Open AI drafts at or above `bbai_max_open_ai_drafts` (07 SUG-061); plan run gets 0 new posts.', __( 'Review or delete the waiting AI drafts', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			// WP-16c additions: fixed results caution (SUG-171, shown by WP-19).
			'AI-SUG-015' => self::e( __( 'Search results change for many reasons. This compares before and after. It doesn\'t prove the change caused it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Fixed caution next to every measured outcome (SUG-171); no causal claim.', $none, 'info' ),
			'AI-SUG-016' => self::e( __( 'BuddyBot skipped a new-article suggestion on a health, money, legal or safety topic. You can allow these in Settings.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Plan item new_post dropped (`sensitive_new_post_blocked`, SUG-178); NewPostCreator also refuses it (AI-APL-003, reason sensitive_topic) unless `allow_sensitive_new_posts` is on.', $none, 'info' ),
			'AI-APL-001' => self::e( __( 'You don\'t have permission to change this post.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`edit_post` denied.', __( 'Ask an editor or administrator', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-002' => self::e( __( 'This suggestion was already handled.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'State not accept-able.', __( 'Refresh the list', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-APL-003' => self::e( __( 'The post was deleted or moved to trash.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Post missing/trash.', __( 'Discard the suggestion', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-004' => self::e( __( 'Someone is editing this post right now. Try again when they\'re done.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`wp_check_post_lock` returned user `{id}`.', __( 'Try again later', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-APL-005' => self::e( __( 'Another change to this post is in progress.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Apply lock held.', __( 'Try again in a minute', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-APL-006' => self::e( __( 'Fill in the highlighted fields first.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Required `needs_input` empty / token remains.', __( 'Fill in the fields', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-APL-007' => self::e( __( 'This change needs another change you didn\'t select.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'depends_on not satisfied.', __( 'Select the linked change', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-APL-008' => self::e( __( 'The post changed after this suggestion was made.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Base hash mismatch on title/excerpt ops.', __( 'Regenerate for the current post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'e.stale' ),
			'AI-APL-009' => self::e( __( 'The paragraph this suggestion edits has changed. Nothing was saved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Hash conflict on ops `{op_ids}`.', __( 'Regenerate for the current post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', false, '', 'e.stale' ),
			'AI-APL-010' => self::e( __( 'BuddyBot matched a change to its paragraph after the paragraph moved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Op relocated by unique block hash (07 SUG-052 step 6).', $none, 'info' ),
			'AI-APL-011' => self::e( __( 'Saved, but WordPress cleaned some formatting for safety.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'kses altered content (warning).', __( 'Check the post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-012' => self::e( __( 'Something failed while undoing. Check this post.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Rollback failure; revision `{id}`.', __( 'Open revisions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			'AI-APL-013' => self::e( __( 'This change can\'t be undone automatically because the post was edited afterwards.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Undo refused, `applied_hash` mismatch (07 SUG-054).', __( 'Open revisions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-014' => self::e( __( 'Saved. The page cache couldn\'t be cleared automatically.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Cache purger failed `{id}` (07 SUG-172).', __( 'Clear your cache', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-020' => self::e( __( 'The new article was saved as a draft and not published.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Status coerced to draft.', $none, 'info' ),
			'AI-APL-021' => self::e( __( 'The new article couldn\'t be created.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`wp_insert_post` WP_Error `{code}`.', __( 'Try again', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error', true ),
			'AI-APL-022' => self::e( __( 'Undo isn\'t available for this change any more.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Undo window passed.', __( 'Open revisions', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-APL-023' => self::e( __( 'The content was restored, but the SEO fields weren\'t, because your SEO plugin changed after the change was applied.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Undo skipped SEO meta: adapter id changed (warning seo_adapter_changed).', __( 'Check the SEO fields', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-024' => self::e( __( 'This suggestion can\'t add alt text to this image.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Alt op refused: not an image attachment used in the post, no edit_post, or bad value.', __( 'Edit the image in the media library', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-025' => self::e( __( 'An SEO field couldn\'t be saved. Copy it into your SEO plugin.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'SEO adapter set() returned false (seo_failed).', __( 'Copy the text', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-026' => self::e( __( 'BuddyBot ignored an SEO add-on that doesn\'t fit.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'bbai_seo_adapters returned an object not implementing SeoAdapter.', $none, 'info' ),
			// WP-16c additions (SUG-172).
			'AI-APL-027' => self::e( __( 'If your site uses a page cache or CDN, it may show the old version for a while.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'No built-in page-cache purger matched after apply/undo (result `cache_note`).', __( 'Clear your cache', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-APL-028' => self::e( __( 'The page cache couldn\'t be cleared for this post. Clear it yourself if visitors still see the old version.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'A `bbai_cache_purgers` purger returned false or threw (warning `cache_purge_failed`); the apply/undo result is unchanged.', __( 'Clear your cache', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-APL-029' => self::e( __( 'You\'ve applied many AI changes today. Review each one carefully to protect your rankings.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'ApplyRateNote: more than `bbai_apply_soft_cap` (25) edits or 5 new drafts applied site-wide in 24 hours (SUG-177). Never blocks.', $none, 'info' ),
			'AI-NTF-001' => self::e( __( 'An email couldn\'t be sent from this site.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'wp_mail false / wp_mail_failed.', __( 'Send a test email', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-NTF-002' => self::e( __( 'BuddyBot combined some emails to avoid sending too many.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Weekly cap reached.', $none, 'info' ),
			'AI-NTF-003' => self::e( __( 'A webhook message couldn\'t be delivered.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Webhook POST failed (transport error or non-2xx); not retried.', $none, 'warning' ),
			'AI-LIC-001' => self::e( __( 'You\'ve used your plan\'s allowance for this period. New suggestions resume on {date}. Everything already created stays available to review.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Entitlements throttle (11).', __( 'See plan limits', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-LIC-002' => self::e( __( 'BuddyBot couldn\'t check your licence just now. It\'s using your last known plan.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Freemius unreachable; cached plan used.', __( 'Open account', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning', true ),
			'AI-LIC-003' => self::e( __( 'Your trial has ended. BuddyBot continues with the free plan.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Trial expiry.', __( 'Compare plans', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-LIC-004' => self::e( __( 'This feature is part of a paid plan.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`can()` false for premium-only feature (only shown on the Plans screen, never as a disabled control).', __( 'Compare plans', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'info' ),
			'AI-SET-001' => self::e( __( 'A setting wasn\'t saved because the value isn\'t valid.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Validation failure `{field}`.', __( 'Review the field', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-SET-003' => self::e( __( 'A chosen author no longer exists or can\'t write posts.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'AuthorResolver skipped id.', __( 'Choose another author', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			// WP-05 additions (D-071(6)).
			'AI-SET-004' => self::e( __( 'The key couldn\'t be saved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`Secret_Result` `empty`, `too_long`, `unknown_id`, `write_failed`.', __( 'Check the key, then try again', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'warning' ),
			'AI-SET-005' => self::e( __( 'This key is set in wp-config.php and can\'t be changed here.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`Secret_Result` `constant`.', $none, 'info' ),
			'AI-SET-006' => self::e( __( 'Your server can\'t encrypt stored keys. Define the key in wp-config.php instead.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), '`Secret_Result` `cannot_encrypt` (AIP-073).', __( 'Learn how', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'error' ),
			// WP-08 additions (D-086(3)): security events for AI key changes.
			'AI-SET-007' => self::e( __( 'AI key saved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Security event `ai_key_saved` (REST save with a key).', $none, 'info' ),
			'AI-SET-008' => self::e( __( 'AI key removed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Security event `ai_key_deleted` (REST delete).', $none, 'info' ),
			'AI-SET-009' => self::e( __( 'Google service account saved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Security event `google_sa_saved` (REST save of the service-account JSON, D-091).', $none, 'info' ),
			'AI-SET-010' => self::e( __( 'Google service account removed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), 'Security event `google_sa_deleted` (REST delete, D-091).', $none, 'info' ),
		);
	}

	/**
	 * Entry for a code; unknown codes give the UNKNOWN entry (the caller logs AI-SYS-099 once, LOG-101).
	 *
	 * @param string $code Catalogue code.
	 * @return array Entry plus 'code'.
	 */
	public static function get( string $code ): array {
		$all  = self::all();
		$code = isset( $all[ $code ] ) ? $code : self::UNKNOWN;
		return array( 'code' => $code ) + $all[ $code ];
	}

	/**
	 * Internal / REST code (without the `bbai_` prefix) => catalogue code (LOG-104).
	 * Rows with two targets map to the first; callers pass the specific code directly (A-05-6).
	 *
	 * @return array<string,string>
	 */
	public static function map(): array {
		return array(
			// LOG-104.
			'module_disabled'           => 'AI-SYS-001',
			'safe_mode'                 => 'AI-SYS-010',
			'forbidden'                 => 'AI-SYS-014',
			'forbidden_post'            => 'AI-SYS-014',
			'cookie_required'           => 'AI-SYS-012',
			'consent_required'          => 'AI-RUN-008',
			'not_consented'             => 'AI-RUN-008',
			'no_provider'               => 'AI-AIP-001',
			'not_configured'            => 'AI-AIP-001',
			'no_data_source'            => 'AI-RUN-010',
			'entitlement_required'      => 'AI-LIC-004',
			'throttled'                 => 'AI-LIC-001',
			'invalid_param'             => 'AI-SET-001',
			'not_found'                 => 'AI-APL-002',
			'invalid_transition'        => 'AI-APL-002',
			'run_active'                => 'AI-RUN-009',
			'run_not_active'            => 'AI-RUN-009',
			'locked'                    => 'AI-SYS-005',
			'rate_limited'              => 'AI-SYS-011',
			'budget_exceeded'           => 'AI-RUN-001',
			'estimate_required'         => 'AI-RUN-013',
			'price_unknown'             => 'AI-RUN-001',
			'circuit_open'              => 'AI-AIP-004',
			'rate_limit'                => 'AI-AIP-004',
			'overloaded'                => 'AI-AIP-004',
			'stale_suggestion'          => 'AI-APL-008',
			'post_locked'               => 'AI-APL-004',
			'missing_input'             => 'AI-APL-006',
			'no_op_accepted'            => 'AI-APL-006',
			'revisions_disabled'        => 'AI-APL-011',
			'confirm_required'          => 'AI-SYS-015',
			'undo_expired'              => 'AI-APL-022',
			'post_changed_since_apply'  => 'AI-APL-013',
			'seo_adapter_changed'       => 'AI-APL-023',
			'alt_not_allowed'           => 'AI-APL-024',
			'seo_failed'                => 'AI-APL-025',
			'cache_note'                => 'AI-APL-027',
			'cache_purge_failed'        => 'AI-APL-028',
			'outcome_caution'           => 'AI-SUG-015',
			'sensitive_new_post'        => 'AI-SUG-016', // WP-16d: plan skip_reason sensitive_new_post_blocked.
			'apply_rate_note'           => 'AI-APL-029',
			'builder_manual_task'       => 'AI-SUG-012',
			'op_not_allowed'            => 'AI-APL-003',
			'product_fact'              => 'AI-APL-003',
			'sensitive_topic'           => 'AI-APL-003',
			'regen_limit'               => 'AI-SUG-010',
			'apply_failed'              => 'AI-APL-012',
			'provider_error'            => 'AI-SYS-099',
			'bad_request'               => 'AI-AIP-015',
			'internal'                  => 'AI-AIP-015',
			'encode_failed'             => 'AI-AIP-015',
			'provider_auth'             => 'AI-AIP-002',
			'auth'                      => 'AI-AIP-002',
			'spend_cap'                 => 'AI-AIP-003',
			'timeout'                   => 'AI-AIP-009',
			'network'                   => 'AI-AIP-011',
			'context_too_long'          => 'AI-AIP-010',
			'model_unavailable'         => 'AI-AIP-008',
			'model_not_allowed'         => 'AI-AIP-012',
			'refusal'                   => 'AI-AIP-007',
			'filtered'                  => 'AI-AIP-014',
			'truncated'                 => 'AI-AIP-006',
			'json_invalid'              => 'AI-AIP-005',
			'validation_failed'         => 'AI-AIP-005',
			'blocked'                   => 'AI-AIP-013',
			'not_supported'             => 'AI-AIP-015',
			'not_available'             => 'AI-SYS-013',
			'host_time_limit'           => 'AI-RUN-006',
			'google_unavailable'        => 'AI-GOO-006',
			'sitekit_permission'        => 'AI-GOO-006',
			'sitekit_incompatible'      => 'AI-GOO-011',
			'rest_blocked'              => 'AI-GOO-012',
			'google_auth'               => 'AI-GOO-002',
			'google_invalid_grant'      => 'AI-GOO-002',
			'google_forbidden'          => 'AI-GOO-003',
			'google_rate_limit'         => 'AI-GOO-004',
			'google_server'             => 'AI-GOO-004',
			'google_api_disabled'       => 'AI-GOO-010',
			'sa_invalid'                => 'AI-GOO-007',
			'csv_invalid'               => 'AI-GOO-007',
			'file_too_large'            => 'AI-GOO-007',
			'no_data'                   => 'AI-GOO-005',
			'google_not_supported'      => 'AI-SYS-099', // WP-09 A-09-12: source cannot serve the method; fallback taken.
			'google_internal'           => 'AI-GOO-006', // WP-09 A-09-12: unexpected throwable caught at the source boundary.
			'google_sa_saved'           => 'AI-SET-009', // WP-09 security event (D-091).
			'google_sa_deleted'         => 'AI-SET-010', // WP-09 security event (D-091).
			'fetch_locked'              => 'AI-SYS-005', // WP-10: another fetch holds the lock.
			'retry_later'               => 'AI-GOO-004', // WP-10: GOO-084 backoff exhausted; step re-queued.
			'mapping_failed'            => 'AI-SYS-099', // WP-10: URL could not be resolved; no SRS 10 code yet.
			'signal_skipped'            => 'AI-GOO-005', // WP-10: a detector lacks data (GOO-093 skipped:<reason>).
			'relay_unreachable'         => 'AI-GOO-008',
			'relay_unavailable'         => 'AI-GOO-013',
			'relay_state_mismatch'      => 'AI-GOO-009',
			'openssl_missing'           => 'AI-SYS-016',
			'target_hash_unknown'       => 'AI-SUG-002', // WP-14: op target hash not issued (PIP-111).
			'disallowed_markup'         => 'AI-SUG-006', // WP-14: generated HTML outside the allow-list (PIP-112).
			'duplicate_topic'           => 'AI-SUG-011', // WP-14: differentiation gate (PIP-131).
			'reasoning_missing'         => 'AI-SUG-001', // WP-14: no usable reasoning (PIP-160).
			'builder_managed'           => 'AI-SUG-012', // WP-14: page-builder post gets a manual task (PIP-200).
			'reasoning_invalid'         => 'AI-SUG-001', // WP-15a: reasoning gate (SUG-005).
			'conflict'                  => 'AI-APL-009', // WP-15a: op hash conflict, all-or-nothing (SUG-052).
			'unsupported_op'            => 'AI-SUG-013', // WP-15a/D-109: op without an executor in v1 (A-15-5).
			'apply_forbidden'           => 'AI-APL-001', // WP-15b: approval-only checks (user, bbai_review, edit_post, not cron/CLI).
			'already_applied'           => 'AI-APL-002', // WP-15b: double accept (SUG-063).
			'post_unavailable'          => 'AI-APL-003', // WP-15b: post missing, trashed, unsupported type or builder-managed.
			'apply_locked'              => 'AI-APL-005', // WP-15b: apply lock held.
			'depends_missing'           => 'AI-APL-007', // WP-15b: depends_on not accepted.
			'rollback_failed'           => 'AI-APL-012', // WP-15b: rollback after a failed write failed.
			'insert_failed'             => 'AI-APL-021', // WP-16a: wp_insert_post failed, nothing created.
			// Core REST code used by module routes.
			'rest_forbidden'            => 'AI-SYS-014',
			'rest_not_logged_in'        => 'AI-SYS-014', // WP-17a: BaseController::guard() step 2 (401).
			'redaction_failed'          => 'AI-SYS-009', // WP-17c: diagnostics bundle refused.
			// WP-05 internal codes (08 section 5.4 "Internal codes").
			'bad_method'                => 'AI-SYS-018',
			'bad_url'                   => 'AI-SYS-018',
			'insecure_url'              => 'AI-SYS-018',
			'forbidden_tools'           => 'AI-SYS-018',
			'transport'                 => 'AI-AIP-011',
			'missing'                   => 'AI-RUN-008',
			'stale_version'             => 'AI-RUN-008',
			'provider_not_consented'    => 'AI-RUN-008',
			'scope_not_consented'       => 'AI-RUN-008',
			'payload_level_exceeded'    => 'AI-RUN-008',
			'consent_blocked'           => 'AI-RUN-008',
			'capability_filter_invalid' => 'AI-SYS-017',
			'empty'                     => 'AI-SET-004',
			'too_long'                  => 'AI-SET-004',
			'unknown_id'                => 'AI-SET-004',
			'write_failed'              => 'AI-SET-004',
			'constant'                  => 'AI-SET-005',
			'cannot_encrypt'            => 'AI-SET-006',
			// WP-07 security events (key saved / deleted, provider id only); SRS 10 has no dedicated code yet.
			'ai_key_saved'              => 'AI-SET-007',
			'ai_key_deleted'            => 'AI-SET-008',
			'tables_missing'            => 'AI-SYS-003',
			'migration_failed'          => 'AI-SYS-010',
			'log_sink_failed'           => 'AI-SYS-007',
			'log_volume_exceeded'       => 'AI-SYS-008',
			// WP-11 licensing: invalid filtered plan config (no SRS code); licence client absent or failing.
			'plan_config_invalid'       => 'AI-SYS-099',
			'license_unavailable'       => 'AI-LIC-002',
		);
	}

	/**
	 * Any code (REST with or without `bbai_`, internal, or AI-*) to its catalogue code.
	 *
	 * @param string $code Code.
	 * @return string Catalogue code, or UNKNOWN.
	 */
	public static function for_code( string $code ): string {
		if ( self::is_catalogue_code( $code ) ) {
			return self::exists( $code ) ? $code : self::UNKNOWN;
		}
		if ( 0 === strpos( $code, 'bbai_' ) ) {
			$code = substr( $code, 5 );
		}
		$map = self::map();
		return isset( $map[ $code ] ) ? $map[ $code ] : self::UNKNOWN;
	}

	/**
	 * Whether a string has the catalogue code format.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_catalogue_code( string $code ): bool {
		return 1 === preg_match( self::PATTERN, $code );
	}

	/**
	 * Whether a catalogue code exists (format and entry).
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function exists( string $code ): bool {
		if ( ! self::is_catalogue_code( $code ) ) {
			return false;
		}
		if ( null === self::$codes ) {
			self::$codes = array_fill_keys( array_keys( self::all() ), true );
		}
		return isset( self::$codes[ $code ] );
	}

	/**
	 * Whether an internal/REST code (with or without `bbai_`) is in map().
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_mapped( string $code ): bool {
		if ( 0 === strpos( $code, 'bbai_' ) ) {
			$code = substr( $code, 5 );
		}
		return array_key_exists( $code, self::map() );
	}

	/**
	 * Builds one entry.
	 *
	 * @param string $admin     Translated admin message.
	 * @param string $developer Technical detail (English).
	 * @param string $fix       Translated fix action.
	 * @param string $severity  error|warning|info.
	 * @param bool   $retryable Retryable.
	 * @param string $notify    Notice class or ''.
	 * @param string $ui_key    09b key or ''.
	 * @return array
	 */
	private static function e( string $admin, string $developer, string $fix, string $severity, bool $retryable = false, string $notify = '', string $ui_key = '' ): array {
		return array(
			'admin_message'    => $admin,
			'developer_detail' => $developer,
			'fix_action'       => $fix,
			'severity'         => $severity,
			'retryable'        => $retryable,
			'notify'           => $notify,
			'ui_key'           => $ui_key,
		);
	}
}
