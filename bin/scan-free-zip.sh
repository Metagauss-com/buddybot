#!/usr/bin/env bash
# LIC-038 scan of a free tree or zip (TST-081/082). Dev only, not shipped.
# Usage: bin/scan-free-zip.sh <dir|zip> [--repo <plugin-root>]
# Exit 0 only when the free tree holds no premium file, premium class name, upsell word outside the
# allow-list (bin/lib/scan-free.php) or secret/plan id. Prints file:line for every finding.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TARGET="${1:-}"
[ -n "$TARGET" ] || { echo "Usage: bin/scan-free-zip.sh <dir|zip>" >&2; exit 2; }
REPO="$ROOT"
if [ "${2:-}" = "--repo" ] && [ -n "${3:-}" ]; then REPO="$3"; fi
PHP_BIN="${PHP_BIN:-php}"
if [ -f "$TARGET" ]; then
	WORK="$(mktemp -d "${TMPDIR:-/tmp}/bbai-scan.XXXXXX")"
	trap 'rm -rf "$WORK"' EXIT
	unzip -q "$TARGET" -d "$WORK"
	TARGET="$WORK"
fi
[ -d "$TARGET" ] || { echo "scan-free-zip: not a directory or zip: $TARGET" >&2; exit 2; }
exec "$PHP_BIN" -d error_reporting=E_ALL "$ROOT/bin/lib/scan-free.php" "$TARGET" "$REPO"
