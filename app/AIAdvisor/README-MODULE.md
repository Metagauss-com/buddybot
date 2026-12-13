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
- `Uninstaller.php` is a stub in WP-01 (no `purge()` yet; WP-03).
- Only `Support/CoreBridge.php` exists under `Support/`; other folders arrive with their work packages.
