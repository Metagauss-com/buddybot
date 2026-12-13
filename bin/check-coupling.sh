#!/usr/bin/env bash
# TST-043 / ARC-111: core may reference the AI module only on the three allowed seam lines,
# and S3 lines must be plain dpwap_after_download actions. Dev only, not shipped.
set -euo pipefail
cd "$(dirname "$0")/.."

ALLOWED=(
	"// AI Content Automator module (removable), see app/AIAdvisor/README-MODULE.md."
	"class_exists( '\\DPWAP\\AIAdvisor\\Loader' ) && \\DPWAP\\AIAdvisor\\Loader::register();"
	"class_exists( '\\DPWAP\\AIAdvisor\\Uninstaller' ) && \\DPWAP\\AIAdvisor\\Uninstaller::run();"
)
trim() { local s="$1"; s="${s#"${s%%[![:space:]]*}"}"; s="${s%"${s##*[![:space:]]}"}"; printf '%s' "$s"; }

fail=0
while IFS= read -r hit; do
	[ -z "$hit" ] && continue
	text="$(trim "$(printf '%s' "$hit" | cut -d: -f3-)")"
	ok=0
	for a in "${ALLOWED[@]}"; do [ "$text" = "$a" ] && ok=1; done
	if [ $ok -eq 0 ]; then echo "COUPLING: $hit"; fail=1; fi
done < <(git grep -n -I -E 'AIAdvisor|dpwap_ai_|DPWAP_AI_|dpwap-ai' -- app download-plugin.php index.php ':!app/AIAdvisor' || true)

while IFS= read -r hit; do
	[ -z "$hit" ] && continue
	text="$(trim "$(printf '%s' "$hit" | cut -d: -f3-)")"
	case "$text" in
		"do_action( 'dpwap_after_download',"*) ;;
		*) echo "S3 NOT A PLAIN ACTION: $hit"; fail=1; continue ;;
	esac
	if printf '%s' "$text" | grep -q -i -E 'AIAdvisor|dpwap_ai|dpwap-ai'; then echo "S3 MODULE REFERENCE: $hit"; fail=1; fi
done < <(git grep -n "dpwap_after_download" -- app download-plugin.php ':!app/AIAdvisor' || true)

if [ $fail -eq 0 ]; then echo "COUPLING PASS"; exit 0; fi
exit 1
