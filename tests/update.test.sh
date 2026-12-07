#!/bin/bash
# News of a newer version, and a real update from it, on this computer only.
#   bash tests/update.test.sh
# Uses the separate local copy (.local/load), which must be served on port 8797 (preview "site-quality-load").
# A made-up release 99.0.0 is built from the plugin as it is and put where that copy serves it; WordPress finds it,
# and updates to it. Every call to another server is answered on this computer. The copy is put back afterwards.
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SITE=http://127.0.0.1:8797
export ESQ_HOME="$SITE"
WP="$ROOT/.local/load.sh"
LOAD="$ROOT/.local/load"
WORK="$(mktemp -d)"
# wp-cli keeps downloaded zips; the test keeps its own, so an older made-up release is never used again.
export WP_CLI_CACHE_DIR="$WORK/cache"
OUT="$LOAD/wp-content/uploads/esq-release-test"
MU="$LOAD/wp-content/mu-plugins/zz-esq-release-test.php"
fail=0
say() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }
cleanup() {
  rm -f "$MU"; rm -rf "$OUT" "$WORK"
  rsync -a --delete "$ROOT/plugin/erics-site-quality/" "$LOAD/wp-content/plugins/erics-site-quality/"
  "$WP" eval 'delete_option("erics_site_quality_release"); delete_site_transient("update_plugins"); wp_unschedule_hook("erics_site_quality_updated"); erics_site_quality_install();' >/dev/null 2>&1
}
trap cleanup EXIT
[ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$SITE/wp-login.php")" != "000" ] || { echo "The local copy does not answer on $SITE: start the preview \"site-quality-load\" first."; exit 1; }

rsync -a --delete "$ROOT/plugin/erics-site-quality/" "$LOAD/wp-content/plugins/erics-site-quality/"
NOW="$(sed -n "s/^ \* Version: //p" "$ROOT/plugin/erics-site-quality/erics-site-quality.php")"
cp -R "$ROOT/plugin/erics-site-quality" "$WORK/next"
sed -i '' "s/^ \* Version: $NOW\$/ * Version: 99.0.0/; s/'ERICS_SITE_QUALITY_VERSION', '$NOW'/'ERICS_SITE_QUALITY_VERSION', '99.0.0'/" "$WORK/next/erics-site-quality.php"
printf 'A made-up release for the test.\nSecond line.\n' > "$WORK/notes.txt"
# A signing key that lives as long as this test; the copy is told its public half below.
PUB="$(php "$ROOT/tools/release-key.php" "$WORK/test.key" | sed -n "s/^ *'\(.*\)',\$/\1/p")"
say "a signing key is made, readable by its owner only" "${#PUB} $(stat -f '%Lp' "$WORK/test.key")" "44 600"
say "a key file that is there is never replaced" "$(php "$ROOT/tools/release-key.php" "$WORK/test.key" >/dev/null 2>&1; echo $?)" "1"
say "no release without a key" "$(php "$ROOT/tools/build-release.php" "$WORK/none" "$SITE/x/" --plugin="$WORK/next" >/dev/null 2>&1; echo $?) $(ls "$WORK/none" 2>/dev/null | wc -l | tr -d ' ')" "1 0"
php "$ROOT/tools/build-release.php" "$OUT" "$SITE/wp-content/uploads/esq-release-test/" --key="$WORK/test.key" --tested=7.1 --notes="$WORK/notes.txt" --plugin="$WORK/next" || exit 1
say "the zip holds one folder, named as the plugin's" "$(unzip -Z1 "$OUT/site-quality-99.0.0.zip" | cut -d/ -f1 | sort -u)" "erics-site-quality"
say "the zip holds every file of the plugin" "$(unzip -Z1 "$OUT/site-quality-99.0.0.zip" | grep -vc '/$')" "$(find "$ROOT/plugin/erics-site-quality" -type f ! -name '.*' | wc -l | tr -d ' ')"

cat > "$MU" <<PHP
<?php
// Test only (tests/update.test.sh): the made-up release, and no call leaves this computer.
define('ESQ_UPDATE_TEST', '$SITE/wp-content/uploads/esq-release-test/');
define('ERICS_SITE_QUALITY_RELEASE', ESQ_UPDATE_TEST . 'release.json');
define('ERICS_SITE_QUALITY_RELEASE_KEYS', '$PUB');
// Scheduled tasks run only when the test asks for them, so it can look in between.
define('DISABLE_WP_CRON', true);
add_filter('http_allowed_safe_ports', function (\$ports) { \$ports[] = 8797; return \$ports; });
add_filter('pre_http_request', function (\$pre, \$args, \$url) {
    \$GLOBALS['esq_test_calls'][] = array(\$url, (string) (\$args['user-agent'] ?? ''));
    @file_put_contents('$WORK/calls.log', \$url . ' | ' . (string) (\$args['user-agent'] ?? '') . "\n", FILE_APPEND);
    if (!empty(\$GLOBALS['esq_test_break'])) {
        return new WP_Error('esq_test', 'made to fail');
    }
    if (strpos(\$url, 'http://127.0.0.1:8797/') === 0) {
        return \$pre;
    }
    return array('headers' => array(), 'body' => '{"plugins":[],"translations":[],"no_update":[]}', 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
}, 10, 3);
PHP

"$WP" eval-file "$ROOT/tests/update.test.php" || fail=1

# The real thing: WordPress's own updater takes the plugin from the installed version to 99.0.0.
say "before: the installed version" "$("$WP" eval 'echo ERICS_SITE_QUALITY_VERSION;' 2>/dev/null)" "$NOW"
"$WP" eval 'delete_option("erics_site_quality_release"); delete_site_transient("update_plugins");' >/dev/null 2>&1
# First with the zip changed on the server after it was signed: nothing is installed.
cp "$OUT/site-quality-99.0.0.zip" "$WORK/good.zip"
printf 'x' >> "$OUT/site-quality-99.0.0.zip"
BAD="$(WP_CLI_CACHE_DIR="$WORK/cache-bad" "$WP" plugin update erics-site-quality 2>&1)"
say "a zip changed after signing: the update is refused, with the reason" "$(echo "$BAD" | grep -c 'not the one Site Quality published')" "1"
say "...and the installed version stays" "$("$WP" plugin get erics-site-quality --field=version --skip-plugins 2>/dev/null)" "$NOW"
say "...with every file as it was" "$(diff -rq "$LOAD/wp-content/plugins/erics-site-quality" "$ROOT/plugin/erics-site-quality" | grep -vc '\.DS_Store')" "0"
cp "$WORK/good.zip" "$OUT/site-quality-99.0.0.zip"
# An offer WordPress still holds from earlier that points at another zip is checked all the same.
cp "$WORK/good.zip" "$OUT/other-99.0.0.zip"; printf 'x' >> "$OUT/other-99.0.0.zip"
"$WP" eval '$t = get_site_transient("update_plugins"); $f = plugin_basename(ERICS_SITE_QUALITY_FILE); $t->response[$f]->package = ESQ_UPDATE_TEST . "other-99.0.0.zip"; $t->last_checked = time(); set_site_transient("update_plugins", $t);' >/dev/null 2>&1
BAD="$(WP_CLI_CACHE_DIR="$WORK/cache-other" "$WP" eval 'require_once ABSPATH . "wp-admin/includes/admin.php"; require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php"; $u = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); $r = $u->upgrade(plugin_basename(ERICS_SITE_QUALITY_FILE)); echo is_wp_error($r) ? $r->get_error_code() : json_encode($r), " | ", implode(" | ", $u->skin->get_upgrade_messages());' 2>&1)"
[ -n "${ESQ_TEST_SHOW:-}" ] && echo "$BAD" | sed 's/^/      /' 
say "a zip from another address than the release names: refused too" "$(echo "$BAD" | grep -c 'not the one Site Quality published')" "1"
say "...and the installed version stays" "$("$WP" plugin get erics-site-quality --field=version --skip-plugins 2>/dev/null)" "$NOW"
"$WP" eval 'delete_site_transient("update_plugins");' >/dev/null 2>&1
"$WP" eval 'wp_unschedule_hook("erics_site_quality_updated");' --skip-plugins >/dev/null 2>&1
"$WP" plugin update erics-site-quality 2>&1 | grep -v "^$" | sed 's/^/      /'
say "after: the installed version" "$("$WP" plugin get erics-site-quality --field=version --skip-plugins 2>/dev/null)" "99.0.0"
# The download says the plugin's name and version, never the site's address (WordPress's own way would).
say "the zip was asked for under the plugin's own name" "$(grep '/site-quality-99.0.0.zip | ' "$WORK/calls.log" | tail -1 | sed 's/.* | //')" "SiteQuality/$NOW"
say "no call for the release or its zip named the site" "$(grep -E 'release.json|99.0.0.zip' "$WORK/calls.log" | grep -c 'WordPress/')" "0"
# Nobody opened the dashboard. The update asked for a scheduled task at once, and that task brings the tables up
# to date. (--skip-plugins: looking must not be what does it.)
say "after: a scheduled task is asked for at once" "$("$WP" cron event list --fields=hook --format=csv --skip-plugins 2>/dev/null | grep -c '^erics_site_quality_updated$')" "1"
say "after: the tables wait for that task" "$("$WP" option get erics_site_quality_version --skip-plugins 2>/dev/null)" "$NOW"
curl -s -o /dev/null --max-time 90 -L -c "$WORK/cron" -b "$WORK/cron" "$SITE/wp-cron.php?doing_wp_cron"
say "after the task: the tables are those of the new version" "$("$WP" option get erics_site_quality_version --skip-plugins 2>/dev/null)" "99.0.0"
# The same for a site whose scheduled tasks are run from the command line.
"$WP" option update erics_site_quality_version "$NOW" --skip-plugins >/dev/null 2>&1
"$WP" eval '1;' >/dev/null 2>&1
say "after a command: the tables are those of the new version" "$("$WP" option get erics_site_quality_version --skip-plugins 2>/dev/null)" "99.0.0"
say "after: the plugin is still switched on" "$("$WP" plugin get erics-site-quality --field=status 2>/dev/null)" "active"
say "after: every file is the release's" "$(diff -rq "$LOAD/wp-content/plugins/erics-site-quality" "$WORK/next" | grep -vc '\.DS_Store')" "0"
say "after: the screen still opens for a signed-in person" "$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 -L -c "$WORK/jar" -b "$WORK/jar" "$SITE/wp-admin/admin.php?page=erics-site-quality")" "200"
say "after: nothing newer is offered" "$("$WP" eval 'delete_site_transient("update_plugins"); wp_update_plugins(); $t = get_site_transient("update_plugins"); $f = plugin_basename(ERICS_SITE_QUALITY_FILE); echo isset($t->response[$f]) ? "offered" : "none", " ", $t->no_update[$f]->new_version ?? "";' 2>/dev/null)" "none 99.0.0"

[ $fail = 0 ] && echo "ok: the update test passed" || echo "FAILED"
exit $fail
