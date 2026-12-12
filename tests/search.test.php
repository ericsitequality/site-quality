<?php
/**
 * Google's clicks, impressions and index answers, checked inside the local WordPress copy against the
 * stand-in Google (run through tests/search.test.sh, which starts it). Never run against a real site.
 */
global $wpdb;
if (strpos((string) get_option('home'), '127.0.0.1') === false) {
    WP_CLI::error('This is not the local test copy.');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
$dir = getenv('ESQ_FAKE_DIR');
$GLOBALS['checks'] = 0;
$GLOBALS['failed'] = 0;
function check($name, $got, $want)
{
    $GLOBALS['checks']++;
    if ($got !== $want) {
        $GLOBALS['failed']++;
        echo "FAIL  {$name}: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n";
    }
}
$p = $wpdb->prefix;
$wpdb->query("TRUNCATE {$p}esq_search");
delete_option('erics_site_quality_search');
delete_option('erics_site_quality_inspected');
update_option('erics_site_quality_period', 28, false);
erics_site_quality_google_save(array('refresh' => 'rt-1', 'access' => 'at-1', 'expires' => time() + 3000, 'property' => 'http://127.0.0.1:8793/', 'since' => time()));
$build = function () {
    $n = 0;
    do {
        $s = erics_site_quality_refresh(30, $n++ === 0);
    } while ($s['phase'] !== 'done');
};
$build();

// Three pages people do not read well (a page read well is good whatever Google says, see $read below).
$old = $wpdb->get_col("SELECT path FROM {$p}esq_pages WHERE pid > 0 AND pub < '2026-01-01' AND visits >= 10 AND google > 0 AND score < 70 AND path NOT IN ('/', '/about/') ORDER BY visits DESC, path LIMIT 3");
list($shown, $unclicked, $gone) = $old;
$read = $wpdb->get_var("SELECT path FROM {$p}esq_pages WHERE pid > 0 AND pub < '2026-01-01' AND score >= 70 AND path NOT IN ('/', '/about/') ORDER BY visits DESC, path LIMIT 1");
// Two entries can share one address (a post and a page both at /about/): Google is asked once per address.
$total = (int) $wpdb->get_var("SELECT COUNT(DISTINCT path) FROM {$p}esq_pages");
$site = 'http://127.0.0.1:8793';
file_put_contents("$dir/search.json", json_encode(array(
    array($site . $shown, 50, 900),
    array('http://www.127.0.0.1:8793' . $shown, 4, 60),       // same page on the www name
    array($site . $shown . '#a-heading', 1, 40),               // same page, a jump link
    array($site . $unclicked, 0, 40),
    array('https://blog.other-part.example' . $shown, 99, 999), // another host of the same property: not this site
)));
file_put_contents("$dir/inspect.json", json_encode(array(
    $unclicked => array('NEUTRAL', 'Crawled - currently not indexed', '2026-10-02T10:00:00Z'),
    $gone      => array('FAIL', 'Not found (404)'),
    $read      => array('NEUTRAL', "Excluded by \u{2018}noindex\u{2019} tag"),
)));
// The last 12 months, asked as the last 3 months and the 9 before them.
file_put_contents("$dir/search-recent.json", json_encode(array(
    array($site . $shown, 10, 200, 4.0),
    array('http://www.127.0.0.1:8793' . $shown, 0, 100, 10.0), // same page on the www name: the place is weighed by impressions
)));
file_put_contents("$dir/search-earlier.json", json_encode(array(
    array($site . $shown, 30, 500, 9.0),
    array($site . $unclicked, 0, 12, 44.0),
)));
@unlink("$dir/inspect.log");
@unlink("$dir/search-year.log");

check('before the first fetch the screen is told no dates for Google', array(erics_site_quality_google_status()['days'], erics_site_quality_google_status()['end']), array(0, ''));
$one = erics_site_quality_search_work(5);
check('first slice fetches clicks and impressions', $one['changed'], true);
check('...and tells the screen more figures come next (the 12 months)', $one['step'], 'figures');
check('the screen is told which days Google\'s figures cover', array(erics_site_quality_google_status()['days'], erics_site_quality_google_status()['end']), array(28, gmdate('Y-m-d', time() - 3 * 86400)));
$asked = json_decode(file_get_contents("$dir/search-asked.json"), true);
check('asked Google per page, 28 days ending 3 days ago', array($asked['dimensions'], (strtotime($asked['endDate']) - strtotime($asked['startDate'])) / 86400, $asked['endDate']), array(array('page'), 27, gmdate('Y-m-d', time() - 3 * 86400)));
check('pages with figures (other hosts left out, variants merged)', erics_site_quality_search_state()['pages'], 2);
$row = erics_site_quality_search_row($wpdb, $shown);
check('variants of one page are added up', array((int) $row['clicks'], (int) $row['impr']), array(55, 1000));

$had = erics_site_quality_search_year_has();
$two = erics_site_quality_search_work(5);
check('second slice fetches the last 12 months', array($had, $two['changed'], erics_site_quality_search_year_has()), array(false, true, true));
check('...and tells the screen the index checks come next, none answered yet', array($two['step'], $two['pages'], $two['checked']), array('index', $total, 0));
$ago = function ($n) {
    return gmdate('Y-m-d', time() - $n * 86400);
};
$year = array_map(function ($line) {
    $a = json_decode($line, true);
    return $a['startDate'] . ':' . $a['endDate'];
}, file("$dir/search-year.log", FILE_IGNORE_NEW_LINES));
check('asked for the last 3 months and the 9 before them, ending 3 days ago', $year, array($ago(93) . ':' . $ago(3), $ago(367) . ':' . $ago(94)));
$kept = function ($path) use ($wpdb, $p) {
    return implode('/', array_map('intval', (array) $wpdb->get_row($wpdb->prepare("SELECT rc, ri, pos, yc, yi, clicks, impr FROM {$p}esq_search WHERE ph = UNHEX(MD5(%s))", $path), ARRAY_N)));
};
check('12 months kept per page: 3 month clicks, impressions, place x 10, 12 month clicks, impressions (the chosen days untouched)', $kept($shown), '10/300/60/40/800/55/1000');
check('12 months: shown only in the earlier 9 months', $kept($unclicked), '0/0/0/0/12/0/40');
check('12 months: asked once a day', array(erics_site_quality_search_year_fresh(), count(file("$dir/search-year.log"))), array(true, 2));

$slices = 0;
do {
    $work = erics_site_quality_search_work(20);
    $slices++;
} while ($work['left'] > 0 && $slices < 50);
$log = file("$dir/inspect.log", FILE_IGNORE_NEW_LINES);
check('every listed page was asked about once', array(count($log), count(array_unique($log))), array($total, $total));
check('pages Google never shows are asked about first', in_array($log[0], array($site . $shown, $site . $unclicked), true), false);
check('nothing left waiting', $work['left'], 0);
check('...and the sign on the screen goes quiet', $work['step'], '');
check('a second pass asks nothing', array(erics_site_quality_inspect_some(5), count(file("$dir/inspect.log"))), array(0, $total));
check('checks counted against the day', erics_site_quality_inspect_budget(), 1800 - $total);

$build();
$page = function ($path) use ($wpdb, $p) {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}esq_pages WHERE path = %s AND pid > 0", $path), ARRAY_A);
};
$a = $page($shown);
check('summary: shown and clicked', array((int) $a['impr'], (int) $a['clicks'], (int) $a['idx']), array(1000, 55, 1));
check('summary: a clicked page is not "No Google visits"', (int) $a['why'] === 1, false);
check('summary: the 12 months of a page', array((int) $a['rclicks'], (int) $a['yclicks'], (int) $a['yimpr'], (int) $a['pos']), array(10, 40, 800, 60));
$b = $page($unclicked);
check('summary: shown, never clicked, not in the index: "Not indexed" comes before "No Google visits"', array((int) $b['impr'], (int) $b['clicks'], (int) $b['idx'], (int) $b['cls'], (int) $b['why']), array(40, 0, 2, 1, 5));
$c = $page($gone);
check('summary: never shown', array((int) $c['impr'], (int) $c['clicks'], (int) $c['idx'], (int) $c['why']), array(0, 0, 2, 5));
check('summary: Google clicks decide, not our own count', (int) $c['google'] > 0, true);
$d = $page($read);
check('summary: a page people read well is good, in the index or not', array((int) $d['idx'], (int) $d['cls'], (int) $d['why'], (int) $d['signs']), array(2, 2, 0, 0));
$data = erics_site_quality_data($wpdb);
$by = array();
foreach ($data['rows'] as $r) {
    $by[$r[0]] = $r;
}
$one = $by[$unclicked];
check('screen: Google\'s own words on the index, with its figures', array($data['about']['said'][$one[13]], $one[11], $one[12], $one[10]), array('Crawled - currently not indexed', 40, 0, 2));
check('screen: the Google columns of a shown page', array($by[$shown][10], $by[$shown][11], $by[$shown][12]), array(1, 1000, 55));
// Transient Google failures must not erase the last good inspection or a complete report.
$badReply = function () use (&$httpCode, &$body) {
    return array('response' => array('code' => $httpCode), 'body' => $body, 'headers' => array(), 'cookies' => array());
};
$wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET checked = '2020-01-01' WHERE path = %s", $shown));
$prior = erics_site_quality_search_row($wpdb, $shown);
add_filter('pre_http_request', $badReply, 99);
foreach (array(503, 403, 200) as $httpCode) {
    $body = $httpCode === 200 ? 'not JSON' : '{}';
    erics_site_quality_inspect_some(2);
    check('failed inspection keeps previous answer ' . $httpCode, erics_site_quality_search_row($wpdb, $shown), $prior);
    check('failed inspection pauses retry', (bool) get_transient('erics_site_quality_inspect_pause'), true);
    delete_transient('erics_site_quality_inspect_pause');
}
foreach (array('', 'not JSON', '{}', '{"rows":[{}]}') as $body) {
    check('damaged report rejected', is_wp_error(erics_site_quality_search_fetch_year()), true);
    check('damaged report keeps annual clicks', (int) $wpdb->get_var($wpdb->prepare("SELECT yc FROM {$p}esq_search WHERE path = %s", $shown)), 40);
}
remove_filter('pre_http_request', $badReply, 99);
$wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET checked = UTC_TIMESTAMP() WHERE path = %s", $shown));
update_post_meta($b['pid'], '_esq_noindex', 'own');
$build();
$intentional = $page($unclicked);
check('intentional noindex keeps the Google answer without the rejection penalty', array((int) $intentional['idx'], (int) $intentional['signs'] & 1, (int) $intentional['gsigns'] & 1), array(2, 0, 0));
delete_post_meta($b['pid'], '_esq_noindex');
$build();
check('the penalty returns when the switch is removed', (int) $page($unclicked)['signs'] & 1, 1);
touch("$dir/quota");
$wpdb->query("UPDATE {$p}esq_search SET checked = NULL LIMIT 5");
$before = count(file("$dir/inspect.log"));
erics_site_quality_inspect_some(5);
check('Google says the day is used up: stop asking', array(count(file("$dir/inspect.log")) - $before, erics_site_quality_inspect_budget()), array(0, 0));
unlink("$dir/quota");

update_option('erics_site_quality_period', 7, false);
check('another period: the old clicks are not used', erics_site_quality_search_has('7'), false);
$build();
check('another period: no Google figures until they are fetched for it', $page($shown)['clicks'], null);
update_option('erics_site_quality_period', 28, false);

// ---- a range of the person's own choosing
update_option('erics_site_quality_range', $ago(20) . ':' . $ago(10), false);
check('range: the clicks of the last 28 days are not used for it', erics_site_quality_search_has(erics_site_quality_span()['key']), false);
check('range: its clicks are fetched', erics_site_quality_search_work(5)['changed'], true);
$asked = json_decode(file_get_contents("$dir/search-asked.json"), true);
check('range: Google is asked for exactly its days', array($asked['startDate'], $asked['endDate']), array($ago(20), $ago(10)));
$status = erics_site_quality_google_status();
check('range: the screen is told the days, not a number of days', array($status['days'], $status['start'], $status['end'], $status['none']), array(0, $ago(20), $ago(10), false));
$build();
check('range: the list has Google\'s figures for it', array((int) $page($shown)['clicks'], (int) $page($shown)['idx']), array(55, 1));
check('range: the 12 months stay as they were', array($kept($shown), count(file("$dir/search-year.log"))), array('10/300/60/40/800/55/1000', 2));

update_option('erics_site_quality_range', $ago(8) . ':' . $ago(0), false);
erics_site_quality_search_work(5);
$asked = json_decode(file_get_contents("$dir/search-asked.json"), true);
check('range to today: Google is asked up to three days ago, where its counting ends', array($asked['startDate'], $asked['endDate']), array($ago(8), $ago(3)));

@unlink("$dir/search-asked.json");
update_option('erics_site_quality_range', $ago(1) . ':' . $ago(0), false);
$work = erics_site_quality_search_work(5);
$status = erics_site_quality_google_status();
check('range of the last two days: Google has counted none of it, so it is not asked', array(file_exists("$dir/search-asked.json"), $status['none'], $status['end'], erics_site_quality_search_has(erics_site_quality_span()['key'])), array(false, true, '', false));
$build();
check('...the list shows no clicks for it, and still says what is in the index', array($page($shown)['clicks'], (int) $page($shown)['idx'], (int) $page($unclicked)['idx']), array(null, 1, 2));
check('...and a second slice goes on to the index checks instead of asking again', isset(erics_site_quality_search_work(5)['error']), false);
delete_option('erics_site_quality_range');
erics_site_quality_search_work(5);
check('back to the last 28 days: their clicks are fetched again', array(erics_site_quality_google_status()['days'], erics_site_quality_search_has('28')), array(28, true));

// ---- the key from the connection service: about one request a day from work in the background
// A stand-in for the connection service inside this test: it counts the requests for a new key and answers as told.
// Anything else that is not on this computer is refused, so the test asks nothing outside.
$desk = array('asked' => 0, 'fail' => false);
add_filter('pre_http_request', function ($pre, $args, $url) use (&$desk) {
    if (strpos($url, 'refresh.php') !== false) {
        $desk['asked']++;
        return $desk['fail']
            ? array('headers' => array(), 'body' => '{"error":"google"}', 'response' => array('code' => 502, 'message' => 'Bad Gateway'), 'cookies' => array(), 'filename' => null)
            : array('headers' => array(), 'body' => '{"access":"at-2","expires":3600}', 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
    }
    return strpos($url, 'http://127.0.0.1:') === 0 ? $pre : new WP_Error('esq_test', 'not on this computer');
}, 10, 3);
$key = function (array $over) {
    erics_site_quality_google_save($over + (array) erics_site_quality_google());
};
$waiting = function ($n) use ($wpdb, $p) {
    $wpdb->query("UPDATE {$p}esq_search SET checked = NULL ORDER BY path LIMIT " . (int) $n);
};
// Pages whose last index check is over 30 days old: due again, but not part of the first pass.
$overdue = function ($n) use ($wpdb, $p) {
    $wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET checked = %s ORDER BY path LIMIT %d", gmdate('Y-m-d H:i:s', time() - 31 * 86400), (int) $n));
};
$asked = function () use ($dir) {
    return count(file("$dir/inspect.log"));
};
$session = function () {
    foreach ((array) _get_cron_array() as $at => $hooks) {
        foreach ((array) ($hooks['erics_site_quality_google_more'] ?? array()) as $event) {
            return array('at' => (int) $at, 'args' => $event['args']);
        }
    }
    return null;
};
delete_option('erics_site_quality_inspected');
wp_unschedule_hook('erics_site_quality_google_more');
erics_site_quality_inspect_some(20);

// A day of hourly tasks, the key run out each time and pages waiting each time.
$key(array('access' => 'at-1', 'expires' => time() - 10, 'renewed' => time() - 24 * 3600));
$waiting(5);
$log = $asked();
do_action('erics_site_quality_hourly');
$g = erics_site_quality_google();
check('hourly task, a day after its last key: asks for one, and Google is asked about the waiting pages', array($desk['asked'], $asked() - $log, $g['access']), array(1, 5, 'at-2'));
check('...the time is noted, and the session is planned a minute on, to end with the key', array(time() - (int) $g['renewed'] < 60, $session() !== null, abs($session()['at'] - time() - 60) < 5, abs($session()['args'][1] - (int) $g['expires']) < 5), array(true, true, true, true));
$spent = erics_site_quality_inspect_budget();
for ($hour = 1; $hour < 24; $hour++) {
    $key(array('expires' => time() - 10, 'renewed' => time() - $hour * 3600 + 1800));
    $overdue(3);
    do_action('erics_site_quality_hourly');
}
check('the other 23 hourly tasks of the day ask for no key and ask Google nothing', array($desk['asked'], $asked() - $log), array(1, 5));
check('...and spend none of the day\'s checks', erics_site_quality_inspect_budget(), $spent);

// The session: slices with the key that came, never a request for another.
wp_unschedule_hook('erics_site_quality_google_more');
$key(array('access' => 'at-2', 'expires' => time() + 3000, 'renewed' => time()));
$state = erics_site_quality_search_state();
$state['fetched'] = time() - 13 * 3600;
update_option('erics_site_quality_search', $state, false);
$log = $asked();
do_action('erics_site_quality_google_more', time() - 60, time() + 3000, 0);
check('session, first slice: the figures that were due are fetched with the key in hand', array(erics_site_quality_search_fresh('28'), $desk['asked']), array(true, 1));
check('...pages still wait, so the next slice is planned and remembers that something came in', array($session() !== null, $session()['args'][2], $asked() - $log), array(true, 1, 0));
wp_unschedule_hook('erics_site_quality_google_more');
do_action('erics_site_quality_google_more', time() - 60, time() + 3000, 1);
check('session, next slice: the waiting pages are asked about', array($asked() - $log, erics_site_quality_inspect_budget()), array(3, $spent - 3));
check('...nothing is due any more, so no further slice is planned and no key was asked for', array($session(), $desk['asked'], erics_site_quality_search_due($wpdb)), array(null, 1, false));
$waiting(4);
$log = $asked();
$key(array('expires' => time() + 100));
do_action('erics_site_quality_google_more', time() - 60, time() + 3000, 0);
check('session with under two minutes of key left: stops, asks nothing', array($asked() - $log, $desk['asked'], $session()), array(0, 1, null));
$key(array('expires' => time() + 3000));
do_action('erics_site_quality_google_more', time() - 60, time() + 100, 0);
check('session past its hour, though a key is good: stops, asks nothing', array($asked() - $log, $desk['asked'], $session()), array(0, 1, null));
$key(array('expires' => time() - 10, 'renewed' => time() - 30 * 3600));
do_action('erics_site_quality_google_more', time() - 60, time() + 3000, 0);
check('session with no key, even when a new one would be due: never asks for one', array($asked() - $log, $desk['asked'], $session()), array(0, 1, null));

// A renewal that fails is tried again by the next hourly task.
$desk['fail'] = true;
do_action('erics_site_quality_hourly');
$g = erics_site_quality_google();
check('hourly task, the connection service fails: asked once, nothing noted, no session, no check spent', array($desk['asked'], time() - (int) $g['renewed'] > 29 * 3600, $session(), $asked() - $log, erics_site_quality_inspect_budget()), array(2, true, null, 0, $spent - 3));
$desk['fail'] = false;
do_action('erics_site_quality_hourly');
$g = erics_site_quality_google();
check('...the next hourly task asks again, gets the key and does the work', array($desk['asked'], time() - (int) $g['renewed'] < 60, $asked() - $log, $session() !== null), array(3, true, 4, true));
wp_unschedule_hook('erics_site_quality_google_more');

// A key that is still good (a person had the screen open) is used by the hourly task without a request.
$waiting(2);
$log = $asked();
$key(array('expires' => time() + 3000));
do_action('erics_site_quality_hourly');
check('hourly task with a good key in hand: works, asks for none, plans no session', array($asked() - $log, $desk['asked'], $session()), array(2, 3, null));

// A person's work from the screen renews whenever it needs to.
$waiting(2);
$log = $asked();
$noted = (int) erics_site_quality_google()['renewed'];
$key(array('expires' => time() - 10));
$work = erics_site_quality_search_work(5);
check('screen: the key has run out minutes after the day\'s renewal, and a new one is asked for all the same', array($desk['asked'], $asked() - $log, isset($work['error'])), array(4, 2, false));
check('...which does not count as the background\'s renewal of the day', (int) erics_site_quality_google()['renewed'], $noted);

// The first pass: while pages still wait for their first index check, the hourly task may ask for a key every hour.
wp_unschedule_hook('erics_site_quality_google_more');
$had = $desk['asked'];
$log = $asked();
$key(array('expires' => time() - 10, 'renewed' => time() - 1800));
$waiting(2);
do_action('erics_site_quality_hourly');
check('first pass, half an hour after the last key: no new key, nothing asked', array($desk['asked'] - $had, $asked() - $log), array(0, 0));
$key(array('expires' => time() - 10, 'renewed' => time() - 3600));
do_action('erics_site_quality_hourly');
check('first pass, an hour after the last key: a new key is asked for and the waiting pages are checked', array($desk['asked'] - $had, $asked() - $log), array(1, 2));
wp_unschedule_hook('erics_site_quality_google_more');
$key(array('expires' => time() - 10, 'renewed' => time() - 3600));
$overdue(2);
do_action('erics_site_quality_hourly');
check('every page has had its first check: back to one key a day, though pages are due again', array($desk['asked'] - $had, $asked() - $log), array(1, 2));
wp_unschedule_hook('erics_site_quality_google_more');

// Two complete 28-day windows, with an intentionally extreme event day that must be ignored.
$event = strtotime(gmdate('Y-m-d', time() - 35 * DAY_IN_SECONDS) . ' UTC');
$dates = erics_site_quality_result_windows($event);
$probePath = '/esq-result-fixture/';
$probeId = md5('u:' . $probePath);
$wpdb->query("DELETE FROM {$p}esq_plan");
$wpdb->query("DELETE FROM {$p}esq_daily WHERE uh = UNHEX('{$probeId}')");
$wpdb->query("INSERT INTO {$p}esq_plan (uh, pid, path, plan, note, done) VALUES (UNHEX('{$probeId}'), 0, '{$probePath}', 1, '', {$event})");
foreach (array(-28 => 5, 0 => 1000, 28 => 6, 29 => 300) as $offset => $amount) {
    $day = gmdate('Y-m-d', $event + $offset * DAY_IN_SECONDS);
    $bucket = $offset < 0 ? 't0' : 't7';
    $wpdb->query("INSERT INTO {$p}esq_daily (day, uh, src, bin, n, {$bucket}) VALUES ('{$day}', UNHEX('{$probeId}'), 1, 1, {$amount}, {$amount})");
}
$fixture = function ($pre, $args, $url) use ($dates, $probePath) {
    if (strpos($url, 'searchAnalytics/query') === false) return $pre;
    $ask = json_decode($args['body'], true);
    $range = array($ask['startDate'], $ask['endDate']);
    $clicks = $range === $dates['before'] ? 50 : ($range === $dates['after'] ? 65 : 0);
    return array('response' => array('code' => 200), 'body' => json_encode(array('rows' => array(array('keys' => array(home_url($probePath)), 'impressions' => 140, 'position' => 4, 'clicks' => $clicks)))));
};
add_filter('pre_http_request', $fixture, 98, 3);
$key(array('expires' => time() + 3000));
erics_site_quality_results_work($wpdb, $event + 28 * DAY_IN_SECONDS);
$res = erics_site_quality_results($wpdb)['u' . $probePath];
check('results: the last day must finish first', isset($res['after']), false);
erics_site_quality_results_work($wpdb, time());
$res = erics_site_quality_results($wpdb)['u' . $probePath];
check('results: compare full windows without the work day', array($res['before']['all'], $res['after']['google']), array(array('visits'=>5,'score'=>0),array('visits'=>6,'score'=>100)));
check('results: paired clicks use the exact fixed dates', array($res['before']['clicks'], $res['after']['clicks']), array(50,65));
check('results: missing rows stay unknown', erics_site_quality_result_clicks(array(), array('/absent/')), null);
check('results: missing history cannot earn a score', erics_site_quality_result_local($wpdb, array($probeId), $dates['before'], $dates['day'])['all']['score'], null);
$wpdb->query("DELETE FROM {$p}esq_daily WHERE uh = UNHEX('{$probeId}')");
erics_site_quality_results_work($wpdb, time() + DAY_IN_SECONDS);
check('results: comparisons survive retention', erics_site_quality_results($wpdb)['u' . $probePath], $res);
erics_site_quality_plan($wpdb, array(array(0, $probePath)), 'undone');
check('results: undo clears fixed comparison', isset(erics_site_quality_results($wpdb)['u' . $probePath]), false);
erics_site_quality_plan($wpdb, array(array(0, $probePath)), 'clear');
remove_filter('pre_http_request', $fixture, 98);

// One destination and two source pages represent one intervention. Count the existing audience once.
$destination = (int) $a['pid'];
$sourceIds = array(md5('u:/esq-s1/'), md5('u:/esq-s2/'));
foreach ($sourceIds as $idx => $hash) {
    $path = '/esq-s' . ($idx + 1) . '/';
    $wpdb->query("INSERT INTO {$p}esq_plan (uh,pid,path,plan,note,done,target) VALUES (UNHEX('{$hash}'),0,'{$path}',2,'',{$event},{$destination})");
    $wpdb->query("INSERT INTO {$p}esq_daily (day,uh,src,bin,n,t7) VALUES ('{$dates['before'][0]}',UNHEX('{$hash}'),1,1,8,8)");
}
$original = erics_site_quality_result_local($wpdb, array(md5('p:' . $destination)), $dates['before'], $dates['before'][0]);
erics_site_quality_results_work($wpdb, time());
$merged = erics_site_quality_results($wpdb);
check('merged plans share one comparison', $merged['u/esq-s1/']['group'], $merged['u/esq-s2/']['group']);
check('merge counts destination once and both sources', $merged['u/esq-s1/']['before']['all']['visits'], 16 + $original['all']['visits']);
check('merge source count', $merged['u/esq-s1/']['sources'], 2);
foreach ($sourceIds as $hash) {
    $wpdb->query("DELETE FROM {$p}esq_daily WHERE uh = UNHEX('{$hash}')");
    $wpdb->query("DELETE FROM {$p}esq_plan WHERE uh = UNHEX('{$hash}')");
}

delete_option('erics_site_quality_google');
$build();
check('disconnected: Google columns are empty again', array($page($shown)['clicks'], $page($shown)['idx'], $page($shown)['yclicks'], $page($shown)['pos']), array(null, null, null, null));
check('disconnected: no page is low quality in Google\'s name', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_pages WHERE signs & 29"), 0);

echo ($GLOBALS['failed'] ? 'FAILED' : 'ok') . ": {$GLOBALS['checks']} checks, {$GLOBALS['failed']} failed\n";
if ($GLOBALS['failed']) {
    exit(1);
}
