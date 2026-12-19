# Visual QA runner (WP-QA-a)

Dev tool only. `tests/` is in `.distignore`, so nothing here ships in the release zip
(guarded by `ModuleGrepTest::test_wpqaa_visual_runner_not_shipped`).

Takes full-page screenshots of every BuddyBot admin screen with Playwright (headless Chromium)
on a separate local site and writes layout checks. The owner's dev site is never used.

## Screenshot site (one-time setup)

Herd serves `~/Herd/<name>` as `https://<name>.test`.

```bash
D=~/Herd/buddybot-dev; S=~/Herd/buddybot-shots
mkdir -p $S/.tools $S/wp-content/plugins $S/wp-content/themes
rsync -a --exclude wp-content --exclude wp-config.php --exclude .tools --exclude wp-cli.phar $D/ $S/
rsync -a $D/wp-content/themes/ $S/wp-content/themes/
cp $D/wp-cli.phar $S/.tools/wp-cli.phar
ln -sfn $D/wp-content/plugins/buddybot-ai-custom-ai-assistant-and-chat-agent \
        $S/wp-content/plugins/buddybot-ai-custom-ai-assistant-and-chat-agent
```

`wp-config.php`: copy `wp-config-sample.php`, set `DB_NAME` to `buddybot_shots`, `DB_HOST`
`127.0.0.1` and the same local MySQL user as the dev site (never commit it), fresh salts, and add:

```php
define( 'BBAI_FREEMIUS_DISABLE', true ); // No Freemius opt-in screens or requests.
define( 'WP_ENVIRONMENT_TYPE', 'local' );
```

Create the empty database `buddybot_shots` (Herd has no `mysql` client on PATH; a one-line PHP
`mysqli` `CREATE DATABASE` works), then:

```bash
. ~/Herd/buddybot-shots/.tools/env.sh      # defines wpshots()
PW=$(openssl rand -hex 16)
printf 'user=shots\npassword=%s\n' "$PW" > ~/Herd/buddybot-shots/.tools/shots-login.txt
chmod 600 ~/Herd/buddybot-shots/.tools/shots-login.txt
wpshots core install --url=https://buddybot-shots.test --title="BuddyBot Shots" \
  --admin_user=shots --admin_password="$PW" --admin_email=shots@example.test --skip-email
wpshots plugin activate buddybot-ai-custom-ai-assistant-and-chat-agent
```

`.tools/` holds the login file and the Playwright auth state; it has its own `.gitignore` (`*`)
and sits outside every repo.

## Running

Always through `run.sh`: it wraps the run in `caffeinate -dimsu` so the Mac stays awake.
Run one screen group at a time.

```bash
bash tests/visual/run.sh --state start --only overview          # 3 PNGs (1440, 960, 782)
bash tests/visual/run.sh --state start --only settings          # groups: overview, review, settings, logs, forms (setup task bodies via #task-n, overview notifications)
bash tests/visual/run.sh --state start --only settings-plan --width 960
bash tests/visual/run.sh --state start --only logs --resume      # skip PNGs newer than the build
bash tests/visual/run.sh --state start --tours                   # first popover of every tour
```

Tour state (WP-QA-d2): screen runs default to `--no-tours`, which marks every tour `done` for the
screenshot user (PUT `/bbai/v1/ui-state`) before capturing, so auto-started popovers do not
distort the screen reports. `--tours` resets every tour to not seen first and captures the
popovers.

```bash
```

`--only` takes a screen name from `screens.json` (exact match wins) or a group name.
Output: `$PLAN/build/screenshots/qa/<state>/<screen>-<width>.png`, `INDEX.md`,
`layout-report-screens.{json,md}` and `layout-report-tours.{json,md}` (reports merge across runs).
`$PLAN` defaults to the BuddyBot 2.0 planning folder; override with `BBAI_PLAN`.

Browser: the newest cached `chromium_headless_shell-*` under `~/Library/Caches/ms-playwright`
(no download); override with `BBAI_CHROME`. Playwright is imported from
`app/Advisor/assets/node_modules` (no new dependency). All requests to hosts other than the
shots site are aborted.

## Layout checks (warnings only, exit 0)

| Check | Meaning |
| --- | --- |
| `page-overflow` | document wider than the viewport |
| `text-overflow` | element in `#wpbody-content` with visible overflow whose content is wider than its box |
| `leaves-parent` | static element whose box sticks out of its parent |
| `shell-narrow` | `#bbai-root` shell narrower than `#wpbody-content` minus 40px |
| `content-narrow` | main content column under half the shell width at >= 960px |
| `layout-shift` | CLS over 0.05 within 2 s after load (measured before the capture); the detail lists up to 8 moving nodes as `tag.class y old->new h old->new (entry value)` |
| `settings-jump` | a Settings section whose content left, content width or shell width differs from Connections |
| `word-broken` | a word whose letters sit on more than one line (the break fell inside the word because its box is narrower than the word); breaks after a hyphen or slash are allowed (WP-21c) |
| `tour-*` | popover under 280px wide, text clipped or overflowing, or outside the viewport |

## Mockups (WP-QA-c)

`--mockups` shoots the chosen design-lab options (D-028..D-032: settings, onboarding,
dashboard, dashboard-drawer from option 5, logs, review) at 1440, 960 and 782 into
`$PLAN/build/screenshots/qa/mockups/<name>-<width>.png`. The files are opened over `file://`
with every http(s) request aborted; no login and no site are involved. `--only <name>` and
`--width <n>` work as for screens.

```bash
bash tests/visual/run.sh --mockups
bash tests/visual/run.sh --mockups --only review --width 1440
```

## Lint

`tests/visual/*.mjs` is outside `app/Advisor/assets` and so outside `npm run lint:js`
(which lints `src`, `bin` and config files only): it is a dev-only Node script that runs in
Node and in the page, and never ships.

## States

- `start`: fresh empty site.
- `filled` (WP-QA-b): before the shots the runner calls `wp bbai demo seed --reset --format=json`
  on the shots site through `.tools/env.sh` (`wpshots`), and reads the seeded ids from its JSON.
  `--no-reset` reuses the current seed. PNGs go to `$PLAN/build/screenshots/qa/filled/`.
  Screens with `"state": "filled"` in `screens.json` (group `detail`: long title, meta
  excerpt, needs input, sensitive topic, manual task, alt text, stale, new post, applied, undone)
  run only in this state; `review-detail` and the review tour use the seeded long-title edit.

One-time on the shots site: add `define( 'BBAI_DEMO', true );` and
`define( 'BBAI_FORCE_PLAN', 'pro' );` to its `wp-config.php` (never on the dev site; the seed
refuses without `BBAI_DEMO`), and run `wpshots bbai install` once.

```bash
bash tests/visual/run.sh --state filled --only overview
bash tests/visual/run.sh --state filled --only detail --no-reset
```

Form rhythm checks (WP-QA-d5, D-154): `form-label-tight` flags a visible label or legend whose top edge is less than 4 px below the element above it; `checkbox-tight` flags two stacked checkboxes less than 6 px apart. Both are warnings in the layout report like the other flags.

## WP-QA-d12 additions

- Widths: the review group and the empty states also run at 1760 and 1920.
- States: `--state empty` (demo cleared, no suggestions) and `--state empty-run` (same, with `/status` patched to show run #1 running, 0 of 2 jobs; browser only, no database row). Both run the review group; PNGs are named `<screen>-<state>-<width>.png`.
- `--tours-on`: screens with every tour not yet seen, so beacons exist (the default `--no-tours` never showed them). `--out <name>` writes to `build/screenshots/qa/<name>`.
- Checks: `grid-not-filled` (a grid whose tracks, or a flex row with a growing child, end more than 8 px short of the content box; skipped with a max-width or non-start `justify-content`), `flush-text` (text closer than 8 px to a bordered or backgrounded container that has 0 padding on that side), `tab-row-wrapped` (tabs of one `.nav-tab-wrapper` differ in top by more than 2 px), `beacon-detached` (dot centre not within 12 px of a corner of its target, outside the screen, or covering text), `filter-row-misaligned` (labels, controls or buttons of a `.bbai-filters` / `.bbai-strip` row not on common edges).
- Beacon hosts are hidden during the overflow checks. A static PNG shows the dot with one ring part way through its ping (the runner freezes animations).

## WP-20c additions

- Group `plans`: `plans-section` (Settings > Plan) and `plans-popover` (Overview, opens the Compare plans popover). Run `bash tests/visual/run.sh --state start --only plans --out after-20c` and the same with `--state filled`, one group at a time. The shots site has no Freemius SDK (`BBAI_FREEMIUS_DISABLE`), so the trial and Manage account buttons do not show there; the jest tests cover them.
