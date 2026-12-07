#!/bin/bash
# End to end on this computer only: a pretend WordPress folder, PHP's own web server, a scratch database,
# and a real Chrome that opens a page, stays two seconds and leaves. Then the tallies are read back.
#   bash tests/e2e.sh
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
DB="esq_e2e_$$"
PORT=8791
CHROME="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
SITE="$WORK/site"

cleanup() {
  [ -n "${SERVER:-}" ] && kill "$SERVER" 2>/dev/null
  mysql -u root -e "DROP DATABASE IF EXISTS \`$DB\`"
  rm -rf "$WORK"
}
trap cleanup EXIT

mkdir -p "$SITE/wp-content/plugins"
cp -R "$ROOT/plugin/erics-site-quality" "$SITE/wp-content/plugins/erics-site-quality"
mysql -u root -e "CREATE DATABASE \`$DB\`"

cat > "$SITE/wp-load.php" <<PHP
<?php
define('ABSPATH', __DIR__ . '/');
require '$ROOT/tests/wpdb-shim.php';
\$GLOBALS['wpdb'] = new Erics_Site_Quality_Test_DB('$DB');
PHP

cat > "$SITE/setup.php" <<PHP
<?php
require __DIR__ . '/wp-load.php';
require __DIR__ . '/wp-content/plugins/erics-site-quality/inc/schema.php';
foreach (erics_site_quality_schema('wp_', 'DEFAULT CHARSET=utf8mb4') as \$sql) { \$GLOBALS['wpdb']->query(\$sql); }
PHP
php "$SITE/setup.php" || exit 1

# A page as the plugin would print it: the script in the head, the end marker after the writing.
cat > "$SITE/post.php" <<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
function add_action() {}
function add_filter() {}
function register_activation_hook() {}
function is_admin() { return false; }
function register_deactivation_hook() {}
function wp_doing_cron() { return false; }
require __DIR__ . '/wp-content/plugins/erics-site-quality/erics-site-quality.php';
$config = json_encode(array('u' => '/wp-content/plugins/erics-site-quality/c.php', 'p' => isset($_GET['person']) ? 322 : 321));
?><!doctype html><html><head><meta charset="utf-8"><title>post</title>
<?php if (isset($_GET['person'])) { ?><script>
// A browser run without a screen says so, and the page script then sends nothing. To see a real send travel from a
// real browser to the tallies, this page hides that one sign; the browser is also started under a person's name.
Object.defineProperty(Navigator.prototype, 'userAgentData', { get: function () { return undefined; } });
</script><?php } ?>
<script nowprocket data-no-optimize="1" data-cfasync="false">window.__esq=<?php echo $config; ?>;<?php echo erics_site_quality_script(); ?></script>
</head><body><h1>A post</h1><div style="height:3000px">writing</div>
<span id="esq-end" aria-hidden="true" style="display:block;height:0"></span>
<div style="height:2000px">comments</div>
<script>setTimeout(function () { window.scrollTo(0, 2600); }, 600); setTimeout(function () { location.href = '/done.html'; }, 2000);</script>
</body></html>
PHP
echo '<!doctype html><title>done</title><p>left</p>' > "$SITE/done.html"

php -S 127.0.0.1:$PORT -t "$SITE" >"$WORK/server.log" 2>&1 &
SERVER=$!
sleep 1

fail=0
say() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }

C="http://127.0.0.1:$PORT/wp-content/plugins/erics-site-quality/c.php"
say "light entrance: a GET is answered with nothing" "$(curl -s -o /dev/null -w '%{http_code}' "$C")" "204"
say "light entrance: installation check" "$(curl -s -X POST -H 'Content-Type: text/plain' --data '{"v":1,"check":1}' "$C")" "esq-ok"
say "light entrance: a visit is accepted" "$(curl -s -o /dev/null -w '%{http_code}' -X POST -A 'Mozilla/5.0 (Macintosh) Safari/605.1.15' -H 'Content-Type: text/plain' --data "{\"v\":1,\"p\":5,\"u\":\"/x/\",\"r\":1,\"d\":\"$(date -u +%F)\",\"c\":[1,42,4],\"o\":0}" "$C")" "204"
say "light entrance: the visit is in the tallies" "$(mysql -u root -N -e "SELECT CONCAT(n,' ',secs,' ',t5,' ',d4,' ',src,' ',bin) FROM \`$DB\`.wp_esq_daily d JOIN \`$DB\`.wp_esq_urls u ON u.uh=d.uh WHERE u.pid=5")" "1 42 1 1 1 1"

printed="$(curl -s "http://127.0.0.1:$PORT/post.php")"
say "printed script: no comment lines left" "$(printf '%s' "$printed" | grep -c '^ *//')" "0"
size="$(printf '%s' "$printed" | sed -n '/<script nowprocket/,/<\/script>/p' | wc -c | tr -d ' ')"
echo "      printed script: $size bytes"
say "printed script: under 7 KB (it was 4.3 KB while it sent a message on arrival and had no check-ins)" "$( [ "$size" -lt 7000 ] && echo yes || echo no)" "yes"

# A real browser, cut off from everything but this computer.
# Headless Chrome does not close by itself after the page moves on, so it gets six seconds and is then stopped.
"$CHROME" --headless=new --disable-gpu --no-first-run --user-data-dir="$WORK/chrome" \
  --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE 127.0.0.1" --window-size=1200,800 \
  "http://127.0.0.1:$PORT/post.php" >"$WORK/chrome.log" 2>&1 &
BROWSER=$!
sleep 6
kill "$BROWSER" 2>/dev/null
wait "$BROWSER" 2>/dev/null
say "browser: moved on to the next page" "$(grep -c 'GET /done.html' "$WORK/server.log")" "1"
say "browser run without a screen: it sends nothing, so nothing is kept" "$(mysql -u root -N -e "SELECT COUNT(*) FROM \`$DB\`.wp_esq_urls WHERE pid=321")/$(grep -c 'POST /wp-content/plugins/erics-site-quality/c.php' "$WORK/server.log")" "0/2"

# The same browser, taken for a person's: the one send on leaving travels all the way to the tallies.
"$CHROME" --headless=new --disable-gpu --no-first-run --user-data-dir="$WORK/chrome2" \
  --user-agent="Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Safari/537.36" \
  --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE 127.0.0.1" --window-size=1200,800 \
  "http://127.0.0.1:$PORT/post.php?person=1" >"$WORK/chrome2.log" 2>&1 &
BROWSER=$!
sleep 6
kill "$BROWSER" 2>/dev/null
wait "$BROWSER" 2>/dev/null
say "person's browser: moved on to the next page" "$(grep -c 'GET /done.html' "$WORK/server.log")" "2"
say "person's browser: one message for the whole visit, none on arrival" "$(grep -c 'POST /wp-content/plugins/erics-site-quality/c.php' "$WORK/server.log")" "3"
got="$(mysql -u root -N -e "SELECT CONCAT('visits=',n,' seconds=',secs,' far=',IF(d4=1,4,IF(d3=1,3,IF(d2=1,2,IF(d1=1,1,0)))),' kind=',bin,' source=',src,' open=',a) FROM \`$DB\`.wp_esq_daily d JOIN \`$DB\`.wp_esq_urls u ON u.uh=d.uh WHERE u.pid=322")"
echo "      browser visit as recorded: $got"
say "person's browser: one visit of 2 seconds, past the end marker, nothing touched" "$got" "visits=1 seconds=2 far=4 kind=2 source=0 open=0"
say "person's browser: page listed with its path" "$(mysql -u root -N -e "SELECT path FROM \`$DB\`.wp_esq_urls WHERE pid=322")" "/post.php"

[ $fail = 0 ] && echo "e2e ok" || { echo "e2e FAILED"; echo "--- server log"; tail -20 "$WORK/server.log"; }
exit $fail
