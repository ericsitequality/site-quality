<?php
/**
 * Site Quality: what Google says about each page.
 *
 * Two things are read from Search Console once the site is connected:
 *   - how often each page was shown in Google's results and how often it was clicked, for the chosen period;
 *   - for each page, whether Google has it in its index, and if not, Google's own reason.
 * Both are kept in the table esq_search, one row per address, and copied into the summary when it is built.
 * A third thing is asked once a day whatever days are chosen: clicks, impressions and Google's average place per
 * page over the last 12 months. A page's level is read from those, not from the chosen days.
 *
 * Google allows 2,000 index checks a day per site, so pages are checked a few at a time, the ones
 * Google rarely shows first, with a share reserved for overdue checks after 30 days.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/google.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/networks.php';
require_once __DIR__ . '/results.php';
require_once __DIR__ . '/competing.php';
require_once __DIR__ . '/changes.php';
require_once __DIR__ . '/coverage.php';

function erics_site_quality_search_table($wpdb)
{
    return $wpdb->prefix . 'esq_search';
}

/** Where Google's services are asked. Tests point this at a stand-in on the same computer. */
function erics_site_quality_google_api($which)
{
    if (defined('ERICS_SITE_QUALITY_GOOGLE')) {
        return untrailingslashit(ERICS_SITE_QUALITY_GOOGLE);
    }
    return $which === 'inspect' ? 'https://searchconsole.googleapis.com' : 'https://www.googleapis.com';
}

/** The path of an address Google reports, when it is on this site; null for other hosts of the same property. */
function erics_site_quality_search_path($url)
{
    static $own = null;
    if ($own === null) {
        $own = preg_replace('/^www\./', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
    }
    $p = wp_parse_url((string) $url);
    if (!$p || empty($p['host']) || preg_replace('/^www\./', '', strtolower($p['host'])) !== $own) {
        return null;
    }
    $path = (string) ($p['path'] ?? '/');
    return $path === '' ? '/' : substr($path, 0, 512);
}

/**
 * Alternate spellings of the same path. Never decode a separator, a literal
 * percent or a plus. Only valid non-ASCII UTF-8 can become literal text.
 * WordPress usually writes lowercase escapes. Preserve all other case.
 */
function erics_site_quality_search_forms($path)
{
    if (!preg_match('/%[0-9a-f]{2}|[\x80-\xff]/i', $path)) {
        return array($path);
    }
    $encoded = preg_replace_callback('/%[0-9a-f]{2}|[\x80-\xff]+/i', static function ($m) {
        return $m[0][0] === '%' ? strtoupper($m[0]) : rawurlencode($m[0]);
    }, $path);
    $lower = preg_replace_callback('/%[0-9A-F]{2}/', static function ($m) {
        return strtolower($m[0]);
    }, $encoded);
    $literal = preg_replace_callback('/(?:%[89A-F][0-9A-F])+/', static function ($m) {
        $bytes = rawurldecode($m[0]);
        return preg_match('//u', $bytes) ? $bytes : $m[0];
    }, $encoded);
    return array_values(array_unique(array($path, $encoded, $lower, $literal)));
}

/**
 * Bind a Google report to existing WordPress paths, without renaming URLs or
 * changing the visitor, post or plan keys. Query only encoded paths, in batches.
 * MySQL may compare case/accent insensitively. Check the exact bytes in PHP.
 */
function erics_site_quality_search_aliases($paths, $local = null)
{
    global $wpdb;
    $aliases = array();
    foreach (array_chunk(array_unique($paths), 200) as $part) {
        $candidates = $keys = array();
        foreach ($part as $path) {
            $forms = erics_site_quality_search_forms($path);
            if (count($forms) > 1) {
                $candidates[$path] = $forms;
                foreach ($forms as $form) {
                    $keys[$form] = true;
                }
            }
        }
        if (!$candidates) {
            continue;
        }
        if ($local === null) {
            $in = implode(',', array_fill(0, count($keys), '%s'));
            $rows = $wpdb->get_col($wpdb->prepare("SELECT path FROM {$wpdb->prefix}esq_pages WHERE path IN ($in)", array_keys($keys)));
            if ($wpdb->last_error) {
                return new WP_Error('esq_search_write', 'Could not match Search Console URLs.');
            }
        } else {
            $rows = $local;
        }
        $known = array_fill_keys($rows, true);
        foreach ($candidates as $path => $forms) {
            if (!isset($known[$path])) {
                $matches = array_intersect_key(array_flip($forms), $known);
                if (count($matches) === 1) {
                    $aliases[$path] = key($matches);
                }
            }
        }
    }
    return $aliases;
}

function erics_site_quality_search_state()
{
    $state = get_option('erics_site_quality_search', array());
    return is_array($state) ? $state : array();
}

/** True when clicks and impressions for these days (see erics_site_quality_span()) were fetched in the last 12 hours. */
function erics_site_quality_search_fresh($key)
{
    $state = erics_site_quality_search_state();
    return (string) ($state['period'] ?? '') === (string) $key && time() - (int) ($state['fetched'] ?? 0) < 12 * HOUR_IN_SECONDS;
}

/** True when the summary may use Google's clicks for these days. Not when Google has nothing for them yet. */
function erics_site_quality_search_has($key)
{
    $state = erics_site_quality_search_state();
    return erics_site_quality_google() !== null && (string) ($state['period'] ?? '') === (string) $key && !empty($state['fetched']) && !empty($state['end']);
}

/**
 * One question to Google: every page shown in its results between two days.
 * Returns path => array(clicks, impressions, place x impressions) or a WP_Error. Dividing the last by the
 * impressions gives Google's average place for the page (1 is the top result).
 */
function erics_site_quality_search_ask(array $g, $start, $end)
{
    $url = erics_site_quality_google_api('search') . '/webmasters/v3/sites/' . rawurlencode($g['property']) . '/searchAnalytics/query';
    $pages = array();
    $answer = erics_site_quality_google_call($url, array(
        'startDate'  => $start,
        'endDate'    => $end,
        'dimensions' => array('page'),
        'rowLimit'   => 25000,
        'startRow'   => 0,
    ));
    if (is_wp_error($answer)) {
        return $answer;
    }
    if (isset($answer['rows']) ? !is_array($answer['rows']) : !isset($answer['responseAggregationType'])) {
        return new WP_Error('esq_google_response', 'Missing search report.');
    }
    $rows = $answer['rows'] ?? array();
    // A small WordPress inventory can belong to a much larger Search Console property.
    // Switch before accumulating additional API pages in PHP, even on the first import.
    if (count($rows) >= 25000) {
        update_option('erics_site_quality_search', array('large_property' => true) + erics_site_quality_search_state(), false);
        return new WP_Error('esq_google_daily', 'The full report will continue in daily batches.');
    }
    foreach ($rows as $row) {
        if (!is_string($row['keys'][0] ?? null) || !wp_parse_url($row['keys'][0], PHP_URL_HOST)
            || !is_numeric($row['clicks'] ?? null) || !is_numeric($row['impressions'] ?? null) || !is_numeric($row['position'] ?? null)) {
            return new WP_Error('esq_google_response', 'Incomplete search report.');
        }
        $path = erics_site_quality_search_path($row['keys'][0]);
        if ($path === null) {
            continue;
        }
        // The same page under http, without www, or with something after "?" or "#" counts as one page.
        if (!isset($pages[$path])) {
            $pages[$path] = array(0, 0, 0.0);
        }
        $shown = (int) round((float) ($row['impressions'] ?? 0));
        $pages[$path][0] += (int) round((float) ($row['clicks'] ?? 0));
        $pages[$path][1] += $shown;
        $pages[$path][2] += (float) ($row['position'] ?? 0) * $shown;
    }
    $aliases = erics_site_quality_search_aliases(array_keys($pages));
    if (is_wp_error($aliases)) {
        return $aliases;
    }
    foreach ($aliases as $from => $to) {
        $base = $pages[$to] ?? array(0, 0, 0.0);
        foreach ($base as $i => $n) {
            $base[$i] += $pages[$from][$i];
        }
        $pages[$to] = $base;
        unset($pages[$from]);
    }
    return $pages;
}

// Replace a report only once all pages have arrived. A failed batch leaves the last complete report in place.
function erics_site_quality_search_write($wpdb, $sql)
{
    if ($wpdb->query($sql) === false) {
        $wpdb->query('ROLLBACK');
        return false;
    }
    return true;
}

/** True when the last 12 months were fetched in the last 24 hours. */
function erics_site_quality_search_year_fresh()
{
    return time() - (int) (erics_site_quality_search_state()['year'] ?? 0) < DAY_IN_SECONDS;
}

/** True when the summary may use Google's last 12 months. */
function erics_site_quality_search_year_has()
{
    return erics_site_quality_google() !== null && !empty(erics_site_quality_search_state()['year']);
}

/**
 * Google's last 12 months per page, whatever days are chosen on the screen: asked as the last 3 months and the 9
 * before them, so a page that had clicks and lost them can be told from one that never had any. Kept per page:
 * clicks and impressions of the 3 months, the average place in them, clicks and impressions of the 12.
 * Returns the number of pages or a WP_Error.
 */
function erics_site_quality_search_fetch_year()
{
    global $wpdb;
    $g = erics_site_quality_google();
    if (!$g) {
        return new WP_Error('esq_not_connected', 'not connected');
    }
    $table = erics_site_quality_search_table($wpdb);
    $end = time() - 3 * DAY_IN_SECONDS;
    $from = gmdate('Y-m-d', $end - 364 * DAY_IN_SECONDS);
    $recent = erics_site_quality_search_ask($g, gmdate('Y-m-d', $end - 90 * DAY_IN_SECONDS), gmdate('Y-m-d', $end));
    if (is_wp_error($recent)) {
        return $recent;
    }
    $earlier = erics_site_quality_search_ask($g, $from, gmdate('Y-m-d', $end - 91 * DAY_IN_SECONDS));
    if (is_wp_error($earlier)) {
        return $earlier;
    }
    $paths = array_keys($recent + $earlier);
    $failure = new WP_Error('esq_search_write', 'Could not save the search report.');
    if ($wpdb->query('START TRANSACTION') === false || !erics_site_quality_search_write($wpdb, "UPDATE {$table} SET rc = 0, ri = 0, pos = 0, yc = 0, yi = 0 WHERE ri > 0 OR yi > 0 OR rc > 0 OR yc > 0")) {
        return $failure;
    }
    foreach (array_chunk($paths, 500) as $part) {
        $values = array();
        foreach ($part as $path) {
            $r = $recent[$path] ?? array(0, 0, 0.0);
            $e = $earlier[$path] ?? array(0, 0, 0.0);
            $values[] = $wpdb->prepare(
                '(UNHEX(MD5(%s)), %s, %d, %d, %d, %d, %d)',
                $path,
                $path,
                $r[0],
                $r[1],
                $r[1] > 0 ? min(65535, max(1, (int) round($r[2] / $r[1] * 10))) : 0,
                $r[0] + $e[0],
                $r[1] + $e[1]
            );
        }
        if (!erics_site_quality_search_write($wpdb,
            "INSERT INTO {$table} (ph, path, rc, ri, pos, yc, yi) VALUES " . implode(',', $values)
            . ' ON DUPLICATE KEY UPDATE rc = VALUES(rc), ri = VALUES(ri), pos = VALUES(pos), yc = VALUES(yc), yi = VALUES(yi)'
        )) {
            return $failure;
        }
    }
    if (!erics_site_quality_search_write($wpdb, 'COMMIT')) {
        return $failure;
    }
    update_option('erics_site_quality_search', array('year_daily' => false, 'year_limited' => 0, 'year' => time(), 'year_from' => $from, 'year_to' => gmdate('Y-m-d', $end), 'year_pages' => count($paths)) + erics_site_quality_search_state(), false);
    return count($paths);
}

/**
 * Clicks and impressions per page for the chosen days, as far as Google has finished counting them
 * (Google's figures run two to three days behind): the last 7, 28 or 90 such days, or the days of a chosen range
 * up to three days ago. Returns the number of pages or a WP_Error.
 *
 * $key  which days, as erics_site_quality_span() names them
 */
function erics_site_quality_search_fetch($key)
{
    global $wpdb;
    $g = erics_site_quality_google();
    if (!$g) {
        return new WP_Error('esq_not_connected', 'not connected');
    }
    $table = erics_site_quality_search_table($wpdb);
    $span = erics_site_quality_span((string) $key);
    $end = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS);
    if ($span['custom']) {
        $start = $span['from'];
        $end = min($end, $span['to']);
    } else {
        $start = gmdate('Y-m-d', time() - (3 + $span['days'] - 1) * DAY_IN_SECONDS);
    }
    if ($start > $end) {
        // A range so recent that Google has counted none of its days yet: there is nothing to ask for.
        // Leave the previous report untouched. An empty end date hides its figures.
        update_option('erics_site_quality_search', array('period' => $span['key'], 'fetched' => time(), 'start' => '', 'end' => '', 'pages' => 0) + erics_site_quality_search_state(), false);
        return 0;
    }
    $pages = erics_site_quality_search_ask($g, $start, $end);
    if (is_wp_error($pages)) {
        return $pages;
    }

    $failure = new WP_Error('esq_search_write', 'Could not save the search report.');
    if ($wpdb->query('START TRANSACTION') === false || !erics_site_quality_search_write($wpdb, "UPDATE {$table} SET clicks = 0, impr = 0 WHERE clicks > 0 OR impr > 0")) {
        return $failure;
    }
    foreach (array_chunk(array_keys($pages), 500) as $part) {
        $values = array();
        foreach ($part as $path) {
            $values[] = $wpdb->prepare('(UNHEX(MD5(%s)), %s, %d, %d)', $path, $path, $pages[$path][0], $pages[$path][1]);
        }
        if (!erics_site_quality_search_write($wpdb,
            "INSERT INTO {$table} (ph, path, clicks, impr) VALUES " . implode(',', $values)
            . ' ON DUPLICATE KEY UPDATE clicks = VALUES(clicks), impr = VALUES(impr)'
        )) {
            return $failure;
        }
    }
    if (!erics_site_quality_search_write($wpdb, 'COMMIT')) {
        return $failure;
    }
    update_option('erics_site_quality_search', array(
        'daily'   => false,
        'limited' => 0,
        'period'  => $span['key'],
        'fetched' => time(),
        'start'   => $start,
        'end'     => $end,
        'pages'   => count($pages),
    ) + erics_site_quality_search_state(), false);
    return count($pages);
}

/** How many index checks are left today (Google allows 2,000 a day per site; 200 are left unused). */
function erics_site_quality_inspect_budget($spend = 0)
{
    $used = get_option('erics_site_quality_inspected', array());
    $today = gmdate('Y-m-d');
    if (!is_array($used) || ($used['day'] ?? '') !== $today) {
        $used = array('day' => $today, 'n' => 0);
    }
    if ($spend > 0) {
        $used['n'] += $spend;
        update_option('erics_site_quality_inspected', $used, false);
    }
    return max(0, 1800 - (int) $used['n']);
}

// Share the allowance between discovery and overdue rechecks. A page that
// ranks well must not slip behind every newer low-impression page forever.
function erics_site_quality_inspection_queue($wpdb, $budget)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $table = erics_site_quality_search_table($wpdb);
    $from = "FROM $pages p LEFT JOIN $table s ON s.ph=UNHEX(MD5(p.path)) WHERE COALESCE(s.retry_at,0)<=UNIX_TIMESTAMP()";
    $fresh = $wpdb->get_col("SELECT p.path $from AND s.checked IS NULL
        ORDER BY COALESCE(s.impr,0), p.visits DESC, p.path, p.uh LIMIT 80");
    $old = $wpdb->get_col($wpdb->prepare("SELECT p.path $from AND s.checked IS NOT NULL AND (s.retry_at > 0 OR s.checked < %s)
        ORDER BY (s.retry_at > 0) DESC, s.checked, p.uh LIMIT 80", gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)));
    $paths = array();
    for ($i = 0; $i < min($budget, 80) && ($fresh || $old); $i++) {
        $paths[] = $old && (!$fresh || ($budget - $i) % 5 === 1) ? array_shift($old) : array_shift($fresh);
    }
    return array_unique($paths);
}

// Ask for the WordPress permalink first. Only try alternate spellings when
// Google explicitly has no record of this URL. A crawl or exclusion is final.
// A second request costs the same quota as the first, even on an HTTP error.
function erics_site_quality_inspect_path($url, $property, $home, $path, $deadline)
{
    $original = null;
    $forms = erics_site_quality_search_forms($path);
    $aliases = null;
    foreach ($forms as $candidate) {
        if ($original !== null) {
            // Do not borrow a verdict from another local page, even when its URL looks equivalent.
            if ($aliases === null) {
                $aliases = erics_site_quality_search_aliases($forms);
                if (is_wp_error($aliases)) {
                    return $aliases;
                }
            }
            if (($aliases[$candidate] ?? null) !== $path) {
                continue;
            }
            if (microtime(true) >= $deadline || erics_site_quality_inspect_budget() < 1) {
                return new WP_Error('esq_google_wait');
            }
        }
        $answer = erics_site_quality_google_call($url, array(
            'inspectionUrl' => $home . $candidate,
            'siteUrl'       => $property,
            'languageCode'  => 'en-US',
        ));
        if (is_wp_error($answer) && in_array($answer->get_error_code(), array('esq_google_wait', 'esq_google', 'esq_not_connected'), true)) {
            return $answer; // No token, so Google was never asked.
        }
        erics_site_quality_inspect_budget(1);
        if (is_wp_error($answer)) {
            if ($original !== null && in_array($answer->get_error_code(), array('esq_google_400', 'esq_google_404'), true)) {
                continue;
            }
            return $answer;
        }
        $result = $answer['inspectionResult']['indexStatusResult'] ?? array();
        if (!in_array($result['verdict'] ?? '', array('PASS', 'NEUTRAL', 'FAIL'), true)) {
            return new WP_Error('esq_google_response');
        }
        if ($result['verdict'] === 'PASS') {
            return $result;
        }
        $original = $original ?? $result;
        if ($result['verdict'] !== 'NEUTRAL' || ($result['coverageState'] ?? '') !== 'URL is unknown to Google'
            || !empty($result['lastCrawlTime']) || !empty($result['googleCanonical'])
            || ($result['robotsTxtState'] ?? '') === 'DISALLOWED'
            || strpos($result['indexingState'] ?? '', 'BLOCKED_') === 0) {
            break;
        }
    }
    return $original;
}

/**
 * Asks Google about pages for up to $seconds: is each one in the index, and if not, why.
 * Returns how many listed pages still wait for their first check.
 */
function erics_site_quality_inspect_some($seconds = 8, &$changed = null)
{
    $changed = false;
    global $wpdb;
    $g = erics_site_quality_google();
    $table = erics_site_quality_search_table($wpdb);
    $pages = erics_site_quality_pages_table($wpdb);
    $waiting = "SELECT COUNT(*) FROM {$pages} p LEFT JOIN {$table} s ON s.ph = UNHEX(MD5(p.path)) WHERE s.checked IS NULL AND COALESCE(s.retry_at,0) <= UNIX_TIMESTAMP()";
    if (!$g || get_transient('erics_site_quality_inspect_pause')) {
        return 0;
    }
    $deadline = microtime(true) + max(1, (float) $seconds);
    $sent = 0;
    $url = erics_site_quality_google_api('inspect') . '/v1/urlInspection/index:inspect';
    $home = erics_site_quality_origin();

    while (microtime(true) < $deadline && erics_site_quality_inspect_budget() > 0) {
        $paths = erics_site_quality_inspection_queue($wpdb, erics_site_quality_inspect_budget());
        if (!$paths) {
            break;
        }
        foreach ($paths as $path) {
            if (($sent && microtime(true) >= $deadline) || erics_site_quality_inspect_budget() < 1) {
                break 2;
            }
            $sent++;
            $status = erics_site_quality_inspect_path($url, $g['property'], $home, $path, $deadline);
            if (is_wp_error($status) && in_array($status->get_error_code(), array('esq_google_wait', 'esq_google', 'esq_not_connected'), true)) {
                break 2;
            }
            if (is_wp_error($status)) {
                if ($status->get_error_code() === 'esq_google_429') {
                    // Google's daily allowance is used up: nothing more today.
                    erics_site_quality_inspect_budget(5000);
                    break 2;
                }
                if (in_array($status->get_error_code(), array('esq_google_400', 'esq_google_404'), true)) {
                    // An invalid individual URL must not block every other page behind it.
                    $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$table} (ph,path,retry_at)
                        VALUES (UNHEX(MD5(%s)),%s,%d) ON DUPLICATE KEY UPDATE retry_at=VALUES(retry_at)",
                        $path, $path, time() + DAY_IN_SECONDS));
                    if ($ok !== false) {
                        continue;
                    }
                }
                // A failed request says nothing about indexing. Pause the worker instead of retrying
                // the same URL repeatedly in this dashboard session or replacing a valid result.
                set_transient('erics_site_quality_inspect_pause', 1, 15 * MINUTE_IN_SECONDS);
                return 0;
            }
            $crawl = empty($status['lastCrawlTime']) ? null : gmdate('Y-m-d H:i:s', (int) strtotime($status['lastCrawlTime']));
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$table} (ph, path, checked, idx, coverage, crawled, canonical)
                 VALUES (UNHEX(MD5(%s)), %s, %s, %d, %s, " . ($crawl === null ? 'NULL' : "'" . esc_sql($crawl) . "'") . ", %s)
                 ON DUPLICATE KEY UPDATE retry_at = 0, checked = VALUES(checked), idx = VALUES(idx), coverage = VALUES(coverage),
                    crawled = VALUES(crawled), canonical = VALUES(canonical)",
                $path,
                $path,
                gmdate('Y-m-d H:i:s'),
                // 1 in Google's index, 2 not in it, 0 Google gave no answer.
                ($status['verdict'] ?? '') === 'PASS' ? 1 : (($status['verdict'] ?? '') === '' ? 0 : 2),
                substr((string) ($status['coverageState'] ?? ''), 0, 190),
                substr((string) ($status['googleCanonical'] ?? ''), 0, 512)
            ));
            if ($ok === false) {
                set_transient('erics_site_quality_inspect_pause', 1, 15 * MINUTE_IN_SECONDS);
                return 0;
            }
            $changed = true;
        }
    }
    return (int) $wpdb->get_var($waiting);
}

/**
 * One slice of Google work, used by the screen while it is open, by the hourly task and by the day's session.
 * Returns array(left => pages still waiting for a first index check, changed => whether anything new came in,
 * step => what the NEXT slice will do, for the sign on the screen: 'figures' (clicks and impressions are still
 * to be fetched), 'index' (pages are being checked, with pages => how many are listed and checked => how many
 * have their first answer) or '' (Google's work has come to rest for now).
 */
function erics_site_quality_search_work($seconds = 8)
{
    global $wpdb;
    if (!erics_site_quality_google()) {
        return array('left' => 0, 'changed' => false);
    }
    // Cron, multiple admin tabs and the CLI must not advance the same day twice.
    $lock = 'esq_google_' . md5(DB_NAME . '|' . $wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        return array('left' => 0, 'changed' => false, 'error' => 'esq_google_busy');
    }
    try {
        return erics_site_quality_search_slice($seconds);
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        return array('left' => 0, 'changed' => false, 'error' => 'esq_search_write');
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function erics_site_quality_search_slice($seconds)
{
    global $wpdb;
    $days = erics_site_quality_span()['key'];
    $year = erics_site_quality_search_fresh($days);
    if ((!$year || !erics_site_quality_search_year_fresh()) && erics_site_quality_large_search($wpdb)) {
        if ($year && erics_site_quality_inspect_budget() > 0 && !get_transient('erics_site_quality_inspect_pause')
            && !get_transient('erics_site_quality_backfill_checks')) {
            set_transient('erics_site_quality_backfill_checks', 1, 5 * MINUTE_IN_SECONDS);
            $checks = erics_site_quality_index_slice($seconds);
            if ($checks['changed']) {
                $checks['left'] = 1;
                return $checks;
            }
        }
        $result = erics_site_quality_coverage_slice(erics_site_quality_google(), $days, $year, $seconds);
        if (($result['error'] ?? '') === 'esq_google_paused') {
            return erics_site_quality_index_slice($seconds);
        }
        return $result;
    }
    if (!$year) {
        $got = erics_site_quality_search_fetch($days);
        if (is_wp_error($got)) {
            if ($got->get_error_code() === 'esq_google_daily') {
                return array('left' => 1, 'changed' => false, 'step' => 'figures');
            }
            return array('left' => 0, 'changed' => false, 'error' => $got->get_error_code());
        }
        return array('left' => 1, 'changed' => true) + erics_site_quality_search_next($wpdb);
    }
    // Once a day, the last 12 months: the levels of the pages are read from them.
    if (!erics_site_quality_search_year_fresh()) {
        $got = erics_site_quality_search_fetch_year();
        if (is_wp_error($got)) {
            if ($got->get_error_code() === 'esq_google_daily') {
                return array('left' => 1, 'changed' => false, 'step' => 'figures');
            }
            return array('left' => 0, 'changed' => false, 'error' => $got->get_error_code());
        }
        return array('left' => 1, 'changed' => true) + erics_site_quality_search_next($wpdb);
    }
    return erics_site_quality_index_slice($seconds);
}

function erics_site_quality_index_slice($seconds)
{
    global $wpdb;
    $changed = false;
    $left = erics_site_quality_inspect_some($seconds, $changed);
    return array('left' => erics_site_quality_inspect_budget() > 0 ? $left : 0, 'changed' => $changed)
        + erics_site_quality_search_next($wpdb, $left);
}

/**
 * What the next slice of Google work will do, for the sign on the screen (see erics_site_quality_search_work).
 * $left: pages still waiting for a first index check, when the caller has just counted them.
 */
function erics_site_quality_search_next($wpdb, $left = null)
{
    if (!erics_site_quality_search_fresh(erics_site_quality_span()['key']) || !erics_site_quality_search_year_fresh()) {
        return array('step' => 'figures');
    }
    $pages = erics_site_quality_pages_table($wpdb);
    if ($left === null) {
        $table = erics_site_quality_search_table($wpdb);
        $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} p LEFT JOIN {$table} s ON s.ph = UNHEX(MD5(p.path)) WHERE s.checked IS NULL AND COALESCE(s.retry_at,0) <= UNIX_TIMESTAMP()");
    }
    // Out of checks for today: the rest waits for tomorrow's hourly task, and the sign goes quiet.
    if ($left < 1 || erics_site_quality_inspect_budget() < 1) {
        return array('step' => '');
    }
    $all = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages}");
    return array('step' => 'index', 'pages' => $all, 'checked' => max(0, $all - (int) $left));
}

/** Google's answer for one address, for the bottom pane. */
function erics_site_quality_search_row($wpdb, $path)
{
    $row = $wpdb->get_row($wpdb->prepare(
        'SELECT clicks, impr, checked, idx, coverage, crawled, canonical FROM ' . erics_site_quality_search_table($wpdb) . ' WHERE ph = UNHEX(MD5(%s))',
        (string) $path
    ), ARRAY_A);
    if ($row && !$row['impr'] && !empty(erics_site_quality_search_state()['daily'])) {
        $row['clicks'] = $row['impr'] = null;
    }
    return $row ?: null;
}

/**
 * True when Google has something to be asked now: the figures of the chosen days or of the last 12 months are
 * due, or a page waits for its first index check or for its check after 30 days while today's checks last.
 */
function erics_site_quality_search_due($wpdb)
{
    if (!erics_site_quality_search_fresh(erics_site_quality_span()['key']) || !erics_site_quality_search_year_fresh()) {
        return true;
    }
    if (get_transient('erics_site_quality_inspect_pause') || erics_site_quality_inspect_budget() < 1) {
        return false;
    }
    $table = erics_site_quality_search_table($wpdb);
    $pages = erics_site_quality_pages_table($wpdb);
    return (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$pages} p LEFT JOIN {$table} s ON s.ph = UNHEX(MD5(p.path)) WHERE (s.checked IS NULL OR s.retry_at > 0 OR s.checked < %s) AND COALESCE(s.retry_at,0) <= UNIX_TIMESTAMP() LIMIT 1",
        gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)
    ));
}

/** True while a listed page still waits for its first index check and today's checks last. */
function erics_site_quality_search_first_pass()
{
    global $wpdb;
    if (get_transient('erics_site_quality_inspect_pause') || erics_site_quality_inspect_budget() < 1) {
        return false;
    }
    $table = erics_site_quality_search_table($wpdb);
    $pages = erics_site_quality_pages_table($wpdb);
    return (bool) $wpdb->get_var("SELECT 1 FROM {$pages} p LEFT JOIN {$table} s ON s.ph = UNHEX(MD5(p.path)) WHERE s.checked IS NULL AND COALESCE(s.retry_at,0) <= UNIX_TIMESTAMP() LIMIT 1");
}

/**
 * Plans the next slice of the session, a minute from now. $until: when the session ends whatever happens.
 * $changed: whether a slice so far brought anything new, so the summary is brought up to date once, at the end.
 */
function erics_site_quality_search_session($until, $changed)
{
    wp_unschedule_hook('erics_site_quality_google_more');
    wp_schedule_single_event(time() + 60, 'erics_site_quality_google_more', array(time(), (int) $until, $changed ? 1 : 0));
}

// Every hour, with or without the screen open: fetch what is due, check some pages, bring the summary up to date.
// The key Google's work needs lasts an hour and comes from the connection service. This task asks for one once
// in 23 hours. In the other hours it works only while a key is still good (a person had the screen open), and
// otherwise leaves Google's work for the day's session below.
add_action('erics_site_quality_hourly', function () {
    // Once a week this also fetches the fresh lists of data-center networks.
    erics_site_quality_networks_refresh();
    $g = erics_site_quality_google();
    if (!$g || (!erics_site_quality_google_live($g) && !erics_site_quality_google_renew_due($g))) {
        return;
    }
    $noted = (int) ($g['renewed'] ?? 0);
    erics_site_quality_google_background(1);
    $work = erics_site_quality_search_work(20);
    erics_site_quality_google_background(0);
    $g = erics_site_quality_google();
    if ($g && (int) ($g['renewed'] ?? 0) > $noted) {
        // A new key came: the day's work goes on in short slices while it lasts, and the summary follows at the end.
        erics_site_quality_search_session(min((int) $g['expires'], time() + HOUR_IN_SECONDS), !empty($work['changed']));
        return;
    }
    if (!empty($work['changed'])) {
        erics_site_quality_refresh(20, true, true);
    }
});

// The day's session: one short slice a minute with the key the hourly task was given, until Google has nothing
// more to be asked, the key has two minutes left or its hour is over. It never asks for a key itself. A slice
// works for 10 seconds, and for up to 20 where the site's scheduler came late, so a site whose scheduler runs
// seldom still gets through its checks.
add_action('erics_site_quality_google_more', function ($last = 0, $until = 0, $changed = 0) {
    global $wpdb;
    $g = erics_site_quality_google();
    $now = time();
    $more = false;
    if ($g && $now < (int) $until - 120 && erics_site_quality_google_live($g, 120)) {
        erics_site_quality_google_background(2);
        $work = erics_site_quality_search_work(max(10, min(20, intdiv($now - (int) $last, 6))));
        erics_site_quality_google_background(0);
        $changed = $changed || !empty($work['changed']);
        $g = erics_site_quality_google();
        $more = $g && empty($work['error']) && time() + 60 < (int) $until - 120
            && erics_site_quality_google_live($g, 180) && erics_site_quality_search_due($wpdb);
    }
    if ($more) {
        erics_site_quality_search_session($until, $changed);
    } elseif ($changed) {
        erics_site_quality_refresh(20, true, true);
    }
}, 10, 3);
