<?php
/**
 * Site Quality: what the URL browser asks for.
 *
 * Small inventories stay local. The paged list shares the same row format and detail pane.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/plan.php';
require_once __DIR__ . '/results.php';
require_once __DIR__ . '/pagination.php';

/**
 * The summary as the screen takes it: one short row per address, 5,000 at a time in the order of their keys.
 *
 * A row: address, level (0 not enough visits, 1 low, 2 good, 3 fair), reason, visits from Google, human visits,
 * middle time in seconds, words, quick exits (percent), reached end (percent), published (20140312),
 * in Google's index (1 yes, 2 no, 0 no answer), impressions, clicks, which of Google's phrases about the
 * index applies (see esq_pages.cov), every sign that the page is low quality (bits, see erics_site_quality_signs()), the bottom
 * pane's figures (see esq_pages.det), and the post behind the address (0 when it is not one). Then the same
 * reading from the visits that came from Google alone: verdict, reason, middle time, quick exits, reached end,
 * its signs, and the pane's figures (see esq_pages.gdet). Last, the score (0 to 100) and
 * the visits that followed a link (percent), of all visits and then of Google's. Missing figures are null.
 * Then what URL details and the filter show beyond the columns: the day the page was last changed (20190303),
 * Google's clicks of the last 3 months and of the last 12, its impressions of the 12, its average place times ten,
 * and the day Google last read the page. A page the person excluded carries one more value after those, 1.
 * Values that are not there at the end of a row are left off, so a site without Search Console sends none of them.
 * A page with a plan carries every value (0 where it is not excluded) and five more: the plan, the note, the day
 * it was marked done, and the score it had then, from all visits and from Google's (see inc/plan.php).
 *
 * $after  the key of the last row already taken, '' to start; set to the last key of this part
 */
function erics_site_quality_data_part($wpdb, &$after, $keys = null)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $ready = erics_site_quality_plan_ready($wpdb);
    $fields = $ready ? 'pl.plan, pl.note, pl.done, IF(pl.done,pl.was,NULL), IF(pl.done,pl.gwas,NULL)' : 'NULL, NULL, NULL, NULL, NULL';
    $join = $ready ? "LEFT JOIN {$wpdb->prefix}esq_plan pl ON pl.uh = p.uh" : '';
    if ($keys === array()) {
        return array();
    }
    $selection = $keys === null ? $wpdb->prepare('p.uh > UNHEX(%s) ORDER BY p.uh ASC LIMIT 5000', $after)
        : 'p.uh IN (' . erics_site_quality_page_keys($keys) . ')';
    $rows = $wpdb->get_results(
        "SELECT HEX(p.uh), p.path, cls, why, google, visits, med, words, quick, fin, DATE_FORMAT(pub, '%Y%m%d'), idx, impr, clicks, cov, signs, det,
                p.pid, gcls, gwhy, gmed, gquick, gfin, gsigns, gdet, score, went, gscore, gwent,
                DATE_FORMAT(modified, '%Y%m%d'), rclicks, yclicks, yimpr, pos, DATE_FORMAT(crawled, '%Y%m%d'), o.uh IS NOT NULL,
                {$fields}
         FROM {$pages} p LEFT JOIN {$wpdb->prefix}esq_out o ON o.uh = p.uh {$join}
         WHERE {$selection}", ARRAY_N);
    if ($keys !== null && $rows !== null) {
        $rows = array_replace(array_fill_keys($keys, null), array_column($rows, null, 0));
        $rows = array_filter($rows);
    }
    $out = array();
    foreach ((array) $rows as $row) {
        $after = $row[0];
        $one = array($row[1], (int) $row[2], (int) $row[3], (int) $row[4], (int) $row[5]);
        for ($i = 6; $i <= 15; $i++) {
            $one[] = $row[$i] === null ? null : (int) $row[$i];
        }
        $one[] = $row[16];
        $one[] = (int) $row[17];
        $one[] = (int) $row[18];
        $one[] = (int) $row[19];
        for ($i = 20; $i <= 23; $i++) {
            $one[] = $row[$i] === null ? null : (int) $row[$i];
        }
        $one[] = $row[24];
        for ($i = 25; $i <= 28; $i++) {
            $one[] = $row[$i] === null ? null : (int) $row[$i];
        }
        for ($i = 29; $i <= 34; $i++) {
            $one[] = $row[$i] === null ? null : (int) $row[$i];
        }
        if ($row[36] !== null) {
            $one[] = (int) $row[35];
            foreach (erics_site_quality_plan_values($row[36], $row[37], $row[38], $row[39], $row[40]) as $value) {
                $one[] = $value;
            }
        } elseif ((int) $row[35] === 1) {
            $one[] = 1;
        } else {
            while (count($one) > 28 && end($one) === null) {
                array_pop($one);
            }
        }
        $out[] = $one;
    }
    return $out;
}

// Inspection time is distinct from Google's last crawl. Restrict this read to
// the displayed page of results and keep the compact row and export format intact.
function erics_site_quality_inspection_times($wpdb, $keys)
{
    if ($keys === array() || !function_exists('erics_site_quality_google') || !erics_site_quality_google()) {
        return array();
    }
    $filter = $keys === null ? '' : ' AND p.uh IN (' . erics_site_quality_page_keys($keys) . ')';
    $rows = $wpdb->get_results("SELECT p.path,s.checked FROM {$wpdb->prefix}esq_pages p
        STRAIGHT_JOIN {$wpdb->prefix}esq_search s ON s.ph = UNHEX(MD5(p.path))
        WHERE p.idx=s.idx AND s.checked IS NOT NULL $filter LIMIT 2000");
    $times = array();
    foreach ((array) $rows as $row) {
        $times[$row->path] = strtotime($row->checked . ' UTC');
    }
    return $times;
}

/** What the screen needs to know about the summary as a whole. */
function erics_site_quality_data_about($wpdb, $keys = null, $ids = null)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $state = erics_site_quality_build_state();
    return array(
        // Which build this is and the days it covers (see erics_site_quality_span()): the screen fetches again when
        // either changes. from and to are the first and last of those days.
        'num'        => ($state['phase'] ?? '') === 'done' ? (int) ($state['num'] ?? 0) : 0,
        'period'     => (string) ($state['shown'] ?? ''),
        'from'       => (string) ($state['shown_from'] ?? ''),
        'to'         => (string) ($state['shown_to'] ?? ''),
        // The first day anything was measured, and today as the server counts days.
        'first'      => erics_site_quality_first_day($wpdb),
        'today'      => gmdate('Y-m-d'),
        // Anything recorded today or yesterday means the measuring is running.
        'collecting' => (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$daily} WHERE day >= %s LIMIT 1", gmdate('Y-m-d', time() - 86400))),
        // Google's phrases about a page's place in its index; a row names one by its place in this list.
        'checked'    => erics_site_quality_inspection_times($wpdb, $keys),
        'said'       => array_values((array) ($state['said'] ?? array(''))),
        // The whole site over time, and the visits a page or a step of a timeline needs before its figures are read.
        'site'       => $state['site'] ?? null,
        'min'        => (int) erics_site_quality_rules()['min_visits'],
        'thin'       => (int) erics_site_quality_rules()['thin_words'],
        // Where the levels begin (under low is low quality, good and over is good), the timed visits the whole site
        // needs before its score is shown, and what a visit counts by its time group (100 from a minute).
        'low'        => (int) erics_site_quality_rules()['low_score'],
        'good'       => (int) erics_site_quality_rules()['good_score'],
        'site_min'   => (int) erics_site_quality_rules()['site_visits'],
        'credit'     => ERICS_SITE_QUALITY_CREDIT,
        'half'       => ERICS_SITE_QUALITY_HALF_LIFE,
        // Every timed visit by a person that is kept, for the box that asks before the data is cleared.
        'timed'      => (int) $wpdb->get_var("SELECT SUM(n) FROM {$wpdb->prefix}esq_site"),
        // When this summary was made (the live sign asks for what changed since), and the last arrival on the site.
        'built'      => (int) ($state['built'] ?? 0),
        'latest'     => erics_site_quality_latest($wpdb),
        // The pages changed from this screen (set to draft, redirected, noindex), for the "Changed" tab.
        'changed'    => function_exists('erics_site_quality_changed') && function_exists('get_post') ? erics_site_quality_changed($wpdb, $ids) : array(),
        // The pages that carry noindex through the SEO plugin's own switch, not given here: the menu offers to remove it.
        'noindex'    => function_exists('erics_site_quality_noindex_elsewhere') ? erics_site_quality_noindex_elsewhere($wpdb, erics_site_quality_noindex_kind(), $ids) : array(),
        // The plans of pages that are no longer in the summary, for the "Planned" tab.
        'results'    => erics_site_quality_plan_ready($wpdb) ? erics_site_quality_results($wpdb, $keys) : array(),
        'plans'      => $keys === null && erics_site_quality_plan_ready($wpdb) ? erics_site_quality_plans_apart($wpdb) : array(),
    );
}

/** The last arrival of a person on the site: the post, the address, when, and where from. Null when there was none. */
function erics_site_quality_latest($wpdb)
{
    list(, $urls) = erics_site_quality_tables($wpdb);
    $wpdb->suppress_errors(true);
    $last = $wpdb->get_row("SELECT pid, path, came_at, came_src FROM {$urls} WHERE came_at > 0 ORDER BY came_at DESC LIMIT 1", ARRAY_A);
    return $last ? array('pid' => (int) $last['pid'], 'path' => (string) $last['path'], 'at' => (int) $last['came_at'], 'src' => (int) $last['came_src']) : null;
}

/** The whole summary in one piece, for sites small enough to hand over with the screen itself, and for tests. */
function erics_site_quality_data($wpdb)
{
    $rows = array();
    $after = '';
    do {
        $part = erics_site_quality_data_part($wpdb, $after);
        foreach ($part as $row) {
            $rows[] = $row;
        }
    } while (count($part) === 5000);
    return array('about' => erics_site_quality_data_about($wpdb), 'rows' => $rows);
}

/**
 * Sends the title of every post in the summary, as [post, title] pairs, a part at a time. The filter asks for
 * them once, the first time a condition is about the title. Titles go as plain words: no tags, no entities.
 */
function erics_site_quality_titles_send($wpdb)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    if (!headers_sent()) {
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
    }
    echo '{"titles":[';
    $after = 0;
    $first = true;
    do {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title FROM {$wpdb->posts} p
             WHERE p.ID > %d AND p.ID IN (SELECT pid FROM {$pages} WHERE pid > %d) ORDER BY p.ID ASC LIMIT 5000",
            $after,
            $after
        ), ARRAY_N);
        $part = array();
        foreach ((array) $rows as $row) {
            $after = (int) $row[0];
            $part[] = array($after, html_entity_decode(wp_strip_all_tags((string) $row[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($part) {
            echo ($first ? '' : ',') . substr(json_encode($part, $flags), 1, -1);
            $first = false;
        }
    } while (count($rows) === 5000);
    echo ']}';
}

/** Sends the whole summary a part at a time, so 100,000 addresses never sit in the server's memory at once. */
function erics_site_quality_data_send($wpdb)
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    if (!headers_sent()) {
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
    }
    echo '{"about":' . wp_json_encode(erics_site_quality_data_about($wpdb)) . ',"rows":[';
    $after = '';
    $first = true;
    do {
        $part = erics_site_quality_data_part($wpdb, $after);
        if ($part) {
            echo ($first ? '' : ',') . substr(json_encode($part, $flags), 1, -1);
            $first = false;
        }
    } while (count($part) === 5000);
    echo ']}';
}
