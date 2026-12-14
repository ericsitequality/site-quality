<?php
/** Historical edits are independent of plans. Never create or change a manual plan here. */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_edit_pattern($path)
{
    $forms = array_map('preg_quote', erics_site_quality_search_forms($path));
    while (count($forms) > 1 && strlen(implode('|', $forms)) > 3399) {
        array_pop($forms);
    }
    return implode('|', $forms);
}

// Ask for just the affected URLs on one edit date. Missing rows stay unknown.
// Keep the anchored RE2 expression below the Search Console filter length limit.
function erics_site_quality_edit_clicks($g, $range, $paths)
{
    $url = erics_site_quality_google_api('search') . '/webmasters/v3/sites/' . rawurlencode($g['property']) . '/searchAnalytics/query';
    $pattern = '^' . preg_quote(erics_site_quality_origin()) . '(' . implode('|', array_map('erics_site_quality_edit_pattern', $paths)) . ')$';
    if (strlen($pattern) > 4096) {
        return null;
    }
    $response = erics_site_quality_google_call($url, array(
        'startDate' => $range[0], 'endDate' => $range[1], 'type' => 'web', 'dataState' => 'final',
        'dimensions' => array('page'), 'rowLimit' => max(100, count($paths) * 4),
        'dimensionFilterGroups' => array(array('filters' => array(array(
            'dimension' => 'page', 'operator' => 'includingRegex', 'expression' => $pattern,
        )))),
    ));
    if (is_wp_error($response) || (!isset($response['rows']) && empty($response['responseAggregationType']))) {
        return null;
    }
    $clicks = array();
    foreach ($response['rows'] ?? array() as $row) {
        $path = erics_site_quality_search_path($row['keys'][0] ?? '');
        if ($path !== null && is_numeric($row['clicks'] ?? null)) {
            $clicks[$path] = ($clicks[$path] ?? 0) + (int) $row['clicks'];
        }
    }
    $aliases = erics_site_quality_search_aliases(array_keys($clicks), $paths);
    $out = array();
    foreach ($clicks as $path => $count) {
        $path = $aliases[$path] ?? $path;
        if (in_array($path, $paths, true)) {
            $out[$path] = ($out[$path] ?? 0) + $count;
        }
    }
    return $out;
}

function erics_site_quality_edit_work($wpdb, $now)
{
    $p = $wpdb->prefix . 'esq_';
    $table = $p . 'edits';
    $g = erics_site_quality_google();
    $live = erics_site_quality_google_live($g, 120);
    // Older days waiting for a Google token must not repeatedly occupy the local work queue.
    $filter = ' AND new_visits IS NULL';
    $day = $wpdb->get_var($wpdb->prepare("SELECT day FROM $table WHERE due<=%d $filter ORDER BY due,day LIMIT 1", $now));
    if (!$day && $live) {
        $filter = '';
        $day = $wpdb->get_var($wpdb->prepare("SELECT day FROM $table WHERE due<=%d ORDER BY due,day LIMIT 1", $now));
    }
    if (!$day) {
        return;
    }
    $start = strtotime($day . ' UTC');
    $windows = erics_site_quality_result_windows($start);
    $first = erics_site_quality_first_day($wpdb, true);
    $jobs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE day=%s AND due<=%d $filter ORDER BY pid LIMIT 60", $day, $now));
    $local = array();
    $paths = array();
    $length = 0;
    foreach ($jobs as $job) {
        $cost = strlen(erics_site_quality_edit_pattern($job->path)) + 1;
        if ($length + $cost > 3400) {
            break;
        }
        $length += $cost;
        $id = (int) $job->pid;
        if ($job->new_visits === null) {
            $keys = array(md5('p:' . $id));
            $a = erics_site_quality_result_local($wpdb, $keys, $windows['before'], $first);
            $b = erics_site_quality_result_local($wpdb, $keys, $windows['after'], $first);
            if (!$a || !$b) {
                continue;
            }
            $local[$id] = array('prior' => $a['all']['score'], 'later' => $b['all']['score'],
                'old_visits' => $a['covered'] ? $a['all']['visits'] : null, 'new_visits' => $b['all']['visits']);
        } else {
            $local[$id] = array();
        }
        $paths[$id] = $job->path;
    }
    $ready = $start + 32 * DAY_IN_SECONDS;
    $before = $after = null;
    if ($paths && $now >= $ready && $now < $start + 120 * DAY_IN_SECONDS && erics_site_quality_google_live($g, 120)) {
        $previous = erics_site_quality_google_background();
        erics_site_quality_google_background(2);
        try {
            $before = erics_site_quality_edit_clicks($g, $windows['before'], $paths);
            if ($before !== null) {
                $after = erics_site_quality_edit_clicks($g, $windows['after'], $paths);
            }
        } finally {
            erics_site_quality_google_background($previous);
        }
    }
    foreach ($paths as $id => $path) {
        $values = $local[$id];
        $values['due'] = max($ready, $now + ($g ? HOUR_IN_SECONDS : DAY_IN_SECONDS));
        if (isset($before[$path], $after[$path])) {
            $values['old_clicks'] = $before[$path];
            $values['new_clicks'] = $after[$path];
            $values['due'] = 4294967295;
        } elseif ($now >= $start + 120 * DAY_IN_SECONDS || ($after !== null && $now >= $ready + 7 * DAY_IN_SECONDS)) {
            $values['due'] = 4294967295;
        } elseif ($after !== null) {
            $values['due'] = $now + DAY_IN_SECONDS;
        }
        $wpdb->update($table, $values, array('pid' => $id, 'day' => $day));
    }
    // Extra small slices for bulk updates. Stop when the due queue is empty or Google is unavailable.
    $stillDue = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $table WHERE due<=%d " .
        ($live ? '' : 'AND new_visits IS NULL') . ' LIMIT 1', $now));
    if ($stillDue && $paths && !wp_next_scheduled('erics_site_quality_more_edits')) {
        $delay = $live && $now >= $ready && $after === null ? 900 : 60;
        wp_schedule_single_event(time() + $delay, 'erics_site_quality_more_edits');
    }
}

function erics_site_quality_edit_run()
{
    global $wpdb;
    $lock = 'esq_edits_' . md5(DB_NAME . $wpdb->prefix);
    if ($wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        try {
            erics_site_quality_edit_work($wpdb, time());
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
add_action('erics_site_quality_more_edits', 'erics_site_quality_edit_run');

add_action('erics_site_quality_hourly', 'erics_site_quality_edit_run', 16);

// Count each article once, using its latest substantial edit. The graph still shows every edit date.
function erics_site_quality_edit_list($wpdb, $offset)
{
    $p = $wpdb->prefix . 'esq_';
    $since = gmdate('Y-m-d', time() - 89 * DAY_IN_SECONDS);
    $from = $wpdb->prepare(" FROM {$p}edits e
        JOIN {$wpdb->posts} post ON post.ID=e.pid AND post.post_status='publish' AND post.post_password=''
        LEFT JOIN {$p}out o ON o.uh=UNHEX(MD5(CONCAT('p:',e.pid))) WHERE o.uh IS NULL AND e.day>=%s
        AND NOT EXISTS (SELECT 1 FROM {$p}edits newer WHERE newer.pid=e.pid AND newer.day>e.day)", $since);
    $status = "CASE WHEN new_visits IS NOT NULL AND (prior IS NULL OR later IS NULL) THEN 'limited'
        WHEN prior IS NULL OR later IS NULL THEN 'pending'
        WHEN later>=prior+5 THEN 'up' WHEN prior>=later+5 THEN 'down' ELSE 'flat' END";
    $summary = $wpdb->get_row("SELECT COUNT(*) total,COALESCE(SUM(($status)='up'),0) improved,
        COALESCE(SUM(($status)='down'),0) declined,COALESCE(SUM(($status)='pending'),0) pending,
        COALESCE(SUM(($status)='limited'),0) limited,COUNT(new_clicks) matched,SUM(CAST(new_clicks AS SIGNED)-CAST(old_clicks AS SIGNED)) delta $from", ARRAY_A);
    $offset = max(0, (int) $offset);
    // Read directly down the day index for the visible rows. Avoid a second site-wide
    // grouping and filesort merely to display 25 items.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT e.pid,e.day,e.path,e.words_before,e.words_after,e.prior,e.later,e.old_visits,e.new_visits,
        e.old_clicks,e.new_clicks,(SELECT COUNT(*) FROM {$p}edits c WHERE c.pid=e.pid AND c.day>=%s) changes,$status AS trend
        FROM {$p}edits e FORCE INDEX (day)
        STRAIGHT_JOIN {$wpdb->posts} post ON post.ID=e.pid AND post.post_status='publish' AND post.post_password=''
        LEFT JOIN {$p}out o ON o.uh=UNHEX(MD5(CONCAT('p:',e.pid)))
        WHERE e.day>=%s AND o.uh IS NULL AND NOT EXISTS (SELECT 1 FROM {$p}edits newer WHERE newer.pid=e.pid AND newer.day>e.day)
        ORDER BY e.day DESC,e.pid DESC LIMIT %d,25", $since, $since, $offset), ARRAY_A);
    if (!$summary || $wpdb->last_error) {
        return array('error' => 'Could not load article updates.');
    }
    return array('summary' => $summary, 'rows' => $rows);
}

function erics_site_quality_reader_report($wpdb, $pid, $layout)
{
    $pid = (int) $pid;
    if ($pid <= 0 || !preg_match('/^[a-f0-9]{8}$/D', $layout) || get_post_status($pid) !== 'publish') {
        return array('error' => 'This article is unavailable.');
    }
    $start = gmdate('Y-m-d', time() - 27 * DAY_IN_SECONDS);
    $cols = array('SUM(views) views','SUM(samples) samples','MIN(day) first_day');
    for ($i = 0; $i < 20; $i++) {
        $cols[] = "SUM(r$i) r$i";
        $cols[] = "SUM(n$i) n$i";
    }
    $row = $wpdb->get_row($wpdb->prepare('SELECT ' . implode(',', $cols) . " FROM {$wpdb->prefix}esq_readers
        WHERE pid=%d AND layout=%s AND day BETWEEN %s AND %s", $pid, $layout, $start, gmdate('Y-m-d')), ARRAY_A);
    if (!$row || $wpdb->last_error) {
        return array('error' => 'Reader activity unavailable.');
    }
    $result = array('views' => (int) $row['views'], 'samples' => (int) $row['samples'], 'first' => $row['first_day'], 'sections' => array());
    for ($i = 0; $i < 20; $i++) {
        $result['sections'][] = array((int) $row["r$i"], (int) $row["n$i"]);
    }
    return $result;
}

function erics_site_quality_edit_history($wpdb, $pid)
{
    $p = $wpdb->prefix . 'esq_';
    $from = gmdate('Y-m-d', time() - 119 * DAY_IN_SECONDS);
    $to = gmdate('Y-m-d');
    $edits = $wpdb->get_col($wpdb->prepare("SELECT day FROM {$p}edits WHERE pid=%d AND day>=%s ORDER BY day", $pid, $from));
    $where = $wpdb->prepare('uh=UNHEX(%s) AND day BETWEEN %s AND %s AND bin IN (1,2)', md5('p:' . $pid), $from, $to);
    $source = erics_site_quality_daily_source($wpdb, $where, $from, true);
    $days = $wpdb->get_results("SELECT day,SUM(n) visits FROM {$source} x GROUP BY day ORDER BY day", ARRAY_A);
    return array('from' => $from, 'to' => $to, 'edits' => $edits, 'days' => array_column($days, 'visits', 'day'),
        'first' => erics_site_quality_first_day($wpdb));
}
