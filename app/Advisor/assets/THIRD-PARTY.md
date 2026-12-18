# Third-party code in the BuddyBot admin build

The files in `build/` are compiled from `src/` with `@wordpress/scripts` (GPL-2.0-or-later).
WordPress packages (`@wordpress/*`, React) are not bundled: they load from WordPress core
script handles (dependency extraction, see each `build/*.asset.php`).

Bundled runtime code: none besides our own `src/` (webpack runtime helpers, MIT).

Dev-only tools (not shipped in `build/`): `@wordpress/scripts`, Jest, `@testing-library/react`
(MIT), `jest-axe` (MIT), React 18.3.1 and the `@wordpress/*` packages at the WordPress 6.6
versions for tests. Exact versions: `package.json` and `package-lock.json`.

Rebuild: `cd app/Advisor/assets && npm ci && npm run build`.
