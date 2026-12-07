<?php
/**
 * Site Quality collector, light entrance.
 *
 * Pages post one small message here when someone leaves (a phone also checks in while it is read). A message is judged and
 * written to a waiting file without loading WordPress or opening the database, so a visit costs the server next
 * to nothing, also with tens of thousands of people on the site at once. Every couple of seconds one of these
 * requests loads WordPress in short mode (database only, no plugins, no theme) and folds the waiting messages
 * into the tallies. Where the waiting file cannot be used, every message takes that slower way by itself.
 */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(204);
    exit;
}

$erics_site_quality_raw = (string) file_get_contents('php://input', false, null, 0, 800);

define('ERICS_SITE_QUALITY_LIGHT', true);
require_once __DIR__ . '/inc/record.php';

/**
 * Where WordPress starts from, '' when it cannot be found from here. It is loaded from the top of this file,
 * never from inside a function: WordPress's own settings have to land among the global variables.
 */
function erics_site_quality_light_find()
{
    $dir = __DIR__;
    for ($i = 0; $i < 6; $i++) {
        $dir = dirname($dir);
        if (is_file($dir . '/wp-load.php')) {
            return $dir . '/wp-load.php';
        }
    }
    return '';
}

header('Cache-Control: no-store');

$erics_site_quality_dir = erics_site_quality_spool_dir();
$erics_site_quality_note = $erics_site_quality_dir === '' ? '' : @include $erics_site_quality_dir . '/secret.php';
if (is_string($erics_site_quality_note) && strlen($erics_site_quality_note) === 64 && ctype_xdigit($erics_site_quality_note)) {
    $GLOBALS['erics_site_quality_secret'] = hex2bin($erics_site_quality_note);
    $erics_site_quality_told = erics_site_quality_judge($erics_site_quality_raw, $_SERVER);
    // Nothing a stranger can post here makes this entrance load WordPress. The installation check is answered
    // from here: WordPress has set this entrance up, which is what it asks. The oldest kind of message came from
    // pages cached before 0.5.0; none is left on any site, so it is let go.
    if ($erics_site_quality_told['needs'] === 'check') {
        http_response_code(200);
        echo 'esq-ok';
        exit;
    }
    if ($erics_site_quality_told['needs'] === 'old') {
        http_response_code(204);
        exit;
    }
    if ($erics_site_quality_told['entry'] === null || erics_site_quality_spool_add($erics_site_quality_dir, $erics_site_quality_told['entry'])) {
        http_response_code($erics_site_quality_told['status']);
        if ($erics_site_quality_told['status'] === 200) {
            echo $erics_site_quality_told['body'];
        }
        // Time to fold? One request does it, having answered its page first; the others leave.
        if ($erics_site_quality_told['entry'] !== null && erics_site_quality_fold_due($erics_site_quality_dir)) {
            $erics_site_quality_lock = @fopen($erics_site_quality_dir . '/fold.lock', 'c');
            if ($erics_site_quality_lock && flock($erics_site_quality_lock, LOCK_EX | LOCK_NB)) {
                @touch($erics_site_quality_dir . '/fold.at');
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                ignore_user_abort(true);
                $erics_site_quality_load = erics_site_quality_light_find();
                if ($erics_site_quality_load !== '') {
                    define('SHORTINIT', true);
                    require $erics_site_quality_load;
                    erics_site_quality_fold($GLOBALS['wpdb'], 4.0, $erics_site_quality_lock);
                }
            } elseif ($erics_site_quality_lock) {
                fclose($erics_site_quality_lock);
            }
        }
        exit;
    }
}

// The slower way: with WordPress and the database. Also the first message after an install or a restart of the
// server, which sets the waiting file up for the ones that follow.
$erics_site_quality_load = erics_site_quality_light_find();
if ($erics_site_quality_load === '') {
    http_response_code(204);
    exit;
}
define('SHORTINIT', true);
require $erics_site_quality_load;
erics_site_quality_spool_open();
$erics_site_quality_status = erics_site_quality_record($GLOBALS['wpdb'], $erics_site_quality_raw, $_SERVER);
http_response_code($erics_site_quality_status);
if ($erics_site_quality_status === 200) {
    echo $GLOBALS['erics_site_quality_body'];
}
