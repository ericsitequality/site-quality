<?php
/**
 * Large properties. Read finalized, page-only days once. Move three windows over the
 * compact daily counts. No HTTP request runs inside a transaction. The inbox contains
 * only one day and a hash, never the query string of the URL Google returned.
 */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_large_search($wpdb)
{
    $state = erics_site_quality_search_state();
    return !empty($state['large_property']) || !empty($state['daily']) || !empty($state['year_daily'])
        || (bool) $wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}esq_pages LIMIT 19999,1");
}

function erics_site_quality_coverage_clear()
{
    global $wpdb;
    delete_transient('erics_site_quality_analytics_pause');
    delete_transient('erics_site_quality_backfill_checks');
    // Invalidate any in-flight response before clearing the private cache.
    foreach (array('state', 'inbox', 'daily', 'roll') as $name) {
        $table = $wpdb->prefix . 'esq_gsc_' . $name;
        if ($wpdb->query("TRUNCATE TABLE $table") === false) {
            $wpdb->query("DELETE FROM $table");
        }
    }
    delete_option('erics_site_quality_search');
}

function erics_site_quality_coverage_state($lock = false)
{
    global $wpdb;
    $json = $wpdb->get_var("SELECT body FROM {$wpdb->prefix}esq_gsc_state WHERE id=1" . ($lock ? ' FOR UPDATE' : ''));
    $state = json_decode((string) $json, true);
    if ($wpdb->last_error || ($json !== null && !is_array($state))) {
        throw new RuntimeException('Invalid import checkpoint');
    }
    return $state ?: array();
}

function erics_site_quality_coverage_begin($state)
{
    erics_site_quality_compete_write('START TRANSACTION');
    if (erics_site_quality_coverage_state(true) !== $state) {
        throw new RuntimeException('Import checkpoint changed');
    }
}

function erics_site_quality_coverage_commit($state)
{
    global $wpdb;
    erics_site_quality_compete_write($wpdb->prepare(
        "REPLACE INTO {$wpdb->prefix}esq_gsc_state (id,body) VALUES (1,%s)", wp_json_encode($state)));
    erics_site_quality_compete_write('COMMIT');
}

function erics_site_quality_coverage_dates($key, $year)
{
    $end = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS);
    $date = 'erics_site_quality_compete_date';
    if ($year) {
        return array(2 => array($date($end, -90), $end), 3 => array($date($end, -364), $date($end, -91)));
    }
    $span = erics_site_quality_span((string) $key);
    return array(1 => $span['custom'] ? array($span['from'], min($span['to'], $end)) : array($date($end, 1 - $span['days']), $end));
}

function erics_site_quality_coverage_read($g, &$state, $day)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $batch = 5000;
    $offset = (int) ($state['offset'] ?? 0);
    $url = erics_site_quality_google_api('search') . '/webmasters/v3/sites/' . rawurlencode($g['property']) . '/searchAnalytics/query';
    $reply = erics_site_quality_google_call($url, array(
        'startDate' => $day, 'endDate' => $day, 'dataState' => 'final', 'dimensions' => array('page'),
        'rowLimit' => $batch, 'startRow' => $offset,
    ));
    if (is_wp_error($reply)) {
        return $reply;
    }
    if (array_key_exists('rows', $reply) ? !is_array($reply['rows']) || count($reply['rows']) > $batch : !isset($reply['responseAggregationType'])) {
        return new WP_Error('esq_google_response', 'Invalid daily report.');
    }
    $rows = $reply['rows'] ?? array();
    $paths = array();
    foreach ($rows as $i => $row) {
        $raw = $row['keys'][0] ?? null;
        if (!is_string($raw) || !wp_parse_url($raw, PHP_URL_HOST)
            || !is_numeric($row['clicks'] ?? null) || !is_numeric($row['impressions'] ?? null)
            || !is_numeric($row['position'] ?? null) || $row['clicks'] < 0 || $row['impressions'] < 0 || $row['position'] < 0) {
            return new WP_Error('esq_google_response', 'Incomplete daily report.');
        }
        $path = erics_site_quality_search_path($raw);
        if ($path === null) {
            continue;
        }
        $paths[$i] = $path;
    }
    $aliases = erics_site_quality_search_aliases($paths);
    if (is_wp_error($aliases)) {
        return $aliases;
    }
    $values = array();
    foreach ($paths as $i => $path) {
        $row = $rows[$i];
        $raw = $row['keys'][0];
        $path = $aliases[$path] ?? $path;
        $shown = (int) round($row['impressions']);
        $values[] = $wpdb->prepare('(UNHEX(%s),%s,UNHEX(%s),%d,%d,%f)',
            md5($raw), $path, md5($path), round($row['clicks']), $shown, $row['position'] * $shown);
    }

    erics_site_quality_coverage_begin($state);
    $write = 'erics_site_quality_compete_write';
    foreach (array_chunk($values, 250) as $chunk) {
        // Overlapping API pages can repeat a URL, especially across ties. Distinct aliases
        // count separately until the entire day can be folded by normalized path.
        $write("REPLACE INTO {$p}gsc_inbox (url_id,path,ph,clicks,impr,mass) VALUES " . implode(',', $chunk));
    }
    $offset += count($rows);
    if (count($rows) < $batch || $offset >= 50000) {
        $write($wpdb->prepare("INSERT INTO {$p}gsc_daily (day,ph,clicks,impr,mass)
            SELECT %s,ph,SUM(clicks),SUM(impr),SUM(mass) FROM {$p}gsc_inbox GROUP BY ph", $day));
        $write("INSERT INTO {$p}search (ph,path) SELECT ph,MIN(path) FROM {$p}gsc_inbox GROUP BY ph
            ON DUPLICATE KEY UPDATE path=VALUES(path)");
        $write("DELETE FROM {$p}gsc_inbox");
        $state['days'][$day] = $offset;
        if (!$offset && $day >= gmdate('Y-m-d', time() - 7 * DAY_IN_SECONDS)) {
            $state['empty'][$day] = time();
        } else {
            unset($state['empty'][$day]);
        }
        unset($state['day'], $state['offset']);
    } else {
        $state['day'] = $day;
        $state['offset'] = $offset;
    }
    erics_site_quality_coverage_commit($state);
    return true;
}

// One date entering or leaving a window per transaction. A normal daily refresh moves
// six edges at most, regardless of whether the site has been connected for weeks or years.
function erics_site_quality_coverage_move(&$state, $bucket, $day, $add)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_gsc_';
    erics_site_quality_coverage_begin($state);
    $sign = $add ? 1 : -1;
    $bucket = (int) $bucket;
    erics_site_quality_compete_write($wpdb->prepare(
        "INSERT INTO {$p}roll (bucket,ph,clicks,impr,mass)
         SELECT %d,ph,clicks*%d,impr*%d,mass*%d FROM {$p}daily d WHERE d.day=%s
         ON DUPLICATE KEY UPDATE clicks={$p}roll.clicks+VALUES(clicks),
           impr={$p}roll.impr+VALUES(impr), mass={$p}roll.mass+VALUES(mass)",
        $bucket, $sign, $sign, $sign, $day));
    if ($add) {
        $state['windows'][$bucket][$day] = 1;
    } else {
        erics_site_quality_compete_write($wpdb->prepare("DELETE r FROM {$p}roll r JOIN {$p}daily d ON d.ph=r.ph
            WHERE d.day=%s AND r.bucket=%d AND r.impr=0 AND r.clicks=0", $day, $bucket));
        unset($state['windows'][$bucket][$day]);
    }
    erics_site_quality_coverage_commit($state);
}

// Publish only a complete set of days. URL inspection columns never participate in the swap.
function erics_site_quality_coverage_publish($state, $ranges, $key, $year, $limited)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $end = $ranges[$year ? 2 : 1][1];
    $start = $ranges[$year ? 3 : 1][0];
    erics_site_quality_coverage_begin($state);
    if ($year) {
        erics_site_quality_compete_write("UPDATE {$p}search s
            LEFT JOIN {$p}gsc_roll r ON r.bucket=2 AND r.ph=s.ph
            LEFT JOIN {$p}gsc_roll e ON e.bucket=3 AND e.ph=s.ph
            SET s.rc=COALESCE(r.clicks,0), s.ri=COALESCE(r.impr,0),
                s.pos=IF(r.impr>0,LEAST(65535,GREATEST(1,ROUND(10*r.mass/r.impr))),0),
                s.yc=COALESCE(r.clicks,0)+COALESCE(e.clicks,0), s.yi=COALESCE(r.impr,0)+COALESCE(e.impr,0)
            WHERE r.ph IS NOT NULL OR e.ph IS NOT NULL OR s.yi>0 OR s.yc>0");
    } else {
        erics_site_quality_compete_write("UPDATE {$p}search s LEFT JOIN {$p}gsc_roll r ON r.bucket=1 AND r.ph=s.ph
            SET s.clicks=COALESCE(r.clicks,0), s.impr=COALESCE(r.impr,0)
            WHERE r.ph IS NOT NULL OR s.impr>0 OR s.clicks>0");
    }
    $column = $year ? 'yi' : 'impr';
    $pages = $wpdb->get_var("SELECT COUNT(*) FROM {$p}search WHERE $column > 0");
    if ($pages === null) {
        throw new RuntimeException('Could not count results');
    }
    $new = $year ? array('year' => time(), 'year_from' => $start, 'year_to' => $end, 'year_pages' => (int) $pages,
        'year_daily' => true, 'year_limited' => $limited)
        : array('period' => $key, 'fetched' => time(), 'start' => $start, 'end' => $end,
            'pages' => (int) $pages, 'daily' => true, 'limited' => $limited);
    $new += erics_site_quality_search_state();
    if (!update_option('erics_site_quality_search', $new, false) && $new !== erics_site_quality_search_state()) {
        throw new RuntimeException('Could not publish report');
    }
    erics_site_quality_compete_write('COMMIT');
}

// Trim only dates outside every supported range. An idle bucket can still contain an
// expired date, so subtract its contribution before dropping the source row.
function erics_site_quality_coverage_trim(&$state, $day)
{
    global $wpdb;
    foreach ($state['windows'] ?? array() as $bucket => $days) {
        if (isset($days[$day])) {
            erics_site_quality_coverage_move($state, $bucket, $day, false);
        }
    }
    erics_site_quality_coverage_begin($state);
    erics_site_quality_compete_write($wpdb->prepare("DELETE FROM {$wpdb->prefix}esq_gsc_daily WHERE day=%s", $day));
    unset($state['days'][$day], $state['empty'][$day]);
    erics_site_quality_coverage_commit($state);
}

/** One slice for the admin, cron or CLI. The caller owns the site-wide worker lock. */
function erics_site_quality_coverage_slice($g, $key, $year, $seconds)
{
    global $wpdb;
    $wait = array('left' => 0, 'changed' => false);
    if (get_transient('erics_site_quality_analytics_pause')) {
        return $wait + array('error' => 'esq_google_paused');
    }
    $until = microtime(true) + max(1, $seconds);
    $ranges = erics_site_quality_coverage_dates($key, $year);
    if (!$year && $ranges[1][0] > $ranges[1][1]) {
        erics_site_quality_search_fetch($key);
        return array('left' => 1, 'changed' => true, 'step' => 'figures');
    }
    $identity = hash('sha256', $g['property'] . '|' . home_url() . '|' . ($g['since'] ?? ''));
    $state = erics_site_quality_coverage_state();
    if ($state && ($state['identity'] ?? '') !== $identity) {
        erics_site_quality_coverage_clear();
        $state = array();
    }
    if (!$state) {
        erics_site_quality_coverage_begin(array());
        $state = array('identity' => $identity, 'days' => array(), 'windows' => array());
        erics_site_quality_coverage_commit($state);
    }
    // A delayed final day can initially be empty. Recheck it after twelve hours.
    // It contributed nothing, so invalidating its window memberships needs no subtraction.
    foreach ($state['empty'] ?? array() as $day => $checked) {
        if (time() - $checked >= 12 * HOUR_IN_SECONDS && $day >= gmdate('Y-m-d', time() - 7 * DAY_IN_SECONDS)) {
            erics_site_quality_coverage_begin($state);
            unset($state['days'][$day], $state['empty'][$day]);
            foreach (array(1,2,3) as $bucket) {
                unset($state['windows'][$bucket][$day]);
            }
            erics_site_quality_coverage_commit($state);
        }
    }
    $want = array();
    $date = 'erics_site_quality_compete_date';
    foreach ($ranges as $bucket => $range) {
        for ($day = $range[1]; $day >= $range[0]; $day = $date($day, -1)) {
            $want[$bucket][$day] = 1;
        }
    }
    $expected = array_sum(array_map('count', $want));
    $cut = gmdate('Y-m-d', time() - ERICS_SITE_QUALITY_RANGE_DAYS * DAY_IN_SECONDS);
    $calls = 0;
    $actions = 0;
    do {
        $ready = 0;
        $limited = 0;
        $next = null;
        foreach ($want as $bucket => $days) {
            $have = $state['windows'][$bucket] ?? array();
            $extra = array_diff_key($have, $days);
            $missing = array_diff_key($days, $have);
            $ready += count($days) - count($missing);
            foreach ($days as $day => $_) {
                if (($state['days'][$day] ?? 0) >= 50000) {
                    $limited++;
                }
            }
            if (!$next && ($extra || $missing)) {
                $next = array($bucket, array_key_first($extra ?: $missing), !$extra);
            }
        }
        if (!$next && empty($state['day'])) {
            erics_site_quality_coverage_publish($state, $ranges, $key, $year, $limited);
            return array('left' => 1, 'changed' => true, 'step' => 'figures');
        }
        if ($actions >= 16 || $calls >= 4 || ($actions && microtime(true) >= $until)) {
            return array('left' => 1, 'changed' => false, 'step' => 'daily', 'checked' => $ready, 'pages' => $expected);
        }
        $actions++;
        // Finish a partially fetched date even if the user switched periods.
        if (isset($state['day']) || !isset($state['days'][$next[1]])) {
            $oldest = $state['days'] ? min(array_keys($state['days'])) : null;
            if ($oldest && $oldest < $cut) {
                erics_site_quality_coverage_trim($state, $oldest);
                continue;
            }
            $calls++;
            $got = erics_site_quality_coverage_read($g, $state, $state['day'] ?? $next[1]);
            if (is_wp_error($got)) {
                $code = $got->get_error_code();
                if (!in_array($code, array('esq_google_wait', 'esq_not_connected'), true)) {
                    set_transient('erics_site_quality_analytics_pause', 1, 15 * MINUTE_IN_SECONDS);
                }
                return $wait + array('error' => $code);
            }
        } else {
            erics_site_quality_coverage_move($state, $next[0], $next[1], $next[2]);
        }
    } while (true);
}

/** Sum only the planned addresses. Distinguish an unfinished date range from an
 * unreported path in a complete range. An absent source makes the comparison unknown. */
function erics_site_quality_coverage_clicks($days, $range, $paths)
{
    global $wpdb;
    $dates = array();
    for ($date = $range[0]; $date <= $range[1]; $date = erics_site_quality_compete_date($date, 1)) {
        if (!isset($days[$date])) {
            return false;
        }
        $dates[] = $wpdb->prepare('%s', $date);
    }
    $sum = 0;
    foreach (array_chunk(array_unique($paths), 100) as $group) {
        $hashes = "UNHEX('" . implode("'),UNHEX('", array_map('md5', $group)) . "')";
        $row = $wpdb->get_row("SELECT COUNT(DISTINCT ph) AS n, SUM(clicks) AS clicks
            FROM {$wpdb->prefix}esq_gsc_daily WHERE day IN (" . implode(',', $dates) . ") AND ph IN ($hashes)");
        if (!$row) {
            return false;
        }
        if ((int) $row->n !== count($group)) {
            return null;
        }
        $sum += (int) $row->clicks;
    }
    return $sum;
}
