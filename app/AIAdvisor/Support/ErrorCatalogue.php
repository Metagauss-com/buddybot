<?php
/**
 * Plain-language error catalogue and code map (SRS 10 LOG-100..104).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Support;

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
		$none = __( 'No action needed.', 'download-plugin' );
		return array(
			// LOG-102.
			'AI-SYS-001' => self::e( __( 'AI Content Automator is switched off on this site.', 'download-plugin' ), '`DPWAP_AI_DISABLE` true or `dpwap_ai_enabled` filter returned false.', __( 'Remove the setting that disables it.', 'download-plugin' ), 'warning', false, '', 'g.err.unavailable' ),
			'AI-SYS-002' => self::e( __( 'Your WordPress or PHP version is too old for AI Content Automator. The rest of the plugin works normally.', 'download-plugin' ), 'Gate failed: need PHP >= 7.4 and WP >= 6.6 (D-004).', __( 'Ask your host to upgrade PHP or WordPress.', 'download-plugin' ), 'warning' ),
			'AI-SYS-003' => self::e( __( 'The automator\'s database tables are missing or out of date.', 'download-plugin' ), '`db_version` mismatch or table absent.', __( 'Repair tables', 'download-plugin' ), 'error', false, 'health_issue' ),
			'AI-SYS-004' => self::e( __( 'Scheduled checks are not running on time.', 'download-plugin' ), 'WP-Cron late > 36 h or `DISABLE_WP_CRON` without external trigger.', __( 'Use the Run now button or ask your host for a real cron job.', 'download-plugin' ), 'warning', false, 'health_issue', 'e.cron_late' ),
			'AI-SYS-005' => self::e( __( 'Another check of the same kind is already running.', 'download-plugin' ), 'Run lock held by token `{token}` age `{s}`.', __( 'Wait a minute and try again.', 'download-plugin' ), 'warning', true ),
			'AI-SYS-006' => self::e( __( 'The site could not write its log safely, so detailed file logging was turned off.', 'download-plugin' ), 'File sink dir not writable/protected.', __( 'Turn off file logging', 'download-plugin' ), 'warning', false, 'health_issue' ),
			'AI-SYS-007' => self::e( __( 'The automator could not write some log entries. Nothing else is affected.', 'download-plugin' ), 'DB/file log sink failed `{count}` times today (LOG-021).', __( 'Open health tab', 'download-plugin' ), 'warning', false, 'health_issue' ),
			'AI-SYS-008' => self::e( __( 'Too many log entries in one request; extra detail was skipped.', 'download-plugin' ), 'Per-request cap 200 (LOG-041).', $none, 'info' ),
			'AI-SYS-009' => self::e( __( 'The diagnostics file was not created because it could not be cleaned of private data.', 'download-plugin' ), 'Redaction re-check changed output.', __( 'Try again. If it repeats, copy a single log entry instead.', 'download-plugin' ), 'error', true ),
			'AI-SYS-010' => self::e( __( 'The automator is in safe mode because its database needs attention. Nothing is changed until it is repaired.', 'download-plugin' ), 'Safe mode (03 DAT-102/104).', __( 'Repair tables', 'download-plugin' ), 'error', false, 'health_issue' ),
			'AI-SYS-011' => self::e( __( 'Too many requests in a short time. Please wait a moment.', 'download-plugin' ), 'Route rate limit (08 JOB-303).', $none, 'warning', true, '', 'g.err.rate' ),
			'AI-SYS-012' => self::e( __( 'This action must be done from the WordPress admin screens.', 'download-plugin' ), 'Cookie + nonce required (08 JOB-410).', $none, 'warning' ),
			'AI-SYS-013' => self::e( __( 'This feature is not available in this version.', 'download-plugin' ), 'Reserved route (refine).', $none, 'info' ),
			'AI-SYS-014' => self::e( __( 'You do not have permission to do this.', 'download-plugin' ), 'Capability check failed (D-035).', __( 'Ask an administrator', 'download-plugin' ), 'warning', false, '', 'g.err.forbidden' ),
			'AI-SYS-015' => self::e( __( 'Please confirm this action first.', 'download-plugin' ), '`confirm:true` missing (08 JOB-412).', $none, 'info' ),
			'AI-SYS-016' => self::e( __( 'Your PHP is missing a security component the automator needs for Google sign-in.', 'download-plugin' ), '`openssl` extension missing.', __( 'Ask your host to enable OpenSSL', 'download-plugin' ), 'error' ),
			'AI-SYS-017' => self::e( __( 'A setting from another plugin tried to change who can use the automator and was ignored.', 'download-plugin' ), '`dpwap_ai_capability` filter returned an invalid value; fell back to `manage_options`.', __( 'Check custom code', 'download-plugin' ), 'warning' ),
			'AI-SYS-018' => self::e( __( 'The automator refused to send a request that was not safe.', 'download-plugin' ), '`Http_Error` `bad_method`, `bad_url`, `insecure_url`, `forbidden_tools` (NFR-011, NFR-026).', $none, 'error' ),
			'AI-SYS-099' => self::e( __( 'Something went wrong.', 'download-plugin' ), 'Unknown code.', __( 'Open the log', 'download-plugin' ), 'error', false, '', 'g.err.generic' ),
			'AI-GOO-001' => self::e( __( 'Google has not been connected yet.', 'download-plugin' ), 'No credential path configured.', __( 'Connect Google', 'download-plugin' ), 'info' ),
			'AI-GOO-002' => self::e( __( 'Your Google connection expired. Connect it again to get fresh search data.', 'download-plugin' ), 'Refresh token invalid_grant / Site Kit not authenticated.', __( 'Reconnect', 'download-plugin' ), 'error', false, '', 'e.google_auth' ),
			'AI-GOO-003' => self::e( __( 'Google did not allow access to this website\'s data.', 'download-plugin' ), '403 on property; account lacks permission.', __( 'Pick a property you own', 'download-plugin' ), 'error', false, '', 'e.google_perm' ),
			'AI-GOO-004' => self::e( __( 'Google is limiting requests right now. We will try again later.', 'download-plugin' ), '429 / quotaExceeded; retry-after `{s}`.', $none, 'warning', true, '', 'e.google_quota' ),
			'AI-GOO-005' => self::e( __( 'Search Console has no data for this site yet.', 'download-plugin' ), 'Empty rows for window (new property or < 3 days).', __( 'Check back in a few days or upload a Search Console CSV', 'download-plugin' ), 'info' ),
			'AI-GOO-006' => self::e( __( 'Site Kit is not active, so we cannot reuse its Google connection.', 'download-plugin' ), 'Site Kit REST route unavailable/403.', __( 'Open Site Kit or use another connection method', 'download-plugin' ), 'warning' ),
			'AI-GOO-007' => self::e( __( 'The uploaded file is not a valid Search Console export.', 'download-plugin' ), 'CSV header mismatch/size.', __( 'Download the example file', 'download-plugin' ), 'warning', false, '', 'e.csv_bad' ),
			'AI-GOO-008' => self::e( __( 'Our Google sign-in service did not answer. We will try again.', 'download-plugin' ), 'Relay timeout/5xx (04 GOO-047).', $none, 'warning', true ),
			'AI-GOO-009' => self::e( __( 'The Google connection could not be confirmed. Please connect again.', 'download-plugin' ), 'Relay state/handoff mismatch.', __( 'Connect again', 'download-plugin' ), 'error' ),
			'AI-GOO-010' => self::e( __( 'A required Google API is switched off in your Google Cloud project.', 'download-plugin' ), 'API not enabled (`google_api_disabled`).', __( 'Show me how to turn it on', 'download-plugin' ), 'error' ),
			'AI-GOO-011' => self::e( __( 'Site Kit changed in a way the automator does not understand yet. Using another method for now.', 'download-plugin' ), 'Site Kit route/shape mismatch (24 h cooldown).', __( 'Use another connection method', 'download-plugin' ), 'warning' ),
			'AI-GOO-012' => self::e( __( 'A security plugin is blocking the site\'s own REST API, so Site Kit data cannot be read.', 'download-plugin' ), 'REST blocked.', __( 'Learn more', 'download-plugin' ), 'warning' ),
			'AI-GOO-013' => self::e( __( 'One-click Google sign-in is not available yet. Use Site Kit, a service account or a CSV file.', 'download-plugin' ), 'Relay not approved (`relay_unavailable`, D-047); the UI normally hides the option.', __( 'Choose another method', 'download-plugin' ), 'info' ),
			'AI-AIP-001' => self::e( __( 'No AI service is connected yet.', 'download-plugin' ), 'No provider configured.', __( 'Connect an AI service', 'download-plugin' ), 'info' ),
			'AI-AIP-002' => self::e( __( 'The AI service refused your key. Check it was copied completely.', 'download-plugin' ), 'HTTP 401/403 authentication.', __( 'Fix AI connection', 'download-plugin' ), 'error', false, '', 'e.ai_key' ),
			'AI-AIP-003' => self::e( __( 'Your AI account has run out of credit or hit its spending limit.', 'download-plugin' ), '402/insufficient_quota/billing error (provider-specific).', __( 'Open your provider\'s billing page', 'download-plugin' ), 'error', false, '', 'e.ai_quota' ),
			'AI-AIP-004' => self::e( __( 'The AI service is busy. We will retry automatically.', 'download-plugin' ), '429/5xx, backoff attempt `{n}`.', $none, 'warning', true, '', 'e.ai_rate' ),
			'AI-AIP-005' => self::e( __( 'The AI service answered, but not in a form we can use. That item was skipped.', 'download-plugin' ), 'Validation failed after one repair retry.', __( 'Retry failed items', 'download-plugin' ), 'warning', true, '', 'e.ai_invalid' ),
			'AI-AIP-006' => self::e( __( 'The AI service stopped before finishing (answer too long). That item was split or skipped.', 'download-plugin' ), '`max_tokens`/`length`; split not possible.', __( 'Retry failed items', 'download-plugin' ), 'warning', true, '', 'e.ai_truncated' ),
			'AI-AIP-007' => self::e( __( 'The AI service declined to answer this item.', 'download-plugin' ), 'refusal / safety stop.', __( 'Skip this item', 'download-plugin' ), 'warning' ),
			'AI-AIP-008' => self::e( __( 'The model you selected is not available for your key.', 'download-plugin' ), '404 model_not_found.', __( 'Choose another model', 'download-plugin' ), 'error' ),
			'AI-AIP-009' => self::e( __( 'The AI service did not respond in time.', 'download-plugin' ), 'wp_remote timeout `{s}`.', __( 'Try again', 'download-plugin' ), 'warning', true, '', 'e.ai_down' ),
			'AI-AIP-010' => self::e( __( 'This item was too long for the AI service. It was split into smaller parts.', 'download-plugin' ), '`context_too_long` (05).', $none, 'info' ),
			'AI-AIP-011' => self::e( __( 'The site could not reach the AI service (network or security certificate problem).', 'download-plugin' ), 'DNS/TLS/cURL error `{code}`.', __( 'Ask your host about outgoing HTTPS (TLS 1.2+)', 'download-plugin' ), 'error', true ),
			'AI-AIP-012' => self::e( __( 'The WordPress AI connector answered with a model the automator does not allow.', 'download-plugin' ), 'WP client model not allow-listed (05).', __( 'Use your own AI connection', 'download-plugin' ), 'error' ),
			'AI-AIP-013' => self::e( __( 'Another plugin blocked this AI request.', 'download-plugin' ), '`wp_ai_client_prevent_prompt` (05).', __( 'Check your AI plugins', 'download-plugin' ), 'warning' ),
			'AI-AIP-014' => self::e( __( 'The AI service\'s safety filter blocked this item.', 'download-plugin' ), 'Provider safety block (`filtered`).', __( 'Skip this item', 'download-plugin' ), 'warning' ),
			'AI-AIP-015' => self::e( __( 'The AI service rejected the request. The item was skipped.', 'download-plugin' ), '`bad_request` / `encode_failed` / `internal` / `not_supported`; see the request id (A-06-10).', __( 'Retry failed items', 'download-plugin' ), 'warning' ),
			'AI-RUN-001' => self::e( __( 'The run stopped because it would go over your spending limit.', 'download-plugin' ), 'Budget guard abort: est `{x}` > cap.', __( 'Raise the cap or run a smaller check', 'download-plugin' ), 'warning', false, '', 'e.budget_cap' ),
			'AI-RUN-002' => self::e( __( 'Part of the run failed. The rest finished normally.', 'download-plugin' ), 'Items failed `{n}/{m}`.', __( 'Retry failed items', 'download-plugin' ), 'warning', true ),
			'AI-RUN-003' => self::e( __( 'No pages had enough search data to suggest anything useful.', 'download-plugin' ), 'Zero candidates.', __( 'Lower the minimum impressions or wait for more data', 'download-plugin' ), 'info', false, '', 'e.pending_posts' ),
			'AI-RUN-004' => self::e( __( 'The run was deferred to respect your plan\'s allowance.', 'download-plugin' ), 'Throttle decision `{window}` (11).', __( 'See plan limits', 'download-plugin' ), 'info' ),
			'AI-RUN-005' => self::e( __( 'A run was interrupted and was resumed.', 'download-plugin' ), 'Stale lock takeover.', $none, 'info' ),
			'AI-RUN-006' => self::e( __( 'Your host stops long requests early, so the run paused.', 'download-plugin' ), '`host_time_limit` (08 JOB-122/124).', __( 'Open health tab', 'download-plugin' ), 'warning', true ),
			'AI-RUN-007' => self::e( __( 'Waiting for your AI provider to finish a batch.', 'download-plugin' ), 'Jobs `awaiting_batch` (08 JOB-125).', $none, 'info' ),
			'AI-RUN-008' => self::e( __( 'Please finish the data-use step first.', 'download-plugin' ), 'No consent (`consent_required`, `not_consented`).', __( 'Open setup', 'download-plugin' ), 'warning' ),
			'AI-RUN-009' => self::e( __( 'Another run is already in progress.', 'download-plugin' ), '`run_active`.', __( 'Open the running check', 'download-plugin' ), 'info' ),
			'AI-RUN-010' => self::e( __( 'No search data source is connected yet.', 'download-plugin' ), '`no_data_source`.', __( 'Connect Google or upload a CSV', 'download-plugin' ), 'info' ),
			'AI-RUN-011' => self::e( __( 'A post was skipped because it contained instructions aimed at AI.', 'download-plugin' ), '`injection_suspected` (06 PIP-013).', __( 'Review post', 'download-plugin' ), 'warning' ),
			'AI-RUN-012' => self::e( __( 'Your plan\'s allowance for this run was reached; the most valuable items were kept.', 'download-plugin' ), 'Throttle trimmed the plan (11).', __( 'See plan limits', 'download-plugin' ), 'info' ),
			'AI-SUG-001' => self::e( __( 'A suggestion was dropped because it had no explanation.', 'download-plugin' ), 'Validation: reasoning missing.', $none, 'info' ),
			'AI-SUG-002' => self::e( __( 'A suggestion was dropped because it referred to text that does not exist.', 'download-plugin' ), 'Op target hash not issued.', $none, 'info' ),
			'AI-SUG-003' => self::e( __( 'A suggestion was hidden because you rejected the same idea before.', 'download-plugin' ), 'Fingerprint matches discard.', __( 'Review discarded ideas', 'download-plugin' ), 'info' ),
			'AI-SUG-004' => self::e( __( 'A new-article idea was dropped because an existing post already covers it.', 'download-plugin' ), 'Similarity >= threshold.', $none, 'info' ),
			'AI-SUG-005' => self::e( __( 'A web-address change was not proposed because redirects would not work with your permalink settings.', 'download-plugin' ), 'Permalink lacks %postname%.', $none, 'info' ),
			'AI-SUG-006' => self::e( __( 'A suggestion with unsafe markup was dropped.', 'download-plugin' ), 'Validator rejected `<script>/<svg>`.', $none, 'warning' ),
			'AI-SUG-010' => self::e( __( 'You have used all retries for this suggestion.', 'download-plugin' ), 'regen_count >= 2.', __( 'Discard and wait for new ideas', 'download-plugin' ), 'info' ),
			'AI-SUG-011' => self::e( __( 'A new-article idea was dropped because it was too close to an existing post.', 'download-plugin' ), 'Differentiation gate `duplicate_topic` (06b PIP-131).', $none, 'info' ),
			'AI-SUG-012' => self::e( __( 'This page is built with a page builder, so the automator gives copy-ready text instead of editing the layout.', 'download-plugin' ), '`builder_managed` (06 PIP-200).', $none, 'info' ),
			'AI-APL-001' => self::e( __( 'You do not have permission to change this post.', 'download-plugin' ), '`edit_post` denied.', __( 'Ask an editor or administrator', 'download-plugin' ), 'warning' ),
			'AI-APL-002' => self::e( __( 'This suggestion was already handled.', 'download-plugin' ), 'State not accept-able.', __( 'Refresh the list', 'download-plugin' ), 'info' ),
			'AI-APL-003' => self::e( __( 'The post was deleted or moved to trash.', 'download-plugin' ), 'Post missing/trash.', __( 'Discard the suggestion', 'download-plugin' ), 'warning' ),
			'AI-APL-004' => self::e( __( 'Someone is editing this post right now. Try again when they are done.', 'download-plugin' ), '`wp_check_post_lock` returned user `{id}`.', __( 'Try again later', 'download-plugin' ), 'warning', true ),
			'AI-APL-005' => self::e( __( 'Another change to this post is in progress.', 'download-plugin' ), 'Apply lock held.', __( 'Try again in a minute', 'download-plugin' ), 'warning', true ),
			'AI-APL-006' => self::e( __( 'Please fill in the highlighted fields first.', 'download-plugin' ), 'Required `needs_input` empty / token remains.', __( 'Fill in the fields', 'download-plugin' ), 'info' ),
			'AI-APL-007' => self::e( __( 'This change needs another change that you did not select.', 'download-plugin' ), 'depends_on not satisfied.', __( 'Select the linked change', 'download-plugin' ), 'info' ),
			'AI-APL-008' => self::e( __( 'The post changed since this suggestion was made.', 'download-plugin' ), 'Base hash mismatch on title/excerpt ops.', __( 'Regenerate on the current post', 'download-plugin' ), 'warning', false, '', 'e.stale' ),
			'AI-APL-009' => self::e( __( 'The paragraph this suggestion edits has changed. Nothing was saved.', 'download-plugin' ), 'Hash conflict on ops `{op_ids}`.', __( 'Regenerate on the current post', 'download-plugin' ), 'warning', false, '', 'e.stale' ),
			'AI-APL-011' => self::e( __( 'Saved, but WordPress cleaned some formatting for safety.', 'download-plugin' ), 'kses altered content (warning).', __( 'Check the post', 'download-plugin' ), 'warning' ),
			'AI-APL-012' => self::e( __( 'Something failed while undoing. Please check this post.', 'download-plugin' ), 'Rollback failure; revision `{id}`.', __( 'Open revisions', 'download-plugin' ), 'error' ),
			'AI-APL-013' => self::e( __( 'This change cannot be undone automatically because the post was edited afterwards.', 'download-plugin' ), 'Undo refused, `applied_hash` mismatch (07 SUG-054).', __( 'Open revisions', 'download-plugin' ), 'warning' ),
			'AI-APL-014' => self::e( __( 'Saved. The page cache could not be cleared automatically.', 'download-plugin' ), 'Cache purger failed `{id}` (07 SUG-172).', __( 'Clear your cache', 'download-plugin' ), 'warning' ),
			'AI-APL-020' => self::e( __( 'The new article was saved as a draft, never published.', 'download-plugin' ), 'Status coerced to draft.', $none, 'info' ),
			'AI-APL-021' => self::e( __( 'The new article could not be created.', 'download-plugin' ), '`wp_insert_post` WP_Error `{code}`.', __( 'Try again', 'download-plugin' ), 'error', true ),
			'AI-APL-022' => self::e( __( 'Undo is no longer available for this change.', 'download-plugin' ), 'Undo window passed.', __( 'Open revisions', 'download-plugin' ), 'info' ),
			'AI-NTF-001' => self::e( __( 'An email could not be sent from this site.', 'download-plugin' ), 'wp_mail false / wp_mail_failed.', __( 'Send a test email', 'download-plugin' ), 'warning' ),
			'AI-NTF-002' => self::e( __( 'Some emails were combined to avoid sending too many.', 'download-plugin' ), 'Weekly cap reached.', $none, 'info' ),
			'AI-LIC-001' => self::e( __( 'Your plan\'s allowance for this period is used up. New suggestions resume on {date}. Everything already created is still yours to review.', 'download-plugin' ), 'Entitlements throttle (11).', __( 'See plan limits', 'download-plugin' ), 'info' ),
			'AI-LIC-002' => self::e( __( 'We could not check your licence right now. We are using your last known plan.', 'download-plugin' ), 'Freemius unreachable; cached plan used.', __( 'Open account', 'download-plugin' ), 'warning', true ),
			'AI-LIC-003' => self::e( __( 'Your trial has ended. The automator continues with the free plan allowances.', 'download-plugin' ), 'Trial expiry.', __( 'Compare plans', 'download-plugin' ), 'info' ),
			'AI-LIC-004' => self::e( __( 'This feature is part of a paid plan.', 'download-plugin' ), '`can()` false for premium-only feature (only shown on the Plans screen, never as a disabled control).', __( 'Compare plans', 'download-plugin' ), 'info' ),
			'AI-SET-001' => self::e( __( 'A setting was not saved because the value is not valid.', 'download-plugin' ), 'Validation failure `{field}`.', __( 'Review the field', 'download-plugin' ), 'warning' ),
			'AI-SET-003' => self::e( __( 'A selected author no longer exists or cannot write posts.', 'download-plugin' ), 'AuthorResolver skipped id.', __( 'Choose another author', 'download-plugin' ), 'warning' ),
			// WP-05 additions (D-071(6)).
			'AI-SET-004' => self::e( __( 'The key could not be saved.', 'download-plugin' ), '`Secret_Result` `empty`, `too_long`, `unknown_id`, `write_failed`.', __( 'Check the key and try again', 'download-plugin' ), 'warning' ),
			'AI-SET-005' => self::e( __( 'This key is set in wp-config.php and cannot be changed here.', 'download-plugin' ), '`Secret_Result` `constant`.', $none, 'info' ),
			'AI-SET-006' => self::e( __( 'Your server cannot encrypt stored keys. Define the key in wp-config.php instead.', 'download-plugin' ), '`Secret_Result` `cannot_encrypt` (AIP-073).', __( 'Show me how', 'download-plugin' ), 'error' ),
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
	 * Internal / REST code (without the `dpwap_ai_` prefix) => catalogue code (LOG-104).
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
			'relay_unreachable'         => 'AI-GOO-008',
			'relay_unavailable'         => 'AI-GOO-013',
			'relay_state_mismatch'      => 'AI-GOO-009',
			'openssl_missing'           => 'AI-SYS-016',
			// Core REST code used by module routes.
			'rest_forbidden'            => 'AI-SYS-014',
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
			'tables_missing'            => 'AI-SYS-003',
			'migration_failed'          => 'AI-SYS-010',
			'log_sink_failed'           => 'AI-SYS-007',
			'log_volume_exceeded'       => 'AI-SYS-008',
		);
	}

	/**
	 * Any code (REST with or without `dpwap_ai_`, internal, or AI-*) to its catalogue code.
	 *
	 * @param string $code Code.
	 * @return string Catalogue code, or UNKNOWN.
	 */
	public static function for_code( string $code ): string {
		if ( self::is_catalogue_code( $code ) ) {
			return self::exists( $code ) ? $code : self::UNKNOWN;
		}
		if ( 0 === strpos( $code, 'dpwap_ai_' ) ) {
			$code = substr( $code, 9 );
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
	 * Whether an internal/REST code (with or without `dpwap_ai_`) is in map().
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_mapped( string $code ): bool {
		if ( 0 === strpos( $code, 'dpwap_ai_' ) ) {
			$code = substr( $code, 9 );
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
