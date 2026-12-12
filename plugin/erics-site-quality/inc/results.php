<?php
/** Fixed, complete comparison windows for completed plans. Never use the dashboard period here. */
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/pages.php';

function erics_site_quality_result_windows($event)
{
    $day = strtotime(gmdate('Y-m-d', $event) . ' UTC');
    $date = function ($offset) use ($day) {
        return gmdate('Y-m-d', $day + $offset * DAY_IN_SECONDS);
    };
    return array('day' => $date(0), 'before' => array($date(-28), $date(-1)), 'after' => array($date(1), $date(28)));
}

// Weight each day relative to the end of its own window, exactly as in the main summary.
// Keys come from the plan table or from the target post ID. Include the destination once
// in the old audience when comparing a group of pages merged into an existing page.
function erics_site_quality_result_local($wpdb, array $keys, array $range, $first)
{
    $daily = $wpdb->prefix . 'esq_daily';
    $points = erics_site_quality_points_sql();
    $totals = array('all' => array(0, 0, 0), 'google' => array(0, 0, 0));
    foreach (array_chunk(array_unique($keys), 300) as $part) {
        $in = "UNHEX('" . implode("'),UNHEX('", $part) . "')";
        $where = $wpdb->prepare("uh IN ({$in}) AND day BETWEEN %s AND %s AND bin IN (1,2)", $range[0], $range[1]);
        $source = erics_site_quality_daily_source($wpdb, $where, $range[0]);
        $rows = $wpdb->get_results(
            "SELECT day, src = 1 AS via_google, SUM(n) AS visits, SUM({$points}) AS points
             FROM {$source} x GROUP BY day, via_google", ARRAY_A);
        if ($wpdb->last_error !== '') {
            return null;
        }
        foreach ($rows as $row) {
            $weight = erics_site_quality_weight($row['day'], $range[1]);
            foreach ($row['via_google'] ? array('all', 'google') : array('all') as $which) {
                $totals[$which][0] += (int) $row['visits'];
                $totals[$which][1] += $weight * $row['visits'];
                $totals[$which][2] += $weight * $row['points'];
            }
        }
    }
    $result = array('dates' => $range, 'covered' => $first !== null && $first <= $range[0]);
    foreach ($totals as $key => $values) {
        list($visits, $weight, $points) = $values;
        $result[$key] = array('visits' => $visits, 'score' => $result['covered'] && $visits >= erics_site_quality_rules()['min_visits'] && $weight
            ? min(100, (int) round($points / $weight)) : null);
    }
    return $result;
}

// A missing page in a bulk report is not a confirmed zero. Leave incomplete comparisons blank.
function erics_site_quality_result_clicks($report, $paths)
{
    $clicks = 0;
    foreach (array_unique($paths) as $path) {
        if (!isset($report[$path])) {
            return null;
        }
        $clicks += (int) $report[$path][0];
    }
    return $clicks;
}

/**
 * One event day per pass, with a bounded set of pages. A fresh access token is never requested
 * just for results. Two Search Console reports serve every comparison for the same event day.
 * Saved windows survive changes to filters, the dashboard summary and daily data retention.
 */
function erics_site_quality_results_work($wpdb, $now)
{
    if (!erics_site_quality_plan_ready($wpdb)) {
        return;
    }
    $table = $wpdb->prefix . 'esq_plan';
    $now = (int) $now;
    $event = 'IF(captured > 0, captured, done)';
    $when = (int) $wpdb->get_var("SELECT {$event} FROM {$table} WHERE done > 0 AND due <= {$now} ORDER BY due, done LIMIT 1");
    if (!$when) {
        return;
    }
    $windows = erics_site_quality_result_windows($when);
    $start = strtotime($windows['day'] . ' UTC');
    $end = $start + DAY_IN_SECONDS;
    $where = "done > 0 AND {$event} >= {$start} AND {$event} < {$end}";
    $fields = 'LOWER(HEX(uh)) AS id, pid, path, plan, done, target, outcome';
    $pending = $wpdb->get_results("SELECT {$fields} FROM {$table} WHERE {$where} AND due <= {$now} ORDER BY due, done LIMIT 100", ARRAY_A);
    $groups = array();
    foreach ((array) $pending as $plan) {
        $group = $plan['target'] ? 'p' . $plan['target'] : $plan['id'];
        $groups[$group][] = $plan;
    }
    $first = erics_site_quality_first_day($wpdb, true);
    if ($wpdb->last_error !== '') {
        return;
    }
    $afterReady = $start + 29 * DAY_IN_SECONDS;
    $googleReady = $start + 31 * DAY_IN_SECONDS;
    $g = erics_site_quality_google();
    $reports = null;
    $large = $g && $now >= $googleReady && $now < $start + 400 * DAY_IN_SECONDS && erics_site_quality_large_search($wpdb);
    if ($large) {
        try {
            $cached = erics_site_quality_coverage_state()['days'] ?? array();
        } catch (Throwable $e) {
            $cached = array();
        }
    } elseif ($now >= $googleReady && $now < $start + 400 * DAY_IN_SECONDS && erics_site_quality_google_live($g, 120)) {
        $before = erics_site_quality_search_ask($g, ...$windows['before']);
        if (!is_wp_error($before)) {
            $after = erics_site_quality_search_ask($g, ...$windows['after']);
            if (!is_wp_error($after)) {
                $reports = array($before, $after);
            }
        }
    }
    foreach ($groups as $group => $members) {
        $plan = $members[0];
        $target = (int) $plan['target'];
        if (!$target && in_array((int) $plan['plan'], array(2, 3), true)) {
            // Legacy completed merges did not record a destination. Never infer one.
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET due = 4294967295, outcome = %s
                WHERE uh = UNHEX(%s) AND done = %d AND target = 0", wp_json_encode(array('missingTarget' => true)), $plan['id'], $plan['done']));
            continue;
        }
        $saved = json_decode((string) $plan['outcome'], true);
        $result = $saved ?: array('day' => $windows['day'], 'group' => $windows['day'] . '-' . $group);
        $keys = array($plan['id']);
        $paths = array($plan['path']);
        $afterKeys = $keys;
        $afterPaths = $paths;
        if ($target > 0) {
            $sources = $wpdb->get_results("SELECT LOWER(HEX(uh)) AS id, path FROM {$table} WHERE {$where} AND target = {$target}", ARRAY_A);
            if (!$sources || $wpdb->last_error !== '') {
                continue;
            }
            $path = $result['target'] ?? (get_post($target) ? erics_site_quality_post_path($target) : '');
            if ($path === '') {
                // A removed destination cannot be compared. Let other jobs advance.
                $wpdb->query("UPDATE {$table} SET due = " . ($now + DAY_IN_SECONDS) . " WHERE {$where} AND target = {$target} AND due <= {$now}");
                continue;
            }
            $result['target'] = $path;
            $result['sources'] = count($sources);
            $afterKeys = array(md5('p:' . $target));
            $afterPaths = array($path);
            $keys = array_merge(array_column($sources, 'id'), $afterKeys);
            $paths = array_merge(array_column($sources, 'path'), $afterPaths);
        }
        $due = $afterReady;
        if (!isset($result['before']) || ($target && !isset($result['after']))) {
            $result['before'] = erics_site_quality_result_local($wpdb, $keys, $windows['before'], $first);
            if (!$result['before']) {
                continue;
            }
        }
        if ($now >= $afterReady) {
            if (!isset($result['after'])) {
                $result['after'] = erics_site_quality_result_local($wpdb, $afterKeys, $windows['after'], $first);
                if (!$result['before'] || !$result['after']) {
                    continue;
                }
            }
            $due = max($googleReady, $now + HOUR_IN_SECONDS);
            if ($large) {
                $before = erics_site_quality_coverage_clicks($cached, $windows['before'], $paths);
                $after = erics_site_quality_coverage_clicks($cached, $windows['after'], $afterPaths);
                if ($before !== false && $after !== false) {
                    $result['before']['clicks'] = $before;
                    $result['after']['clicks'] = $after;
                    $due = 4294967295;
                }
            } elseif ($reports !== null) {
                $result['before']['clicks'] = erics_site_quality_result_clicks($reports[0], $paths);
                $result['after']['clicks'] = erics_site_quality_result_clicks($reports[1], $afterPaths);
                $due = 4294967295;
            } elseif ($now >= $start + 400 * DAY_IN_SECONDS) {
                $due = 4294967295;
            } elseif (!$g) {
                $due = $now + DAY_IN_SECONDS;
            }
        }
        $ids = "UNHEX('" . implode("'),UNHEX('", array_column($members, 'id')) . "')";
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET outcome = %s, due = %d
            WHERE {$where} AND uh IN ({$ids}) AND due <= {$now} AND target = {$target}", wp_json_encode($result), $due));
    }
}

add_action('erics_site_quality_hourly', function () {
    global $wpdb;
    erics_site_quality_results_work($wpdb, time());
}, 15);

// The original score stays in the row for old clients and exports. The fixed windows travel
// separately so that unplanned pages keep their compact wire format.
function erics_site_quality_results($wpdb, $keys = null)
{
    $scope = $keys === null ? '' : ' AND uh IN (' . erics_site_quality_page_keys($keys) . ')';
    $rows = $wpdb->get_results("SELECT pid, path, captured, done, snapshot, outcome, target FROM {$wpdb->prefix}esq_plan WHERE (done > 0 OR target > 0){$scope}", ARRAY_A);
    $out = array();
    foreach ((array) $rows as $row) {
        $key = $row['pid'] ? 'p' . $row['pid'] : 'u' . $row['path'];
        $item = json_decode((string) $row['outcome'], true) ?: array();
        $item['day'] = gmdate('Y-m-d', (int) ($row['captured'] ?: $row['done']));
        $item['snapshot'] = json_decode((string) $row['snapshot'], true);
        $item['targetId'] = (int) $row['target'];
        $out[$key] = $item;
    }
    return $out;
}
