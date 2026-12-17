# Site Kit spike (WP-09) - FROM SOURCE, NOT FROM A LIVE INSTALL

Dev only (bin/ is distignored). Read 2026-12-17 from `google/site-kit-wp` branch `main` on GitHub (raw files; no release tag pinned, commit not recorded by the fetch tool). Mark rows VERIFIED only after the owner-run live check below.

| Route (namespace `google-site-kit/v1`) | Method | Params / keys | Permission (from source) | Status |
|---|---|---|---|---|
| `core/modules/data/list` | GET | items: `slug, name, active, connected, owner{id,login}, shareable, ...` | `VIEW_SPLASH` or `VIEW_DASHBOARD` | from source (`includes/Core/Modules/REST_Modules_Controller.php`) |
| `modules/search-console/data/searchanalytics` | GET | `startDate`, `endDate` (Y-m-d; invalid -> last 28 days), `dimensions` (comma list), `limit` or `rowLimit`, `url` (page filter). Default row limit 1000; NO cap in Site Kit code; no `startRow` -> no paging. Response: the API `rows` list `{keys[], clicks, impressions, ctr, position}` | default `VIEW_POSTS_INSIGHTS` (or datapoint-specific) | from source (`Search_Console/Datapoints/Search_Analytics_Trait.php`) |
| `modules/search-console/data/settings` | GET | `propertyID` | `VIEW_SPLASH` or `VIEW_DASHBOARD` (view-only keys for non-admins) | key VERIFY |
| `modules/analytics-4/data/settings` | GET | `propertyID` | same | key VERIFY (file not read) |
| `modules/analytics-4/data/report` | GET | not read | - | NOT BUILT (A-09-11): `fetch_ga4_report()` returns `google_not_supported` |
| `core/user/data/authentication` | GET | `authenticated` | - | not used in code (fixture only) |

Build choices: pairs (`page,query`) are requested in one call; a row with fewer keys than dimensions -> `meta.skipped = no_pair_data`. Limit capped at 25,000 (Search Console API maximum). 404 / `rest_no_route` / non-list response -> `sitekit_incompatible` (24 h). Refusal codes `rest_cannot_access`, `rest_login_required`, `rest_disabled`, `rest_not_logged_in`, `rest_authentication_required` -> `rest_blocked` (security layer); other 401/403 (incl. core `rest_forbidden` from Site Kit's own callback) -> `sitekit_permission` / `needs_reauth`. This split is a heuristic: confirm on a live site.

## Owner-run live check (public test site; Site Kit cannot connect on `.test`)
1. Install and connect Site Kit (Search Console + Analytics) on a public throwaway site; give BuddyBot Google consent.
2. `wp dpwap-ai google test sitekit` as the admin who connected Site Kit (stores the owner user). Expect `sitekit pass`.
3. `wp dpwap-ai google status`; compare one `searchanalytics` response with `tests/ai-advisor/fixtures/google/sitekit/searchanalytics_ok.json`.
4. Check: `limit` above 25,000 honoured or capped; `dimensions=page,query` returns 2 keys per row; a dashboard-sharing-only user (no Site Kit setup cap) gets 403; record the Site Kit version and update this file.
