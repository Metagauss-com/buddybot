# Optional Download Plugin integration (ARC-112, ARC-161)

Download Plugin is OPTIONAL (D-076): BuddyBot never requires it and has no `Requires Plugins:` header.
The module may use ONLY the Download Plugin surface below, and only through
`Support/CoreBridge.php` (except a future plain `add_action` listener on `dpwap_after_download`).
Every row is optional and may be absent; `CoreBridge` detects it at call time.

| Surface (optional, may be absent) | Kind | Notes |
|---|---|---|
| `DPWAP_PLUGIN_FILE` | constant | Defined on every request (before the S2 gate). |
| `DPWAP_VERSION` | constant | Every request; idempotent define (ARC-137). |
| `dpwap_is_pro_active()` | function | Declared unconditionally after the gate, so PHP hoists it and it exists on every request, but outside admin it loads `wp-admin/includes/plugin.php`. Use only via `CoreBridge::is_pro_active()` in admin; entitlements use stored licence status (ARC-138). |
| `dpwap_free_download_count` | option, read-only | Incremented by core `\DPWAP\Main::dpwap_record_free_download()` (skipped when Pro is active). |
| `dpwap_pro_*` | options, read-only | Never written by the module. |
| `dpwap_download_plugin_loaded` | action | Admin requests only (fired by `dpwap_plugin_loaded()`). |
| `dpwap_after_download` | action | Every request type that serves a download; see below. |

## `dpwap_after_download`

```php
do_action( 'dpwap_after_download', string $item_type, string $item_slug, array $context );
// $item_type: 'plugin' | 'theme' | 'post'
// $context:   array( 'user_id' => int ) only. No IP, no user agent.
```

Call sites (one action per downloaded item):

| File:line | Function | Type | Slug | Fires |
|---|---|---|---|---|
| `app/Plugins/Base.php:320` | `dpwap_plugin_download_action()` | plugin | `$dpwap_download` | After `readfile()`/`unlink()`, before the counter call and `exit`. |
| `app/Plugins/Base.php:401` | `dpwap_plugin_multiple_download_func()` (AJAX `dpwap_plugin_download_url`) | plugin | `$folderpath` | Once per plugin of a bulk download: `assets/js/multiple.js` sends one AJAX request per checked plugin, each builds that plugin's zip; the browser later fetches the zips from `uploads/dpwap_plugins/` via hidden iframes (no PHP). Before the counter call, so the core counter and the action both count once per plugin. |
| `app/Themes/Base.php:71` | `dpwap_theme_download()` | theme | `$dtwap_download` | After `readfile()`/`unlink()`, before the counter call and `exit`. |
| `download-plugin.php:249` | `dpwap_handle_download()` | post | `$post_id` | Single post/page CSV export, just before `dpwap_export_bulk_csv()` (which sends and exits). No counter call (unchanged). |
| `download-plugin.php:291` | `dpwap_handle_bulk_download()` | post | `$post_id` | Bulk post CSV export, once per post inside the existing loop, before the CSV is sent. No counter call (unchanged). |

The action is placed before the core counter call so it also fires for Pro users (the counter returns
early when Pro is active). User, comment and term CSV exports do not fire it.

## Behaviour when Download Plugin is absent
`CoreBridge::core_present()` false, `core_version()` '', `is_pro_active()` false (also false outside
wp-admin), `free_download_count()` 0. `dpwap_after_download` is simply never fired. No other Download
Plugin symbol is referenced (`bin/check-standalone.sh`). The call-site table above documents the emitter
in Download Plugin 3.0.0; line numbers refer to that plugin.
