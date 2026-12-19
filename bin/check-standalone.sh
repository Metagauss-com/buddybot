#!/usr/bin/env bash
# BuddyBot standalone check (D-076): no hard dependency on Download Plugin. Dev only, not shipped.
set -uo pipefail
cd "$(dirname "$0")/.."

SLUG="buddybot-ai-custom-ai-assistant-and-chat-agent"
BRIDGE="app/Advisor/Support/CoreBridge.php"
fail=0
report() { echo "FAIL: $1"; fail=1; }

# The vendored Freemius SDK (app/Advisor/Licensing/freemius, WP-20a) is third-party code and skipped.
php_files() { find buddybot.php uninstall.php app -name '*.php' -not -path '*/node_modules/*' -not -path '*/Licensing/freemius/*' 2>/dev/null | sort; }

# 1. Download Plugin symbols only inside CoreBridge.
while IFS= read -r f; do
	[ "$f" = "$BRIDGE" ] && continue
	while IFS= read -r hit; do
		[ -n "$hit" ] && report "$f:$hit Download Plugin symbol outside $BRIDGE"
	done < <(grep -nE 'DPWAP_PLUGIN_FILE|dpwap_is_pro_active|\\DPWAP\\Main|DPWAP\\\\Main|dpwap_pro_|dpwap_free_download_count|DPWAP_VERSION' "$f" | cut -d: -f1 || true)
done < <(php_files)

# 2. No require/include of a Download Plugin path.
while IFS= read -r f; do
	while IFS= read -r hit; do
		[ -n "$hit" ] && report "$f:$hit require/include of a download-plugin path"
	done < <(grep -nE '(require|include)(_once)?[ (].*download-plugin' "$f" | cut -d: -f1 || true)
done < <(php_files)

# 3. Download Plugin stays optional.
grep -q 'Requires Plugins:' buddybot.php && report "buddybot.php has a Requires Plugins: header"

# 4. Every gettext call uses the literal slug text domain (heuristic: a quoted last argument).
while IFS= read -r f; do
	while IFS= read -r hit; do
		[ -n "$hit" ] && report "$f:${hit%%:*} gettext call with a text domain other than $SLUG"
	done < <(grep -nE "\b(__|_e|_x|_ex|_n|_nx|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e|esc_attr_x)\(.*, *'[a-z0-9-]+' *\)" "$f" | grep -vE "'$SLUG' *\)" || true)
done < <(php_files)

# 5. uninstall.php is the only uninstall path.
[ -f uninstall.php ] || report "uninstall.php missing"
if grep -rlnE --include='*.php' --exclude-dir=freemius 'register_uninstall_hook *\(' buddybot.php uninstall.php app 2>/dev/null | grep -q .; then
	report "register_uninstall_hook found (uninstall.php is the only uninstall path)"
fi

if [ $fail -eq 0 ]; then echo "check-standalone: PASS"; exit 0; fi
exit 1
