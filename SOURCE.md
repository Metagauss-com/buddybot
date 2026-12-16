# Source of this repository

- Source repo: /Users/vikramsingh/Herd/download-plugin-dev/wp-content/plugins/download-plugin
- Source branch: feature/ai-content-advisor
- Source commit (SRC): f09e43d5a887857fd1a0d154c8d966ccb7c3fc1f
- Extracted: 2026-12-16 (WP-05b, decision D-076)
- Strategy: history filtered (git filter-branch on a throwaway clone)
- Filter: `git filter-branch --prune-empty --index-filter 'git rm -r -q --cached --ignore-unmatch -- . && git reset -q $GIT_COMMIT -- app/AIAdvisor tests/ai-advisor bin docs'`
- Kept paths: app/AIAdvisor, tests/ai-advisor, bin, docs (tree hashes identical to SRC).
