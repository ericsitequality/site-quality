#!/bin/bash
# A picture of the URL browser on the local test copy, at twice the size, for looking closely.
#   bash tests/shot.sh "<part after #>" out.png [width] [height]
OUT="$2"; W="${3:-1455}"; H="${4:-770}"
PROFILE="$(mktemp -d)"
"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless=new --disable-gpu --no-first-run --hide-scrollbars \
  --user-data-dir="$PROFILE" --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE 127.0.0.1" \
  --force-device-scale-factor=2 --window-size="$W,$H" --virtual-time-budget=6000 \
  --screenshot="$OUT" "http://127.0.0.1:8793/wp-admin/admin.php?page=erics-site-quality#$1" >/dev/null 2>&1
ls -la "$OUT" | awk '{print $5, $9}'
