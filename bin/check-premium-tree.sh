#!/usr/bin/env bash
# Builds the premium tree (what the Freemius premium zip holds, before Freemius adds its own edits) and proves
# it keeps what the free tree must not have (WP-20d): the premium files and the Freemius SDK updater.
# Dev only, not shipped. Usage: bin/check-premium-tree.sh [<tree-out-dir>]  (prints PREMIUM_TREE=<path>)
# Exit 0 only when: every *__premium_only file is present, the SDK updater is the real one (update hooks present),
# every PHP file lints, and the main plugin file is intact.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2
SLUG="buddybot-ai-custom-ai-assistant-and-chat-agent"
PHP_BIN="${PHP_BIN:-php}"
OUT="${1:-${BBAI_PREMIUM_OUT:-$(mktemp -d "${TMPDIR:-/tmp}/bbai-premium.XXXXXX")}}"
TREE="$OUT/$SLUG"
rm -rf "$TREE"; mkdir -p "$TREE"
rsync -a --exclude-from=.distignore ./ "$TREE/" || { echo "check-premium-tree: rsync failed" >&2; exit 1; }
SDK="$TREE/app/Advisor/Licensing/freemius/includes"
fail=0
want="$(cd "$ROOT" && git ls-files 'app/*__premium_only.php' | wc -l | tr -d ' ')"
have="$(find "$TREE" -name '*__premium_only.php' | wc -l | tr -d ' ')"
echo "check-premium-tree: premium files in the tree: $have (source has $want)"
[ "$have" -gt 0 ] && [ "$have" -eq "$want" ] || { echo "check-premium-tree: premium files missing" >&2; fail=1; }
hooks="$(grep -c "pre_set_site_transient_update_plugins\|plugins_api" "$SDK/class-fs-plugin-updater.php" 2>/dev/null || true)"
echo "check-premium-tree: updater hook lines in includes/class-fs-plugin-updater.php: ${hooks:-0}"
[ "${hooks:-0}" -gt 0 ] || { echo "check-premium-tree: the premium tree lost the SDK updater" >&2; fail=1; }
grep -q "site_transient_update_plugins" "$SDK/class-freemius.php" || { echo "check-premium-tree: SDK update filter missing" >&2; fail=1; }
bad=0; n=0
while IFS= read -r f; do
	n=$((n + 1))
	"$PHP_BIN" -l "$f" > /dev/null 2>&1 || { echo "check-premium-tree: php -l failed: ${f#$TREE/}" >&2; bad=$((bad + 1)); }
done < <(find "$TREE" -name '*.php' -not -path '*/node_modules/*' | sort)
echo "check-premium-tree: php -l $n file(s), $bad failed"
[ "$bad" -eq 0 ] || fail=1
[ -f "$TREE/buddybot.php" ] || { echo "check-premium-tree: buddybot.php missing" >&2; fail=1; }
[ "$fail" -eq 0 ] || exit 1
echo "PREMIUM_TREE=$TREE"
