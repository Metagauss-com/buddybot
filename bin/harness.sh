#!/usr/bin/env bash
# BuddyBot test and static-analysis harness (dev only, not shipped). Writes harness-result.json.
# Env (optional): BBAI_TOOLS, PHP_BIN, BBAI_GATE_BASE, WP_TESTS_DIR, BBAI_PLUGIN_CHECK=1, BBAI_HARNESS_OUT.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2

TOOLS="${BBAI_TOOLS:-$(cd ../../.. && pwd)/.tools}"
PHP_BIN="${PHP_BIN:-php}"
OUT="${BBAI_HARNESS_OUT:-harness-result.json}"
BASE="${BBAI_GATE_BASE:-bb-extract-base}"
PHPUNIT="$TOOLS/vendor/bin/phpunit"
PHPCS="$TOOLS/vendor/bin/phpcs"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/bbai-harness.XXXXXX")"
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
		git diff --name-only --no-renames --diff-filter=AM "$BASE"...HEAD 2>/dev/null
		git diff --name-only --no-renames --diff-filter=AM HEAD 2>/dev/null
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

# 2
run_phpunit phpunit_advisor --testsuite advisor

# 4
if [ -d tests/advisor/non-admin ]; then
	BBAI_TEST_IS_ADMIN=0 run_phpunit phpunit_non_admin -c tests/advisor/non-admin/phpunit.xml.dist
else
	record phpunit_non_admin fail "tests/advisor/non-admin missing"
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
if [ -f app/Advisor/assets/package.json ]; then
	if [ ! -d app/Advisor/assets/node_modules ]; then
		record js fail "run npm ci in app/Advisor/assets"
	else
		js_ran=""; js_failed=""
		for js_sub in lint:js lint:style test build:check check:size check:i18n; do
			js_ran="$js_ran $js_sub"
			if [ "$js_sub" = test ]; then js_args=(test -- --watchAll=false); else js_args=(run "$js_sub"); fi
			if ! npm --prefix app/Advisor/assets "${js_args[@]}" > "$TMP/js-${js_sub//:/-}.txt" 2>&1; then
				js_failed="$js_failed $js_sub"; tail -20 "$TMP/js-${js_sub//:/-}.txt"
			fi
		done
		js_tests="$(grep -E '^Tests:' "$TMP/js-test.txt" | tail -1)"
		if [ -z "$js_failed" ]; then record js pass "ran:$js_ran; $js_tests"; else record js fail "failed:$js_failed (ran:$js_ran)"; fi
	fi
else
	record js skipped "no JS yet"
fi

# 6b free tree (WP-20b): strip the premium code, lint it, run the unit suite on it, scan it (LIC-038)
FREE_ROOT="$TMP/free"; FREE_SLUG="buddybot-ai-custom-ai-assistant-and-chat-agent"; mkdir -p "$FREE_ROOT"
if BBAI_FREE_OUT="$FREE_ROOT" BBAI_TOOLS="$TOOLS" PHP_BIN="$PHP_BIN" bin/check-free-build.sh > "$TMP/free-build.txt" 2>&1 && PHP_BIN="$PHP_BIN" bin/scan-free-zip.sh "$FREE_ROOT/$FREE_SLUG" > "$TMP/free-scan.txt" 2>&1 && "$PHP_BIN" bin/readme-external-services.php --check >> "$TMP/free-scan.txt" 2>&1; then
	record free pass "$(grep -E '^check-free-build: advisor suite' "$TMP/free-build.txt" | tail -1 | sed 's/^check-free-build: //'); $(grep -E '^scan-free:' "$TMP/free-scan.txt" | tail -1); $(grep -E '^readme-external-services:' "$TMP/free-scan.txt" | tail -1 | sed 's/^readme-external-services: //')"
else
	record free fail "free tree build or scan failed"; tail -30 "$TMP/free-build.txt"; tail -30 "$TMP/free-scan.txt" 2>/dev/null
fi

# 6c premium tree (WP-20d): the premium zip content keeps the premium files and the SDK updater; the free tree has no updater (scan above)
PREMIUM_ROOT="$TMP/premium"; mkdir -p "$PREMIUM_ROOT"
if PHP_BIN="$PHP_BIN" bin/check-premium-tree.sh "$PREMIUM_ROOT" > "$TMP/premium-tree.txt" 2>&1; then
	record premium_tree pass "$(grep -E 'premium files in the tree|updater hook lines' "$TMP/premium-tree.txt" | sed 's/^check-premium-tree: //' | tr '\n' ';')"
else
	record premium_tree fail "premium tree check failed"; tail -20 "$TMP/premium-tree.txt"
fi

# 7 phpcs (informational counts; the gate decides)
phpcs_totals() { "$PHP_BIN" -r '$j=json_decode(file_get_contents($argv[1]),true); $t=isset($j["totals"])?$j["totals"]:array("errors"=>0,"warnings"=>0); echo json_encode(array("errors"=>$t["errors"],"warnings"=>$t["warnings"]));' "$1" 2>/dev/null || echo '{}'; }
PHPCS_FILES="$TMP/phpcs-a.json"
"$PHPCS" --standard=.phpcs.xml.dist --report=json --basepath=. -q > "$TMP/phpcs-a.json" 2>/dev/null
A="$(phpcs_totals "$TMP/phpcs-a.json")"
B_JSON='{}'; C_JSON='{}'
if [ -f app/Advisor/Loader.php ]; then
	lf=(buddybot.php uninstall.php app/Advisor/Loader.php app/Advisor/Uninstaller.php)
	"$PHPCS" --standard=PHPCompatibilityWP --runtime-set testVersion 5.6- --report=json --basepath=. -q "${lf[@]}" > "$TMP/phpcs-b.json" 2>/dev/null
	PHPCS_FILES="$PHPCS_FILES,$TMP/phpcs-b.json"; B_JSON="$(phpcs_totals "$TMP/phpcs-b.json")"
fi
if [ -d app/Advisor ]; then
	"$PHPCS" --standard=PHPCompatibilityWP --runtime-set testVersion 8.2- --report=json --basepath=. -q --extensions=php '--ignore=*/Loader.php,*/Uninstaller.php,*/assets/*,*/Licensing/freemius/*' app/Advisor > "$TMP/phpcs-c.json" 2>/dev/null
	PHPCS_FILES="$PHPCS_FILES,$TMP/phpcs-c.json"; C_JSON="$(phpcs_totals "$TMP/phpcs-c.json")"
fi
record phpcs pass "informational; gate decides" "{\"ruleset\":$A,\"loader_5_6\":$B_JSON,\"module_8_2\":$C_JSON}"

# 7b php82 (WP-21d F-06, floor raised to 8.2 in WP-21f): PHPCompatibilityWP 9.3.5 cannot judge anything newer than 7.4, so
# bin/check-php82.php reads the token stream for syntax and APIs newer than 8.2 (typed class constants, property hooks,
# asymmetric visibility, the pipe operator, PHP 8.3 to 8.5 functions and classes). Fails on any finding there or in
# PHPCompatibilityWP (8.2-; Loader and the main file 5.6- so the gate notice shows on an old PHP).
if "$PHP_BIN" bin/check-php82.php > "$TMP/php82.txt" 2>&1; then
	P82_COMPAT_BAD="$("$PHP_BIN" -r '$n=0; foreach (array($argv[1],$argv[2]) as $j) { $d=json_decode($j,true); $n += (int)($d["errors"] ?? 0) + (int)($d["warnings"] ?? 0); } echo $n;' "$B_JSON" "$C_JSON")"
	if [ "${P82_COMPAT_BAD:-1}" = "0" ]; then record php82 pass "$(tail -1 "$TMP/php82.txt"); PHPCompatibilityWP 8.2- and 5.6- (Loader): 0 findings"; else record php82 fail "PHPCompatibilityWP reports $P82_COMPAT_BAD finding(s); see phpcs counts"; fi
else
	record php82 fail "$(tail -1 "$TMP/php82.txt")"; head -30 "$TMP/php82.txt"
fi

# 8 checks
chk_fail=0; chk_detail=""
run_check() { if "$@" > "$TMP/chk.out" 2>&1; then chk_detail="$chk_detail $1:pass"; else chk_fail=1; chk_detail="$chk_detail $1:FAIL"; cat "$TMP/chk.out"; fi; }
run_check bin/check-ignores.sh
run_check bin/check-standalone.sh
if [ -f uninstall.php ] && ! grep -rlqE --include='*.php' --exclude-dir=freemius 'register_uninstall_hook *\(' buddybot.php uninstall.php app; then chk_detail="$chk_detail uninstall.php-present:pass"; else chk_fail=1; chk_detail="$chk_detail uninstall.php-present:FAIL"; fi
if [ $chk_fail -eq 0 ]; then record checks pass "${chk_detail# }"; else record checks fail "${chk_detail# }"; fi

# 9 plugin check
PC_ARG=()
if [ "${BBAI_PLUGIN_CHECK:-0}" = 1 ]; then
	SITE="$(cd ../../.. && pwd)"
	# Check a shipped-tree copy (honours .distignore) so dev-only files never reach the gate.
	PCDIR="bb-pc-head"; rm -rf "$SITE/wp-content/plugins/$PCDIR"; mkdir "$SITE/wp-content/plugins/$PCDIR"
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
	# Same check on the stripped free tree (TST-105); the gate reads both outputs.
	if [ -d "$FREE_ROOT/$FREE_SLUG" ]; then
		PCFREE="bb-pc-free"; rm -rf "$SITE/wp-content/plugins/$PCFREE"; mkdir "$SITE/wp-content/plugins/$PCFREE"
		rsync -a "$FREE_ROOT/$FREE_SLUG/" "$SITE/wp-content/plugins/$PCFREE/"
		if "$PHP_BIN" -d memory_limit=512M "$SITE/wp-cli.phar" plugin check "$PCFREE" --format=json --path="$SITE" > "$TMP/plugin-check-free.txt" 2> "$TMP/plugin-check-free.err" || [ -s "$TMP/plugin-check-free.txt" ]; then
			if grep -qE 'plugin_updater_detected|update_modification_detected' "$TMP/plugin-check-free.txt"; then
				record plugin_check_free_updater fail "Plugin Check reports an updater in the free tree (wordpress.org forbids it)"; grep -E 'plugin_updater_detected|update_modification_detected' "$TMP/plugin-check-free.txt" | head -5
			else
				record plugin_check_free_updater pass "0 plugin_updater_detected, 0 update_modification_detected in the free tree"
			fi
			record plugin_check_free pass "ran on the free tree"; PC_ARG=(--plugin-check="${PC_ARG[0]:+${PC_ARG[0]#--plugin-check=},}$TMP/plugin-check-free.txt")
		else
			record plugin_check_free fail "wp-cli failed on the free tree: $(head -c 200 "$TMP/plugin-check-free.err" | tr '\n\t' '  ')"
		fi
		rm -rf "$SITE/wp-content/plugins/$PCFREE"
	else
		record plugin_check_free fail "no free tree to check"
	fi
else
	record plugin_check skipped "set BBAI_PLUGIN_CHECK=1 (needs MySQL)"
fi

# 10 gate
GATE_NEW=0; GATE_SEC=0; GATE_TOTAL=0
if [ -z "$BASE" ]; then
	record gate fail "no base commit (set BBAI_GATE_BASE)"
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
