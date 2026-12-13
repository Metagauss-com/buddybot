# AI Content Automator module (`app/AIAdvisor/`)

Removable module of Download Plugin. Namespace `DPWAP\AIAdvisor`, prefix `dpwap_ai_` / `DPWAP_AI_`,
text domain `download-plugin`. Spec: SRS 02 (architecture), 03 sect. 13 (uninstall). Core surface it may
use: `CORE-CONTRACT.md`. Excluded from the release zip via `.distignore` (with `CORE-CONTRACT.md`).

## Core seams (the only core edits)
- **S1** `download-plugin.php`, right after `require_once ... vendor/autoload.php`:
  `// AI Content Automator module (removable), see app/AIAdvisor/README-MODULE.md.`
  `class_exists( '\DPWAP\AIAdvisor\Loader' ) && \DPWAP\AIAdvisor\Loader::register();`
- **S2** the old `if( !is_admin() ) return;` (top of file) moved below S1 as
  `if ( ! is_admin() ) { return; }`. Constants, `dpwap_add_utm_params()`, `wp_upload_dir()` and the
  Composer autoloader now run on every request; everything from the activation hooks down stays admin-only.
  `DPWAP_VERSION` is defined only `if ( ! defined( 'DPWAP_VERSION' ) )` (ARC-137).
- **S1-U** first statement of `dpwap_func_uninstall()`:
  `class_exists( '\DPWAP\AIAdvisor\Uninstaller' ) && \DPWAP\AIAdvisor\Uninstaller::run();`
  The module never calls `register_uninstall_hook` or listens on `uninstall_{plugin}`; core has no `uninstall.php`.
- **S3** `do_action( 'dpwap_after_download', $type, $slug, array( 'user_id' => ... ) )`, generic core API
  with no module reference. Call sites: `CORE-CONTRACT.md`.

## Kill switch (evaluated in `Loader::register()`, first match wins)
1. Constant `define( 'DPWAP_AI_DISABLE', true );` in `wp-config.php`.
2. Filter `dpwap_ai_enabled` returning false. At S1 time only mu-plugins and plugins loaded before
   Download Plugin can hook it.
3. Option `dpwap_ai_module_enabled` = `'0'` (read through `wp_load_alloptions()`, no extra query).
4. Code level: comment out the S1 line. Core keeps working.

When off, `Loader::boot` is never added: no module hook, include, query or output. Uninstall (S1-U)
still runs.

## Runtime gate (`Loader::gate_reason()`, on `plugins_loaded` priority 20)
Codes, first failure wins: `php_version` (< 7.4), `wp_version` (< 6.6), `ext_json`,
`ext_openssl_or_sodium`, `utf8mb4_db`, `not_standalone_dup` (`DPWAP_AI_LOADED` already defined).
A failure stores the code in transient `dpwap_ai_gate_reason` (12 h) and shows one admin notice on the
Plugins screen and Download Plugin screens. The module's own files are never included.

## PHP 5.6-safe files
`Loader.php` and `Uninstaller.php` only (checked with PHPCompatibilityWP `testVersion 5.6-`). Every other
file may use PHP 7.4 syntax and is loaded only after the gate passes.

## Request context caveat
`Loader::context()` returns `cli`, `cron`, `ajax`, `rest`, `admin` or `front`. At `plugins_loaded`
`REST_REQUEST` is not yet defined, so REST requests report `front`. Later work packages register REST
routes on `rest_api_init` in the `front` context; no URL sniffing is done.

## Removal (SRS 02 sect. 7)
Ship the purge release first, then delete `app/AIAdvisor/`, the S1 comment + line and the S1-U line.
S2 and S3 may stay. Because S1 and S1-U use `class_exists`, core keeps working even if only the folder
is deleted (tested: Composer PSR-4 `class_exists` on a missing file returns false silently).

## Extraction
See SRS 02 sect. 6. `Support/CoreBridge.php` is the only class that reads core and is what a standalone
build stubs.

## Deviations from SRS 02 section 5 tree
- `Loader.php` does not register uninstall (S1-U calls `Uninstaller::run()` directly, ARC-170).
- Only `Support/CoreBridge.php` exists under `Support/`; other folders arrive with their work packages.

## Storage (WP-03)
- Repositories live in `Storage/Repository/` (namespace `DPWAP\AIAdvisor\Storage\Repository`, PSR-4 of the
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
