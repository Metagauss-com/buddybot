#!/usr/bin/env bash
# Builds the free tree (what the wordpress.org zip holds) and proves it stands alone (LIC-036, LIC-038).
# Dev only, not shipped. Usage: bin/check-free-build.sh
#   1. rsync with .distignore into <out>/<slug>   (out = $BBAI_FREE_OUT or a fresh temp folder)
#   2. strip the premium files, blocks and functions (bin/lib/strip-premium.php)
#   2b. strip the plugin updater of the Freemius SDK (bin/lib/strip-updater.php): wordpress.org forbids updaters
#   3. php -l every PHP file of the tree, then bin/check-php74.php (syntax and APIs newer than PHP 7.4)
#   4. run the advisor unit suite against the stripped tree (BBAI_TEST_PLUGIN_FILE)
# The last line printed is `FREE_TREE=<path>` for the caller. Exit 0 only when every step passes.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2
SLUG="buddybot-ai-custom-ai-assistant-and-chat-agent"
PHP_BIN="${PHP_BIN:-php}"
TOOLS="${BBAI_TOOLS:-$(cd ../../.. && pwd)/.tools}"
OUT="${BBAI_FREE_OUT:-$(mktemp -d "${TMPDIR:-/tmp}/bbai-free.XXXXXX")}"
TREE="$OUT/$SLUG"
rm -rf "$TREE"; mkdir -p "$TREE"
rsync -a --exclude-from=.distignore ./ "$TREE/" || { echo "check-free-build: rsync failed" >&2; exit 1; }
"$PHP_BIN" bin/lib/strip-premium.php "$TREE" || { echo "check-free-build: strip failed" >&2; exit 1; }
"$PHP_BIN" bin/lib/strip-updater.php "$TREE" || { echo "check-free-build: updater strip failed" >&2; exit 1; }
bad=0; n=0
while IFS= read -r f; do
	n=$((n + 1))
	"$PHP_BIN" -l "$f" > /dev/null 2>&1 || { echo "check-free-build: php -l failed: ${f#$TREE/}" >&2; bad=$((bad + 1)); }
done < <(find "$TREE" -name '*.php' -not -path '*/node_modules/*' | sort)
echo "check-free-build: php -l $n file(s), $bad failed"
[ "$bad" -eq 0 ] || exit 1
# 3b. PHP 7.4 syntax and API compatibility of the stripped tree (no 7.4 binary is available; see bin/check-php74.php, WP-21d F-06).
"$PHP_BIN" bin/check-php74.php "$TREE" || { echo "check-free-build: PHP 7.4 compatibility check failed" >&2; exit 1; }
if [ -x "$TOOLS/vendor/bin/phpunit" ]; then
	BBAI_TEST_PLUGIN_FILE="$TREE/buddybot.php" "$TOOLS/vendor/bin/phpunit" --testsuite advisor > "$OUT/unit.txt" 2>&1
	rc=$?
	line="$(grep -E '^(OK|Tests:|No tests)' "$OUT/unit.txt" | tail -1)"
	echo "check-free-build: advisor suite on the stripped tree: ${line:-exit $rc}"
	if [ $rc -ne 0 ]; then tail -30 "$OUT/unit.txt"; exit 1; fi
else
	echo "check-free-build: phpunit not found in $TOOLS, unit run skipped" >&2
fi
echo "FREE_TREE=$TREE"
