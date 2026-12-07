#!/bin/bash
# Google's figures (clicks, impressions, index answers) against the stand-in Google, on this computer.
#   bash tests/search.test.sh                          on the shared local copy (it reseeds it)
#   ESQ_WP=.local/load.sh bash tests/search.test.sh    on the separate copy
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
WP="$ROOT/${ESQ_WP:-.local/wp.sh}"
ESQ_FAKE_DIR="$WORK" php -S 127.0.0.1:8796 "$ROOT/tests/fake-google.php" >"$WORK/fake.log" 2>&1 & FAKE=$!
trap 'kill $FAKE 2>/dev/null; rm -r "$WORK"' EXIT
sleep 1
"$WP" eval 'erics_site_quality_install();' >/dev/null 2>&1
"$WP" eval-file "$ROOT/tests/seed.php" >/dev/null 2>&1
ESQ_FAKE_DIR="$WORK" "$WP" eval-file "$ROOT/tests/search.test.php"
