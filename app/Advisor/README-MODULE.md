# BuddyBot module (`app/Advisor/`)

The whole of BuddyBot 2.0.0 (wordpress.org slug and text domain
`buddybot-ai-custom-ai-assistant-and-chat-agent`, decision D-076). Extracted from Download Plugin on
2026-12-16 (WP-05b, see `SOURCE.md`). Internal identifiers stay: namespace `BuddyBot\Advisor`, prefix
`dpwap_ai_` / `DPWAP_AI_`, REST `dpwap-ai/v1`, CLI `wp dpwap-ai` (D-077(5)). Spec: SRS 02 (architecture),
03 sect. 13 (uninstall). Optional Download Plugin integration: `CORE-CONTRACT.md`. This file and
`CORE-CONTRACT.md` are excluded from the wordpress.org build via `.distignore`.

## How it loads
- Main file `buddybot.php` (the name must never change: WordPress stores active plugins as
  `folder/file.php`, a rename would deactivate BuddyBot on every site at upgrade). PHP 5.6-safe, four
  statements: `ABSPATH` guard, `DPWAP_AI_PLUGIN_FILE` define, `require_once app/Advisor/Loader.php`,
  `\BuddyBot\Advisor\Loader::register()`. No Composer autoloader; `Loader::boot()` registers the module
  `Autoloader`.
- No activation hook (the module installs lazily), no `register_uninstall_hook`.
- No `Requires Plugins:` header: Download Plugin is optional (see "Download Plugin integration").

## Uninstall
`uninstall.php` (PHP 5.6-safe) calls `\BuddyBot\Advisor\Uninstaller::run()`. Data is deleted only when
`dpwap_ai_delete_data_on_uninstall` is set (keep-data default); multisite, time box and
`dpwap_ai_uninstall_incomplete` unchanged; no HTTP call (D-067(3)). Data of BuddyBot 1.x (`buddybot*`
options, tables, cron events) is never read or deleted (D-076(6); `OldBuddyBotDataSurvivesTest`).
`wp dpwap-ai purge` stays registered by `Loader::register()`.

## Text domain
Literal `'buddybot-ai-custom-ai-assistant-and-chat-agent'` in every gettext call (`Support/I18nGuard::DOMAIN`,
`wp dpwap-ai i18n-check`, `bin/check-standalone.sh`). No `Domain Path`; translations come from
wordpress.org language packs. JS translations (`wp_set_script_translations`) arrive with WP-18.

## Download Plugin integration (optional)
`Support/CoreBridge.php` is the only class that reads Download Plugin symbols; every method detects the
plugin at call time and returns a neutral value when it is absent. The diagnostics bundle reports
`meta.download_plugin = { present, version }`. Download Plugin emits `dpwap_after_download`; BuddyBot has
no listener yet (WP-10/12 add one with a plain `add_action`).

## Future rename option (decided: not renamed, D-077(5))
A rename would touch every file and test for no user-visible gain. If ever reopened: namespace
`BuddyBot\...` collides with the BuddyBot 1.x namespace `BuddyBot`, so use e.g. `Metagauss\BuddyBot`;
the `buddybot` option prefix collides with 1.x options, so use a new prefix such as `bbai_` plus a data migration.
After 2.0.0 ships, option and table names are frozen.

## Freemius (WP-20)
No SDK, no `fs_*` call and no key in this tree. WP-20 adds the SDK adapter implementing
`Licensing\LicenseClient`. Model (SLUGS-AND-NAMES section 3, D-081): ONE Freemius product (existing id
48886, renamed BuddyBot, slug = the wp.org slug), plans BuddyBot Free / Plus / Pro / Agency. ONE free zip on
wordpress.org (no paid-only code) and ONE premium zip from Freemius (same plugin plus `__premium_only`
files). Plans are not add-on plugins: the licence unlocks the premium zip and sets numeric limits through
`Entitlements`. Plans are matched by slug, no plan IDs in code (D-088). No build work package reads `ops/access/`.

## Kill switch (evaluated in `Loader::register()`, first match wins)
1. Constant `define( 'DPWAP_AI_DISABLE', true );` in `wp-config.php`.
2. Filter `dpwap_ai_enabled` returning false. At plugin-file load only mu-plugins and plugins loaded
   before BuddyBot can hook it.
3. Option `dpwap_ai_module_enabled` = `'0'` (read through `wp_load_alloptions()`, no extra query).
4. Code level: comment out the `Loader::register()` line in `buddybot.php`.

When off, `Loader::boot` is never added: no module hook, include, query or output. `uninstall.php`
still runs.

## Runtime gate (`Loader::gate_reason()`, on `plugins_loaded` priority 20)
Codes, first failure wins: `php_version` (< 7.4), `wp_version` (< 6.6), `ext_json`,
`ext_openssl_or_sodium`, `utf8mb4_db`, `not_standalone_dup` (`DPWAP_AI_LOADED` already defined).
A failure stores the code in transient `dpwap_ai_gate_reason` (12 h) and shows one admin notice on the
Plugins screen and BuddyBot screens (ids containing `buddybot` or `dpwap-ai`). The module's own files are never included.

## PHP 5.6-safe files
`buddybot.php`, `uninstall.php`, `Loader.php` and `Uninstaller.php` only (checked with PHPCompatibilityWP `testVersion 5.6-`). Every other
file may use PHP 7.4 syntax and is loaded only after the gate passes.

## Request context caveat
`Loader::context()` returns `cli`, `cron`, `ajax`, `rest`, `admin` or `front`. At `plugins_loaded`
`REST_REQUEST` is not yet defined, so REST requests report `front`. Later work packages register REST
routes on `rest_api_init` in the `front` context; no URL sniffing is done.

## Deviations from SRS 02 section 5 tree
- `Loader.php` does not register uninstall (`uninstall.php` calls `Uninstaller::run()` directly, ARC-170).
- Only `Support/CoreBridge.php` exists under `Support/`; other folders arrive with their work packages.

## Storage (WP-03)
- Repositories live in `Storage/Repository/` (namespace `BuddyBot\Advisor\Storage\Repository`, PSR-4 of the
  02 tree), singular class names from SRS 03 DAT-120 (A-03-2).
- First install only through `Storage\Migrator::ensure()` (consent save, `wp dpwap-ai install`, tests);
  `admin_init` -> `maybe_upgrade()` only upgrades/repairs an existing install (D-067(1), A-03-4). Activation creates nothing.
- Migrator lock is a simple `add_option` lock (`dpwap_ai_lock_migrate`, stale takeover after expiry + 10 s).
  The runner WP must switch it to `Jobs/Lock` (JOB-131 compare-and-delete) (A-03-6).
- Migration failures are stored in `dpwap_ai_last_error` (safe mode) and, since WP-05, also logged (channel `storage`).
- New names: transient `dpwap_ai_schema_checked` (hourly missing-table check, A-03-5); network option
  `dpwap_ai_uninstall_incomplete` (multisite uninstall time box 25 s, A-03-9).
- Uninstaller deletes user meta and post meta through `delete_metadata()` / `delete_post_meta_by_key()` after a
  prepared `LIKE` key lookup (cache-correct), instead of a raw `DELETE` + `wp_cache_flush_group` (A-03-10 changed).
- `JobRepository::release_expired()` fails (instead of re-queueing) a leased job whose attempts already reached
  `max_attempts`, so crash-looping jobs stop (SRS 03 8.2 intent).
- Plugin Check honours `PluginCheck.Security.DirectDB.UnescapedDBParameter` in the same `phpcs:ignore` list;
  it is added only on lines where Plugin Check reports it (generic SQL helpers in `BaseRepository`, `Schema::drop_all`).
- Schema 2 (D-068): ledger `unit` widened from varchar(12) to varchar(16) so `credit_micros` fits; `Migration_0002` is an empty data step, dbDelta alters the column. SRS 03 section 3.8 must say varchar(16).
- Google token revocation is not done on uninstall (no HTTP); it belongs to the Disconnect flow (WP-09, A-03-11).

## Security core (WP-04)

- Secrets: `Support\Secret_Store` is the only reader/writer of `dpwap_ai_provider_keys`, `dpwap_ai_google_sa`, `dpwap_ai_google_relay` (autoload no). Envelope `dpwap1:<sodium|openssl|opensslcbc>:<base64>`; key = salts + `DPWAP_AI_SECRET_KEY` pepper, bound to the secret id (A-04-1).
- wp-config overrides, both spellings (A-04-2): `DPWAP_AI_<P>_KEY` then `DPWAP_AI_KEY_<P>` (P = ANTHROPIC, OPENAI, GEMINI, COMPAT); Google SA: `DPWAP_AI_GOOGLE_SA_JSON`, `DPWAP_AI_GOOGLE_SA_FILE`, `DPWAP_AI_GOOGLE_SERVICE_ACCOUNT_FILE` (file <= 16 KB).
- Key rotation (A-04-3): changed salts/pepper make secrets `unreadable` (kept, never sent). Planned rotation: new `DPWAP_AI_SECRET_KEY` + old value in `DPWAP_AI_SECRET_KEY_PREVIOUS`; reads re-encrypt lazily, or run `wp dpwap-ai secrets rotate --yes`; then remove the previous constant. `rotate()` also upgrades openssl envelopes to sodium.
- Outbound HTTP: `Http\Client::request()` is the only `wp_remote_request` call site; it calls `Http\ConsentGate::assert()` first (also refuses when the kill switch is on, A-04-8) and blocks top-level tool/browse/fetch keys in AI bodies.
- Capabilities: `dpwap_ai_manage`, `dpwap_ai_review` (filter `dpwap_ai_capability`), `dpwap_ai_secrets` (always `manage_options`, not filterable); no role writes.
- Consent route `POST /dpwap-ai/v1/consent`: cap `dpwap_ai_secrets`, cookie + `X-WP-Nonce` (Application Passwords refused unless `dpwap_ai_allow_external_clients`), 12/hour per user, optional `providers`/`scopes` (A-04-11); first grant runs `Migrator::ensure()`.
- Privacy: policy text, exporter/eraser `dpwap-ai` (eraser blanks user ids, keeps audit rows, deletes user-addressed notices and `dpwap_ai_*` user meta).
- New hooks: actions `dpwap_ai_security_event`, `dpwap_ai_consent_saved`, `dpwap_ai_consent_revoked`, `dpwap_ai_http_response`; filter `dpwap_ai_min_impressions`.
- Deviations: `Encryption::decrypt_with_info()`, `method_available()`, `method_of()` and test-only `override_available_for_tests()` added; `Client` takes a test-only `?callable $transport`; `PiiFilter` drops rows under the threshold with reason `below_threshold`; `Secret_Store::masked()` returns `***` for Google ids and `...` for keys under 12 chars.

## Logging (WP-05)

- Logger: container id `logger` -> `Logging\Logger` (contract `Contracts\Logger`: `error|warning|info|debug|log|is_enabled`; `is_enabled` instead of the SRS `isEnabled` because WPCS reports camelCase, A-05-9). PSR-3 aliases: emergency/alert/critical -> error, notice -> info. Threshold option `dpwap_ai_log_level` (`error|warning|info`, default `warning`), read once per request; `debug` only while the debug window is open.
- Rules: `{placeholder}` interpolation, then `Support\Redactor` on message, context and exception (`redact_context => 'gsc_query'` for GSC strings). `code` is required for warning/error; unknown -> `AI-SYS-099` + `context.original_code`. Channels are `LogRepository::CHANNELS`; unknown -> `runner` + `context.original_channel` (A-05-1). Context JSON is capped at 8 KB.
- Buffering: one multi-row INSERT per request at `shutdown` priority 99 (`LogRepository::insert_many`, chunks of 200); an `error` line flushes at once; CLI/tests call `flush()`. Max 200 lines per request, then one `AI-SYS-008` line and info/debug are dropped. Action `dpwap_ai_log_written( array $record )` gets each redacted record. The logger never throws.
- Sinks: `DbSink` (drops silently before install, on a newer schema, or in safe mode when the log table is missing); `FileSink` off unless the debug window "file" box is on or filter `dpwap_ai_log_file_enabled` returns true; folder `uploads/dpwap-ai/logs-<dpwap_ai_log_dir_key>/` with `index.php`, `.htaccess`, `web.config`; 1 MB rotation, 5 files, 0640 (A-05-2). A failing sink increments transient `dpwap_ai_log_failures` (1 day) once per request; there is no PHP error-log fallback (A-05-5).
- Debug window: `Logging\DebugWindow::start( '15m'|'1h'|'24h', $user_id, $prompt_text, $file )`, option `dpwap_ai_debug_until`; expiry is lazy (no cron) and writes an info audit line, as do start/stop.
- Retention: `Logging\LogPruner` (debug 1 d, info 14 d, warning/error 30 d; overrides in `dpwap_ai_log_retention` clamped debug 1..7, info 1..30, warning/error 7..90, A-05-4); row cap 10,000 (oldest non-error first); batches of 500; 10 s budget; resumable (`done=false`). `clear_all()` keeps one row (the clear event). `cutoffs()` gives level => GMT cutoff: the WP-17 viewer must apply it to `LogRepository::query()` results (LOG-042). Scheduling in `dpwap_ai_daily` is WP-12.
- Events: `Logging\EventListener` logs `dpwap_ai_security_event` (warning, channel `security`, code via the catalogue) and `dpwap_ai_http_response` (debug; status 0 -> warning `AI-AIP-011`). No headers, no body, no query string.
- Catalogue: `Support\ErrorCatalogue` (`all`, `get`, `map`, `for_code`, `is_catalogue_code`, `exists`, `is_mapped`). Strings are translated when read. New codes: AI-SYS-007, AI-SYS-008, AI-SYS-017, AI-SYS-018, AI-SET-004, AI-SET-005, AI-SET-006 (D-071(6)).
- Health: container id `health` -> `Health\HealthCheck` (cached 5 min in transient `dpwap_ai_health`, `run( true )` bypasses). Built checks: `tables`, `cron` (skip until WP-12 records the last run), `storage_log`, `log_failures`, `revisions`, `email` (skip until WP-17). Later WPs add `google`, `ai_key` (passive), `site_kit`, `budget`, `license`, `loopback` through filter `dpwap_ai_health_checks` (A-05-7).
- Diagnostics: container id `bundle` -> `Diagnostics\BundleBuilder` (`build`, `to_json`, `summary`). Data only; delivery is WP-17 (A-05-8). Sections owned by later WPs are `{ "available": false }`; secrets appear only as `{ "present": bool }`; a final redaction pass that would change anything throws `\RuntimeException( 'AI-SYS-009' )`. `Schema::table_sizes()` and `Schema::server_info()` were added for it.
- CLI: `wp dpwap-ai log tail [--n=20] [--level=warning]`, `wp dpwap-ai log prune`, `wp dpwap-ai health`.

## Providers and budget (WP-06)
- Folder `Providers/` (namespace `BuddyBot\Advisor\Providers`). Contract: `Contracts\AiProvider` (SRS 05 `Provider` method set) and `Contracts\Provider_Router` (`for_tier()` returns null when nothing is configured).
- No real adapter yet (WP-07/08). Adapters extend `Provider_Base` and implement only `do_complete()`; `complete()` is final and runs: validate, configured, consent pre-check, circuit, model resolve and clamp, budget admission under a per-run lock (`Budget_Gate`: `Budget_Lock` + `Budget_Guard::check()` + `Ledger_Writer::reserve()` + post-reserve `confirm()`), adapter call through `safe_call()`, settle/fail/void, one log line on channel `provider`.
- Network: adapters send only through `Transport::send()` (retry/backoff, never sleeps > 10 s), which calls `Http\Client::request()`.
- Registry: classes only from the `dpwap_ai_providers` filter (id => class); `Provider_Registry` is the only constructor of adapters. Router seam: `dpwap_ai_provider_router` (must return a `Provider_Router`).
- Catalogue: `Providers/data/model-catalogue.json`, layered with `dpwap_ai_catalogue_remote` (read only, when `signature_ok`), `dpwap_ai_catalogue_override`, filter `dpwap_ai_model_catalogue`. Prices only in data, integers in micro-units.
- Budget: defaults $5 run / $10 day / $30 month (D-047); a cap of 0 blocks paid calls; day/month in the site timezone; ledger `usage_date` written in site time. Warn dedupe option `dpwap_ai_budget_warned`; circuit transient `dpwap_ai_circuit_<provider>`. Notices are intents only (WP-17 creates them).
- Estimator: `Estimator::run( Run_Plan )`, token defaults filterable through `dpwap_ai_estimator_tokens`, calibration from `runs.stats_json.estimate_ratio` (written by WP-12).
- Container ids: `catalogue.models`, `cost`, `budget`, `ledger.writer`, `circuit`, `transport`, `providers`, `router`, `estimator` (lazy). Health checks `budget` and `catalogue`. CLI: `wp dpwap-ai budget`, `estimate`, `ledger void-stale`, `ledger rollup`.
- Known gap (A-06-14): `Budget_Lock` uses the options API (add_option + owner-checked delete); a true compare-and-delete arrives with WP-12's lock helper behind the same method names.

## Anthropic and OpenAI adapters (WP-07)
- `Providers\Http_Adapter` (abstract, extends `Provider_Base`) holds the shared flow: `Prompt_Renderer::render()`, `Schema_Compiler::for_provider()`, `wp_json_encode` (failure -> `dpwap_ai_encode_failed`), size guard (encoded body > `context * 3` chars -> `dpwap_ai_context_too_long` before sending), key read (`Secret_Store::get()` only here, registered with the Redactor at once, never stored or logged), send through `Transport::send()` with a per-adapter `classify()`, parse. `Anthropic_Provider` and `OpenAI_Provider` are final and implement body, headers, parse and classify.
- Anthropic: `POST https://api.anthropic.com/v1/messages`, `output_config.format` json_schema, `anthropic-version` from catalogue `provider_meta.anthropic.version` (`Catalogue::provider_meta()`); version 2026-10-21 rejects `temperature`/`top_p`/`top_k`, so none is sent. Two `cache_control` breakpoints (system, prefix) when `cache_prefix`. Spend cap: 429 with `error.details.error_code = enforced_spend_limit_reached` or without `retry-after`, and 400 spend-limit messages.
- OpenAI: `POST https://api.openai.com/v1/responses`, `text.format` json_schema strict, `store: false` always, `prompt_cache_key = dpwap-ai-<stage>-<schema_name>` when `cache_prefix`, `temperature` omitted when the model row has `no_temperature`. `Usage::$input = input_tokens - cached_tokens`. Spend cap: 429 with `insufficient_quota` / `credit_balance_exhausted` / `*_spend_limit_exceeded` / `organization_usage_limit_exceeded`.
- Never sent: tools, tool_choice, web search, citations, files, stream, background, previous_response_id, conversation (`Http\Client` also blocks tool keys).
- `Prompt_Renderer`: SRS 06 PIP-010 blocks `<<<DATA id="XXXXXXXX" label="LABEL" untrusted="true|false">>>` ... `<<<END id="XXXXXXXX">>>`, fresh 8-hex id per block, `<<<` in content -> `< < <`, label `/^[A-Z_]{1,32}$/`, `untrusted` default true, eligibility gate through filter `dpwap_ai_post_eligible` (true) until WP-13.
- `Connection_Tester` (container `conn.tester`): checks `key_present`, `auth` (model list, no tokens), `models_available` (page 1 only), `generate` (optional, ledgered with purpose `test`, schema `dpwap_conn_test_v1`), `region_hint`; stops at the first fail; cached in transient `dpwap_ai_conn_test_<provider>` for 600 s.
- REST: `POST|DELETE /dpwap-ai/v1/connections/ai/{anthropic|openai}`, `POST .../test` (`Rest\AiConnectionsController`, permission `ConsentController::permission`, limiter `ConsentController::limit()`: 12 / 10 min save+delete, 10 / 10 min test).
- Health check `ai_key` (passive: key status + cached test). CLI: `wp dpwap-ai provider status`, `wp dpwap-ai provider test <provider> [--generate]` (real calls; owner-run).
- Fixtures: `tests/ai-advisor/fixtures/ai/anthropic/*.json`, `tests/ai-advisor/fixtures/ai/openai/*.json` (recorded-shape, hand-written, dummy values).

## Remaining providers, batch, hosted seam (WP-08)
- Adapters (registered through `dpwap_ai_providers` in `Bootstrap::register_providers()`): `Providers\Gemini_Provider` (`gemini`; `POST /v1beta/models/{model}:generateContent`, key only in `x-goog-api-key`, schema under the catalogue row's `schema_field`, default `responseJsonSchema`; thought parts never reach `raw_text`, thought tokens count as output), `Providers\OpenAI_Compatible_Provider` (`compat`; `{base_url}/chat/completions`), `Providers\WP_Client_Provider` (`wp_client`; only when core has `wp_ai_client_prompt()`), `Providers\Hosted_Provider` (`hosted`; only when wp-config defines `DPWAP_AI_HOSTED_ENABLED` true; inert, returns `not_supported`, no network).
- Settings inside `dpwap_ai_provider_settings`: `compat` = `{ base_url, local_server, schema_mode (json_schema|json_object|prompt_only), label, terms_url, extra_headers (max 3, non-secret names only), max_tokens_param, prices? {in,out} }`; `wp_client` = `{ enabled }`. wp-config constants `DPWAP_AI_HOSTED_ENABLED`, `DPWAP_AI_HOSTED_URL` (read only). Filter `dpwap_ai_wp_client_builder` (builder factory, default `'wp_ai_client_prompt'`; test seam).
- Compat base URL: https required, except `localhost`/`127.0.0.1`/`::1` over http when `local_server` is on (no `*.local`); IP literals in `169.254.0.0/16`, `0.0.0.0/8`, `fd00::/8`, `fe80::/10` and `::` are refused always; no userinfo, query or fragment. A 400 that names `response_format`/`json_schema` steps the schema mode down once per call, saves it and retries once. Missing usage -> `Result::$usage` null and `meta.usage_missing` (WP-06 settle estimates). Admin prices become catalogue rows via `dpwap_ai_model_catalogue`.
- WP client: consent asserted in the adapter (core does the HTTP), builder calls only `using_system_instruction`, `using_max_tokens`, `using_temperature`, `using_model_preference` (catalogue tier models of every provider), `as_json_response`, `generate_text_result`; timeout filter added and removed around the call; `prompt_prevented` -> `dpwap_ai_blocked`; an answering model outside the tier's catalogue models -> `dpwap_ai_model_not_allowed` with usage (ledger row `failed`).
- Anthropic batches: `Anthropic_Provider::submit_batch|poll_batch|fetch_batch_results` over `Providers\Batch\Anthropic_Batch` (digest stage only, 1..100 requests, `custom_id` `^[A-Za-z0-9_-]{1,64}$`, one budget check on the summed batch estimate, one `is_batch=1` reservation per request before the POST, voided when the POST fails; poll <= 10 s, older than 48 h -> `expired`; results only from `https://api.anthropic.com`, JSONL per line: succeeded settled at batch prices, errored/canceled/expired voided, missing ids kept for `void_stale`). `Batch_Handle::$custom_ids` maps custom_id => [reservation id, model id]. `Anthropic_Provider::build_params()` is the sync body builder shared with batches. No cron: WP-12 drives poll/fetch. OpenAI and Gemini batch stay `not_supported`.
- Connection tester: checks `key_present, auth, models_available, generate, schema_mode, region_hint`; compat model list 404/405 -> `skip`; `schema_mode` (compat, with `--generate`) reports the mode that worked; region hints: Gemini free-tier note, compat data host, WP client "model chosen by WordPress". REST `{provider}` = `anthropic|openai|gemini|compat|wp_client` (`hosted` is never routable). CLI: `wp dpwap-ai provider batch-status <batch_id>` (one poll, owner-run).
- Error catalogue: `AI-SET-007` "AI key saved", `AI-SET-008` "AI key removed" (info) for the `ai_key_saved` / `ai_key_deleted` security events.

## Google sources (WP-09)
- Contract `Contracts\GoogleSource`; value objects `Google\Window`, `Ga4_Query`, `Source_Status`, `Row_Set`; errors `Google\Errors` (`dpwap_ai_<code>`, data `{source, status, retryable, retry_after, raw_code}`; never a body, token or query string).
- `Google\Source_Manager` (container `google.sources`): registry filter `dpwap_ai_google_sources_registry` (id => class; defaults `internal`, `csv`, `sitekit`, `service_account`), active map `dpwap_ai_google_sources`, fallback `dpwap_ai_google_fallback` (`csv`|`internal`), chain active -> fallback -> internal. Transient errors (`google_rate_limit`, `google_server`) go back to the caller; others move on. `RELAY_STATUS = 'disabled'`: `oauth_relay` is never registered.
- `Google\Google_Transport` (container `google.transport`): the only Google path, over `Http\Client` (consent first). At most one immediate retry when `Retry-After` <= 2 s; never sleeps; backoff and quota stop rules are WP-10.
- Rungs: `Sitekit_Source` (Site Kit REST routes in-process as the stored owner user, consent asserted first, user restored in `finally`, 24 h `dpwap_ai_sitekit_incompatible` cooldown; GA4 via Site Kit not built), `Service_Account_Source` + `Jwt` (RS256 with `openssl_sign`, token cached encrypted in `dpwap_ai_sa_token`), `Csv_Source` + `Csv_Importer` (GSC export ZIP/CSV, entries read into memory streams, preview transient `dpwap_ai_csv_preview_<user>`), `Internal_Source` / `Internal_Signals` (zero network, stores nothing).
- Opt-in `Search_Logger` (option `dpwap_ai_log_searches`, autoload yes so the front check costs no query) and `Download_Counts::record_daily()` (only when Download Plugin is present; WP-12 schedules it).
- REST `dpwap-ai/v1/connections/google/{detect,service-account,csv,test,property}` and `DELETE /connections/google/{method}`; `relay/start` is not registered.
- Health checks `google`, `site_kit` (passive). CLI `wp dpwap-ai google status|test <method>|import-csv <path> [--start --end --commit]`.
- Site Kit route notes: `bin/spike-sitekit.md` (from source, not from a live install).

## Fetch, mapping and signals (WP-10)
- Flow: `Google\Fetch_Job` (container `fetch_job`) plans finalised ISO weeks (Pacific Time, `today - 3` days; W90 13 weeks + the 4 WY weeks inside 16 months) per shape (`gsc_page`, `gsc_query`, `ga4` when GA4 is active), walks the source chain, maps each URL through `Google\Page_Mapper` (`page_mapper`, resolver `Analytics\PageResolver`) and writes through `Analytics\SnapshotWriter` (`snapshot_writer`: `Google\Query_Filter` first, min impressions, top N + clicked up to N+10, one `other` row, window-atomic replace by `extra.fetch_id`).
- Step/budget model: `step( $budget )` holds the `dpwap_ai_lock_fetch` lock (TTL budget x 3), persists `dpwap_ai_fetch_state` after every unit and never sleeps: transient errors return `wait_until` (2/4/8/16 s + jitter or `Retry-After`), then `retry_later` (15 min, 6 re-queues) and the week is listed as `missing`. GA4 pauses for an hour when `tokensPerHour.remaining` < 2,000. Row cap `DPWAP_AI_GSC_MAX_ROWS` / `dpwap_ai_gsc_max_rows` (100,000) marks a week `partial`.
- Mapping: cache, `url_to_postid`, `get_page_by_path`, filter `dpwap_ai_resolve_url`, front/posts page, `_wp_old_slug`, filter `dpwap_ai_resolve_redirect` (max 3 hops), canonical, language (Polylang/WPML), else `unmapped`. Suffixes via `dpwap_ai_mapping_strip_suffixes`. Redirect adapters (Redirection, Rank Math, Yoast Premium) ship disabled until their schemas are verified. Invalidation hooks register on `init` in admin, cron and CLI requests and on `rest_api_init`, never on a plain front request.
- `Storage\Pruner` (`pruner`): merge week rows older than 8 weeks into month rows (top 10 + `other`), retention `dpwap_ai_retention_snapshots_days` (180, max 485, `dpwap_ai_retention`), row cap `snapshot_max_rows` (400,000; zero-click query rows first, then oldest months; warning once a day via `dpwap_ai_snapshot_warned`), then stale `page_map` rows; batches of 1,000; cursor `dpwap_ai_prune_cursor`.
- Signals: `Signals\Window_Aggregator` (SQL-level sums over week + month rows, month rows pro-rated by days, `gsc` preferred over `csv` per week), `Pipeline\Detectors\{Detector, Detector_Context, Registry}` (`detectors`; filter `dpwap_ai_detectors`), seven free detectors in `Signals\Detectors\` (`striking_distance`, `ctr_gap`, `zero_click`, `new_query_cluster`, `orphan_thin`, `search_gap`, `download_demand` = always `skipped:no_item_counts`), `Signals\Scorer` (`dpwap_ai_signal_weights`), `Signals\Engine` (`signals`; discard matcher applied before scoring). Thresholds `dpwap_ai_signal_thresholds`, curve `dpwap_ai_ctr_curve`, enable list `dpwap_ai_signals_enabled`.
- Settings keys (inside `dpwap_ai_settings`): `dpwap_ai_snapshot_top_n`, `dpwap_ai_min_impressions`, `dpwap_ai_retention_snapshots_days`, `snapshot_max_rows`, `dpwap_ai_signals_enabled`.
- CLI: `wp dpwap-ai fetch plan|step [--budget]|reset`, `wp dpwap-ai map <url>|recheck [--limit]`, `wp dpwap-ai prune [--budget]`, `wp dpwap-ai signals run [--dry-run]` (ids and counts only).
- Later: WP-12 schedules fetch/prune on `dpwap_ai_daily`/`dpwap_ai_tick`; WP-13 wraps `Signal` into `Candidate` and passes the Fingerprinter discard matcher; WP-20 adds premium detectors (content decay, cannibalisation) through `dpwap_ai_detectors`.

## Plans and entitlements (WP-11)
- Flow: `Licensing/plans.php` (data) -> `LimitConfig` (filter `dpwap_ai_plan_config`, validate, clamp to
  `bounds`; a filter may lower bounds, never raise them) -> `Entitlements` (the only plan/limit/throttle
  decider, `Contracts\Entitlement`). Resolution: `DPWAP_AI_FORCE_PLAN` (only `local`/`development` env or
  `DPWAP_AI_TESTING`; else ignored with one warning) > highest valid source (`FreemiusSource`, reads the
  snapshot only) > `free`. Never summed; cached per request; filter `dpwap_ai_effective_plan`.
- Snapshot: option `dpwap_ai_plan_snapshot` (autoload no; licence hash only; TTL 12 h -> `refresh_due`,
  grace 7 days, then `free`). Removed on every uninstall, also with delete-data off (D-088).
- `refresh()` asks `FreemiusSource::refresh()` (the only `LicenseClient` caller); failures keep the last
  snapshot (warning `AI-LIC-002`); fires `dpwap_ai_plan_changed( $old, $new )` on change. Until WP-20 the
  container's `license.client` is null, so every site resolves `free` (or forced).
- Throttle: `reserve()` for `suggestions` (per run, ISO week pace, calendar month in the site timezone,
  interval since the last `refresh`/`post` run; new posts trimmed first) and `runs` (interval only).
  `deferred_until_gmt` is the boundary that clears the binding limit; `AI-LIC-001` when deferred,
  `AI-RUN-012` when only a per-run cap trimmed. Context `run_started_gmt` excludes the asking run.
  Reservations live in memory for one request; `consume()` is idempotent and writes nothing.
- Usage is counted from rows (`SuggestionRepository::count_quota_bearing`, `RunRepository::last_started_gmt`):
  every later writer of suggestions MUST set `type`, `status`, `created_gmt` (and `ready_gmt` once queued;
  a `superseded` row counts only with `ready_gmt`). Rows dated after the window still count (clock safety).
- `can()`: flag AND (ships in free build, i.e. flagged on `free`, OR registered in `Capability_Registry`
  via action `dpwap_ai_register_capabilities`). Nothing registers in the free build.
- Names: option `dpwap_ai_plan_snapshot`; filters `dpwap_ai_plan_config`, `dpwap_ai_effective_plan`; actions
  `dpwap_ai_plan_changed`, `dpwap_ai_register_capabilities`; constant `DPWAP_AI_FORCE_PLAN`; container ids
  `plans`, `plan.snapshot`, `usage`, `capabilities.registry`, `license.client`, `entitlements`; CLI
  `plan`, `plan limits`, `plan usage`, `plan reserve --dry-run`, `plan refresh`.
- Dropped (D-051, D-076, D-088): LegacyPro/EventPrime bridges, `Filter_Source`,
  `dpwap_ai_entitlement_sources`, `dpwap_ai_enable_filter_sources`, Freemius plan IDs in code.
- Later: wiring into runs and deferral (WP-12/13), notices (WP-17), Plans screen (WP-17/18), SDK and
  `__premium_only` files (WP-20), retention pruning by `history_retention_days`.

## Runner, cron and triggers (WP-12)
- Tick model: `Jobs\Runner::tick( $trigger, ?$max_seconds )` (`cron|admin_step|cli|piggyback`) = gates
  (module on, schema ok, not safe mode) -> runner lock -> reapers -> active run -> resume check -> batch
  poll -> claim/handle/persist loop -> continuation (`dpwap_ai_tick [run_id, slice_no]`) -> release. No state
  between ticks except DB rows and `runs.cursor_json` (`stage`, `stage_cursor`, `slice_no`, `batches`).
  Budget: `min( setting 20 s, 0.6 x max_execution_time, filter dpwap_ai_time_budget )`, floor 5 s, at most
  25 items (`dpwap_ai_slice_max_items`). Handlers implement `Contracts\StepHandler` (`dpwap_ai_step_handlers`);
  only `Collect_Handler` (drives `Google\Fetch_Job`) exists until WP-13. `StageAdvancer` pages items through
  the handler's `next_items()` (D-093) and finalizes runs (`dpwap_ai_run_completed`).
- Locks: `Jobs\Lock` over `Storage\Repository\LockRepository` (INSERT IGNORE + exact-value compare-and-
  delete/compare-and-swap; JSON `{owner, expires, pid, host}`; never transients). Names `runner`, `migrate`,
  `prune`, `google_refresh`, `budget_<run>` (`Providers\Budget_Lock` keeps its API). WP-10's `fetch` lock
  (`Google\Fetch_Job`, `Daily_Dispatcher::replan_missing()`) uses `Jobs\Lock` too since WP-13a (D-098).
- Leases and reaper: expired job leases go back to pending; stale named locks are removed by CAS; a run
  whose heartbeat is older than the runner TTL is continued (AI-RUN-005). `awaiting_batch` jobs are never reaped.
- Exec modes: `sync`, `batch` (digest on Anthropic only, D-089), `split`; host limits learnt through a
  shutdown function (`host_time_limit`, AI-RUN-006). Backoff: Retry-After or 30 s doubling to 3600 s with
  jitter (`dpwap_ai_backoff_delay`); Retry-After over 6 h pauses `rate_limited`.
- Circuit: `Providers\Circuit_Breaker` (option `dpwap_ai_circuit_<id>`): 5 consecutive failures, 900/3600/21600 s
  (`dpwap_ai_circuit_thresholds`), one half-open probe, auth-open never auto-closes; actions
  `dpwap_ai_circuit_opened`, `dpwap_ai_circuit_closed`; runs pause `circuit_open`.
- Throttle wiring: `Jobs\Throttle_Gate` asks `Entitlements::reserve()` with `run_started_gmt` (D-096): `runs`
  at creation (`Run_Factory`), `suggestions` through `grant()` (stored in `stats_json.throttle`, idempotent).
  A scheduled run that is refused is not created (AI-RUN-004, deferral in `dpwap_ai_runner_state`); a
  manual one answers `dpwap_ai_throttled`. Throttle never pauses a run mid-way.
- Cron: `Jobs\CronQueue` (`dpwap_ai_daily` at 03:00 site time + `dpwap_ai_daily_offset`; one tick per run;
  `dpwap_ai_process_dirty` debounced by `dpwap_ai_debounce_seconds`, 300-900 s); no `spawn_cron()`.
  `Jobs\Cron` registers the handlers in every context; `dpwap_ai_runner_mode` (`cron|admin|both`).
  `Jobs\Daily_Dispatcher` tasks: reap, resume, dirty (`dpwap_ai_dirty_processor` seam), google_refresh
  (re-plans weeks marked `missing` for 7 days, D-094; one `refresh:<date>` run), scheduled analysis
  (cadence from `schedule.cadence`, missing = off), prune, host_profile; more via `dpwap_ai_daily_tasks`.
- Triggers: `Triggers\PostHooks` (one digests upsert + one schedule check per save; `dpwap_ai_post_eligible`,
  `dpwap_ai_supported_post_types`; `PostHooks::$applying` seam for WP-15), `Triggers\Dispatcher`.
- Kill switch: module off -> no handler registered, leftover events fire as no-ops; on re-enable
  `Cron::ensure_scheduled()` keeps exactly one daily event and the in-flight run is continued. Consent
  revoked -> ticks and dirty events cleared on the next admin load and the active run paused `consent_revoked`.
- No-loopback fallback: `POST /dpwap-ai/v1/runs/{id}/step` (`Rest\RunnerController`, `dpwap_ai_manage`, cookie
  nonce, 60/min, 423 `dpwap_ai_locked` + `Retry-After: 3`), admin piggyback (`Jobs\Piggyback`, 5 s, once per
  300 s, only when stale with work pending), `wp dpwap-ai tick`. Health check `loopback` makes no HTTP request.
- Names: option `dpwap_ai_runner_state`; container ids `lock`, `jobs.handlers`, `jobs.queue`, `jobs.backoff`,
  `jobs.host`, `jobs.exec`, `jobs.batch`, `jobs.throttle`, `jobs.advancer`, `runner`, `runs.factory`, `cron`,
  `cron.health`, `daily`, `triggers`; CLI `tick [--budget]`, `cron status|reschedule`, `lock list`,
  `circuit status [<id>]`, `circuit reset <id> --yes`.
- Later: pipeline handlers and the dirty processor (WP-13), `Applying::active()` (WP-15), `RunsController`
  and notices (WP-17), the React runner hook (WP-18).

## Pipeline part 1 (WP-13a)

- Stage order (`Pipeline\Orchestrator::ORDER`): `analysis` = collect, digest, profile (stops there until 13b
  adds candidates/plan); `post` and `refresh` = collect, digest; `dry_run` = collect. The orchestrator
  registers `Stages\Collect_Stage` (wraps WP-12's `Collect_Handler` for fetch items, adds post paging of
  200 with spawn), `Stages\Digest_Stage` and `Stages\Voice_Stage` (job stage `profile`, request stage
  `voice`) on `dpwap_ai_step_handlers`. Items come from `Job_Factory` pages through `next_items()`.
- Idempotency: jobs are unique per `(run_id, stage, item_key)`; `input_hash` = sha256 of the canonical
  JSON of stage, schema/prompt versions and inputs (PIP-002); a succeeded job with the same hash in any
  run is reused at zero cost. Repair and truncation retry are later steps of the same job (state in
  `jobs.output_json.pending`), so a step makes at most one provider call; max 3 attempts.
- Prompt store: `Pipeline/PromptStore/<id>.md` (front matter id, semver, stage, schema_id; `## system`,
  `## user`); shared `preamble.md` is prepended to every system prompt; `repair.md`. Schemas in
  `Pipeline/Schemas/<name>.v<N>.json`. Versions in `Stage_Registry` (digest_version `1.1`). Data goes in
  `Prompt_Renderer` blocks; the instruction text is a trusted final block labelled `INSTRUCTION`.
- Validation: `Validator::check()` = finish reason -> structure (`Schema_Validator`, own subset incl.
  `x-max`/`x-min` from descriptions, enum case folding) -> stage semantic hook -> sanitise. Near-miss ->
  one repair (`VALIDATION_ERRORS` block, purpose `repair`); truncation -> one retry with more room and
  a shorter-output line; refusal/filtered -> fail; transient provider errors go back to the runner.
- Safe text: `Text_Extractor`/`Block_Index` never render blocks, run shortcodes or fetch embeds; dynamic
  and third-party blocks become `[[KEEP:n block=...]]` tokens; tables over 30 rows are read-only;
  classic content splits on blank lines. `Builder_Detector` (cached in `_dpwap_ai_builder`) marks builder
  posts read-only. `Eligibility` (published, supported type, no password, not excluded/quarantined,
  language setting) is ANDed onto `dpwap_ai_post_eligible`.
- Digest cache: fresh row for the same content hash and digest version -> no job; same content on
  another post -> copied; same `input_hash` -> reused. Economy mode + batch-capable provider -> jobs go
  `batch` through WP-12's `Batch_Driver`. `Dirty_Processor` fills `dpwap_ai_dirty_processor` (debounce,
  unchanged -> fresh without AI, changed -> open refresh run or micro run `dirty:<date>-<n>`).
- Quarantine (PIP-013): `injection_suspected` -> `_dpwap_ai_quarantine` meta, action
  `dpwap_ai_post_quarantined`, warning with ids only, run stat `quarantined`; once per post and run.
- Voice: `Voice_Sampler` (deterministic, >= 400 words, older than 30 days, max 3 per category, guests
  `_dpwap_ai_guest` skipped, middle-paragraph excerpts, filter `dpwap_ai_voice_sample_size` 6..12),
  `Style_Stats`, `Voice_Profile` (option `dpwap_ai_voice_<lang>`, autoload no, locked fields, reset to
  detected, re-detect, refresh when > 25 % of the sample changed and older than 90 days, `render()`).
  Validation failure or fewer than 3 sample posts -> PHP-only profile; the job still succeeds.
- Send mode (consent `payload_level`): `titles_urls_metrics` -> digest gets title, meta and headings only
  (`partial_text`), voice is PHP-only; `excerpts`/`full_content` -> full digest input and voice excerpts.
- Expected seconds are capped below one slice (`HostProfile::time_budget()`) so a model call is never
  skipped forever on a host with a 20 s budget.
- Names: container ids `pipeline.orchestrator`, `pipeline.registry`, `pipeline.validator`,
  `pipeline.prompts`, `pipeline.collector`, `pipeline.voice`, `pipeline.factory`, `pipeline.digest`,
  `pipeline.sampler`, `pipeline.voice_stage`, `pipeline.dirty`, `pipeline.router`; filters
  `dpwap_ai_stage_budgets`, `dpwap_ai_detect_builder`, `dpwap_ai_voice_sample_size`,
  `dpwap_ai_meta_description`, `dpwap_ai_prompt_store_dir` (tests); actions `dpwap_ai_post_quarantined`,
  `dpwap_ai_voice_profile_updated`; CLI `pipeline digest <post_id> [--dry-run]`, `voice show [<lang>]`,
  `voice sample [<lang>]`.
- 13b adds candidates, related finder, evidence, fingerprints, the plan stage, guards and the Voice REST
  routes; notices for quarantine and voice refresh are log rows until WP-17.
