<?php
/**
 * Site Quality: one address over time, for the bottom pane.
 *
 * Works with WordPress loaded in short mode (only the database and the stored settings are needed), so the
 * screen's light entrance t.php can answer at once. The same function answers through the dashboard where a
 * host does not allow the light entrance.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/pages.php';

/**
 * A pass for the light entrance, good for 12 hours. It is handed to the dashboard screen, which only people
 * who manage the site can open, and says nothing about who holds it.
 */
function erics_site_quality_pass()
{
    $key = (string) get_option('erics_site_quality_key', '');
    if (strlen($key) < 64) {
        $key = bin2hex(random_bytes(32));
        update_option('erics_site_quality_key', $key, false);
    }
    $until = time() + 12 * 3600;
    return $until . '.' . hash_hmac('sha256', 'timeline|' . $until, $key);
}

function erics_site_quality_pass_ok($pass)
{
    $parts = explode('.', (string) $pass, 2);
    $key = (string) get_option('erics_site_quality_key', '');
    if (count($parts) !== 2 || strlen($key) < 64 || !ctype_digit($parts[0]) || (int) $parts[0] < time()) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', 'timeline|' . $parts[0], $key), $parts[1]);
}

/**
 * What changed since the screen last asked: the live sign of visits.
 *
 * $since  the server's own time (seconds) of the last answer the screen has; pages whose visits changed after it
 *         are given, the newest 30
 * $key    the chosen days, as erics_site_quality_span() names them: the figures are read from those days
 *
 * Returns now (the server's time, to ask with next), hour (people who arrived in the last 60 minutes, counted in
 * five-minute steps), latest (the last arrival on the site: pid, path, at, src; null when there was none) and
 * pages: one entry each with pid, path, when a person last arrived there and from where, then the page's figures
 * as the list holds them: visits, from Google, middle time, quick exits, reached end, the last three again for
 * Google's visitors alone, and the timed visits of all and of Google's.
 */
function erics_site_quality_live($wpdb, $since, $key)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    // What is still waiting to be added to the tallies is added first: the answer is of this very moment.
    erics_site_quality_fold($wpdb, 1.5);
    $span = erics_site_quality_span((string) $key);
    $now = time();
    $out = array('now' => $now, 'hour' => 0, 'latest' => null, 'pages' => array());
    $wpdb->suppress_errors(true);
    $out['hour'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(n), 0) FROM {$wpdb->prefix}esq_live WHERE slot > %d", intdiv($now, 300) - 12));
    $last = $wpdb->get_row("SELECT pid, path, came_at, came_src FROM {$urls} WHERE came_at > 0 ORDER BY came_at DESC LIMIT 1", ARRAY_A);
    if ($last) {
        $out['latest'] = array('pid' => (int) $last['pid'], 'path' => (string) $last['path'], 'at' => (int) $last['came_at'], 'src' => (int) $last['came_src']);
    }
    $since = max((int) $since, $now - 3600);
    $changed = (array) $wpdb->get_results($wpdb->prepare(
        "SELECT LOWER(HEX(uh)) AS uh, pid, path, came_at, came_src FROM {$urls} WHERE seen_at > %d ORDER BY seen_at DESC LIMIT 30",
        $since
    ), ARRAY_A);
    $picks = array();
    foreach (erics_site_quality_site_columns() as $col => $pick) {
        $picks[] = "COALESCE(SUM({$pick}), 0) AS {$col}";
    }
    foreach ($changed as $page) {
        $where = $wpdb->prepare('uh = UNHEX(%s) AND day BETWEEN %s AND %s AND bin IN (1,2)',
            $page['uh'], $span['from'], $span['to']);
        $source = erics_site_quality_daily_source($wpdb, $where, $span['from']);
        $row = $wpdb->get_row('SELECT ' . implode(', ', $picks) . " FROM {$source} x", ARRAY_A);
        if (!$row) {
            continue;
        }
        $all = erics_site_quality_tally_figures(erics_site_quality_tally_read($row, ''));
        $google = erics_site_quality_tally_figures(erics_site_quality_tally_read($row, 'g'));
        $out['pages'][] = array(
            (int) $page['pid'], (string) $page['path'], (int) $page['came_at'], (int) $page['came_src'],
            $all[0], $google[0], $all[1], $all[2], $all[3], $google[1], $google[2], $google[3],
            // How many of the visits said how long they lasted, of all and of Google's: a page's score needs enough of them.
            $all[6], $google[6],
        );
    }
    return $out;
}

/**
 * The timeline of one address: 'all' for every visit by a person, 'google' for the ones that came from Google.
 * See erics_site_quality_series() for what each holds. Null while nothing has been measured on the site.
 *
 * $pid   the post behind the address, 0 for an address that is not one (a list, the blog index)
 * $path  the address, used only when $pid is 0
 */
function erics_site_quality_timeline($wpdb, $pid, $path, $period)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $first = erics_site_quality_first_day($wpdb);
    if ($first === null) {
        return null;
    }
    $today = gmdate('Y-m-d');
    $span = erics_site_quality_span((string) $period);
    $key = md5((int) $pid > 0 ? 'p:' . (int) $pid : 'u:' . (string) $path);

    $picks = array();
    foreach (erics_site_quality_site_columns() as $col => $pick) {
        $picks[] = "SUM({$pick}) AS {$col}";
    }
    $from = erics_site_quality_series_from($today, $span['from'], $span['to']);
    $where = $wpdb->prepare('uh = UNHEX(%s) AND day >= %s AND bin IN (1,2)', $key, $from);
    $source = erics_site_quality_daily_source($wpdb, $where, $from);
    $rows = $wpdb->get_results('SELECT day, ' . implode(', ', $picks) . " FROM {$source} x GROUP BY day", ARRAY_A);
    $days = array('' => array(), 'g' => array());
    foreach ((array) $rows as $row) {
        foreach (array('', 'g') as $who) {
            $days[$who][(string) $row['day']] = erics_site_quality_tally_read($row, $who);
        }
    }
    $min = (int) erics_site_quality_rules()['min_visits'];
    $series = array(
        'all'    => erics_site_quality_series($days[''], (string) $first, $today, $span['from'], $span['to'], $min),
        'google' => erics_site_quality_series($days['g'], (string) $first, $today, $span['from'], $span['to'], $min),
    );
    if ((int) $pid > 0) {
        $edits = $wpdb->get_col($wpdb->prepare("SELECT day FROM {$wpdb->prefix}esq_edits WHERE pid=%d AND day>=%s ORDER BY day",
            $pid, $series['all']['start']));
        if ($edits) {
            $series['all']['edits'] = $series['google']['edits'] = $edits;
        }
    }
    return $series;
}
