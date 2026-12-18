# BuddyBot module (`app/Advisor/`)

The whole of BuddyBot 2.0.0 (wordpress.org slug and text domain
`buddybot-ai-custom-ai-assistant-and-chat-agent`, decision D-076). Origin: see `SOURCE.md`. Internal identifiers (D-100): namespace `BuddyBot\Advisor`, prefix
`bbai_` / `BBAI_`, REST `bbai/v1`, CLI `wp bbai`. Spec: SRS 02 (architecture),
03 sect. 13 (uninstall). Optional Download Plugin integration: `CORE-CONTRACT.md`. This file and
`CORE-CONTRACT.md` are excluded from the wordpress.org build via `.distignore`.

## How it loads
- Main file `buddybot.php` (the name must never change: WordPress stores active plugins as
  `folder/file.php`, a rename would deactivate BuddyBot on every site at upgrade). PHP 5.6-safe, four
  statements: `ABSPATH` guard, `BBAI_PLUGIN_FILE` define, `require_once app/Advisor/Loader.php`,
  `\BuddyBot\Advisor\Loader::register()`. No Composer autoloader; `Loader::boot()` registers the module
  `Autoloader`.
- No activation hook (the module installs lazily), no `register_uninstall_hook`.
- No `Requires Plugins:` header: Download Plugin is optional (see "Download Plugin integration").

## Uninstall
`uninstall.php` (PHP 5.6-safe) calls `\BuddyBot\Advisor\Uninstaller::run()`. Data is deleted only when
`bbai_delete_data_on_uninstall` is set (keep-data default); multisite, time box and
`bbai_uninstall_incomplete` unchanged; no HTTP call (D-067(3)). Data of BuddyBot 1.x (`buddybot*`
options, tables, cron events) is never read or deleted (D-076(6); `OldBuddyBotDataSurvivesTest`).
`wp bbai purge` stays registered by `Loader::register()`.

## Text domain
Literal `'buddybot-ai-custom-ai-assistant-and-chat-agent'` in every gettext call (`Support/I18nGuard::DOMAIN`,
`wp bbai i18n-check`, `bin/check-standalone.sh`). No `Domain Path`; translations come from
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
1. Constant `define( 'BBAI_DISABLE', true );` in `wp-config.php`.
2. Filter `bbai_enabled` returning false. At plugin-file load only mu-plugins and plugins loaded
   before BuddyBot can hook it.
3. Option `bbai_module_enabled` = `'0'` (read through `wp_load_alloptions()`, no extra query).
4. Code level: comment out the `Loader::register()` line in `buddybot.php`.

When off, `Loader::boot` is never added: no module hook, include, query or output. `uninstall.php`
still runs.

## Runtime gate (`Loader::gate_reason()`, on `plugins_loaded` priority 20)
Codes, first failure wins: `php_version` (< 7.4), `wp_version` (< 6.6), `ext_json`,
`ext_openssl_or_sodium`, `utf8mb4_db`, `not_standalone_dup` (`BBAI_LOADED` already defined).
A failure stores the code in transient `bbai_gate_reason` (12 h) and shows one admin notice on the
Plugins screen and BuddyBot screens (ids containing `buddybot` or `bbai`). The module's own files are never included.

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
- First install only through `Storage\Migrator::ensure()` (consent save, `wp bbai install`, tests);
  `admin_init` -> `maybe_upgrade()` only upgrades/repairs an existing install (D-067(1), A-03-4). Activation creates nothing.
- Migrator lock is a simple `add_option` lock (`bbai_lock_migrate`, stale takeover after expiry + 10 s).
  The runner WP must switch it to `Jobs/Lock` (JOB-131 compare-and-delete) (A-03-6).
- Migration failures are stored in `bbai_last_error` (safe mode) and, since WP-05, also logged (channel `storage`).
- New names: transient `bbai_schema_checked` (hourly missing-table check, A-03-5); network option
  `bbai_uninstall_incomplete` (multisite uninstall time box 25 s, A-03-9).
- Uninstaller deletes user meta and post meta through `delete_metadata()` / `delete_post_meta_by_key()` after a
  prepared `LIKE` key lookup (cache-correct), instead of a raw `DELETE` + `wp_cache_flush_group` (A-03-10 changed).
- `JobRepository::release_expired()` fails (instead of re-queueing) a leased job whose attempts already reached
  `max_attempts`, so crash-looping jobs stop (SRS 03 8.2 intent).
- Plugin Check honours `PluginCheck.Security.DirectDB.UnescapedDBParameter` in the same `phpcs:ignore` list;
  it is added only on lines where Plugin Check reports it (generic SQL helpers in `BaseRepository`, `Schema::drop_all`).
- Schema 2 (D-068): ledger `unit` widened from varchar(12) to varchar(16) so `credit_micros` fits; `Migration_0002` is an empty data step, dbDelta alters the column. SRS 03 section 3.8 must say varchar(16).
- Google token revocation is not done on uninstall (no HTTP); it belongs to the Disconnect flow (WP-09, A-03-11).

## Security core (WP-04)

- Secrets: `Support\Secret_Store` is the only reader/writer of `bbai_provider_keys`, `bbai_google_sa`, `bbai_google_relay` (autoload no). Envelope `bbai1:<sodium|openssl|opensslcbc>:<base64>`; key = salts + `BBAI_SECRET_KEY` pepper, bound to the secret id (A-04-1).
- wp-config overrides, both spellings (A-04-2): `BBAI_<P>_KEY` then `BBAI_KEY_<P>` (P = ANTHROPIC, OPENAI, GEMINI, COMPAT); Google SA: `BBAI_GOOGLE_SA_JSON`, `BBAI_GOOGLE_SA_FILE`, `BBAI_GOOGLE_SERVICE_ACCOUNT_FILE` (file <= 16 KB).
- Key rotation (A-04-3): changed salts/pepper make secrets `unreadable` (kept, never sent). Planned rotation: new `BBAI_SECRET_KEY` + old value in `BBAI_SECRET_KEY_PREVIOUS`; reads re-encrypt lazily, or run `wp bbai secrets rotate --yes`; then remove the previous constant. `rotate()` also upgrades openssl envelopes to sodium.
- Outbound HTTP: `Http\Client::request()` is the only `wp_remote_request` call site; it calls `Http\ConsentGate::assert()` first (also refuses when the kill switch is on, A-04-8) and blocks top-level tool/browse/fetch keys in AI bodies.
- Capabilities: `bbai_manage`, `bbai_review` (filter `bbai_capability`), `bbai_secrets` (always `manage_options`, not filterable); no role writes.
- Consent route `POST /bbai/v1/consent`: cap `bbai_secrets`, cookie + `X-WP-Nonce` (Application Passwords refused unless `bbai_allow_external_clients`), 12/hour per user, optional `providers`/`scopes` (A-04-11); first grant runs `Migrator::ensure()`.
- Privacy: policy text, exporter/eraser `bbai` (eraser blanks user ids, keeps audit rows, deletes user-addressed notices and `bbai_*` user meta).
- New hooks: actions `bbai_security_event`, `bbai_consent_saved`, `bbai_consent_revoked`, `bbai_http_response`; filter `bbai_min_impressions`.
- Deviations: `Encryption::decrypt_with_info()`, `method_available()`, `method_of()` and test-only `override_available_for_tests()` added; `Client` takes a test-only `?callable $transport`; `PiiFilter` drops rows under the threshold with reason `below_threshold`; `Secret_Store::masked()` returns `***` for Google ids and `...` for keys under 12 chars.

## Logging (WP-05)

- Logger: container id `logger` -> `Logging\Logger` (contract `Contracts\Logger`: `error|warning|info|debug|log|is_enabled`; `is_enabled` instead of the SRS `isEnabled` because WPCS reports camelCase, A-05-9). PSR-3 aliases: emergency/alert/critical -> error, notice -> info. Threshold option `bbai_log_level` (`error|warning|info`, default `warning`), read once per request; `debug` only while the debug window is open.
- Rules: `{placeholder}` interpolation, then `Support\Redactor` on message, context and exception (`redact_context => 'gsc_query'` for GSC strings). `code` is required for warning/error; unknown -> `AI-SYS-099` + `context.original_code`. Channels are `LogRepository::CHANNELS`; unknown -> `runner` + `context.original_channel` (A-05-1). Context JSON is capped at 8 KB.
- Buffering: one multi-row INSERT per request at `shutdown` priority 99 (`LogRepository::insert_many`, chunks of 200); an `error` line flushes at once; CLI/tests call `flush()`. Max 200 lines per request, then one `AI-SYS-008` line and info/debug are dropped. Action `bbai_log_written( array $record )` gets each redacted record. The logger never throws.
- Sinks: `DbSink` (drops silently before install, on a newer schema, or in safe mode when the log table is missing); `FileSink` off unless the debug window "file" box is on or filter `bbai_log_file_enabled` returns true; folder `uploads/bbai/logs-<bbai_log_dir_key>/` with `index.php`, `.htaccess`, `web.config`; 1 MB rotation, 5 files, 0640 (A-05-2). A failing sink increments transient `bbai_log_failures` (1 day) once per request; there is no PHP error-log fallback (A-05-5).
- Debug window: `Logging\DebugWindow::start( '15m'|'1h'|'24h', $user_id, $prompt_text, $file )`, option `bbai_debug_until`; expiry is lazy (no cron) and writes an info audit line, as do start/stop.
- Retention: `Logging\LogPruner` (debug 1 d, info 14 d, warning/error 30 d; overrides in `bbai_log_retention` clamped debug 1..7, info 1..30, warning/error 7..90, A-05-4); row cap 10,000 (oldest non-error first); batches of 500; 10 s budget; resumable (`done=false`). `clear_all()` keeps one row (the clear event). `cutoffs()` gives level => GMT cutoff: the WP-17 viewer must apply it to `LogRepository::query()` results (LOG-042). Scheduling in `bbai_daily` is WP-12.
- Events: `Logging\EventListener` logs `bbai_security_event` (warning, channel `security`, code via the catalogue) and `bbai_http_response` (debug; status 0 -> warning `AI-AIP-011`). No headers, no body, no query string.
- Catalogue: `Support\ErrorCatalogue` (`all`, `get`, `map`, `for_code`, `is_catalogue_code`, `exists`, `is_mapped`). Strings are translated when read. New codes: AI-SYS-007, AI-SYS-008, AI-SYS-017, AI-SYS-018, AI-SET-004, AI-SET-005, AI-SET-006 (D-071(6)).
- Health: container id `health` -> `Health\HealthCheck` (cached 5 min in transient `bbai_health`, `run( true )` bypasses). Built checks: `tables`, `cron` (skip until WP-12 records the last run), `storage_log`, `log_failures`, `revisions`, `email` (skip until WP-17). Later WPs add `google`, `ai_key` (passive), `site_kit`, `budget`, `license`, `loopback` through filter `bbai_health_checks` (A-05-7).
- Diagnostics: container id `bundle` -> `Diagnostics\BundleBuilder` (`build`, `to_json`, `summary`). Data only; delivery is WP-17 (A-05-8). Sections owned by later WPs are `{ "available": false }`; secrets appear only as `{ "present": bool }`; a final redaction pass that would change anything throws `\RuntimeException( 'AI-SYS-009' )`. `Schema::table_sizes()` and `Schema::server_info()` were added for it.
- CLI: `wp bbai log tail [--n=20] [--level=warning]`, `wp bbai log prune`, `wp bbai health`.

## Providers and budget (WP-06)
- Folder `Providers/` (namespace `BuddyBot\Advisor\Providers`). Contract: `Contracts\AiProvider` (SRS 05 `Provider` method set) and `Contracts\Provider_Router` (`for_tier()` returns null when nothing is configured).
- No real adapter yet (WP-07/08). Adapters extend `Provider_Base` and implement only `do_complete()`; `complete()` is final and runs: validate, configured, consent pre-check, circuit, model resolve and clamp, budget admission under a per-run lock (`Budget_Gate`: `Budget_Lock` + `Budget_Guard::check()` + `Ledger_Writer::reserve()` + post-reserve `confirm()`), adapter call through `safe_call()`, settle/fail/void, one log line on channel `provider`.
- Network: adapters send only through `Transport::send()` (retry/backoff, never sleeps > 10 s), which calls `Http\Client::request()`.
- Registry: classes only from the `bbai_providers` filter (id => class); `Provider_Registry` is the only constructor of adapters. Router seam: `bbai_provider_router` (must return a `Provider_Router`).
- Catalogue: `Providers/data/model-catalogue.json`, layered with `bbai_catalogue_remote` (read only, when `signature_ok`), `bbai_catalogue_override`, filter `bbai_model_catalogue`. Prices only in data, integers in micro-units.
- Budget: defaults $5 run / $10 day / $30 month (D-047); a cap of 0 blocks paid calls; day/month in the site timezone; ledger `usage_date` written in site time. Warn dedupe option `bbai_budget_warned`; circuit transient `bbai_circuit_<provider>`. Notices are intents only (WP-17 creates them).
- Estimator: `Estimator::run( Run_Plan )`, token defaults filterable through `bbai_estimator_tokens`, calibration from `runs.stats_json.estimate_ratio` (written by WP-12).
- Container ids: `catalogue.models`, `cost`, `budget`, `ledger.writer`, `circuit`, `transport`, `providers`, `router`, `estimator` (lazy). Health checks `budget` and `catalogue`. CLI: `wp bbai budget`, `estimate`, `ledger void-stale`, `ledger rollup`.
- Known gap (A-06-14): `Budget_Lock` uses the options API (add_option + owner-checked delete); a true compare-and-delete arrives with WP-12's lock helper behind the same method names.

## Anthropic and OpenAI adapters (WP-07)
- `Providers\Http_Adapter` (abstract, extends `Provider_Base`) holds the shared flow: `Prompt_Renderer::render()`, `Schema_Compiler::for_provider()`, `wp_json_encode` (failure -> `bbai_encode_failed`), size guard (encoded body > `context * 3` chars -> `bbai_context_too_long` before sending), key read (`Secret_Store::get()` only here, registered with the Redactor at once, never stored or logged), send through `Transport::send()` with a per-adapter `classify()`, parse. `Anthropic_Provider` and `OpenAI_Provider` are final and implement body, headers, parse and classify.
- Anthropic: `POST https://api.anthropic.com/v1/messages`, `output_config.format` json_schema, `anthropic-version` from catalogue `provider_meta.anthropic.version` (`Catalogue::provider_meta()`); version 2026-10-21 rejects `temperature`/`top_p`/`top_k`, so none is sent. Two `cache_control` breakpoints (system, prefix) when `cache_prefix`. Spend cap: 429 with `error.details.error_code = enforced_spend_limit_reached` or without `retry-after`, and 400 spend-limit messages.
- OpenAI: `POST https://api.openai.com/v1/responses`, `text.format` json_schema strict, `store: false` always, `prompt_cache_key = bbai-<stage>-<schema_name>` when `cache_prefix`, `temperature` omitted when the model row has `no_temperature`. `Usage::$input = input_tokens - cached_tokens`. Spend cap: 429 with `insufficient_quota` / `credit_balance_exhausted` / `*_spend_limit_exceeded` / `organization_usage_limit_exceeded`.
- Never sent: tools, tool_choice, web search, citations, files, stream, background, previous_response_id, conversation (`Http\Client` also blocks tool keys).
- `Prompt_Renderer`: SRS 06 PIP-010 blocks `<<<DATA id="XXXXXXXX" label="LABEL" untrusted="true|false">>>` ... `<<<END id="XXXXXXXX">>>`, fresh 8-hex id per block, `<<<` in content -> `< < <`, label `/^[A-Z_]{1,32}$/`, `untrusted` default true, eligibility gate through filter `bbai_post_eligible` (true) until WP-13.
- `Connection_Tester` (container `conn.tester`): checks `key_present`, `auth` (model list, no tokens), `models_available` (page 1 only), `generate` (optional, ledgered with purpose `test`, schema `bbai_conn_test_v1`), `region_hint`; stops at the first fail; cached in transient `bbai_conn_test_<provider>` for 600 s.
- REST: `POST|DELETE /bbai/v1/connections/ai/{anthropic|openai}`, `POST .../test` (`Rest\AiConnectionsController`, permission `ConsentController::permission`, limiter `ConsentController::limit()`: 12 / 10 min save+delete, 10 / 10 min test).
- Health check `ai_key` (passive: key status + cached test). CLI: `wp bbai provider status`, `wp bbai provider test <provider> [--generate]` (real calls; owner-run).
- Fixtures: `tests/advisor/fixtures/ai/anthropic/*.json`, `tests/advisor/fixtures/ai/openai/*.json` (recorded-shape, hand-written, dummy values).

## Remaining providers, batch, hosted seam (WP-08)
- Adapters (registered through `bbai_providers` in `Bootstrap::register_providers()`): `Providers\Gemini_Provider` (`gemini`; `POST /v1beta/models/{model}:generateContent`, key only in `x-goog-api-key`, schema under the catalogue row's `schema_field`, default `responseJsonSchema`; thought parts never reach `raw_text`, thought tokens count as output), `Providers\OpenAI_Compatible_Provider` (`compat`; `{base_url}/chat/completions`), `Providers\WP_Client_Provider` (`wp_client`; only when core has `wp_ai_client_prompt()`), `Providers\Hosted_Provider` (`hosted`; only when wp-config defines `BBAI_HOSTED_ENABLED` true; inert, returns `not_supported`, no network).
- Settings inside `bbai_provider_settings`: `compat` = `{ base_url, local_server, schema_mode (json_schema|json_object|prompt_only), label, terms_url, extra_headers (max 3, non-secret names only), max_tokens_param, prices? {in,out} }`; `wp_client` = `{ enabled }`. wp-config constants `BBAI_HOSTED_ENABLED`, `BBAI_HOSTED_URL` (read only). Filter `bbai_wp_client_builder` (builder factory, default `'wp_ai_client_prompt'`; test seam).
- Compat base URL: https required, except `localhost`/`127.0.0.1`/`::1` over http when `local_server` is on (no `*.local`); IP literals in `169.254.0.0/16`, `0.0.0.0/8`, `fd00::/8`, `fe80::/10` and `::` are refused always; no userinfo, query or fragment. A 400 that names `response_format`/`json_schema` steps the schema mode down once per call, saves it and retries once. Missing usage -> `Result::$usage` null and `meta.usage_missing` (WP-06 settle estimates). Admin prices become catalogue rows via `bbai_model_catalogue`.
- WP client: consent asserted in the adapter (core does the HTTP), builder calls only `using_system_instruction`, `using_max_tokens`, `using_temperature`, `using_model_preference` (catalogue tier models of every provider), `as_json_response`, `generate_text_result`; timeout filter added and removed around the call; `prompt_prevented` -> `bbai_blocked`; an answering model outside the tier's catalogue models -> `bbai_model_not_allowed` with usage (ledger row `failed`).
- Anthropic batches: `Anthropic_Provider::submit_batch|poll_batch|fetch_batch_results` over `Providers\Batch\Anthropic_Batch` (digest stage only, 1..100 requests, `custom_id` `^[A-Za-z0-9_-]{1,64}$`, one budget check on the summed batch estimate, one `is_batch=1` reservation per request before the POST, voided when the POST fails; poll <= 10 s, older than 48 h -> `expired`; results only from `https://api.anthropic.com`, JSONL per line: succeeded settled at batch prices, errored/canceled/expired voided, missing ids kept for `void_stale`). `Batch_Handle::$custom_ids` maps custom_id => [reservation id, model id]. `Anthropic_Provider::build_params()` is the sync body builder shared with batches. No cron: WP-12 drives poll/fetch. OpenAI and Gemini batch stay `not_supported`.
- Connection tester: checks `key_present, auth, models_available, generate, schema_mode, region_hint`; compat model list 404/405 -> `skip`; `schema_mode` (compat, with `--generate`) reports the mode that worked; region hints: Gemini free-tier note, compat data host, WP client "model chosen by WordPress". REST `{provider}` = `anthropic|openai|gemini|compat|wp_client` (`hosted` is never routable). CLI: `wp bbai provider batch-status <batch_id>` (one poll, owner-run).
- Error catalogue: `AI-SET-007` "AI key saved", `AI-SET-008` "AI key removed" (info) for the `ai_key_saved` / `ai_key_deleted` security events.

## Google sources (WP-09)
- Contract `Contracts\GoogleSource`; value objects `Google\Window`, `Ga4_Query`, `Source_Status`, `Row_Set`; errors `Google\Errors` (`bbai_<code>`, data `{source, status, retryable, retry_after, raw_code}`; never a body, token or query string).
- `Google\Source_Manager` (container `google.sources`): registry filter `bbai_google_sources_registry` (id => class; defaults `internal`, `csv`, `sitekit`, `service_account`), active map `bbai_google_sources`, fallback `bbai_google_fallback` (`csv`|`internal`), chain active -> fallback -> internal. Transient errors (`google_rate_limit`, `google_server`) go back to the caller; others move on. `RELAY_STATUS = 'disabled'`: `oauth_relay` is never registered.
- `Google\Google_Transport` (container `google.transport`): the only Google path, over `Http\Client` (consent first). At most one immediate retry when `Retry-After` <= 2 s; never sleeps; backoff and quota stop rules are WP-10.
- Rungs: `Sitekit_Source` (Site Kit REST routes in-process as the stored owner user, consent asserted first, user restored in `finally`, 24 h `bbai_sitekit_incompatible` cooldown; GA4 via Site Kit not built), `Service_Account_Source` + `Jwt` (RS256 with `openssl_sign`, token cached encrypted in `bbai_sa_token`), `Csv_Source` + `Csv_Importer` (GSC export ZIP/CSV, entries read into memory streams, preview transient `bbai_csv_preview_<user>`), `Internal_Source` / `Internal_Signals` (zero network, stores nothing).
- Opt-in `Search_Logger` (option `bbai_log_searches`, autoload yes so the front check costs no query) and `Download_Counts::record_daily()` (only when Download Plugin is present; WP-12 schedules it).
- REST `bbai/v1/connections/google/{detect,service-account,csv,test,property}` and `DELETE /connections/google/{method}`; `relay/start` is not registered.
- Health checks `google`, `site_kit` (passive). CLI `wp bbai google status|test <method>|import-csv <path> [--start --end --commit]`.
- Site Kit route notes: `bin/spike-sitekit.md` (from source, not from a live install).

## Fetch, mapping and signals (WP-10)
- Flow: `Google\Fetch_Job` (container `fetch_job`) plans finalised ISO weeks (Pacific Time, `today - 3` days; W90 13 weeks + the 4 WY weeks inside 16 months) per shape (`gsc_page`, `gsc_query`, `ga4` when GA4 is active), walks the source chain, maps each URL through `Google\Page_Mapper` (`page_mapper`, resolver `Analytics\PageResolver`) and writes through `Analytics\SnapshotWriter` (`snapshot_writer`: `Google\Query_Filter` first, min impressions, top N + clicked up to N+10, one `other` row, window-atomic replace by `extra.fetch_id`).
- Step/budget model: `step( $budget )` holds the `bbai_lock_fetch` lock (TTL budget x 3), persists `bbai_fetch_state` after every unit and never sleeps: transient errors return `wait_until` (2/4/8/16 s + jitter or `Retry-After`), then `retry_later` (15 min, 6 re-queues) and the week is listed as `missing`. GA4 pauses for an hour when `tokensPerHour.remaining` < 2,000. Row cap `BBAI_GSC_MAX_ROWS` / `bbai_gsc_max_rows` (100,000) marks a week `partial`.
- Mapping: cache, `url_to_postid`, `get_page_by_path`, filter `bbai_resolve_url`, front/posts page, `_wp_old_slug`, filter `bbai_resolve_redirect` (max 3 hops), canonical, language (Polylang/WPML), else `unmapped`. Suffixes via `bbai_mapping_strip_suffixes`. Redirect adapters (Redirection, Rank Math, Yoast Premium) ship disabled until their schemas are verified. Invalidation hooks register on `init` in admin, cron and CLI requests and on `rest_api_init`, never on a plain front request.
- `Storage\Pruner` (`pruner`): merge week rows older than 8 weeks into month rows (top 10 + `other`), retention `bbai_retention_snapshots_days` (180, max 485, `bbai_retention`), row cap `snapshot_max_rows` (400,000; zero-click query rows first, then oldest months; warning once a day via `bbai_snapshot_warned`), then stale `page_map` rows; batches of 1,000; cursor `bbai_prune_cursor`.
- Signals: `Signals\Window_Aggregator` (SQL-level sums over week + month rows, month rows pro-rated by days, `gsc` preferred over `csv` per week), `Pipeline\Detectors\{Detector, Detector_Context, Registry}` (`detectors`; filter `bbai_detectors`), seven free detectors in `Signals\Detectors\` (`striking_distance`, `ctr_gap`, `zero_click`, `new_query_cluster`, `orphan_thin`, `search_gap`, `download_demand` = always `skipped:no_item_counts`), `Signals\Scorer` (`bbai_signal_weights`), `Signals\Engine` (`signals`; discard matcher applied before scoring). Thresholds `bbai_signal_thresholds`, curve `bbai_ctr_curve`, enable list `bbai_signals_enabled`.
- Settings keys (inside `bbai_settings`): `bbai_snapshot_top_n`, `bbai_min_impressions`, `bbai_retention_snapshots_days`, `snapshot_max_rows`, `bbai_signals_enabled`.
- CLI: `wp bbai fetch plan|step [--budget]|reset`, `wp bbai map <url>|recheck [--limit]`, `wp bbai prune [--budget]`, `wp bbai signals run [--dry-run]` (ids and counts only).
- Later: WP-12 schedules fetch/prune on `bbai_daily`/`bbai_tick`; WP-13 wraps `Signal` into `Candidate` and passes the Fingerprinter discard matcher; WP-20 adds premium detectors (content decay, cannibalisation) through `bbai_detectors`.

## Plans and entitlements (WP-11)
- Flow: `Licensing/plans.php` (data) -> `LimitConfig` (filter `bbai_plan_config`, validate, clamp to
  `bounds`; a filter may lower bounds, never raise them) -> `Entitlements` (the only plan/limit/throttle
  decider, `Contracts\Entitlement`). Resolution: `BBAI_FORCE_PLAN` (only `local`/`development` env or
  `BBAI_TESTING`; else ignored with one warning) > highest valid source (`FreemiusSource`, reads the
  snapshot only) > `free`. Never summed; cached per request; filter `bbai_effective_plan`.
- Snapshot: option `bbai_plan_snapshot` (autoload no; licence hash only; TTL 12 h -> `refresh_due`,
  grace 7 days, then `free`). Removed on every uninstall, also with delete-data off (D-088).
- `refresh()` asks `FreemiusSource::refresh()` (the only `LicenseClient` caller); failures keep the last
  snapshot (warning `AI-LIC-002`); fires `bbai_plan_changed( $old, $new )` on change. Until WP-20 the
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
  via action `bbai_register_capabilities`). Nothing registers in the free build.
- Names: option `bbai_plan_snapshot`; filters `bbai_plan_config`, `bbai_effective_plan`; actions
  `bbai_plan_changed`, `bbai_register_capabilities`; constant `BBAI_FORCE_PLAN`; container ids
  `plans`, `plan.snapshot`, `usage`, `capabilities.registry`, `license.client`, `entitlements`; CLI
  `plan`, `plan limits`, `plan usage`, `plan reserve --dry-run`, `plan refresh`.
- Dropped (D-051, D-076, D-088): LegacyPro/EventPrime bridges, `Filter_Source`,
  `bbai_entitlement_sources`, `bbai_enable_filter_sources`, Freemius plan IDs in code.
- Later: wiring into runs and deferral (WP-12/13), notices (WP-17), Plans screen (WP-17/18), SDK and
  `__premium_only` files (WP-20), retention pruning by `history_retention_days`.

## Runner, cron and triggers (WP-12)
- Tick model: `Jobs\Runner::tick( $trigger, ?$max_seconds )` (`cron|admin_step|cli|piggyback`) = gates
  (module on, schema ok, not safe mode) -> runner lock -> reapers -> active run -> resume check -> batch
  poll -> claim/handle/persist loop -> continuation (`bbai_tick [run_id, slice_no]`) -> release. No state
  between ticks except DB rows and `runs.cursor_json` (`stage`, `stage_cursor`, `slice_no`, `batches`).
  Budget: `min( setting 20 s, 0.6 x max_execution_time, filter bbai_time_budget )`, floor 5 s, at most
  25 items (`bbai_slice_max_items`). Handlers implement `Contracts\StepHandler` (`bbai_step_handlers`);
  only `Collect_Handler` (drives `Google\Fetch_Job`) exists until WP-13. `StageAdvancer` pages items through
  the handler's `next_items()` (D-093) and finalizes runs (`bbai_run_completed`).
- Locks: `Jobs\Lock` over `Storage\Repository\LockRepository` (INSERT IGNORE + exact-value compare-and-
  delete/compare-and-swap; JSON `{owner, expires, pid, host}`; never transients). Names `runner`, `migrate`,
  `prune`, `google_refresh`, `budget_<run>` (`Providers\Budget_Lock` keeps its API). WP-10's `fetch` lock
  (`Google\Fetch_Job`, `Daily_Dispatcher::replan_missing()`) uses `Jobs\Lock` too since WP-13a (D-098).
- Leases and reaper: expired job leases go back to pending; stale named locks are removed by CAS; a run
  whose heartbeat is older than the runner TTL is continued (AI-RUN-005). `awaiting_batch` jobs are never reaped.
- Exec modes: `sync`, `batch` (digest on Anthropic only, D-089), `split`; host limits learnt through a
  shutdown function (`host_time_limit`, AI-RUN-006). Backoff: Retry-After or 30 s doubling to 3600 s with
  jitter (`bbai_backoff_delay`); Retry-After over 6 h pauses `rate_limited`.
- Circuit: `Providers\Circuit_Breaker` (option `bbai_circuit_<id>`): 5 consecutive failures, 900/3600/21600 s
  (`bbai_circuit_thresholds`), one half-open probe, auth-open never auto-closes; actions
  `bbai_circuit_opened`, `bbai_circuit_closed`; runs pause `circuit_open`.
- Throttle wiring: `Jobs\Throttle_Gate` asks `Entitlements::reserve()` with `run_started_gmt` (D-096): `runs`
  at creation (`Run_Factory`), `suggestions` through `grant()` (stored in `stats_json.throttle`, idempotent).
  A scheduled run that is refused is not created (AI-RUN-004, deferral in `bbai_runner_state`); a
  manual one answers `bbai_throttled`. Throttle never pauses a run mid-way.
- Cron: `Jobs\CronQueue` (`bbai_daily` at 03:00 site time + `bbai_daily_offset`; one tick per run;
  `bbai_process_dirty` debounced by `bbai_debounce_seconds`, 300-900 s); no `spawn_cron()`.
  `Jobs\Cron` registers the handlers in every context; `bbai_runner_mode` (`cron|admin|both`).
  `Jobs\Daily_Dispatcher` tasks: reap, resume, dirty (`bbai_dirty_processor` seam), google_refresh
  (re-plans weeks marked `missing` for 7 days, D-094; one `refresh:<date>` run), scheduled analysis
  (cadence from `schedule.cadence`, missing = off), prune, host_profile; more via `bbai_daily_tasks`.
- Triggers: `Triggers\PostHooks` (one digests upsert + one schedule check per save; `bbai_post_eligible`,
  `bbai_supported_post_types`; `PostHooks::$applying` seam for WP-15), `Triggers\Dispatcher`.
- Kill switch: module off -> no handler registered, leftover events fire as no-ops; on re-enable
  `Cron::ensure_scheduled()` keeps exactly one daily event and the in-flight run is continued. Consent
  revoked -> ticks and dirty events cleared on the next admin load and the active run paused `consent_revoked`.
- No-loopback fallback: `POST /bbai/v1/runs/{id}/step` (`Rest\RunnerController`, `bbai_manage`, cookie
  nonce, 60/min, 423 `bbai_locked` + `Retry-After: 3`), admin piggyback (`Jobs\Piggyback`, 5 s, once per
  300 s, only when stale with work pending), `wp bbai tick`. Health check `loopback` makes no HTTP request.
- Names: option `bbai_runner_state`; container ids `lock`, `jobs.handlers`, `jobs.queue`, `jobs.backoff`,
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
  `voice`) on `bbai_step_handlers`. Items come from `Job_Factory` pages through `next_items()`.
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
  classic content splits on blank lines. `Builder_Detector` (cached in `_bbai_builder`) marks builder
  posts read-only. `Eligibility` (published, supported type, no password, not excluded/quarantined,
  language setting) is ANDed onto `bbai_post_eligible`.
- Digest cache: fresh row for the same content hash and digest version -> no job; same content on
  another post -> copied; same `input_hash` -> reused. Economy mode + batch-capable provider -> jobs go
  `batch` through WP-12's `Batch_Driver`. `Dirty_Processor` fills `bbai_dirty_processor` (debounce,
  unchanged -> fresh without AI, changed -> open refresh run or micro run `dirty:<date>-<n>`).
- Quarantine (PIP-013): `injection_suspected` -> `_bbai_quarantine` meta, action
  `bbai_post_quarantined`, warning with ids only, run stat `quarantined`; once per post and run.
- Voice: `Voice_Sampler` (deterministic, >= 400 words, older than 30 days, max 3 per category, guests
  `_bbai_guest` skipped, middle-paragraph excerpts, filter `bbai_voice_sample_size` 6..12),
  `Style_Stats`, `Voice_Profile` (option `bbai_voice_<lang>`, autoload no, locked fields, reset to
  detected, re-detect, refresh when > 25 % of the sample changed and older than 90 days, `render()`).
  Validation failure or fewer than 3 sample posts -> PHP-only profile; the job still succeeds.
- Send mode (consent `payload_level`): `titles_urls_metrics` -> digest gets title, meta and headings only
  (`partial_text`), voice is PHP-only; `excerpts`/`full_content` -> full digest input and voice excerpts.
- Expected seconds are capped below one slice (`HostProfile::time_budget()`) so a model call is never
  skipped forever on a host with a 20 s budget.
- Names: container ids `pipeline.orchestrator`, `pipeline.registry`, `pipeline.validator`,
  `pipeline.prompts`, `pipeline.collector`, `pipeline.voice`, `pipeline.factory`, `pipeline.digest`,
  `pipeline.sampler`, `pipeline.voice_stage`, `pipeline.dirty`, `pipeline.router`; filters
  `bbai_stage_budgets`, `bbai_detect_builder`, `bbai_voice_sample_size`,
  `bbai_meta_description`, `bbai_prompt_store_dir` (tests); actions `bbai_post_quarantined`,
  `bbai_voice_profile_updated`; CLI `pipeline digest <post_id> [--dry-run]`, `voice show [<lang>]`,
  `voice sample [<lang>]`.
- 13b adds candidates, related finder, evidence, fingerprints, the plan stage, guards and the Voice REST
  routes; notices for quarantine and voice refresh are log rows until WP-17.

## Pipeline part 2 (WP-13b)

- Stage order: `analysis` = collect, digest, profile, candidates, plan; `post` = collect, digest,
  candidates, plan. A run may narrow its stages with `scope_json.stages` (used by tests and voice
  re-detect). `Stages\Candidates_Stage` runs one job `candidates:all`; `Stages\Plan_Stage` plans in
  shards of 10 candidates when the estimated input passes the plan input cap (`bbai_stage_budgets`).
- Candidates (`Candidate_Builder`): eligible posts with a usable digest -> detector registry (gated by
  `detector.<id>` capabilities, never by plan name; the builder names no detector class) -> filters
  (not eligible, open suggestion, recent edit; content decay is the exception) -> merge per post or
  query cluster -> discard memory check -> related posts (`Related_Finder`, BM25 over digest keywords)
  -> cannibalisation pre-check -> caps (`bbai_max_candidates` default 25, hard 30; new posts
  min(setting, plan `new_posts_per_run`, weekly room); 20 % reserve; 3 per cluster). Evidence lines
  (`Evidence`) carry keys `E1..` and the number whitelist the plan rationale must respect.
- Plan: prompt `plan.v1` / schema `bbai_plan_v1`; voice profile (untrusted block) and site facts go in
  the cached prefix, candidates and up to 20 recent discards (title and reason code only) in the user
  part. Semantic checks: known candidate ids, target and merge posts among the candidate's posts,
  known queries and evidence keys, numbers only from evidence, unique priorities. Post-processing:
  caps from the plan (`suggestions_per_run`, `new_posts_per_run`), guards
  (`Guards\Scaled_Content_Guard`, `Guards\Cannibalisation_Guard`, `Guards\Protected_Page_Guard`),
  fingerprints (`Fingerprinter`: `fp_exact`, `fp_topic`, tokens, SimHash) and a second discard check
  (`Discard_Matcher`, Jaccard `bbai_discard_similarity_threshold` 0.6, SimHash
  `bbai_discard_simhash_distance` 3). Items live in the run's `stats_json.plan` (`Plan_Items`); action
  `bbai_plan_ready( $run_id, $count )` fires when every shard is in.
- Voice REST: `GET|PUT /bbai/v1/voice`, `POST /bbai/v1/voice/redetect` (`Rest\VoiceController`; manage
  capability, nonce on writes, rate limited, 1 MB body cap). Re-detect queues a profile-only run.
- Settings: `bbai_max_candidates`, `max_new_posts_per_run`, `bbai_min_days_since_edit`; post meta
  `_bbai_allow_body` lets a protected page get body edits.
- Names: container ids `pipeline.candidates`, `pipeline.candidates_stage`, `pipeline.related`,
  `pipeline.fingerprinter`, `pipeline.discards`, `pipeline.plan`; filters `bbai_max_candidates`,
  `bbai_new_post_weekly_ceiling`, `bbai_min_days_since_edit`, `bbai_discard_similarity_threshold`,
  `bbai_discard_simhash_distance`; CLI (`Cli\Pipeline_Commands`, read-only) `candidates run [--post=<id>]
  [--json]`, `candidates instant [--limit=<n>]`, `pipeline plan <run_id>`,
  `fingerprint <post_id> --type=<action> --query=<q> [--title] [--change-kind] [--lang]`.

## Generation and verify (WP-14)

Job stages after `plan`: `execute` -> `verify` -> `finalize` (modes `analysis` and `post`). The runner keys handlers by job stage, so `Execute_Stage` dispatches by `item_type` (`edit`, `outline`, `section`) and `Verify_Stage` also runs regeneration items enqueued in its own stage (A-14-1). Nothing in these stages writes a post: the proposed change lives in the suggestion row.

- Block addressing: `Post_Blocks::render()` sends `[n|hash|block] text` lines (full text up to 2,500 words, else the top 5 sections by BM25 against the opportunity queries; at payload level `titles_urls_metrics` no body text and meta operations only). The model names a block by index + 12-char hash; `Edit_Validator` rejects unknown or stale pairs (`target_hash_unknown`).
- HTML: `Html_To_Blocks` converts a small allow-list (p, h2-h4, ul/ol/li, strong, em, a[data-link], blockquote, table) to core blocks and refuses comments, scripts, `on*` attributes and `[[KEEP:` tokens (`disallowed_markup`); `href` written by the model is dropped. Links are only `data-link="L#"` ids from `Link_Target_Builder` (up to 12 eligible published posts), resolved by PHP (`bbai_link_target_ok` filter). `bbai_allowed_generated_html` may only remove tags.
- Edit stage: request stage `generate`, tier DRAFT, temperature 0.2, `bbai_edit_v1`, 4,000 output tokens (5,000 and "Maximum 4 operations." after a cut-off). One repair. `Number_Guard` lists invented numbers as claims (more than 5 -> repair). Injection -> post quarantined.
- New posts: `Outline_Stage` (ANALYSIS, 0.5, `bbai_outline_v1`, archetype from `Archetype_Picker`, `FORBIDDEN_PATTERNS`), differentiation gate (heading Jaccard > 0.55 -> repair, then `duplicate_topic`), then one `Section_Stage` job per section in order (DRAFT, 0.6, `bbai_section_v1`, word count 50-160 % of target, no h2, no repeated opening). A failed section fails the whole post. `Newpost_Assembler` builds draft block markup with `[[INPUT:id]]` tokens visible.
- Verify: `Verify_Checks` (markup, safe markup, links, headings, length, meta + pixel width, keyword stuffing, banned phrases from `Data/banned-phrases.php` + option `bbai_banned_phrases` + voice avoid phrases + filter `bbai_banned_phrases`, 8-word shingle duplicates, number provenance, input tokens, outcome promises, structural similarity). Any fail -> one regeneration with `EDITOR_FEEDBACK`, else drop. Otherwise one ANALYSIS call (`bbai_verify_v1`, 0.2, 1,500 tokens) and `Verify_Router` (create / regenerate once / drop as `rejected_by_verify`).
- Finalize: discard memory (place 3), `Reasoning_Composer` (five parts; evidence lines are the stored PHP texts only; rung-B line when the run had no search data), `SuggestionRepository::insert()` (idempotent on run + candidate id), `Throttle_Gate::consume()` per row, action `bbai_suggestion_ready( array $row )`. At run end `Finalize_Stage::on_run_completed()` releases the unused allowance and marks the run `completed_with_errors` when items were dropped or failed (`stats_json.generation`, `skipped`; note `failed_quality` when nothing was created and drafts failed).
- What WP-15 consumes: `payload.ops[]` {op, path, hash, block_name, new_html, markup, meta_field, new_value, op_reason, evidence_refs}, or `payload.post` {blocks_html, title, seo_title, meta_description, slug, excerpt, status draft, needs_input, link_ids}; `base_hash` = sha256 of `post_content` at generation; `needs_input` entries {id, kind, prompt, why, required}; `verify_json` {checks, verdict, reason, flags}.
- CLI (read only, no model call): `wp bbai generate show <run_id>`, `wp bbai verify checks <suggestion_id>`, `wp bbai blocks <post_id>`.

## Suggestions and discards (WP-15a)

Server-side suggestion domain without apply (15b adds preview, apply, undo, regenerate). Code in
`Suggestions/`, `Ops/`, `Discards/`; container ids `suggestions.machine`, `ops.executor`, `discards`,
`suggestions.upkeep`. Nothing in part a writes a post (grep-enforced in `ModuleGrepTest`).

- **State machine** (`Suggestions\SuggestionStateMachine`, SUG-080..083): `TRANSITIONS` maps
  from => action => allowed targets (first is the default; `save_inputs`, `regen_failed` and
  `restore` take `$context['to']`). Actions: `save_inputs`, `accept`, `apply_done`, `apply_failed`,
  `regenerate`, `discard_idea`, `discard_permanent`, `regen_done`, `regen_failed`, `expire`, `stale`,
  `undo` (stays `applied`, sets `undone_gmt`), `restore`, `unstick`, `fail`, `task_done`
  (manual tasks only). `transition( $id, $action, $context )` returns the row or `WP_Error`
  (`invalid_transition` with the current status + a warning, `not_found`, `reasoning_invalid`,
  `missing_input`); it is a CAS on the current status, writes one audit line (`channel=suggestion`,
  `AI-SUG-101..116`, ids only), sets `decided_*` on admin decisions and fires
  `bbai_suggestion_status_changed( $id, $new, $old )`. WP-14 rows (plain insert, `proposed` or
  `needs_input`, no `expires_gmt`) are valid starting states. `wp bbai suggestion transitions` prints
  the table.
- **Only writer**: no code outside the state machine (and WP-14's initial insert) writes
  `suggestions.status`; `SuggestionRepository::set_fields()` refuses `status`.
- **Reasoning gate** (`ReasoningSchema`, SUG-005): the five `Reasoning_Composer` parts, non-empty
  `why_this_post`/`what_changes`, evidence lines keyed `E<n>`/`B` that equal the stored PHP evidence
  text. A failing row cannot be accepted (`AI-SUG-001`) and the daily task moves it to `failed`.
- **Ops** (`OpSchema`, `BlockHasher`, `BlockLocator`, `OpExecutor`): v1 executes `replace_block`,
  `insert_after`, `delete_block`, `update_meta` `excerpt`; every other known op is `unsupported` until
  an executor is registered through `bbai_op_executors` (`'<op>'` or `'update_meta:<field>'` =>
  callable, WP-16). Max 12 ops; unknown op or `depends_on` to a missing op is invalid. The block hash is
  the `Block_Index` hash (A-15-4). Location: same path + hash -> ok; else the unique leaf with that
  hash -> relocated (`AI-APL-010`); else conflict. `OpExecutor::execute()` locates every op first and
  refuses the whole set on any conflict (`conflict` -> `AI-APL-009`, data `op_ids`), fills
  `[[INPUT:id]]`/`[[NEEDS:id]]` with escaped values (a surviving token -> `missing_input`), mutates
  through `Op_Applier_Preview::apply()` (one mutator, result equals the preview) and checks every
  untouched leaf kept its hash. Returns `{content, excerpt, changed_paths, relocated, conflicts}`;
  writes nothing.
- **Discards** (`Discards\DiscardService`): `discard( $id, regenerate|idea|permanent, {code, note},
  $user )` writes the `discards` row (scope variant/idea/permanent, fp columns copied, tokens
  `<lang>|...` from `Fingerprinter`, `fp_content` for variant) and the transition in one transaction,
  fires `bbai_suggestion_discarded( Suggestion, $mode )` and returns an undo token valid 10 s
  (`undo()`); after that only `restore( $discard_id )` (back to `proposed`, or `expired` past TTL).
  `bulk()` idea/permanent only, max 50, permanent needs the typed word `DISCARD`; `clear_all( 'CLEAR' )`
  restores every active row and is logged (`AI-SUG-117`). No bulk accept anywhere.
- **Upkeep**: `Suggestions\Stale_Watcher` on `post_updated` (priority 20) sets `needs_recheck` with one
  indexed UPDATE, no status change. Daily tasks through `bbai_daily_tasks`: `suggestions_expire`
  (`expires_gmt`, else `created_gmt` + `bbai_suggestion_ttl_days`, default 45), `suggestions_unstick`
  (`accepted` older than 5 minutes -> `proposed`, `last_error=accept_timeout`),
  `suggestions_reasoning` (gate failures -> `failed`).
- **15b adds**: preview service, apply under lock with revisions, undo, manual task flow, new-post
  delegation, regenerate job (calls `DiscardService::discard( ..., 'regenerate', ... )`) and the
  pipeline branch. CLI: `wp bbai suggestion show <id>` (status, type, ids, op count, reasoning valid).

## Apply, undo and regenerate (WP-15b)
- Approval only (owner brief): `Apply\ApplyService` (container `apply`) and `Apply\UndoService` (`undo`) refuse unless the acting user is the logged-in user, holds `bbai_review` and `edit_post` on the target, and the call is not from cron or WP-CLI (`AI-APL-001`). Nothing in `Jobs/`, `Pipeline/`, `Triggers/` or `Cli/` references them; only these two files write posts. No plan gate (D-007).
- `preview( $id )` (read only, WP-17 serves it): per op `{op_id, op, status ok|relocated|conflict|unsupported, before_markup (live post), after_markup, rationale}`, `after_content` (executor result), `accept_blockers` (required_inputs, no_ops, conflict, post_locked). An all-conflict `proposed` row becomes `stale`; `needs_recheck` is cleared.
- `apply( $id, $accepted_op_ids, $inputs, $user_id )` preconditions in order: approval (`AI-APL-001`), status `proposed` (needs_input filled in the same call; `applied` -> `already_applied`, 409 with the stored result, `AI-APL-002`), reasoning gate (`AI-SUG-001`), required inputs (`AI-APL-006`), accepted set non-empty, supported (`unsupported_op` -> `AI-SUG-013`) and `depends_on` closed (`AI-APL-007`), post exists / not trash / supported type / not builder-managed (`AI-APL-003`), core edit lock of another user (`AI-APL-004`, holder name in data).
- Then CAS `proposed -> accepted`, per-post lock `apply_<post_id>` (60 s, option `bbai_lock_apply_<post_id>`; held -> `AI-APL-005`, back to `proposed`), fresh read after `clean_post_cache()`, hash guard (fast path when `base_hash` equals `Hasher::content_hash()` or WP-14's sha256 of the content; else per-op location, relocation logged `AI-APL-010`; target edited -> `AI-APL-009`, nothing written; accepted excerpt op with the excerpt changed -> `AI-APL-008` + `stale`).
- Links (D-109): stored ops keep `a[data-link]`; at apply (and in the preview) each id is resolved through `Link_Target_Builder` (published, eligible, `bbai_link_target_ok`); an invalid target becomes plain text and is logged (`AI-SUG-121`).
- Write: `undo_snapshot` `{post_title, post_excerpt, post_name, post_content, post_status, post_modified_gmt, meta, applied_ops}` stored BEFORE any write; `RevisionGuard::before()` saves a core revision (revisions off -> warning `revisions_disabled`, snapshot only); filter `bbai_before_apply_allowed( true, $suggestion )` (WP_Error vetoes); action `bbai_before_apply( $suggestion, $ops )`; one `wp_update_post()` with ID, content and excerpt only, as the approving user (core kses for users without `unfiltered_html`; a kses difference is warning `AI-APL-011`, still success). Never post_status, post_date, post_author or post_name.
- After: `apply_done` with decided/applied fields, `applied_hash` (sha256 of the written content), revision ids, `ops_applied`, `payload.decisions`, `outcome_due_gmt` (+31 days, WP-16 measures); `clean_post_cache()` + `bbai_purge_post_cache( $post_id, $url )`; `bbai_after_apply( $suggestion, $post_id, $revision_id )`; audit `AI-SUG-119`. The lock is released in `finally`.
- Rollback: a failure after the write restores content and excerpt from the snapshot, status back to `proposed` with `last_error`, action `bbai_apply_failed( $suggestion, $code )`; if the restore does not stick: `AI-APL-012` error plus a "Manual check needed" row with the revision id.
- `complete_task()`: `manual_task` -> `applied`, no write. `merge_redirect`: only kept-post ops; the folded post and redirects stay manual. `new_post`: delegated to container `apply.newpost` (WP-16, not registered: `not_available`); `ALLOWED_NEW_STATUSES = array( 'draft' )`.
- Undo: `can_undo()` / `undo()`; same approval checks and apply lock; status `applied`, `undone_gmt` empty, within `bbai_undo_days` (30) else `AI-APL-022`; post content hash must equal `applied_hash` and title equal the snapshot, else `AI-APL-013` with the revision compare URL (no blind restore); restores the pre-apply revision, or the snapshot when revisions were off; sets `undone_gmt` (status stays `applied`); action `bbai_suggestion_undone( $id, $post_id )`; audit `AI-SUG-120`. No whole-run undo.
- Regenerate: `Jobs\RegenerateJob` (container `regenerate`) `request( $id, $reasons, $note, $user_id )` from proposed/needs_input/stale/expired; limit `min( 2, regenerate_per_suggestion )` (`AI-SUG-010`); 5 queued per user (`rate_limited`); variant discard + `regenerate_requested`; one `post` run (trigger manual) through `Run_Factory` with `settings_json.regenerate`; a refusal (`run_active`, throttle, consent) reverts the discard and the status. Pipeline: `Orchestrator::stage_order( 'post', $settings )` = execute, verify, finalize; the execute handler is wrapped so the one edit job with EDITOR_FEEDBACK (reasons, note, "Previous attempt rejected" summary) is seeded; `Finalize_Stage` stores the new version (origin regenerate, parent_id, version + 1, regen_count + 1, inputs carried) and consumes one unit; the parent becomes `superseded` (`bbai_suggestion_ready`) or returns to its previous status with `last_error = regen_failed` (`bbai_run_completed`).
- CLI (read only): `wp bbai suggestion preview <id>` prints op id, op and status, no post text. No CLI apply, undo or regenerate.
- WP-16/17 plug in: `apply.newpost` (NewPostCreator, drafts only), `bbai_op_executors` (SEO/alt/link/slug ops; v1 refuses them until dispatched), REST routes over these services.

## New posts and authorship (WP-16a)

- `Apply\NewPostCreator` (container `apply.newpost`): `create( array $row, array $inputs, int $user_id ): array|WP_Error`, reached only through `ApplyService::apply()` (logged-in acting user, not cron/CLI, `bbai_review`, plus the type's `create_posts`). Type must be in `bbai_supported_post_types` and never `product` (`AI-APL-003`). Status is always `draft` (`ApplyService::ALLOWED_NEW_STATUSES`); a requested `publish`/`future`/`private`/`pending` is coerced and logged `AI-APL-020`, and a `wp_insert_post_data` guard keeps `draft` against other filters. `[[NEEDS:`/`[[INPUT:` tokens use the WP-15a replacer (`AI-APL-006` if one survives); `<svg`/`<canvas` refused (`AI-SUG-006`). Categories must exist in a hierarchical taxonomy of the type (never created); tags by existing name, new ones only with setting `allow_new_tags`. `post_name` only when unique. No `meta_input`, no date, no featured image, no media. Insert error: nothing created, row back to `proposed`, `last_error = insert_failed`, `AI-APL-021`. After insert: `DisclosureMeta::record()`, `ImageBrief::store()`, `AuthorResolver::advance()`, `apply_done` with `created_post_id`; action `bbai_after_new_post( $suggestion, $post_id )`. Result `{status, post_id, edit_url, author_id, warnings[], seo_pending[]}`; `seo_pending` names `seo_title`/`meta_description`/`focus_keyphrase` present in the payload (written in WP-16b). Lock `apply_newpost` serialises new-post applies (round-robin cursor).
- `Authoring\AuthorResolver` (container `authoring.resolver`): setting `authorship` inside `bbai_settings` (`mode` approver|single|round_robin|per_category, `user_ids`, `category_map`, `fallback_user_id`, `rr_cursor`); invalid users (missing, no `edit_posts`) skipped with `AI-SET-003`; all invalid -> approver. Never creates users. Edits never touch `post_author`.
- `Authoring\DisclosureMeta` (container `authoring.disclosure`): post meta `_bbai_assisted` JSON `{v:1, history:[{type, suggestion_id, run_id, provider, model, prompt_version, approved_by, approved_gmt, scope, ops_applied}]}`, newest 20, no text. Written for new posts and after every edit apply; the edit undo snapshot carries the previous value under `meta` and undo restores it. Admin post state "AI draft". Privacy exporter lists posts the user approved. Uninstall deletes `_bbai_*` post meta only on the delete-data path (existing sweep).
- `Authoring\DisclosureFilter`: settings `disclosure_enabled` (off), `disclosure_text`, `disclosure_scope` (`new_only`|`new_and_edited`). Off: no `the_content` callback, no query (setting read from the autoload cache). On: `the_content` priority 20, singular main query in the loop, filter `bbai_disclosure_text`, escaped, no link.
- `Images\ImageBrief`: up to 5 sanitised briefs in `_bbai_image_briefs` (alt <= 125 chars, `format_hint` enum). Never written into content, never fetched or uploaded.
- Open-draft guard: `NewPostCreator::open_ai_drafts()` (drafts/pending with a `new_post` record, capped 200); at or above `bbai_max_open_ai_drafts` (15) the plan run gets 0 new posts and one info row `AI-SUG-014`.
- CLI (read only): `wp bbai authorship show` (mode and valid user ids).

## SEO adapters and alt text (WP-16b)
- `Contracts\SeoAdapter`: `id()`, `is_active()`, `supports( $field )`, `get( $post_id, $field )` (raw, template variables kept), `set( $post_id, $field, $value )` (plain text via `sanitize_text_field( wp_strip_all_tags() )`; `''` deletes; never throws). Fields: `seo_title`, `meta_description`, `focus_keyphrase`.
- `Seo\SeoRegistry::active()` (container `seo.registry`, cached per request, `reset()`): setting `seo_adapter` (`auto` default | `yoast|rankmath|aioseo|seopress|none` | third-party id) wins only when that plugin is active, else `NullAdapter`; auto order Yoast (`WPSEO_VERSION`), Rank Math (`class RankMath`), AIOSEO (`function aioseo`), SEOPress (`SEOPRESS_VERSION`), then filter `bbai_seo_adapters` (id => adapter; non-contract objects ignored, log `AI-APL-026`). `writable_fields()` feeds stage 5 (`SITE_FACTS.writable_fields` = `title`, `excerpt`, `image_alt` + adapter fields). `noindex( $post_id )` is the D-109 link-target check (moved from ApplyService): Yoast `_yoast_wpseo_meta-robots-noindex = '1'`, Rank Math `rank_math_robots` contains `noindex`, SEOPress `_seopress_robots_index = 'yes'`, AIOSEO model `! robots_default && robots_noindex` (WP-16b2). Per-post flags only; a global "noindex this post type" setting is not detected.
- Keys (confirmed live on Yoast 29.1, Rank Math 1.0.285, AIOSEO 5.0.7, SEOPress 10.5.1; V-R5-4, WP-16b2): Yoast `_yoast_wpseo_title|_metadesc|_focuskw`; Rank Math `rank_math_title|rank_math_description|rank_math_focus_keyword` and SEOPress `_seopress_titles_title|_seopress_titles_desc|_seopress_analysis_target_kw` (both focus keys are comma lists: get the first entry, set replaces only the first and keeps the rest; `MetaAdapter::list_fields()`); AIOSEO only through `AIOSEO\Plugin\Common\Models\Post::getPost()` + `savePost()` (columns `title`, `description`, `focus_keyword` max 255, null when empty; savePost sanitizes and mirrors `_aioseo_title|_aioseo_description|_aioseo_focus_keyword` post meta), never SQL. AIOSEO focus read falls back to legacy `keyphrases.focus.keyphrase` only when the column is empty; that JSON is kept in sync when it already has a focus entry. Verify-read checks the canonical column. savePost nulls a title/description equal to the post type's default format, so such a write reports false.
- `Seo\OpExecutors::register` on `bbai_op_executors` (every context): `update_meta:<seo field>` and SRS names `update_seo_title|update_meta_description|update_focus_keyphrase` only when the adapter supports the field; `update_title`/`update_meta:title` (core `post_title`, written in ApplyService's one `wp_update_post`); `update_image_alt` (`Images\AltTextOp`, container `seo.alt`). Callable: `fn( int $post_id, array $op ): bool`.
- Apply order: hash guard (title/excerpt/SEO ops: `old_value` compared, else base rule, `AI-APL-008`), alt checks (`alt_not_allowed`, `AI-APL-024`), snapshot (adds `seo {adapter, fields}` and `attachment_alts {id: old}`, later `applied_title`), revision, `wp_update_post` (content, excerpt, title), then executors; any false -> full rollback incl. title, SEO fields and alts. SEO ops without an adapter are copy items: preview `unsupported`, never block accept, apply drops them to `rejected`.
- Undo restores title (revision or snapshot), SEO fields through the same adapter and alts; a different active adapter skips the SEO part (`warnings: [seo_adapter_changed]`, `AI-APL-023`).
- New drafts: `seo_pending` fields written through the adapter after insert; unsupported stay in `seo_pending`, failures add warning `seo_failed` (`AI-APL-025`), post kept.
- `AltTextOp`: op `{op: update_image_alt, attachment_id, new_value}`; image attachment referenced in the post (`wp-image-<id>`, block `"id":<id>` or its URL), `edit_post` on it, value <= 125 chars; writes `_wp_attachment_image_alt` only.
- CLI: `wp bbai seo status` (adapter id and fields, no values). No new phpcs ignores. `update_slug` stays unsupported.

## Outcomes, cache purge and history (WP-16c)
- `Outcomes\OutcomeMeasurer` (container `outcomes.measurer`; daily task `measure_outcomes` added through `bbai_daily_tasks`, SUG-170, JOB-011 step 9): rows `status = applied`, `undone_gmt` NULL, no `outcome_json`, `outcome_due_gmt <= now` (manual tasks: Done time `applied_gmt`/`decided_gmt` + 31 days). Batches of 50 by id until the 5 s budget ends; the rest waits for the next tick. No AI call, no post write; result through `SuggestionRepository::set_outcome()` (not a status change).
- Windows: 28 days before and after `applied_gmt` from weekly snapshot rows via `SnapshotRepository::window_page_totals()` (pro-rated, gsc preferred). New posts (`created_post_id`): first week with impressions > 0 within 90 days; windows are that first 28 days and the next 28 (none in 90 days -> `insufficient_data`). Site trend = summed page rows (no site-level row kind, A-16c-2). Verdict = page click change minus site trend: `improved` > +10 points, `declined` < -10, else `flat` (filter `bbai_outcome_thresholds` `{improved, declined}`, A-16c-1); a window without rows -> `insufficient_data`. Queries: the page's top 10 query rows (by before-window impressions; the stored evidence block has no query ids). Confounders: `post_edited_again` (post modified after the apply), always `seasonality_unknown`, `algorithm_update_unknown`.
- `outcome_json` = `{window_days: 28, change_kind, before, after, queries[], site_trend_pct, confounders[], verdict, measured_gmt}`; metrics `{clicks, impressions, ctr, position}` (impression-weighted position). `change_kind` = payload `change_kind`, else `mode`, else the type.
- `Outcomes\OutcomeSummary` (container `outcomes.summary`): `lines()` at most 10 "`<change_kind>`: N measured, M improved" lines once >= 3 outcomes (not `insufficient_data`, not undone) exist; `Plan_Stage` adds them as the `OUTCOMES` user block (untrusted false) before `INSTRUCTION`, no block when empty (PIP-201). `calibration_ratio()` median realised/estimated click gain over >= 10 outcomes with an `impact_estimate` `{low, high}`, clamped [0.3, 1.5]; read helper only (no impact-estimate code to wire yet).
- Caution text for WP-19: `AI-SUG-015` ("Search results change for many reasons. This compares before and after; it does not prove the change caused it.").
- `Cache\CachePurger` (container `cache.purger`) on `bbai_purge_post_cache( $post_id, $url )`: built-ins WP Rocket `rocket_clean_post`, LiteSpeed `do_action( 'litespeed_purge_post' )` (only with a listener), W3 Total Cache `w3tc_flush_post`, WP Super Cache `wpsc_delete_post_cache` (all VERIFY); WP-Optimize and SiteGround Optimizer omitted (no local copy to confirm function names; owner check). Filter `bbai_cache_purgers` (id => `fn( $post_id, $url ): ?bool`, null = not present). Each purger once per post state per request; false or a throw logs warning `cache_purge_failed` (`AI-APL-028`) and never changes the apply/undo result. Apply and undo results carry `cache_note` (`''`, or `AI-APL-027` "If your site uses a page cache or CDN, it may show the old version for a while." when no purger was present).
- `Suggestions\HistoryQuery` (container `history`, SUG-175): `list( $filters, $page, $per_page )` -> `{rows, total}`; decided rows (applied, partial, discarded, regenerated, undone, task_done) with id, decided_gmt, action, type, user_id, user, post_id, post_title, scope, verdict; filters `from`, `to`, `user_id`, `type`, `verdict`, `post_id`; only rows decided within `Entitlements::limit( 'history_retention_days' )`. `csv( $filters )`: fixed header, max 5,000 rows, every cell quoted, cells starting with `=`, `+`, `-`, `@`, tab get a leading `'`; never post content, inputs or reasoning. REST in WP-17, UI in WP-19.
- Repository methods (additive): `SuggestionRepository::outcome_due()`, `set_outcome()`, `measured_outcomes()`, `history()`, `history_count()`.
- CLI (read only): `wp bbai outcome show <id>` (verdict, numbers, query count), `wp bbai history export --format=csv [--from --to --user --type --verdict --post]` (stdout).
- New phpcs ignores: `CachePurger` LiteSpeed hook name (`PrefixAllGlobals`, third-party hook), CLI CSV echo (`EscapeOutput`, stdout CSV); see `docs/phpcs-ignores.md`.

## Builders, products and sensitive topics (WP-16d)
- `Ops\PostTypeRules` (container `ops.post_type_rules`, SUG-173/174) is the one rule source. Allowed op keys (`OpSchema::key()`): builder-managed post (`Builder_Detector` non-empty) -> title, excerpt, SEO meta, image alt only; `post`/`page` -> every known v1 op; `product` -> content ops (long description), excerpt (short description), title, SEO meta, alt (no slug, no taxonomy); other types -> content ops only with `editor` support, else title/excerpt/meta/alt. Filter `bbai_post_type_rules( $ops, $post )` may only remove ops (intersection). Used by `OpSchema::support( $op, array( 'post' => $post ) )` (refused -> `unsupported`), `Finalize_Stage::row()` via `PostTypeRules::filter_payload()` (refused ops dropped at generation, logged in payload `dropped_ops` `{op, reason}`; all dropped -> item dropped `op_not_allowed`) and `ApplyService` precondition 6 (`post_unavailable`, AI-APL-003, reason `builder_managed` or `op_not_allowed`).
- Product facts: an op on a product whose number/unit tokens differ from the current text (`changes_product_fact()`, text cleaned with `Number_Guard::plain()`) is dropped at generation (reason `product_fact`) unless the new tokens come from a needs-input value. No code writes `_price`, `_regular_price`, `_sale_price`, `_sku`, `_stock`, `_product_attributes` or any other Woo meta; `new_post` of type `product` is refused by `NewPostCreator`.
- `Pipeline\Builder_Task_Converter` (called by `Finalize_Stage::step()`): a builder post's content ops (replace/insert/delete/link) become one `manual_task` row "Edit in <Builder>" (`task_kind` other, `steps[]` `{n, heading, copy_text, action, old_text}` plain text, max 12, `why_not_automated` = AI-SUG-012 text, `target_post_id`, `verify.kind` none) with the source row's reasoning and evidence; title/excerpt/meta/alt ops stay an `edit_existing` row. UNIQUE `(run_id, plan_item_key)` -> the task row of a split uses `<key>~task`. `Execute_Stage` no longer drops builder items (they are generated so the copy text exists). "Mark as done" (`complete_task()`) sets `applied_gmt` and starts the outcome window; no post or builder meta write.
- `Suggestions\SensitiveTopicRules` (container `suggestions.sensitive`, SUG-178, PIP-202): digest `sensitive_topic` != none -> required needs-input `{id/key: reviewer, label "Who reviewed this for accuracy?", required: true, published: false}` (value kept in `input_values`; `OpExecutor::inputs_for()` skips unpublished inputs so it never fills a token), payload `sensitive_topic`, and `default_decision: reject` on claim ops (op has a `claims_to_verify[].op_index`, or its new text has a digit). New-post ideas inherit the most common topic of `overlap_post_ids` digests in `Plan_Stage::postprocess()`; a sensitive idea becomes `ignore` with `skip_reason` `sensitive_new_post_blocked` (log AI-SUG-016) unless setting `allow_sensitive_new_posts` (in `bbai_settings`, default false) is on; `NewPostCreator` refuses it too (AI-APL-003, reason `sensitive_topic`).
- `Apply\ApplyRateNote` (container `apply.rate_note`, SUG-177): `note( $user_id )` returns AI-APL-029 text when more than `bbai_apply_soft_cap` (25) edits or 5+ new drafts were applied site-wide in 24 hours, else null. Read only, never blocks; `ApplyService::preview()` returns it as `rate_note`. Repository method (additive): `SuggestionRepository::count_applied_since()`.
- Catalogue: AI-SUG-016, AI-APL-029; map `sensitive_new_post`, `apply_rate_note`, `builder_manual_task`, `op_not_allowed`, `product_fact`, `sensitive_topic`. No new phpcs ignores.

### WP-16 summary (16a..16d)
- 16a new posts (NewPostCreator, AuthorResolver, disclosure); 16b SEO adapters and alt text (+16b2 fixes); 16c outcomes, cache purge, history; 16d post type/product rules, builder copy tasks, sensitive-topic safeguards, apply-rate note. Nothing publishes, creates products, writes builder or Woo meta, or writes taxonomies beyond 16a's validated categories/tags on new drafts.

## REST (WP-17a)
- Namespace `bbai/v1` (`Rest\BaseController::NAMESPACE_V1`). Shared pieces (static): `BaseController::guard( $request, $cap, $cookie )` in this order: module gated off (`Loader::is_enabled()` false) -> 503 `bbai_module_disabled`; not logged in -> 401 `rest_not_logged_in`; lacking cap -> 403 `rest_forbidden`; `$cookie` and (Application Password used, or missing/invalid `X-WP-Nonce` for `wp_rest`) -> 403 `bbai_cookie_required` unless filter `bbai_allow_external_clients` is true; non-GET while `Migrator::is_read_only()` -> 409 `bbai_safe_mode`. `limit( $bucket, $user, $max, $window )` (transient `bbai_rl_<bucket>_<user>`, filter `bbai_rest_rate_limit( array( $max, $window ), $bucket )`, 429 `bbai_rate_limited` + `Retry-After`; counted only in the callback, after the guard). `error( $code, $data )` / `from_service( WP_Error )`: one table `BaseController::ERROR_MAP` maps service codes to SRS 08 5.4 REST codes and HTTP status; the message is the catalogue `admin_message`; only `id, op_ids, reason, field, result, revisions_link, user` pass through; 500s carry `log_id` (null until log ids exist). List helpers `list_args()`, `page()` (`per_page` <= 100, orderby allow-list), `paged()` (`X-WP-Total`, `X-WP-TotalPages`). `body_cap()` (256 KB decision routes, 1 MB others -> 413 `bbai_file_too_large`), `body( $request, $allowed )` (unknown keys -> 400), `confirm()` (428 `bbai_confirm_required` unless `confirm: true`).
- Validation order: core validates declared args before `permission_callback` (`class-wp-rest-server.php` `respond_to_request()`, verified on WP 7.2). The module keeps declared args and hooks `rest_request_before_callbacks` (`BaseController::permission_first`): for `/bbai/v1/` routes a pending `rest_invalid_param` / `rest_missing_callback_param` is replaced by the permission result when the permission callback refuses, so 401/403 always come before 400 (`RestOrderTest`). Bodies are also checked inside callbacks (unknown keys, nested shapes).
- `Rest\Permissions` is the single permission source: `can( $cap )`, `review_post( $row )` (bbai_review + `edit_post` on the STORED row's `post_id`; `create_posts` of the payload type for target-less new_post rows; else 403 `bbai_forbidden_post`), `read_post( $row )` (list filter, JOB-403), `edit_target( $row )`, `cookie( $request, $allow_external )`, `app_password_used()`. The five WP-04..13b controllers use `Permissions::cookie()` and `BaseController::limit()` with unchanged buckets, limits and codes (the step route still ignores `bbai_allow_external_clients`).
- `Rest\Schema`: `get( $name )`, `names()`, `add( $name, $properties )` for later parts. Built in: `SuggestionSummary`, `Suggestion`, `SuggestionPreview`, `ApplyRequest`, `ApplyResult`, `UndoResult`, `DiscardRequest`, `DiscardResult`, `BulkDiscardResult`, `RegenerateResult`. Core applies `_fields`.
- `Rest\SuggestionsController` (`ROUTES` table: method, path, cookie, edit_post, body cap, rate limit, callback, schema): GET `/suggestions` (status[], type[], post_id, run_id, search; summaries only via `SuggestionRepository::search()` / `search_count()`; rows the user cannot `read_post` are dropped from the page), GET `/suggestions/{id}`, GET `/{id}/preview` (+edit_post, `format=ops|html`, all-conflict -> 409 `bbai_stale_suggestion`), PATCH `/{id}` (+edit_post; `op_decisions` kept per user in transient `bbai_review_<id>_<user>` 30 days, `input_values` via `ApplyService::save_inputs()`), POST `/{id}/apply` (+edit_post; `base_hash` compared with the stored row, `accept_ops` = op indexes or op ids, `publish_status` only `draft` for new posts, `pending` refused), `/{id}/discard` (permanent needs `confirm: true`), `/{id}/undo-discard` (`token`; discarder only), `/bulk-discard` (<= 50 ids, permanent needs `confirm` and the typed `confirmation`), `/{id}/undo` (+edit_post, `confirm: true`), `/{id}/regenerate` (+edit_post, reasons from `DiscardService::REASONS`, note <= 300, 12/hour), `/{id}/task-done` (`done: true`), `/{id}/refine` (always 501). Body `post_id` is ignored (JOB-415). Responses never include provider, model, prompt version, tokens, cost or the undo snapshot; `input_values` only for users who can edit the target.
- Tests: `RestPermissionMatrixTest` iterates every `bbai/v1` route (later parts are covered automatically), `RestOrderTest`, `RestBaseTest`, `RestRateLimitTest`, `RestNoSecretsTest`, `SuggestionsControllerTest`; grep rule `ModuleGrepTest::test_wp17a_rest_rules`.

## REST (WP-17b)
- `Rest\RunsController` (`ROUTES`: method, path, cap, cookie, rate limit, callback, schema; buckets `runs_<key>`): GET `/runs` (R, 120/min; list args, `mode[]`, `status[]`, orderby `id|created_gmt|finished_gmt`; `Run` summaries: public columns, `scope`, `counts` only, no tokens/models/estimate/stats), GET `/runs/active` (R, 120/min; `RunStatus` with `cron_stale` (`Cron_Health::stale()`), `lock_held` (runner lock holder), `next_scheduled_gmt` (pending tick of the run, else next daily), `message_key` `run.<status>[.<pause_reason>]`, idle shape id 0 / `run.idle`), GET `/runs/{id}` (R; `Run` + `stage_counts` = jobs per status; 404 `bbai_not_found`), POST `/runs` (M, cookie, 6/hour; `RunCreate {mode: dry_run|analysis, scope{post_ids<=100, categories<=100, max_suggestions 1..30, max_new_posts 0..10}, estimate_id?, budget_cap_micros?, quality?}`; unknown keys 400; `dry_run` -> estimate per quality level, no row; `analysis` -> `Run_Factory::create( 'manual', 'analysis', $scope, $settings )` -> 201 `Run`), POST `/runs/{id}/pause|resume|cancel` (M, cookie, 30/min) and `/retry-failed|finish` (M, cookie, 12/hour) through `Jobs\Run_Control`. The step route stays in `RunnerController`.
- Run refusals (one table, `BaseController::ERROR_MAP`): `no_data_source` 412, `consent_required` 412, `no_provider` 412 (consent valid but no AI provider in it), `budget_exceeded` 409 `data.scope` day|month (cap already reached; per-run caps stay with the runner), `run_active` 409 `data.run_id`, `throttled` 429 `data.resets_gmt` (D-007: plan limits throttle, `entitlement_required` 403 is mapped but no run path answers it in v1). Error data keys added: `run_id`, `scope`, `resets_gmt`, `upgrade_url`.
- `Jobs\Run_Control` (container `runs.control`): `pause( $id )` queued|running|waiting -> paused (`admin`), `resume( $id )` paused -> running after `default_resume_check()` (no run/day/month cap already reached -> `budget_exceeded`; no open circuit -> `circuit_open`) and schedules the next slice, `cancel( $id, $keep_ready = true )` queued|running|paused|waiting -> cancelled (ticks cancelled; `keep_ready` false expires the run's proposed/needs_input rows through the suggestion state machine; rows are never deleted), `retry_failed( $id )` on a non-final run with failed jobs (`JobRepository::reset_failed()`, info log, next slice scheduled unless paused; none failed -> 409), `finish( $id )` running|paused|waiting -> completed_with_errors (`stats_json.note = finished_by_admin`). Every change is `RunRepository::transition()` (CAS) + `bbai_run_status_changed( $id, $to, $from )` + an info log row with the user id. Illegal -> `bbai_invalid_transition` 409.
- `Rest\Settings_Schema` is the one key list (type, enum/range, default, label key `settings.<key>`, `readonly`, `secret` false for all): every `Options::SET_*`, the `Support\Settings` keys, `languages`, `post_types`, `schedule {cadence, weekday, hour}`, `time_budget`, `seo_adapter`, `allow_external_clients`, `onboarding` (read only), `log_level` (option `bbai_log_level`), `budget.<key>` (sub keys of `bbai_budget`; `budget.currency` read only), `consent.payload_level` (read only; consent route owns it), `history_retention_days` (read only; plan limit). `Rest\SettingsController`: GET `/settings` (M, 120/min, `fields[]`), POST `/settings` (M, cookie, 30/min; partial merge, objects merged; unknown, read-only or wrongly typed key -> 400 `bbai_invalid_param` with `data.field` = the key; turning on `allow_external_clients` or `log_level=info` logs an info row with the user id, JOB-416), GET `/settings/schema` (M, 60/min). The `allow_external_clients` setting is now the default value of the `bbai_allow_external_clients` filter (`Permissions::cookie()`; the filter still wins).
- `Rest\StatusController` (buckets `status_<key>`): GET `/status` (R, 300/min; plan, usage, active `RunStatus`, `unread_count` through the seam filter `bbai_unread_count( 0, $user_id )` for WP-17e, `pending_review` = proposed + needs_input, setup progress), GET `/budget` (M; caps, spent day/month/run, `by_provider[] {id, unit, calls, spent_micros}` this month, `price_table_version`), GET `/entitlements` (M, 60/min; plan, label, trial, limits, usage, `upgrade_url` from filter `bbai_upgrade_url`, '' until WP-20), GET `/onboarding` (M; seven tasks `consent, google, ai, voice, budget, estimate, finish` with done/locked/reason `locked_consent|locked_connect`, derived from consent, connections, voice option, budget option, plus stored flags in `bbai_settings['onboarding']`), POST `/onboarding/{voice|budget|finish}` (M, cookie, 30/min; consent required 412; `budget {month_cap_micros?}`, `finish {run_first?, tours?}` locked 409 until Google and AI are connected; finish stores `run_first` only, it starts no run), GET `/consent/preview` (M, 30/min; newest published post: title, URL, 300-char excerpt with emails, IPs and card-like numbers removed, W90 metrics; `sample: true`, `external_request: false`), POST `/estimate` (M, cookie, 30/min; `{quality?, scope{post_ids}?}` through `Cli\Commands::estimate_run()` = the `wp bbai estimate` path; no row, `ai_calls: 0`; marks the estimate task), GET `/insights` and `/dashboard` (R, 60/min; `Candidate_Builder::instant()` lists + KPIs from `Window_Aggregator`, one shared query cached 60 s in transient `bbai_insights_cache`), GET `/connections` (M; `AiConnectionsController::connection()` per provider and `GoogleConnectionsController::connection()` per method; masked last 4 only), GET|PUT `/ui-state` (R; user meta `bbai_ui_state`; PUT keys `v, tours, resume_banner_dismissed_until, review, settings, notice_drawer_seen`, tours values null|done|hidden, depth <= 2, merged, > 4 KB -> 413).
- Schemas added: `Run`, `RunCreate`, `RunStatus`, `Estimate`, `Settings` (built from the key list at route registration), `SettingsSchema`, `Status`, `Budget`, `Entitlements`, `Onboarding`, `ConsentPreview`, `Insights`, `Dashboard`, `Connections`, `UiState`. Repository: `RunRepository::search()` / `search_count()` / `ORDERBY` (additive). CLI: `Commands::estimate_run()` extracted from `estimate_data()` (same plan).
- Tests: `RunsControllerTest`, `SettingsControllerTest`, `StatusControllerTest`, `RestNoSecretsTest::test_wp17b_responses_carry_no_secrets_or_prompts`, `ModuleGrepTest::test_wp17b_runs_settings_status_rules`; `RouteSecurityMatrixTest` now expects `/consent/preview` to exist (it asserted its absence before WP-17b).

## REST (WP-17c)
- `Rest\LogsController` (buckets `logs_<key>`): GET `/logs` (M, 120/min; `level` minimum, `channel`, `code`, `run_id`, `search` (message LIKE), `from`, `to`, list args; viewer window = oldest `LogPruner::cutoffs()`; rows redacted again and context keys `prompt|prompt_text|system|system_prompt|messages|instructions|post_content|content|body|html|new_html|old_html` dropped), GET `/logs/{id}` (M; + catalogue `admin_message`, `fix_action`), DELETE `/logs` (M, cookie, 6/hour; `{older_than_days?: 1..3650, confirm:true}`; without days = `LogPruner::clear_all()`), POST `/logs/debug` (M, cookie, 12/hour; `{duration: 15m|1h|24h|off}` -> `{until, until_gmt}`; `DebugWindow::start|stop` audit the user id), POST `/logs/client` (R, cookie, 10/10 min; `{message<=300, screen, code? AI-XXX-000}`; first line only, braces stripped, Redactor, warning row channel `rest`), GET `/ledger` (M, 60/min; `from`, `to` Y-m-d (default last 30 days), `group_by=day|run|model`; `LedgerRepository::sum_by()` / new `sum_by_run()`).
- `Rest\DiagnosticsController` (buckets `diag_<key>`): GET `/diagnostics/health` (M, 30/min; `force`; `[{id, status, message_key, fix_key, message, fix}]`, `message_key` = check code, `fix_key` = code when warn/fail), GET `/diagnostics/bundle` (S = `bbai_secrets`, cookie + nonce, 3/hour; `BundleBuilder::build()` + log context scrub + `to_json()`, sent as the JSON body with `Content-Disposition: attachment`, never written to disk; redaction failure -> 500 `bbai_redaction_failed` = AI-SYS-009), POST `/diagnostics/repair` (M, cookie, 12/hour; `{action: recreate_tables|reset_locks|reschedule_cron|reset_circuit, confirm:true, id?}`: `Migrator::ensure()`, expired module locks only (`compare_and_delete`), `jobs.queue->ensure_daily()`, `circuit->close()` for one id or all; health cache cleared; audit row).
- `Rest\ReportsController` (buckets `reports_<key>`): GET `/outcomes` (R, 60/min; `from`, `to` (measured day), `verdict`, list args; `{summary: OutcomeSummary::lines(), rows: [outcome show fields + type]}`), GET `/history` (R, 60/min; `user`, `post_id`, `from`, `to`, `action` (filters the page), list args; `history` container, plan retention), GET `/reports/export` (M, 6/hour; `kind=suggestions|outcomes|ledger|history`, `from`, `to`, `format=csv`; UTF-8 BOM + CSV, `text/csv`, printed raw by `rest_pre_serve_request` (`serve_csv`), never stored; kinds other than history via `Suggestions\ExportQuery` (`reports.export`) which reuses `HistoryQuery::csv_cell()`), GET `/seo/status` (M, 60/min; NEW route: `{adapter, detected[], writable_fields[]}`).
- `Rest\DiscardsController` (buckets `discards_<key>`): GET `/discards` (M, 120/min; `scope`, `post_id`, `type`, list args; `X-WP-Total` is a lower bound), DELETE `/discards/{id}` (M, cookie, 30/min; `{confirm:true}` -> `{restored:true, suggestion_id}` via `DiscardService::restore()`), POST `/posts/{id}/clear-quarantine` (R + edit_post on the path post, cookie, 30/min; `{confirm:true}` -> `{cleared}` via new `Quarantine\QuarantineService` (container `quarantine`), the only remover of `_bbai_quarantine`).
- CLI parity (`CliRestParityTest`): health, log tail, budget, plan status/usage, seo status, outcome show, history export (REST = BOM + CLI bytes), suggestion show.
- Full bbai/v1 route list so far: `/consent`; `/connections/ai/{provider}` (+`/test`); `/connections/google/detect|service-account|csv|test|property|{method}`; `/runs/{id}/step`; `/voice`, `/voice/redetect`; suggestions (WP-17a: list, show, preview, PATCH, apply, undo, discard, undo-discard, bulk, regenerate, task-done, refine); `/runs`, `/runs/active`, `/runs/{id}`, `/runs/{id}/pause|resume|cancel|retry-failed|finish`; `/settings`, `/settings/schema`; `/status`, `/budget`, `/entitlements`, `/onboarding`, `/onboarding/{task}`, `/consent/preview`, `/estimate`, `/insights`, `/dashboard`, `/connections`, `/ui-state`; WP-17c routes above.

## Abilities (WP-17d)
- Core checked: WordPress 7.2 (dev site and the PHPUnit install share `ABSPATH`, so the integration suite runs the real API). Verified names (`wp-includes/abilities-api.php`, `abilities-api/class-wp-ability*.php`): `wp_register_ability( $name, $args )` (only inside `wp_abilities_api_init`, name must match `^[a-z0-9-]+/[a-z0-9-]+$`), `wp_register_ability_category( $slug, $args )` (only inside `wp_abilities_api_categories_init`; `label` and `description` required), `wp_get_ability()`, `wp_has_ability()`, `wp_get_abilities()`, class `WP_Ability`. Args: `label`, `description`, `category`, `input_schema`, `output_schema`, `execute_callback`, `permission_callback`, `meta`. Meta keys: `meta.annotations.readonly|destructive|idempotent` (bool|null) and `meta.show_in_rest` (bool, default false; `meta.public` also exists, not used). A refused `permission_callback` makes `WP_Ability::execute()` return `WP_Error` `ability_invalid_permissions` (a `WP_Error` from the callback also raises `_doing_it_wrong`, so ours return bool). Input/output are checked with `rest_validate_value_from_schema()` (`ability_invalid_input` / `ability_invalid_output`).
- `Abilities\Registrar::hook()` (from `Bootstrap`, so only when the module boots) adds the two registry hooks only when `function_exists( 'wp_register_ability' )`; on older cores nothing is hooked and nothing warns. Both registry callbacks re-check `Loader::is_enabled()` and the filter `bbai_register_abilities` (default true). Core functions are called by name through `call_user_func()` because Plugin Check flags 6.9 functions against `Requires at least: 6.6` even behind `function_exists()`.
- Category `bbai`; five read-only abilities, all `readonly: true, destructive: false, idempotent: true`, `show_in_rest` = filter `bbai_ability_show_in_rest( false, $ability_id )`; no required-capabilities argument (JOB-455). Schemas in `Abilities\Ability_Schemas` (integers, never `number`).
  - `bbai/list-suggestions` (bbai_review): input `status[]`, `type[]`, `per_page` (1..50, default 20), `page`; output `{items: [SuggestionsController::summary()], total}`; rows the user cannot `read_post` are skipped (as GET /suggestions).
  - `bbai/get-suggestion` (bbai_review + `read_post` + `Permissions::review_post()` (edit_post) on the stored target; stricter than GET /suggestions/{id}, which needs read_post only): `{id, type, status, post_id, title, reasoning{why_this_post, what_changes, expected_benefit, risks} (600 chars each), ops[{op, block_count, default_decision}], needs_input[labels], evidence[ids]}`. Never markup, post content, input values, prompts or provider data.
  - `bbai/get-run-status` (bbai_review): `RunsController::active()` (same RunStatus as GET /runs/active).
  - `bbai/get-opportunities` (bbai_review): `StatusController::insights()` KPIs plus the number of rows per list (no list rows).
  - `bbai/get-budget-status` (bbai_manage, as GET /budget): caps (`currency`, run/day/month micros, run tokens, `warn_pct`) and `spent_run|day|month` from `StatusController::budget()`; no `by_provider`, keys or models.
- Kill switch (JOB-305): `BaseController::permission_first` (rest_request_before_callbacks) now answers 503 `bbai_module_disabled` for every bbai/v1 route when `Loader::is_enabled()` turns false after boot; before WP-17d the consent, AI/Google connection, runner step and voice routes did not. `KillSwitchSurfaceTest`: constant (separate process), filter and option each leave no route, ability or category.
- Grep rules (`ModuleGrepTest::test_wp17d_abilities_rules`): `Abilities/` has no `wp_update_post`, `wp_insert_post`, `update_post_meta`, `delete_`, `rest_do_request`, `$wpdb`, the required-capabilities argument, `destructive => true`, `wp_remote_` or old names.
- D-120: `Logging\TextKeys` (deny-list `prompt|prompt_text|system|system_prompt|messages|instructions|post_content|content|body|html|new_html|old_html`, recursive) runs in `Logger::record()` before redaction (never stored) and again in `BundleBuilder::log_rows()` (older rows, CLI and REST bundle alike); `LogsController::TEXT_KEYS`/`hide_text()` now use it.

## Notifications (WP-17e)

- `Notifications\Types`: closed catalogue of NTF-002 (17 types). Per type: default level, email class `digest|critical|none` (read by WP-17f), dedupe-key prefix (`Types::key( $type, $parts )`, <= 120 chars, parts reduced to `[a-z0-9_-]`), allowed action ids (max 3 per notice) and the "Only you can do these" group (`manual_task`, `connection_problem`, `ai_key_invalid`, `budget_paused`). Titles/bodies are catalogue strings with counts only (`Types::text()`). Unknown type -> `invalid_param`.
- `Notifications\NoticeService` (container `notifications`): `raise( $type, $dedupe_key, $fields )` (lock `notice_<md5>` 5 s; merge into the open row with the key: occurrences +1, updated_gmt, text refreshed; unread again only for `error` or a power-of-two count; NTF-120: a new `error` notice of a type already raised in the last hour merges into that row), `resolve( $key )` / `resolve_prefix( $prefix, $keep )` (dismissed_gmt + "Resolved."), `mark_read|mark_unread( $ids, $user )`, `mark_all_read( $user )`, `dismiss( $id, $user )`, `complete( $id, $user )` (manual task: `ApplyService::complete_task()` then `done_gmt`/`done_by`; 409 `invalid_transition` otherwise), `unread_count( $user )` (transient `bbai_unread_<user>` 60 s, keyed to option `bbai_notice_gen` which every raise/resolve/prune bumps; one COUNT on a miss), `list( $filters, $user )`, `prune()`. Broadcast rows (user_id 0) keep per-user state in user meta `bbai_notice_state` `{read, dismissed}` (500 each, oldest dropped). Text is plain, tag-stripped, key-like strings masked, title <= 120, body <= 500; `link` must pass `wp_validate_redirect` (off-site refused). Actions: `bbai_notice_created( $notice )` after insert; `bbai_notice_critical( $notice, $is_new )` on every raise of a critical-email type. `emailed_gmt` untouched (WP-17f).
- `Notifications\Center` (hooks only, lazy service, failures swallowed): `bbai_run_completed` (priority 20, after Finalize; review_ready per run with the proposed/needs_input count, else run_completed; clean run resolves run_failed), `bbai_run_status_changed` (failed/completed_with_errors -> run_failed `run_failed:<code>:<day>`; paused + `host_time_limit` -> host_limit; paused -> running/cancelled resolves host_limit and budget_paused), `bbai_budget_paused` (budget_paused per month), `bbai_circuit_opened` kind `auth` (ai_key_invalid `aikey:<provider>:auth`, google -> connection_problem), `bbai_circuit_closed` (resolves), `bbai_suggestion_ready` manual_task (step `text` and `why_not_automated` only; builder copy/old text stays on the suggestion), `bbai_suggestion_status_changed` (applied -> done, discarded/superseded/failed/expired -> resolved), `bbai_post_quarantined` (quarantine). Daily tasks (filter `bbai_daily_tasks`, priority 20): `notices_watch` (health fail -> health_issue, Google/Site Kit fail -> connection_problem, ok resolves; month spend >= `warn_pct` of a set cap -> budget_warning; proposed waiting >= 7 days -> review_pending per ISO week; >= 3 stale/expired -> stale_suggestions per ISO week; outcomes measured in the last 7 days -> outcomes_ready per ISO week; cleared quarantine mark resolves), `notices_prune` (NTF-030 ages, NTF-031 500-row cap, batches of 500, open manual tasks kept). `bbai_unread_count` seam of GET `/status` answered here.
- No source yet for `throttle_info`, `trial_ending`, `update_notes` (types exist; nothing raises them).
- `Rest\NoticesController` (cap `bbai_review`, buckets `notices_<key>`): GET `/notices` (300/min; `unread_only`, `group=all|unread|needs_you|fyi`, `before` cursor or `page`, <= 50 per page; headers `X-WP-Total`, `X-BBAI-Unread`, `X-BBAI-Next-Cursor`), GET `/notices/unread-count` (300/min, `{count}`), POST `/notices/{id}/read|unread` (120/min, Notice), POST `/notices/{id}/complete` (60/min, Notice; 409 if not an open manual task), POST `/notices/read-all` (30/min, `{updated}`), DELETE `/notices/{id}` (120/min, `{dismissed:true}`). Writes: cookie + nonce, empty body only. Schema `Notice`.
- D-122 (WP-17f): `steps` and `why` of a manual-task notice whose suggestion is bound to a post are returned only to users who can `edit_post` that post (site-level tasks: every reviewer; suggestion row gone: hidden). `NoticeService::item( $row, $state, $user_id )`; suggestion lookup injected (`notifications` container passes `repo.suggestions->find`).

## Email (WP-17f)
- `Notifications\Mailer` (container `email.mailer`) is the only `wp_mail` caller. Switches: constant `BBAI_NO_EMAIL`, filter `bbai_email_enabled` (false = no mail at all); filters `bbai_email_subject|body( $text, $kind, $user_id )` (output still guarded). `wp_mail_content_type` is added and removed inside the call (text/plain; text/html when setting `email_html`, built from the text: escaped lines, system fonts, inline styles, links with the URL as text, no images). From header untouched. `assert_safe()` refuses keys (`sk-`, `AIza`, `ya29.`, `Bearer`, PEM), `<script|img|iframe|style`, prompt markers, short links/`utm_`, URLs outside `admin_url()` and any line over 300 characters; refusal logged (warning, channel `email`). Failure (`wp_mail` false or `wp_mail_failed`): warning `AI-NTF-001` with the error code only; option `bbai_email_failures`; at 3 in a row option `bbai_email_muted_until` = now + 7 days and one `health_issue` notice `health:email` "Emails are not leaving this site". The test email ignores the mute and a success clears it.
- `Notifications\Email\Recipients` (container `email.recipients`): setting `email_recipients` (user ids), else consent `granted_by`, never `admin_email`; filter `bbai_email_recipients`; every id re-checked for `bbai_review` and an email address. Prefs user meta `bbai_email_prefs {digest: off|daily|weekly (default weekly), critical: bool (default true), hour?: 0..23 (default setting email_hour = 9)}`. Plan key `email_digest_min_interval_days` (`Entitlements::limit()`; Free 7, paid 1) clamps daily to weekly. Send history user meta `bbai_email_state {last_digest, retry, sent[], crit[], keys{dedupe_key: time}, folded, fold_logged}` (7 days kept).
- `Notifications\Email\DigestBuilder` (container `email.digest`): new waiting suggestions since the user's last digest (top 5 by priority + "...and N more"), waiting > 7 days, open manual tasks (count + 3 titles), digest-class notices with `emailed_gmt` NULL (`NoticeRepository::digest_unsent()`; set by `mark_emailed()` after a sent digest), critical mails held back. Rows the user cannot `read_post` are skipped. Titles: tags, URLs, keys and deny-list matches removed, one line, <= 90 chars. Null when nothing is new and nothing old waits.
- `Notifications\Email\Scheduler`: cron hook `bbai_digest` (hourly, scheduled at the next full hour from `bbai_daily` and `admin_init` once the module is installed; in `Options::CRON_HOOKS`/`Uninstaller::CRON_HOOKS`, so `CronQueue::clear_all()` and uninstall remove it; `bbai_notify_digest` stays reserved and unused). A tick sends when the site-time hour equals the user's hour and a period has passed (daily 1 day, weekly 7 days, minus 1 hour), or when one retry is pending after a failed send (one retry, never more). Ceiling 3 non-critical per rolling 7 days: the digest waits (content stays unsent) and info `AI-NTF-002` is logged once a day. Listener `bbai_notice_critical` -> `Email\CriticalMailer` (container `email.critical`): per recipient with `critical` on, one mail per dedupe key per 7 days, at most 3 per 24 h and 3 per rolling 7 days; over a cap the mail is folded (`folded` +1, shown in the next digest) and `AI-NTF-002` logged. Resolving sends nothing.
- Templates `app/Advisor/Templates/{digest,critical,test}.txt.php` return `fn( array $tokens ): [subject, body]` (SRS 10 2.2 texts, product name BuddyBot, literal text domain, translators comments). Footer: reason sentence + `Mailer::settings_url()` = `admin.php?page=bbai&tab=settings&section=notifications` (stable; the screen is WP-18).
- `Rest\NotificationPrefsController` (buckets `email_<key>`, schema `EmailPrefs`): GET `/notifications/prefs` (R, 120/min) and PUT (R, cookie, 30/min; `{digest?, critical?, hour?|null}`) for the current user only (`user_id` naming another user -> 403 `bbai_forbidden`); POST `/notifications/test-email` (M, cookie, 1/min per user -> 429; empty body; `{sent, enabled}`; to the current user only). Settings keys `email_recipients` (int[]), `email_html` (bool), `email_hour` (0..23) in `Settings_Schema`.
- Privacy: exporter/eraser cover user meta `bbai_email_prefs` and `bbai_email_state`; erase also removes the user from `email_recipients`. Uninstall: options `bbai_email_*` and user meta `bbai_*` already swept by prefix.
- Tests: `DigestTest` (AC-10-G, AC-10-H, daily/weekly, Free clamp, hour, ceiling + AI-NTF-002, notice mailed once, one retry, read_post filter, cron hook), `CriticalMailTest` (AC-10-I, 3 per 24 h fold), `MailFailureTest` (AC-10-J), `MailContentTest` (AC-10-K, guard, templates), `MailSwitchTest` (constant in a separate process, filter, content type scope, recipients, settings keys), `NotificationPrefsControllerTest`; grep rule `ModuleGrepTest::test_wp17f_email_rules`. Mail is captured with `pre_wp_mail`; nothing is sent.

### WP-17 summary (17a..17f)
- Routes (bbai/v1; R = `bbai_review`, M = `bbai_manage`, S = `bbai_secrets`; every write needs cookie + `wp_rest` nonce; every route 503 when the module is off): consent, AI and Google connections, `/runs/{id}/step`, voice (pre-17); suggestions list/show/preview/PATCH/apply/undo/discard/undo-discard/bulk/regenerate/task-done/refine (17a); `/runs`, `/runs/active`, `/runs/{id}` + pause/resume/cancel/retry-failed/finish, `/settings` (+ schema), `/status`, `/budget`, `/entitlements`, `/onboarding`, `/consent/preview`, `/insights`, `/dashboard`, `/connections`, `/ui-state` (17b); `/logs`, `/logs/{id}`, `/logs/debug`, `/logs/client`, `/ledger`, `/diagnostics/health|bundle|repair`, `/outcomes`, `/history`, `/reports/export`, `/discards`, `/posts/{id}/clear-quarantine` (17c); `/notices`, `/notices/unread-count`, `/notices/{id}/read|unread|complete`, `/notices/read-all`, DELETE `/notices/{id}` (17e); `/notifications/prefs`, `/notifications/test-email` (17f). Exact caps, limits and schemas per route: the 17a..17f sections above.
- Abilities (17d): `bbai/list-suggestions`, `bbai/get-suggestion`, `bbai/get-run-status`, `bbai/get-opportunities`, `bbai/get-budget-status` (read only, WP 6.9+).
- Notices (17e): 17 types, container `notifications`, actions `bbai_notice_created`, `bbai_notice_critical`; unread count for the admin bar = `NoticeService::unread_count( $user_id )` (also GET `/notices/unread-count`, header `X-BBAI-Unread`, `/status.unread_count`).
- Email (17f): digest, critical, test; this section.

## Admin UI (WP-18a)
- PHP (`app/Advisor/Admin/`, admin context only, wired by `Admin\Menu::register()` in `Bootstrap`): `Menu` (top-level "BuddyBot", slug `bbai`, cap `bbai_review`, icon `dashicons-lightbulb` placeholder, position 58.7; submenus Overview `bbai` (R), Review `bbai-review` (R), Settings `bbai-settings` (M), Logs and health `bbai-logs` (M); badge = `Rest\StatusController::pending_review_count()` (same source as `/status.pending_review`), core `awaiting-mod` markup + screen-reader text, hidden at 0, 0 while the schema is not installed); hook suffixes are the ones WordPress returns (`Menu::hooks()`, `Menu::page_for_hook()`), never hardcoded. `Redirects` on `load-<top-level hook>`: `page=bbai&tab=settings[&section=x]` -> `page=bbai-settings[&section=x]`, `page=bbai&tab=logs|runs|ledger|health` -> `page=bbai-logs&tab=<same>`; other args dropped. `PageFrame`: `.wrap.bbai-wrap`, H1, `hr.wp-header-end`, `#bbai-root[data-screen]`, noscript. `Assets`: only on the four stored hooks; handle `bbai-screen-<screen>` (`setup` when `page=bbai&view=setup`, else `overview`; `review`, `settings`, `logs`), deps from `build/<screen>.asset.php` + `wp-api-fetch` (core nonce middleware; no second nonce printed), `wp_set_script_translations( handle, 'buddybot-ai-custom-ai-assistant-and-chat-agent', languages/ )`, style with `rtl` = `replace`, `window.bbaiBoot` (inline before: `restRoot, screen, assetsUrl, caps{review,manage,secrets}, plan{key,label}, features{multi_provider, webhook_notifications, refine_panel, image_generation, white_label, client_reports}, siteTz, docsUrl (filter bbai_docs_url, default empty), adminUrl, version`). `AdminBar`: node `bbai-bell` for `bbai_review` users in wp-admin, title "BuddyBot" or "BuddyBot: N new" (`NoticeService::unread_count`), link `admin.php?page=bbai&tab=notifications`, no script. Kill switch: no menu, no node, no enqueue.
- JS (`app/Advisor/assets/`): `@wordpress/scripts` 35.0.0 (last release that runs on Node 20; 36+ need Node 22), exact pins, `package-lock.json` committed, `node_modules/` git-ignored and in `.distignore`. One webpack entry per screen (`setup, overview, settings, logs, review`), no dynamic chunks; `@wordpress/*` and React come from core handles. `build/` is committed and must match a fresh build byte for byte. Rebuild: `cd app/Advisor/assets && npm ci && npm run build`.
- Source layout: `src/api/client.js` (`path()`, `get/post/put/del`, `request()`, `normaliseError()` -> `{code,message,data,kind}`; kind `expired` for `rest_cookie_invalid_nonce`, `module_off` for 503 `bbai_module_disabled`, `network`, `error`); `src/store/` (store `bbai`: slices `boot`, `status`, `uiState` as `{data,isLoading,error}`, `app{sessionExpired,moduleOff}`; thunks `fetchStatus`, `fetchUiState`, `saveUiState`, `logClientError(message, screen)`; `polling.js` `createPoller()` 5 s while a run is active and visible, 15 s after 2 min, stops while hidden); `src/shell/` (`Shell`, `ErrorBoundary`, `Toasts` + `useToast()`, `EmptyState`, `Skeleton`, `StatusBadge`, `Meter`, `Sparkline`, `ModuleOff`, `SessionExpired`, `useUrlState(key, allowed, fallback)`, `mount(screen, Component)`, `shell.scss`); `src/screens/<name>/{index.js,Screen.js}`.
- Harness `js` step: `lint:js` (ESLint 9 flat config `eslint.config.cjs` = wp-scripts default, `@wordpress/eslint-plugin` recommended incl. jsx-a11y), `lint:style`, `test` (Jest via `jest.config.js`, `@testing-library/react`, `jest-axe`), `build:check` (rebuild to a temp dir, byte compare), `check:size` (gzip: setup/overview/settings/review 60 KB, logs 120 KB, CSS 15 KB; fail above +10%), `check:i18n` (AST via `@babel/parser`: gettext calls need the literal domain; no bare JSX text). Missing `node_modules` -> fail "run npm ci in app/Advisor/assets".
- Adding a screen section (18b..18e): put components under `src/screens/<name>/`, read data with `useSelect( ( s ) => s( 'bbai' ).getX() )` from a new slice (reducer case via `SLICE_*` actions and a `load( slice, call )` thunk), call REST only through `api/client.js`, show `Skeleton` / error `Notice` with retry / `EmptyState`, toasts with `useToast()`, tab/section with `useUrlState`. Tests: mock `@wordpress/api-fetch` (`jest.mock( '@wordpress/api-fetch', () => jest.fn() )`), render inside `RegistryProvider` with a fresh `createRegistry()` + `store` + `noticesStore`, and run `axe()` on every state (see `src/screens/test/screens.js`).
