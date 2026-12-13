#!/usr/bin/env bash
# Test and static-analysis harness (dev only, not shipped). Writes harness-result.json.
# Env (optional): DPWAP_TOOLS, PHP_BIN, DPWAP_GATE_BASE, WP_TESTS_DIR, DPWAP_PLUGIN_CHECK=1, DPWAP_HARNESS_OUT.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2

TOOLS="${DPWAP_TOOLS:-$(cd ../../.. && pwd)/.tools}"
PHP_BIN="${PHP_BIN:-php}"
OUT="${DPWAP_HARNESS_OUT:-harness-result.json}"
BASE="${DPWAP_GATE_BASE:-$(git merge-base origin/master HEAD 2>/dev/null || true)}"
PHPUNIT="$TOOLS/vendor/bin/phpunit"
PHPCS="$TOOLS/vendor/bin/phpcs"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/dpwap-harness.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
STARTED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
: > "$TMP/steps.tsv"
OVERALL=pass

# record <name> <status> <detail> [counts-json]
record() {
	printf '%s\t%s\t%s\t%s\n' "$1" "$2" "$3" "${4:-{\}}" >> "$TMP/steps.tsv"
	printf '%-20s %-8s %s\n' "$1" "$2" "$3"
	[ "$2" = fail ] && OVERALL=fail
	return 0
}

# 1. lint
changed_php() {
	{
		git diff --name-only --diff-filter=AM "$BASE"...HEAD 2>/dev/null
		git diff --name-only --diff-filter=AM HEAD 2>/dev/null
		git ls-files --others --exclude-standard
	} | grep '\.php$' | grep -v '^vendor/' | sort -u
}
lint_fail=0; lint_n=0
while IFS= read -r f; do
	[ -z "$f" ] && continue
	[ -f "$f" ] || continue
	lint_n=$((lint_n + 1))
	if ! "$PHP_BIN" -l "$f" > "$TMP/lint.out" 2>&1; then lint_fail=$((lint_fail + 1)); cat "$TMP/lint.out"; fi
done < <(changed_php)
if [ "$lint_fail" -eq 0 ]; then record lint pass "$lint_n changed PHP files" "{\"files\":$lint_n}"; else record lint fail "$lint_fail of $lint_n files failed" "{\"files\":$lint_n,\"failed\":$lint_fail}"; fi

# phpunit helper: run_phpunit <name> <args...>
run_phpunit() {
	local name="$1"; shift
	"$PHPUNIT" "$@" > "$TMP/$name.txt" 2>&1
	local rc=$?
	local line; line="$(grep -E '^(OK|Tests:|No tests)' "$TMP/$name.txt" | tail -1)"
	if [ $rc -eq 0 ]; then record "$name" pass "$line"; else record "$name" fail "${line:-exit $rc}"; tail -20 "$TMP/$name.txt"; fi
}

# 2-3
run_phpunit phpunit_core --testsuite core
run_phpunit phpunit_ai_advisor --testsuite ai-advisor

# 4
if [ -d tests/ai-advisor/non-admin ]; then
	DPWAP_TEST_IS_ADMIN=0 run_phpunit phpunit_non_admin -c tests/ai-advisor/non-admin/phpunit.xml.dist
else
	record phpunit_non_admin skipped "added in WP-01"
fi

# 5
if [ -n "${WP_TESTS_DIR:-}" ]; then
	run_phpunit phpunit_integration -c phpunit-integration.xml.dist --exclude-group slow
else
	record phpunit_integration skipped "WP_TESTS_DIR not set (needs MySQL)"
fi

# 5b multisite (WP test library reads env WP_MULTISITE=1)
if [ -n "${WP_TESTS_DIR:-}" ]; then
	WP_MULTISITE=1 run_phpunit phpunit_integration_ms -c phpunit-integration.xml.dist --group multisite
else
	record phpunit_integration_ms skipped "WP_TESTS_DIR not set (needs MySQL)"
fi

# 6
if [ -f app/AIAdvisor/assets/package.json ]; then
	if npm --prefix app/AIAdvisor/assets test -- --watchAll=false > "$TMP/js.txt" 2>&1; then record js pass "npm test"; else record js fail "npm test failed"; tail -20 "$TMP/js.txt"; fi
else
	record js skipped "no JS yet"
fi

# 7 phpcs (informational counts; the gate decides)
phpcs_totals() { "$PHP_BIN" -r '$j=json_decode(file_get_contents($argv[1]),true); $t=isset($j["totals"])?$j["totals"]:array("errors"=>0,"warnings"=>0); echo json_encode(array("errors"=>$t["errors"],"warnings"=>$t["warnings"]));' "$1" 2>/dev/null || echo '{}'; }
PHPCS_FILES="$TMP/phpcs-a.json"
"$PHPCS" --standard=.phpcs.xml.dist --report=json --basepath=. -q > "$TMP/phpcs-a.json" 2>/dev/null
A="$(phpcs_totals "$TMP/phpcs-a.json")"
B_JSON='{}'; C_JSON='{}'
if [ -f app/AIAdvisor/Loader.php ]; then
	lf=(app/AIAdvisor/Loader.php download-plugin.php); [ -f app/AIAdvisor/Uninstaller.php ] && lf+=(app/AIAdvisor/Uninstaller.php)
	"$PHPCS" --standard=PHPCompatibilityWP --runtime-set testVersion 5.6- --report=json --basepath=. -q "${lf[@]}" > "$TMP/phpcs-b.json" 2>/dev/null
	PHPCS_FILES="$PHPCS_FILES,$TMP/phpcs-b.json"; B_JSON="$(phpcs_totals "$TMP/phpcs-b.json")"
fi
if [ -d app/AIAdvisor ]; then
	"$PHPCS" --standard=PHPCompatibilityWP --runtime-set testVersion 7.4- --report=json --basepath=. -q --extensions=php '--ignore=*/Loader.php,*/Uninstaller.php,*/assets/*' app/AIAdvisor > "$TMP/phpcs-c.json" 2>/dev/null
	PHPCS_FILES="$PHPCS_FILES,$TMP/phpcs-c.json"; C_JSON="$(phpcs_totals "$TMP/phpcs-c.json")"
fi
record phpcs pass "informational; gate decides" "{\"ruleset\":$A,\"loader_5_6\":$B_JSON,\"module_7_4\":$C_JSON}"

# 8 checks
chk_fail=0; chk_detail=""
run_check() { if "$@" > "$TMP/chk.out" 2>&1; then chk_detail="$chk_detail $1:pass"; else chk_fail=1; chk_detail="$chk_detail $1:FAIL"; cat "$TMP/chk.out"; fi; }
run_check bin/check-ignores.sh
for c in bin/check-coupling.sh bin/check-seam-diff.sh; do
	if [ -x "$c" ]; then run_check "$c"; else chk_detail="$chk_detail $c:skipped"; fi
done
if [ -e uninstall.php ]; then chk_fail=1; chk_detail="$chk_detail uninstall.php:FAIL(exists)"; else chk_detail="$chk_detail no-uninstall.php:pass"; fi
if [ $chk_fail -eq 0 ]; then record checks pass "${chk_detail# }"; else record checks fail "${chk_detail# }"; fi

# 9 plugin check
PC_ARG=()
if [ "${DPWAP_PLUGIN_CHECK:-0}" = 1 ]; then
	SITE="$(cd ../../.. && pwd)"
	# Check a shipped-tree copy (honours .distignore) so dev-only files never reach the gate.
	PCDIR="dpwap-pc-head"; rm -rf "$SITE/wp-content/plugins/$PCDIR"; mkdir "$SITE/wp-content/plugins/$PCDIR"
	rsync -a --exclude-from=.distignore ./ "$SITE/wp-content/plugins/$PCDIR/"
	if "$PHP_BIN" -d memory_limit=512M "$SITE/wp-cli.phar" plugin check "$PCDIR" --format=json --path="$SITE" > "$TMP/plugin-check.txt" 2> "$TMP/plugin-check.err"; then
		record plugin_check pass "ran"; PC_ARG=(--plugin-check="$TMP/plugin-check.txt")
	elif [ -s "$TMP/plugin-check.txt" ]; then
		# Plugin Check exits non-zero when it reports findings; the gate decides.
		record plugin_check pass "ran (findings reported)"; PC_ARG=(--plugin-check="$TMP/plugin-check.txt")
	else
		record plugin_check fail "wp-cli failed: $(head -c 200 "$TMP/plugin-check.err" | tr '\n\t' '  ')"
	fi
	rm -rf "$SITE/wp-content/plugins/$PCDIR"
else
	record plugin_check skipped "set DPWAP_PLUGIN_CHECK=1 (needs MySQL)"
fi

# 10 gate
GATE_NEW=0; GATE_SEC=0; GATE_TOTAL=0
if [ -z "$BASE" ]; then
	record gate fail "no base commit (set DPWAP_GATE_BASE)"
else
	"$PHP_BIN" bin/gate-changed-lines.php --base="$BASE" --phpcs="$PHPCS_FILES" "${PC_ARG[@]+"${PC_ARG[@]}"}" --out="$TMP/gate.json" > "$TMP/gate.txt" 2>&1
	grc=$?
	if [ -f "$TMP/gate.json" ]; then
		read -r GATE_NEW GATE_SEC GATE_TOTAL < <("$PHP_BIN" -r '$g=json_decode(file_get_contents($argv[1]),true); echo count($g["new"])," ",$g["security_new"]," ",$g["total"],"\n";' "$TMP/gate.json")
	fi
	if [ $grc -eq 0 ]; then record gate pass "$(tail -1 "$TMP/gate.txt")"; else record gate fail "$(tail -1 "$TMP/gate.txt")"; cat "$TMP/gate.txt"; fi
fi

FINISHED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
DIRTY=false; [ -n "$(git status --porcelain)" ] && DIRTY=true
"$PHP_BIN" -r '
$steps = array();
foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES ) as $l ) {
	list( $n, $s, $d, $c ) = array_pad( explode( "\t", $l, 4 ), 4, "{}" );
	$steps[ $n ] = array( "status" => $s, "detail" => $d, "counts" => json_decode( $c, true ) ?: new stdClass() );
}
echo json_encode( array(
	"commit" => $argv[2], "dirty" => "true" === $argv[3], "base" => $argv[4], "php" => PHP_VERSION,
	"started_at" => $argv[5], "finished_at" => $argv[6], "steps" => $steps,
	"gate" => array( "new" => (int) $argv[7], "security_new" => (int) $argv[8], "total" => (int) $argv[9] ),
	"result" => $argv[10],
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
' "$TMP/steps.tsv" "$(git rev-parse HEAD)" "$DIRTY" "$BASE" "$STARTED" "$FINISHED" "$GATE_NEW" "$GATE_SEC" "$GATE_TOTAL" "$OVERALL" > "$OUT"

if [ "$OVERALL" = pass ]; then echo "HARNESS PASS"; exit 0; fi
echo "HARNESS FAIL"; exit 1
