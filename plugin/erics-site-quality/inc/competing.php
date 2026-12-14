<?php
/** Optional Search Console report. All Google requests run in cron, never in the list or detail views. */
if (!defined('ABSPATH')) {
    exit;
}

const ERICS_SITE_QUALITY_QUERY_BATCH = 5000;

function erics_site_quality_compete_write($sql)
{
    global $wpdb;
    $n = $wpdb->query($sql);
    if ($n === false) {
        throw new RuntimeException('Report write failed');
    }
    return $n;
}

function erics_site_quality_compete_state($lock = false)
{
    global $wpdb;
    $json = $wpdb->get_var("SELECT body FROM {$wpdb->prefix}esq_scan WHERE id = 1" . ($lock ? ' FOR UPDATE' : ''));
    return json_decode((string) $json, true) ?: array();
}

function erics_site_quality_compete_clear()
{
    global $wpdb;
    wp_unschedule_hook('erics_site_quality_compete');
    // Removing the checkpoint invalidates any Google response still in flight.
    $p = $wpdb->prefix . 'esq_';
    if ($wpdb->query("DELETE FROM {$p}scan") === false) {
        return false;
    }
    // A large import can have millions of rows. Reclaim the table space where the host allows it.
    $ok = true;
    foreach (array('queries', 'query_pages', 'query_totals', 'shortlist', 'competing') as $table) {
        if (!$wpdb->get_var("SELECT 1 FROM {$p}{$table} LIMIT 1")) {
            $ok = $ok && !$wpdb->last_error;
            continue;
        }
        $old = $wpdb->suppress_errors();
        $cleared = $wpdb->query("TRUNCATE TABLE {$p}{$table}");
        $wpdb->suppress_errors($old);
        if ($cleared === false && $wpdb->query("DELETE FROM {$p}{$table}") === false) {
            $ok = false;
        }
    }
    return $ok;
}

function erics_site_quality_compete_start()
{
    global $wpdb;
    $g = erics_site_quality_google();
    if (!$g || get_option('erics_site_quality_version') !== ERICS_SITE_QUALITY_VERSION) {
        return false;
    }
    if (!erics_site_quality_google_live($g) && is_wp_error(erics_site_quality_google_token())) {
        return false;
    }
    $state = array('key' => wp_generate_uuid4(), 'property' => $g['property'], 'phase' => 'dates',
        'days' => array(), 'shown' => array(), 'wait' => 0, 'error' => '');
    erics_site_quality_compete_write($wpdb->prepare("INSERT INTO {$wpdb->prefix}esq_scan (id,body) VALUES (1,%s)
        ON DUPLICATE KEY UPDATE id = 1", wp_json_encode($state)));
    erics_site_quality_compete_schedule();
    return true;
}

function erics_site_quality_compete_schedule()
{
    $state = erics_site_quality_compete_state();
    if (!$state || wp_next_scheduled('erics_site_quality_compete')) {
        return;
    }
    wp_schedule_single_event(max(time() + 5, $state['wait']), 'erics_site_quality_compete');
}
add_action('erics_site_quality_hourly', 'erics_site_quality_compete_schedule', 20);

function erics_site_quality_compete_date($start, $offset)
{
    return gmdate('Y-m-d', strtotime($start . ' UTC') + DAY_IN_SECONDS * $offset);
}

// Find the most recent finalized date before requesting query data. A missing day inside that
// window may have zero impressions. Ask for it explicitly so an empty day can be checkpointed.
function erics_site_quality_compete_fetch($s)
{
    $url = erics_site_quality_google_api('search') . '/webmasters/v3/sites/' . rawurlencode($s['property']) . '/searchAnalytics/query';
    $today = wp_date('Y-m-d', time(), new DateTimeZone('America/Los_Angeles'));
    $dates = $s['phase'] === 'dates';
    $body = $dates
        ? array('dimensions' => array('date'), 'startDate' => erics_site_quality_compete_date($today, -30), 'endDate' => $today)
        : array('dimensions' => array('query', 'page'), 'startDate' => $s['day'], 'endDate' => $s['day'],
            'rowLimit' => ERICS_SITE_QUALITY_QUERY_BATCH, 'startRow' => $s['offset']);
    $response = erics_site_quality_google_call($url, $body + array('type' => 'web', 'dataState' => 'final'));
    if (is_wp_error($response)) {
        return $response;
    }
    $rows = $response['rows'] ?? array();
    if (!is_array($rows) || (array_key_exists('rows', $response) && !is_array($response['rows'])) || (!isset($response['rows']) && !isset($response['responseAggregationType']))
        || count($rows) > ($dates ? 31 : ERICS_SITE_QUALITY_QUERY_BATCH)) {
        return new WP_Error('invalid');
    }
    foreach ($rows as $row) {
        $first = $row['keys'][0] ?? null;
        if (!is_array($row['keys'] ?? null) || !is_string($first) || ($dates
            ? (!preg_match('/^\d{4}-\d\d-\d\d$/D', $first) || $first > $today || $first < $body['startDate']
                || erics_site_quality_compete_date($first, 0) !== $first)
            : (!is_string($row['keys'][1] ?? null) || !wp_parse_url($row['keys'][1], PHP_URL_HOST)
                || !is_numeric($row['impressions'] ?? null) || $row['impressions'] < 0
                || !is_numeric($row['clicks'] ?? null) || $row['clicks'] < 0
                || !is_numeric($row['position'] ?? null) || $row['position'] < 0))) {
            return new WP_Error('invalid');
        }
    }
    return $rows;
}

// Match only unambiguous, local, clean post paths. Never ask WordPress to resolve each individual URL.
// A URL key makes replay of tied rows across API offsets harmless, while preserving host variants.
function erics_site_quality_compete_import($day, $rows)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    foreach (array_chunk($rows, 250) as $batch) {
        $paths = array();
        foreach ($batch as $row) {
            list($query, $url) = $row['keys'];
            $path = erics_site_quality_search_path($url);
            if ($path && $path !== '/' && strlen($path) < 512 && strpbrk($url, '?#') === false
                && trim($query) !== '' && $row['impressions'] > 0) {
                $paths[$path][] = $row;
            }
        }
        if (!$paths) {
            continue;
        }
        $aliases = erics_site_quality_search_aliases(array_keys($paths));
        if (is_wp_error($aliases)) {
            throw new RuntimeException('Page lookup failed');
        }
        foreach ($aliases as $from => $to) {
            $paths[$to] = array_merge($paths[$to] ?? array(), $paths[$from]);
            unset($paths[$from]);
        }
        $in = implode(',', array_fill(0, count($paths), '%s'));
        $pages = $wpdb->get_results($wpdb->prepare("SELECT x.path, x.pid FROM {$p}pages x LEFT JOIN {$p}out o ON o.uh=x.uh
            WHERE x.path IN ($in) AND x.pid > 0 AND o.uh IS NULL", array_keys($paths)));
        if ($wpdb->last_error) {
            throw new RuntimeException('Page lookup failed');
        }
        $ids = $terms = $values = array();
        foreach ($pages as $page) {
            $ids[$page->path] = isset($ids[$page->path]) ? 0 : (int) $page->pid;
        }
        foreach ($paths as $path => $items) {
            if (empty($ids[$path])) {
                continue;
            }
            foreach ($items as $row) {
                list($query, $url) = $row['keys'];
                $hash = md5($query);
                $terms[$hash] = $wpdb->prepare('(UNHEX(%s),%s,%s)', $hash, $query, $day);
                $values[] = $wpdb->prepare('(UNHEX(%s),%d,%s,UNHEX(%s),%d,%d,%f)',
                    $hash, $ids[$path], $day, md5($url), $row['impressions'], $row['clicks'], $row['position']);
            }
        }
        if ($values) {
            erics_site_quality_compete_write("INSERT INTO {$p}queries (qh,phrase,latest) VALUES " . implode(',', $terms)
                . ' ON DUPLICATE KEY UPDATE latest = GREATEST(latest, VALUES(latest))');
            erics_site_quality_compete_write("INSERT INTO {$p}query_pages (qh,pid,day,urlkey,imp,clicks,pos) VALUES " . implode(',', $values)
                . ' ON DUPLICATE KEY UPDATE imp = VALUES(imp), clicks = VALUES(clicks), pos = VALUES(pos)');
        }
    }
}

// Top five per phrase, sorted by impressions then post ID. Require five impressions on each URL,
// and at least a tenth of the stronger URL's visibility. A single phrase needs 100 on both.
function erics_site_quality_compete_group($gen, $hash, $top, &$pairs, &$short)
{
    $used = array();
    foreach ($top as $i => $x) {
        for ($j = $i + 1; $j < count($top); $j++) {
            $y = $top[$j];
            if ($y['imp'] * 10 < $x['imp']) {
                break;
            }
            $used[$i] = $used[$j] = true;
            list($a, $b) = $x['id'] < $y['id'] ? array($x, $y) : array($y, $x);
            $key = $a['id'] . ',' . $b['id'];
            if (!isset($pairs[$key])) {
                $pairs[$key] = array($gen, $a['id'], $b['id'], 0, 0, 0, 0);
            }
            $pairs[$key][3]++;
            $pairs[$key][4] += $a['imp'];
            $pairs[$key][5] += $b['imp'];
            $pairs[$key][6] += $y['imp'];
        }
    }
    foreach ($used as $i => $_) {
        $x = $top[$i];
        $short[] = sprintf("(%d,%d,UNHEX('%s'),%d,%d,%.6F)", $gen, $x['id'], $hash, $x['imp'], $x['clicks'], $x['pos']);
    }
}

function erics_site_quality_compete_batch($table, $columns, $values, $update = '')
{
    foreach (array_chunk($values, 250) as $chunk) {
        erics_site_quality_compete_write("INSERT INTO $table ($columns) VALUES " . implode(',', $chunk) . $update);
    }
}

/** Keyset scan in primary-key order. Only five contenders survive a checkpoint even for a site-wide query. */
function erics_site_quality_compete_rank(&$s)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $gen = $s['gen'];
    $after = $s['hash'] === '' ? '' : $wpdb->prepare('AND (qh > UNHEX(%s) OR (qh = UNHEX(%s) AND pid > %d))',
        $s['hash'], $s['hash'], $s['pid']);
    $rows = $wpdb->get_results($wpdb->prepare("SELECT HEX(qh) h, pid, SUM(imp) n, SUM(clicks) c, SUM(pos*imp)/SUM(imp) av
        FROM {$p}query_pages FORCE INDEX (PRIMARY) WHERE day BETWEEN %s AND %s $after
        GROUP BY qh,pid ORDER BY qh,pid LIMIT 4000", $s['from'], $s['end']));
    if ($wpdb->last_error) {
        throw new RuntimeException('Ranking failed');
    }
    $pairs = $totals = $short = array();
    foreach ($rows as $r) {
        if ($r->h !== $s['hash']) {
            erics_site_quality_compete_group($gen, $s['hash'], $s['top'], $pairs, $short);
            $s['top'] = array();
            $s['hash'] = $r->h;
        }
        $id = $s['pid'] = (int) $r->pid;
        $n = (int) $r->n;
        $totals[$id] = ($totals[$id] ?? 0) + $n;
        if ($n >= 5) {
            $s['top'][] = array('id' => $id, 'imp' => $n, 'clicks' => (int) $r->c, 'pos' => (float) $r->av);
            usort($s['top'], function ($a, $b) {
                return ($b['imp'] <=> $a['imp']) ?: ($a['id'] <=> $b['id']);
            });
            if (count($s['top']) > 5) {
                array_pop($s['top']);
            }
        }
    }
    $done = count($rows) < 4000;
    if ($done) {
        erics_site_quality_compete_group($gen, $s['hash'], $s['top'], $pairs, $short);
    }
    $values = array();
    foreach ($totals as $id => $imp) {
        $values[] = "($gen,$id,$imp)";
    }
    erics_site_quality_compete_batch($p . 'query_totals', 'gen,pid,imp', $values, ' ON DUPLICATE KEY UPDATE imp=imp+VALUES(imp)');
    $values = array();
    foreach ($pairs as $pair) {
        $values[] = '(' . implode(',', $pair) . ')';
    }
    erics_site_quality_compete_batch($p . 'competing', 'gen,a,b,shared,ai,bi,priority', $values,
        ' ON DUPLICATE KEY UPDATE shared=shared+VALUES(shared),ai=ai+VALUES(ai),bi=bi+VALUES(bi),priority=priority+VALUES(priority)');
    erics_site_quality_compete_batch($p . 'shortlist', 'gen,pid,qh,imp,clicks,pos', $short);
    if ($done) {
        $s['shown'] = array('gen' => $gen, 'from' => $s['from'], 'end' => $s['end'],
            'days' => count($s['days']), 'capped' => array_sum($s['days']));
        $s['phase'] = 'clean';
        $s['step'] = 0;
        unset($s['top'], $s['hash'], $s['pid']);
    }
}

// Publish a preview after one and seven days. On subsequent runs preserve the old report until
// the entire replacement is ready, even if several dates have to be caught up after a missed cron.
function erics_site_quality_compete_next(&$s)
{
    for ($i = 0; $i < 28; $i++) {
        $date = erics_site_quality_compete_date($s['end'], -$i);
        if (!isset($s['days'][$date])) {
            $s['phase'] = 'import';
            $s['day'] = $date;
            $s['offset'] = 0;
            return;
        }
    }
    $s['phase'] = 'dates';
    $s['wait'] = time() + 6 * HOUR_IN_SECONDS;
}

function erics_site_quality_compete_step(&$s, $rows)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $s['error'] = '';
    $s['wait'] = 0;
    if (is_wp_error($rows)) {
        $s['error'] = in_array($rows->get_error_code(), array('esq_google_429', 'esq_google_403'), true)
            ? 'Google limited access. Retrying in 15 minutes.' : 'Search Console did not return a usable report. Retrying in 15 minutes.';
        $s['wait'] = time() + 900;
        return;
    }
    if ($s['phase'] === 'dates') {
        if (!$rows) {
            $s['error'] = 'No finalized search data yet. Checking again in six hours.';
            $s['wait'] = time() + 6 * HOUR_IN_SECONDS;
            return;
        }
        $end = max(array_map(function ($row) { return $row['keys'][0]; }, $rows));
        if (isset($s['end']) && $end < $s['end']) {
            $s['wait'] = time() + 6 * HOUR_IN_SECONDS;
            return;
        }
        $s['end'] = $end;
        $s['days'] = array_filter($s['days'], function ($day) use ($end) {
            return $day >= erics_site_quality_compete_date($end, -27);
        }, ARRAY_FILTER_USE_KEY);
        erics_site_quality_compete_next($s);
    } elseif ($s['phase'] === 'import') {
        erics_site_quality_compete_import($s['day'], $rows);
        $s['offset'] += count($rows);
        if (count($rows) === ERICS_SITE_QUALITY_QUERY_BATCH && $s['offset'] < 50000) {
            return;
        }
        $s['days'][$s['day']] = (int) ($s['offset'] >= 50000);
        $n = count($s['days']);
        if ($n === 28 || (empty($s['shown']) && $n === 1) || ($n === 7 && ($s['shown']['days'] ?? 0) < 7)) {
            $s['phase'] = 'rank';
            $s['from'] = min(array_keys($s['days']));
            $s['gen'] = ($s['shown']['gen'] ?? 0) + 1;
            $s['hash'] = '';
            $s['pid'] = 0;
            $s['top'] = array();
        } else {
            erics_site_quality_compete_next($s);
        }
    } elseif ($s['phase'] === 'rank') {
        erics_site_quality_compete_rank($s);
    } else {
        $old = (int) $s['gen'];
        $first = $wpdb->prepare('%s', $s['from']);
        $clean = array("competing WHERE gen < $old", "shortlist WHERE gen < $old", "query_totals WHERE gen < $old",
            "query_pages WHERE day < $first", "queries WHERE latest < $first");
        while (isset($clean[$s['step']])) {
            if (erics_site_quality_compete_write("DELETE FROM {$p}" . $clean[$s['step']] . ' LIMIT 5000') === 5000) {
                return;
            }
            $s['step']++;
        }
        erics_site_quality_compete_next($s);
    }
}

function erics_site_quality_compete_tick()
{
    global $wpdb;
    $s = erics_site_quality_compete_state();
    $g = erics_site_quality_google();
    if (!$s || !$g || $s['property'] !== $g['property'] || $s['wait'] > time()) {
        return false;
    }
    $remote = in_array($s['phase'], array('dates', 'import'), true);
    if ($remote && !erics_site_quality_google_live($g, 120)) {
        // The existing hourly session owns token renewal.
        return false;
    }
    $rows = $remote ? erics_site_quality_compete_fetch($s) : array();
    erics_site_quality_compete_write('START TRANSACTION');
    try {
        if (erics_site_quality_compete_state(true) !== $s) {
            erics_site_quality_compete_write('ROLLBACK');
            return false;
        }
        erics_site_quality_compete_step($s, $rows);
        erics_site_quality_compete_write($wpdb->prepare("UPDATE {$wpdb->prefix}esq_scan SET body = %s WHERE id = 1", wp_json_encode($s)));
        erics_site_quality_compete_write('COMMIT');
    } catch (Throwable $e) {
        $wpdb->query('ROLLBACK');
        throw $e;
    }
    return !$s['wait'];
}

add_action('erics_site_quality_compete', function () {
    global $wpdb;
    $lock = 'esq_' . md5(DB_NAME . $wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        return;
    }
    $before = erics_site_quality_google_background();
    erics_site_quality_google_background(2);
    try {
        $until = microtime(true) + 6;
        do {
            $more = erics_site_quality_compete_tick();
        } while ($more && microtime(true) < $until);
        $s = erics_site_quality_compete_state();
        if ($more || ($s['wait'] ?? 0) > time()) {
            erics_site_quality_compete_schedule();
        }
    } catch (Throwable $e) {
        // Do not expose SQL or search terms. Retry from the last committed cursor.
        $s = erics_site_quality_compete_state();
        if ($s) {
            $s['error'] = 'The database could not finish this batch. Retrying in 15 minutes.';
            $s['wait'] = time() + 900;
            $wpdb->update($wpdb->prefix . 'esq_scan', array('body' => wp_json_encode($s)), array('id' => 1));
            erics_site_quality_compete_schedule();
        }
    } finally {
        erics_site_quality_google_background($before);
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
});

/** Read only the visible slice. Keyset pagination keeps deep pages independent of earlier offsets. */
function erics_site_quality_compete_list($s, $cursor)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $gen = (int) ($s['shown']['gen'] ?? 0);
    $out = array('connected' => (bool) erics_site_quality_google(), 'enabled' => (bool) $s,
        'shown' => $s['shown'] ?? null, 'days' => count($s['days'] ?? array()), 'phase' => $s['phase'] ?? '',
        'errorNote' => $s['error'] ?? '', 'rows' => array(), 'next' => '');
    if ($s && !$s['error'] && in_array($s['phase'], array('import', 'dates'), true)
        && $s['wait'] <= time() && !erics_site_quality_google_live(erics_site_quality_google(), 120)) {
        $out['errorNote'] = 'Waiting for the next Search Console sync.';
    }
    if (!$gen) {
        return $out;
    }
    $out['shown']['key'] = $s['key'];
    $after = '';
    if ($cursor !== '') {
        $parts = array_map('intval', explode(',', $cursor));
        if (count($parts) !== 4 || $parts[0] !== $gen) {
            return array('error' => 'The report has changed. Refresh to see the latest pairs.');
        }
        list(, $score, $a, $b) = $parts;
        $after = "AND (c.priority < $score OR (c.priority = $score AND (c.a < $a OR (c.a = $a AND c.b < $b))))";
    }
    $hiddenA = erics_site_quality_noindex_sql($wpdb, 'x');
    $hiddenB = erics_site_quality_noindex_sql($wpdb, 'y');
    $rows = $wpdb->get_results("SELECT c.a,c.b,c.shared,c.priority,x.path ax,y.path bx,
        ROUND(100*c.ai/u.imp,1) ao, ROUND(100*c.bi/v.imp,1) bo
        FROM {$p}competing c FORCE INDEX (ranked)
        STRAIGHT_JOIN {$p}query_totals u ON u.gen=c.gen AND u.pid=c.a
        STRAIGHT_JOIN {$p}query_totals v ON v.gen=c.gen AND v.pid=c.b
        STRAIGHT_JOIN {$p}pages x ON x.pid=c.a
        STRAIGHT_JOIN {$p}pages y ON y.pid=c.b
        STRAIGHT_JOIN {$wpdb->posts} px ON px.ID=c.a AND px.post_status='publish'
        STRAIGHT_JOIN {$wpdb->posts} py ON py.ID=c.b AND py.post_status='publish'
        LEFT JOIN {$p}out ox ON ox.uh=x.uh LEFT JOIN {$p}out oy ON oy.uh=y.uh
        WHERE c.gen=$gen AND c.priority >= 10 AND (c.shared >= 2 OR c.priority >= 100) $after
        AND ox.uh IS NULL AND oy.uh IS NULL AND COALESCE(x.idx,0)<>2 AND COALESCE(y.idx,0)<>2
        AND NOT $hiddenA AND NOT $hiddenB
        ORDER BY c.priority DESC,c.a DESC,c.b DESC LIMIT 26", ARRAY_A);
    if ($wpdb->last_error) {
        throw new RuntimeException('List unavailable');
    }
    if (count($rows) > 25) {
        array_pop($rows);
        $last = end($rows);
        $out['next'] = implode(',', array($gen, $last['priority'], $last['a'], $last['b']));
    }
    $out['rows'] = $rows;
    return $out;
}

function erics_site_quality_compete_detail($gen, $a, $b, $source = 0)
{
    global $wpdb;
    $p = $wpdb->prefix . 'esq_';
    $missing = array('error' => 'This pair is no longer available. Refresh the report.');
    if (!$gen || $a < 1 || $b <= $a || !$wpdb->get_var($wpdb->prepare(
        "SELECT shared FROM {$p}competing WHERE gen=%d AND a=%d AND b=%d AND (shared >= 2 OR priority >= 100)", $gen, $a, $b))) {
        return $missing;
    }
    $pages = $wpdb->get_results($wpdb->prepare("SELECT x.pid,x.path,x.google,x.gmed,x.gquick,x.gscore,x.gfin,pl.plan,pl.target
        FROM {$p}pages x LEFT JOIN {$p}out o ON o.uh=x.uh LEFT JOIN {$p}plan pl ON pl.uh=x.uh
        WHERE x.pid IN (%d,%d) AND o.uh IS NULL AND COALESCE(x.idx,0)<>2 ORDER BY x.pid", $a, $b), ARRAY_A);
    if (count($pages) !== 2) {
        return $missing;
    }
    foreach ($pages as $page) {
        $id = (int) $page['pid'];
        if (get_post_status($id) !== 'publish' || !is_post_type_viewable(get_post_type($id))
            || erics_site_quality_noindex_is($id, erics_site_quality_noindex_kind()) || erics_site_quality_redirect_url($id)) {
            return $missing;
        }
    }
    if ($source) {
        if (!in_array($source, array($a, $b), true) || $pages[0]['plan'] || $pages[1]['plan']) {
            return array('error' => 'Review the existing plans before choosing a merge.');
        }
        $target = $source === $a ? $b : $a;
        // Preserve all existing work, including notes. Only the source gets a new plan.
        $saved = erics_site_quality_compete_write($wpdb->prepare("INSERT INTO {$p}plan (uh,pid,path,plan,at,target)
            SELECT x.uh,x.pid,x.path,2,%d,%d FROM {$p}pages x WHERE x.pid=%d
            ON DUPLICATE KEY UPDATE uh = {$p}plan.uh", time(), $target, $source));
        return $saved === 1 ? array('ok' => true) : array('error' => 'This page already has a plan.');
    }
    $terms = $wpdb->get_results($wpdb->prepare("SELECT q.phrase,x.imp ai,y.imp bi,x.clicks ac,y.clicks bc,
        ROUND(x.pos,1) ap, ROUND(y.pos,1) bp FROM {$p}shortlist x JOIN {$p}shortlist y ON x.gen=y.gen AND x.qh=y.qh
        JOIN {$p}queries q ON q.qh=x.qh WHERE x.gen=%d AND x.pid=%d AND y.pid=%d
        AND GREATEST(x.imp,y.imp) <= 10*LEAST(x.imp,y.imp)
        ORDER BY LEAST(x.imp,y.imp) DESC,x.qh LIMIT 50", $gen, $a, $b), ARRAY_A);
    if (!$terms || $wpdb->last_error) {
        return $missing;
    }
    $build = erics_site_quality_build_state();
    return array('pages' => $pages, 'terms' => $terms, 'from' => $build['shown_from'] ?? '', 'to' => $build['shown_to'] ?? '');
}

function erics_site_quality_compete_request($text)
{
    global $wpdb;
    $action = $text('do');
    $merging = $action === 'compete_merge';
    try {
        if ($action === 'compete_start' && !erics_site_quality_compete_start()) {
            return array('error' => 'Check the Search Console connection and database upgrade.');
        }
        if ($action === 'compete_clear' && !erics_site_quality_compete_clear()) {
            return array('error' => 'Could not clear all imported rows. Check database permissions and retry.');
        }
        // Lock the published checkpoint before rechecking both plan slots. This serializes
        // opposite-direction saves against one another and against a report swap or reset.
        if ($merging) {
            erics_site_quality_compete_write('START TRANSACTION');
        }
        $s = erics_site_quality_compete_state($merging);
        $g = erics_site_quality_google();
        if (!$g || ($s && $s['property'] !== $g['property'])) {
            $s = array();
        }
        if ($action !== 'compete_detail' && $action !== 'compete_merge') {
            return erics_site_quality_compete_list($s, $text('cursor'));
        }
        $gen = (int) ($s['shown']['gen'] ?? 0);
        $source = $merging ? (int) $text('source') : 0;
        if (!$gen || $s['key'] !== $text('key') || $gen !== (int) $text('gen') || ($merging && !$source)) {
            $answer = array('error' => 'Refresh the report to see the current pairs.');
        } else {
            $answer = erics_site_quality_compete_detail($gen, (int) $text('a'), (int) $text('b'), $source);
        }
        if ($merging) {
            erics_site_quality_compete_write(!empty($answer['ok']) ? 'COMMIT' : 'ROLLBACK');
        }
        return $answer;
    } catch (Throwable $e) {
        if ($merging) {
            $wpdb->query('ROLLBACK');
        }
        return array('error' => 'The report could not be read or saved. Check the database and try again.');
    }
}
