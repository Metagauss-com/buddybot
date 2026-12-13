#!/usr/bin/env bash
# SRS 02 sect. 1 acceptance (b) / TST-043: outside the module, the branch changes only the seam lines.
# Dev only, not shipped.
set -euo pipefail
cd "$(dirname "$0")/.."

S3_FILES="app/Plugins/Base.php app/Themes/Base.php"
SEAM_FILES="download-plugin.php readme.txt $S3_FILES"
base="${DPWAP_GATE_BASE:-$(git merge-base origin/master HEAD)}"

trim() { local s="$1"; s="${s#"${s%%[![:space:]]*}"}"; s="${s%"${s##*[![:space:]]}"}"; printf '%s' "$s"; }

ADD_OK=(
	"// AI Content Automator module (removable), see app/AIAdvisor/README-MODULE.md."
	"class_exists( '\\DPWAP\\AIAdvisor\\Loader' ) && \\DPWAP\\AIAdvisor\\Loader::register();"
	"if ( ! is_admin() ) {"
	"return;"
	"}"
	"class_exists( '\\DPWAP\\AIAdvisor\\Uninstaller' ) && \\DPWAP\\AIAdvisor\\Uninstaller::run();"
	"if ( ! defined( 'DPWAP_VERSION' ) ) {"
	"define( 'DPWAP_VERSION', '2.4.8' );"
	""
)
DEL_OK=(
	"if( !is_admin() ) return;"
	"define('DPWAP_VERSION', '2.4.8');"
	""
)

fail=0
while IFS= read -r f; do
	[ -z "$f" ] && continue
	case " $SEAM_FILES " in
		*" $f "*) ;;
		*) echo "FILE OUTSIDE SEAMS: $f"; fail=1 ;;
	esac
done < <(git diff --name-only "$base"...HEAD -- . ':!app/AIAdvisor' ':!tests' ':!bin' ':!docs' ':!.phpcs.xml.dist' ':!phpunit.xml.dist' ':!phpunit-integration.xml.dist' ':!.gitignore' ':!.gitattributes' ':!.distignore')

for f in download-plugin.php $S3_FILES; do
	while IFS= read -r l; do
		case "$l" in '+++'*|'---'*) continue ;; esac
		sign="${l:0:1}"; text="$(trim "${l:1}")"
		ok=0
		if [ "$sign" = "+" ]; then
			case "$text" in "do_action( 'dpwap_after_download', "*) ok=1 ;; esac
			for a in "${ADD_OK[@]}"; do [ "$text" = "$a" ] && ok=1; done
		elif [ "$sign" = "-" ]; then
			for a in "${DEL_OK[@]}"; do [ "$text" = "$a" ] && ok=1; done
		else
			continue
		fi
		if [ $ok -eq 0 ]; then echo "$f: unexpected line: $l"; fail=1; fi
	done < <(git diff -U0 "$base"...HEAD -- "$f" | grep -E '^[+-]' || true)
done

if [ $fail -eq 0 ]; then echo "SEAM DIFF PASS"; exit 0; fi
exit 1
