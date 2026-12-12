<?php
/** Server-side list. Sort and count narrow rows, then load detail fields for the current page only. */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_paged($wpdb)
{
    return (bool) $wpdb->get_var("SELECT 1 FROM {$wpdb->prefix}esq_pages LIMIT 2000,1");
}

function erics_site_quality_page_keys($keys)
{
    $hex = array_filter($keys, static function ($key) {
        return preg_match('/^[0-9a-f]{32}$/iD', $key);
    });
    return $hex ? "UNHEX('" . implode("'),UNHEX('", $hex) . "')" : 'NULL';
}

// Reuse only the unfiltered totals. A new build or an exclusion invalidates them.
function erics_site_quality_page_counts($wpdb, $g, $about)
{
    $cache = 'erics_site_quality_page_counts' . $g;
    $stamp = array($about['built'], $about['num'], $about['period'], get_option('erics_site_quality_list_revision', ''));
    $saved = get_transient($cache);
    if ($saved && $saved['stamp'] === $stamp) {
        return $saved['counts'];
    }
    $c = array_fill_keys(array('all','out','low','fair','good','nev','dor','scored','r1','r2','r3','r4','r5'), 0);
    $c['reported'] = $c['inspected'] = 0;
    $c['coverage'] = array();
    $levels = array('nev','low','good','fair','dor');
    $groups = $wpdb->get_results("SELECT p.{$g}cls AS level_id, p.{$g}why AS reason_id,
        IF(p.{$g}why=5,COALESCE(p.cov,0),0) AS phrase, o.uh IS NOT NULL AS excluded,
        COUNT(*) AS n, COUNT(p.{$g}score) AS scored, SUM(p.impr>0) AS reported, COUNT(p.idx) AS inspected
        FROM {$wpdb->prefix}esq_pages p LEFT JOIN {$wpdb->prefix}esq_out o ON p.uh=o.uh
        GROUP BY level_id, reason_id, phrase, excluded", ARRAY_A);
    if ($wpdb->last_error) {
        return null;
    }
    foreach ($groups as $row) {
        $n = (int) $row['n'];
        if ($row['excluded']) {
            $c['out'] += $n;
            continue;
        }
        $c['all'] += $n;
        $c['reported'] += (int) $row['reported'];
        $c['inspected'] += (int) $row['inspected'];
        $c['scored'] += (int) $row['scored'];
        $c[$levels[$row['level_id']] ?? 'nev'] += $n;
        if ($row['reason_id'] > 0) {
            $c['r' . $row['reason_id']] += $n;
        }
        if ((int) $row['reason_id'] === 5) {
            $c['coverage'][$row['phrase']] = ($c['coverage'][$row['phrase']] ?? 0) + $n;
        }
    }
    set_transient($cache, array('stamp' => $stamp, 'counts' => $c), 300);
    return $c;
}

// Mirror the labels in list.js, including the status of an unscored page.
function erics_site_quality_status_order($g, $dir)
{
    $why = "p.{$g}why";
    $bits = "p.{$g}signs";
    $visits = $g ? 'p.google' : 'p.visits';
    $timed = array();
    for ($i = 1; $i <= 6; $i++) {
        $timed[] = "CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(p.{$g}det,',',$i),',',-1) AS UNSIGNED)";
    }
    $total = '(' . implode('+', $timed) . ')';
    $limit = (int) erics_site_quality_rules()['min_visits'];
    $labels = array(1=>'Not indexed', 2=>'Readers leave fast', 32=>'Thin',
        4=>'No Google visits', 8=>'Never shown by Google', 16=>'Lost its Google visits');
    $parts = array();
    foreach ($labels as $flag => $label) {
        $parts[] = "IF($bits & $flag,'$label',NULL)";
    }
    $all = 'CONCAT_WS(\', \',' . implode(',', $parts) . ')';
    $said = erics_site_quality_build_state()['said'] ?? array('');
    $phrase = "ELT(1+p.cov,'" . implode("','", array_map('esc_sql', $said ?: array(''))) . "')";
    $words = "CASE WHEN $why=0 THEN IF(p.{$g}cls=0 AND $visits>0 AND $total>0,
        CONCAT('Gathering visitor data ', LEAST($total,$limit),'/$limit'),NULL)
        WHEN BIT_COUNT($bits)>1 THEN $all
        WHEN $why=5 THEN COALESCE(NULLIF($phrase,''),'Not indexed')
        WHEN $bits>0 THEN $all ELSE ELT($why,'No Google visits','Readers leave fast','','Thin') END";
    return "($words) IS NULL, LOWER($words) $dir";
}

function erics_site_quality_page_sql($wpdb, $q, $g, $tab)
{
    $cls = "p.{$g}cls";
    $why = "p.{$g}why";
    $bits = "p.{$g}signs";
    $score = "p.{$g}score";
    $fields = array(
        'address' => 'p.path', 'title' => 't.post_title', 'google' => 'p.google', 'visits' => 'p.visits',
        'time' => "p.{$g}med", 'score' => $score, 'quick' => "p.{$g}quick", 'went' => "p.{$g}went",
        'end' => "p.{$g}fin", 'words' => 'p.words', 'indexed' => 'p.idx', 'impressions' => 'p.impr',
        'clicks' => 'p.clicks', 'clicks3' => 'p.rclicks', 'clicks12' => 'p.yclicks', 'impr12' => 'p.yimpr',
        'place' => 'p.pos', 'published' => 'DATE(p.pub)+0', 'changed' => 'DATE(p.modified)+0',
        'read' => 'DATE(p.crawled)+0', 'done' => "DATE(DATE_ADD('1970-01-01', INTERVAL NULLIF(pl.done,0) SECOND))+0", 'before' => "IF(pl.done,pl.{$g}was,NULL)",
        'impact' => "(p.google * (100 - $score))", 'note' => 'pl.note',
        'plan' => "ELT(pl.plan,'Update','Merge','Redirect','Remove','Keep','Note')",
    );
    $from = "{$wpdb->prefix}esq_pages p";
    $where = array();
    $sort = is_string($q['sort'] ?? null) ? $q['sort'] : 'visits';
    $desc = ($q['order'] ?? '') !== 'asc';
    $dir = $desc ? 'DESC' : 'ASC';
    $levels = array('nev','low','good','fair','dor');
    $level = array_search($tab, $levels, true);
    $plan = in_array($sort, array('plan','done','before','note'), true);
    $title = false;
    $search = is_string($q['q'] ?? null) ? trim(substr($q['q'], 0, 800)) : '';
    if ($tab === 'target') {
        $where[] = 'p.pid > 0';
        $title = $search !== '';
        $omit = array_map('intval', array_slice((array) ($q['omit'] ?? array()), 0, 200));
        if ($omit) {
            $where[] = 'p.pid NOT IN (' . implode(',', $omit) . ')';
        }
    } else {
        $from .= " LEFT JOIN {$wpdb->prefix}esq_out o ON o.uh=p.uh";
        $where[] = $tab === 'out' ? 'o.uh IS NOT NULL' : 'o.uh IS NULL';
        if ($level !== false) {
            $where[] = "$cls = $level";
        } elseif (preg_match('/^r([1-5])$/D', $tab, $m)) {
            $where[] = "$why = " . (int) $m[1];
        }
    }
    if ($search !== '') {
        $like = $wpdb->prepare(' LIKE %s', '%' . $wpdb->esc_like($search) . '%');
        $where[] = $title ? "(p.path$like OR t.post_title$like)" : "p.path$like";
    }
    foreach (array_slice((array) ($q['filters'] ?? array()), 0, 12) as $f) {
        if (!is_array($f) || !is_string($f[0] ?? null) || !isset($fields[$f[0]], $f[1], $f[2]) || !is_string($f[1])) {
            continue;
        }
        $field = $fields[$f[0]];
        $plan = $plan || strpos($field, 'pl.') !== false;
        $title = $title || $f[0] === 'title';
        if (in_array($f[0], array('title','address','note','plan'), true) && is_string($f[2])) {
            $op = $f[1] === 'not' ? 'NOT LIKE' : 'LIKE';
            $where[] = $wpdb->prepare("($field <> '' AND $field $op %s)", '%' . $wpdb->esc_like($f[2]) . '%');
        } elseif (is_numeric($f[2]) && is_numeric($f[3] ?? null)) {
            $op = array('lt' => '<', 'gt' => '>', 'eq' => '=')[$f[1]] ?? '=';
            $where[] = $wpdb->prepare("($field) $op %f", (float) ($op === '>' ? $f[3] : $f[2]));
        }
    }
    if ($title) {
        $from .= " LEFT JOIN {$wpdb->posts} t ON t.ID=p.pid";
    }
    if ($plan) {
        $from .= " LEFT JOIN {$wpdb->prefix}esq_plan pl ON pl.uh=p.uh";
    }
    if ($sort === 'quality') {
        $strength = "10*IF($bits,BIT_COUNT($bits),$why>0)+CASE $why WHEN 5 THEN 4 WHEN 2 THEN 3 WHEN 1 THEN 2 WHEN 4 THEN 1 ELSE 0 END";
        $order = "CASE $cls WHEN 0 THEN 2 WHEN 4 THEN 1 ELSE 0 END, FIELD($cls,1,3,2) $dir,
            IF($cls=1,$strength,0) " . ($desc ? 'ASC' : 'DESC');
    } elseif ($sort === 'reason') {
        $order = erics_site_quality_status_order($g, $dir);
    } elseif ($sort === 'address') {
        $order = "BINARY p.path $dir";
    } else {
        $field = $sort === 'plan' ? 'pl.plan' : ($fields[$sort] ?? 'p.visits');
        $order = "($field) IS NULL, ($field) $dir";
    }
    return array($from . ' WHERE ' . implode(' AND ', $where), $order . ', BINARY p.path, p.uh');
}

function erics_site_quality_page($wpdb, array $q)
{
    $g = !empty($q['google']) ? 'g' : '';
    $tab = is_string($q['tab'] ?? null) ? $q['tab'] : 'all';
    $pages = erics_site_quality_pages_table($wpdb);
    $plan = $wpdb->prefix . 'esq_plan';
    $export = !empty($q['export']);
    $size = $export ? 2000 : 100;
    $revision = (string) get_option('erics_site_quality_list_revision', '');
    $page = max(1, (int) ($q['page'] ?? 1));
    $after = '';
    $special = $tab === 'mg' || $tab === 'plan';
    if ($special) {
        // These work queues include detached posts and their before/after comparisons. Only
        // on an explicit visit, load that queue so its existing comparison tools stay local.
        $about = erics_site_quality_data_about($wpdb, $tab === 'plan' ? null : array());
        if ($tab === 'plan') {
            $keys = $wpdb->get_col("SELECT HEX(p.uh) FROM $plan pl JOIN $pages p ON p.uh=pl.uh");
        } else {
            $ids = array_map('intval', array_column($about['changed'], 0));
            $keys = $ids ? $wpdb->get_col("SELECT HEX(uh) FROM $pages WHERE pid IN (" . implode(',', $ids) . ')') : array();
        }
        $rows = array();
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach (erics_site_quality_data_part($wpdb, $after, $chunk) as $row) {
                $rows[] = $row;
            }
        }
        $ids = array_merge(array_column($rows, 16), array_column($about['plans'], 0), array_column($about['changed'], 0));
        $about['titles'] = $ids ? $wpdb->get_results("SELECT ID, post_title FROM {$wpdb->posts} WHERE ID IN (" .
            implode(',', array_map('intval', $ids)) . ')', ARRAY_N) : array();
    } else {
        list($source, $order) = erics_site_quality_page_sql($wpdb, $q, $g, $tab);
        if ($tab === 'target') {
            $matches = $wpdb->get_results("SELECT p.pid,p.path FROM $source ORDER BY $order LIMIT 6", ARRAY_N);
            return array('matches' => $matches);
        }
        $total = $wpdb->get_var("SELECT COUNT(*) FROM $source");
        if ($total === null) {
            return array('error' => 'count');
        }
        $total = (int) $total;
        $page = min($page, max(1, (int) ceil($total / $size)));
        $offset = ($page - 1) * $size;
        $keys = $wpdb->get_col("SELECT HEX(p.uh) FROM $source ORDER BY $order LIMIT $offset,$size");
        if ($wpdb->last_error) {
            return array('error' => 'select');
        }
        $rows = erics_site_quality_data_part($wpdb, $after, $keys);
        if (count($rows) !== count($keys)) {
            return array('error' => 'changed');
        }
        if ($export) {
            $state = erics_site_quality_build_state();
            return array('rows' => $rows, 'about' => array('page' => compact('page','offset','size','total'),
                'revision' => $revision, 'built' => (int) ($state['built'] ?? 0),
                'num' => ($state['phase'] ?? '') === 'done' ? (int) ($state['num'] ?? 0) : 0));
        }
        $about = erics_site_quality_data_about($wpdb, $keys, array_column($rows, 16));
        $about['revision'] = $revision;
        $ids = array_filter(array_column($rows, 16));
        $about['titles'] = $ids ? $wpdb->get_results("SELECT ID, post_title FROM {$wpdb->posts} WHERE ID IN (" .
            implode(',', array_map('intval', $ids)) . ')', ARRAY_N) : array();
        $about['page'] = compact('page','offset','size','total');
    }
    $counts = erics_site_quality_page_counts($wpdb, $g, $about);
    if (!$counts) {
        return array('error' => 'summary');
    }
    $counts['plan'] = $tab === 'plan' ? count($rows) + count($about['plans']) : (int) $wpdb->get_var("SELECT COUNT(*) FROM $plan");
    $counts['mg'] = $tab === 'mg' ? count($about['changed']) : (int) $wpdb->get_var(
        "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_esq_path','_esq_to','_esq_noindex')");
    $about['counts'] = $counts;
    return compact('about','rows');
}
