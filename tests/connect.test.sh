#!/bin/bash
# The whole "Connect Search Console" loop on this computer: the local WordPress copy, the connection
# service, and a stand-in for Google. Nothing leaves the machine.
#   bash tests/connect.test.sh
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
WP="$ROOT/.local/wp.sh"
SITE=http://127.0.0.1:8793
SCREEN="$SITE/wp-admin/admin.php?page=erics-site-quality"
J="$WORK/cookies"
fail=0
say() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }
cleanup() { kill ${RELAY:-} ${FAKE:-} ${OWNWP:-} 2>/dev/null; "$WP" option delete erics_site_quality_google >/dev/null 2>&1; rm -r "$WORK"; }
trap cleanup EXIT

cat > "$WORK/config.php" <<PHP
<?php
return array('client_id' => 'test-client', 'client_secret' => 'test-secret', 'state_key' => str_repeat('k', 40),
  'callback' => 'http://127.0.0.1:8795/callback.php', 'auth_url' => 'http://127.0.0.1:8796/auth',
  'token_url' => 'http://127.0.0.1:8796/token', 'sites_url' => 'http://127.0.0.1:8796/sites',
  'revoke_url' => 'http://127.0.0.1:8796/revoke', 'local' => true);
PHP
ESQ_CONNECT_CONFIG="$WORK/config.php" php -S 127.0.0.1:8795 -t "$ROOT/connect" >"$WORK/relay.log" 2>&1 & RELAY=$!
ESQ_FAKE_DIR="$WORK" php -S 127.0.0.1:8796 "$ROOT/tests/fake-google.php" >"$WORK/fake.log" 2>&1 & FAKE=$!
if ! curl -s -o /dev/null "$SITE/wp-login.php"; then
  php -S 127.0.0.1:8793 -t "$ROOT/.local/wp" >"$WORK/wp.log" 2>&1 & OWNWP=$!
fi
sleep 1
"$WP" option delete erics_site_quality_google >/dev/null 2>&1

page() { curl -s -L -c "$J" -b "$J" "$SCREEN"; }
field() { python3 -c "import sys,re,json; m=re.search(r'window.__esqAdmin=(\{.*?\});', sys.stdin.read()); d=json.loads(m.group(1)); print(eval('d'+sys.argv[1]))" "$1"; }
ajax() { curl -s -c "$J" -b "$J" --data "action=erics_site_quality&nonce=$NONCE&do=$1" "$SITE/wp-admin/admin-ajax.php"; }
# Press Connect, go through the sign-in, and post back to the site what the service hands over.
connect() {
  START="$(ajax connect | python3 -c 'import sys,json; print(json.load(sys.stdin)["url"])')"
  curl -s -L "$START" > "$WORK/back.html"
  python3 - "$WORK/back.html" "$WORK/post.txt" <<'PY'
import re, sys, html, urllib.parse
h = open(sys.argv[1]).read()
action = html.unescape(re.search(r'<form[^>]*action="([^"]*)"', h).group(1))
fields = {html.unescape(n): html.unescape(v) for n, v in re.findall(r'<input type="hidden" name="([^"]*)" value="([^"]*)"', h)}
open(sys.argv[2], 'w').write(action + "\n" + urllib.parse.urlencode(fields))
PY
  curl -s -o /dev/null -w '%{http_code}' -c "$J" -b "$J" --data "$(body)" "$(action)"
}
action() { sed -n 1p "$WORK/post.txt"; }
body() { sed -n 2p "$WORK/post.txt"; }

NONCE="$(page | field "['nonce']")"
say "screen: button offered, not connected" "$(page | field "['google']['offered'], d['google']['connected']")" "(True, False)"

say "connect: site sends the person back to the screen" "$(connect)" "302"
say "connect: where the keys were sent" "$(action)" "$SCREEN"
say "connect: asked Google for read-only access and a lasting key" "$(python3 -c "import json; d=json.load(open('$WORK/auth.json')); print(d['scope'], d['access_type'], d['prompt'])")" "https://www.googleapis.com/auth/webmasters.readonly offline consent"
say "connect: nothing sensitive in any address" "$(grep -c 'rt-1\|at-1' "$WORK/relay.log" "$WORK/fake.log" | tr '\n' ' ')" "$WORK/relay.log:0 $WORK/fake.log:0 "
say "connect: screen shows connected, with the property" "$(page | field "['google']['connected'], d['google']['property'], d['google']['note']")" "(True, 'http://127.0.0.1:8793/', 'connected')"
say "stored: keys are scrambled in the database" "$("$WP" eval 'echo strpos((string) get_option("erics_site_quality_google"), "rt-1") === false ? "scrambled" : "PLAIN";' 2>/dev/null)" "scrambled"
say "stored: the site can read them back" "$("$WP" eval '$g = erics_site_quality_google(); echo $g["refresh"], " ", $g["property"];' 2>/dev/null)" "rt-1 http://127.0.0.1:8793/"
say "replay: the same hand-over posted again is refused" "$(curl -s -o /dev/null -c "$J" -b "$J" --data "$(body)" "$(action)"; page | field "['google']['note']")" "expired"
say "replay: and the connection is untouched" "$("$WP" eval 'echo erics_site_quality_google()["refresh"];' 2>/dev/null)" "rt-1"

say "key: fresh one is used as is" "$("$WP" eval 'echo erics_site_quality_google_token();' 2>/dev/null)" "at-1"
say "key: renewed through the service when it has run out" "$("$WP" eval '$g = erics_site_quality_google(); $g["expires"] = 1; erics_site_quality_google_save($g); echo erics_site_quality_google_token(), " ", erics_site_quality_google()["access"];' 2>/dev/null)" "at-2 at-2"
say "read: a call to Google carries the key" "$("$WP" eval '$r = erics_site_quality_google_call("http://127.0.0.1:8796/sites"); echo is_wp_error($r) ? $r->get_error_message() : $r["siteEntry"][0]["siteUrl"];' 2>/dev/null)" "http://127.0.0.1:8793/"
touch "$WORK/gone"
say "access removed at Google: the site notices and forgets" "$("$WP" eval '$g = erics_site_quality_google(); $g["expires"] = 1; erics_site_quality_google_save($g); $t = erics_site_quality_google_token(); echo is_wp_error($t) ? "error" : $t, " ", erics_site_quality_google() ? "still stored" : "forgotten";' 2>/dev/null)" "error forgotten"
rm "$WORK/gone"

echo '{"siteEntry":[{"siteUrl":"https://someone-else.example/","permissionLevel":"siteOwner"},{"siteUrl":"http://127.0.0.1:8793/","permissionLevel":"siteUnverifiedUser"}]}' > "$WORK/sites.json"
: > "$WORK/revoked.log"
connect >/dev/null
say "wrong account: no keys handed over" "$(grep -c 'esq_google' "$WORK/back.html")" "0"
say "wrong account: the screen says why" "$(page | field "['google']['connected'], d['google']['note']")" "(False, 'no_property')"
say "wrong account: the keys were cancelled at Google" "$(cat "$WORK/revoked.log")" "rt-1"
rm "$WORK/sites.json"

touch "$WORK/deny"
connect >/dev/null
say "declined at Google" "$(page | field "['google']['connected'], d['google']['note']")" "(False, 'declined')"
rm "$WORK/deny"

R=http://127.0.0.1:8795
KEY="$(python3 -c "import base64; print(base64.urlsafe_b64encode(b'p'*32).decode().rstrip('='))")"
code() { curl -s -o /dev/null -w '%{http_code}' "$1"; }
enc() { python3 -c "import urllib.parse,sys; print(urllib.parse.quote(sys.argv[1], safe=''))" "$1"; }
say "service: a normal start goes to Google" "$(code "$R/start.php?return=$(enc "$SCREEN")&key=$KEY&state=abcdefghijklmnop1234")" "302"
say "service: another page of the site is refused" "$(code "$R/start.php?return=$(enc "$SITE/wp-admin/admin.php?page=other")&key=$KEY&state=abcdefghijklmnop1234")" "400"
say "service: an outside address without https is refused" "$(code "$R/start.php?return=$(enc "http://example.com/wp-admin/admin.php?page=erics-site-quality")&key=$KEY&state=abcdefghijklmnop1234")" "400"
say "service: an address with a name and password in it is refused" "$(code "$R/start.php?return=$(enc "https://a:b@example.com/wp-admin/admin.php?page=erics-site-quality")&key=$KEY&state=abcdefghijklmnop1234")" "400"
say "service: a short lock is refused" "$(code "$R/start.php?return=$(enc "$SCREEN")&key=abc&state=abcdefghijklmnop1234")" "400"
say "service: a made-up return from Google is refused" "$(code "$R/callback.php?code=fake-code&state=abc.def")" "400"
say "service: renewing needs a POST" "$(code "$R/refresh.php")" "400"
say "service: its helper file shows nothing" "$(curl -s "$R/lib.php" | wc -c | tr -d ' ')" "0"
say "service: property choice" "$(php -r 'require "'"$ROOT"'/connect/lib.php";
  $r = "https://www.site.com/wp-admin/admin.php?page=erics-site-quality";
  $e = function ($u, $p = "siteOwner") { return array("siteUrl" => $u, "permissionLevel" => $p); };
  echo esq_property(array($e("https://www.site.com/"), $e("sc-domain:site.com")), $r), "|";
  echo esq_property(array($e("http://www.site.com/"), $e("https://www.site.com/")), $r), "|";
  echo esq_property(array($e("https://site.com/"), $e("sc-domain:othersite.com"), $e("sc-domain:ite.com")), $r), "|";
  echo esq_property(array($e("sc-domain:site.com", "siteUnverifiedUser")), $r), "|";
  echo esq_property(array($e("https://www.site.com/shop/")), $r), "|";
  echo esq_property(array($e("https://www.site.com/blog/")), "https://www.site.com/blog/wp-admin/admin.php?page=erics-site-quality");')" "sc-domain:site.com|https://www.site.com/||||https://www.site.com/blog/"

connect >/dev/null
: > "$WORK/revoked.log"
say "disconnect: screen shows not connected" "$(ajax disconnect)" '{"offered":true,"connected":false,"property":"","days":0,"start":"","end":"","none":false}'
say "disconnect: keys cancelled at Google and forgotten here" "$(cat "$WORK/revoked.log") $("$WP" eval 'echo erics_site_quality_google() ? "stored" : "forgotten";' 2>/dev/null)" "rt-1 forgotten"

[ $fail = 0 ] && echo "connect ok" || { echo "connect FAILED"; tail -5 "$WORK/relay.log"; }
exit $fail
