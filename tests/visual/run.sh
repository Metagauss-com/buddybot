#!/usr/bin/env bash
# Visual QA runner wrapper (WP-QA-a): keeps the Mac awake for the whole run.
# Usage: bash tests/visual/run.sh --state start [--only <screen|group>] [--width <n>] [--resume] [--tours]
set -euo pipefail
here="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
exec caffeinate -dimsu node "$here/shots.mjs" "$@"
