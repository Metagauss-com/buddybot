# Test fixtures (dev only, not shipped)

- `FixtureGenerator.php` builds deterministic synthetic sites (seeded, `mt_rand` only).
- `generate.php` writes `site-seed<seed>-posts<n>.json` to `generated/` (git-ignored).
- Run: `php tests/ai-advisor/fixtures/generate.php --seed=42 --posts=30 [--out=DIR]`
- The seed is part of the file name, so every fixture can be recreated exactly.
- Only synthetic text and `https://example.test/...` URLs. No real names, sites or personal data.
- Never commit generated output or real customer data.
- `gate/` holds small hand-written inputs for the changed-lines gate tests.
