<?php
// Destructive. Run with wp eval-file on a disposable clone after the ordinary search tests.
global $wpdb, $checks;
if (DB_NAME !== 'esq_review_020' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Use the disposable esq_review_020 database on loopback.');
}
$p = $wpdb->prefix . 'esq_';
$checks = 0;
function expect_pair($condition, $message)
{
    global $checks;
    $checks++;
    if (!$condition) {
        WP_CLI::error($message);
    }
}
erics_site_quality_compete_clear();
$wpdb->query("DELETE FROM {$p}plan");
$pages = $wpdb->get_results("SELECT pid,path FROM {$p}pages WHERE pid>0 AND path <> '/' ORDER BY pid LIMIT 8");
$a = (int) $pages[0]->pid;
$b = (int) $pages[1]->pid;
$origin = erics_site_quality_origin();
$latest = gmdate('Y-m-d', time() - 3*86400);
$yesterday = erics_site_quality_compete_date($latest, -1);
$mode = 'bad';
$requests = array();
$fake = function ($index, $query, $imp, $pos = 3) use ($origin, $pages) {
    return array('keys' => array($query, $origin . $pages[$index]->path), 'impressions' => $imp, 'clicks' => 2, 'position' => $pos);
};
add_filter('pre_http_request', function ($pre, $args, $url) use (&$mode, &$requests, &$latest, $yesterday, $fake) {
    if (strpos($url, '/searchAnalytics/query') === false) {
        return new WP_Error('blocked');
    }
    $body = json_decode($args['body'], true);
    $requests[] = $body;
    $rows = array();
    if ($body['dimensions'] === array('date')) {
        $rows[] = array('keys' => array($latest));
    } elseif ($mode === 'bad') {
        $rows = array(array('keys' => array('broken')));
    } elseif ($mode === 'quota') {
        return array('response' => array('code' => 429), 'body' => '{}');
    } elseif ($body['startDate'] === $latest) {
        $rows = array($fake(0,'one',80,4), $fake(1,'one',15), $fake(0,'two',10), $fake(1,'two',5),
            $fake(1,'unrelated',180), $fake(0,'one',80,4), $fake(0,'ignored',4), $fake(1,'ignored',4),
            $fake(2,'dominant',2000), $fake(3,'dominant',100), $fake(2,'rare',9), $fake(3,'rare',8));
        $other = $fake(1,'one',200);
        $other['keys'][1] .= '?campaign=abc';
        $rows[] = $other;
        $other['keys'][1] = 'https://elsewhere.example/path/';
        $rows[] = $other;
        foreach (range(2,7) as $i) {
            $rows[] = $fake($i,'many',110);
        }
    } elseif ($body['startDate'] === $yesterday) {
        $rows = array($fake(0,'one',20,9));
    }
    return array('response' => array('code' => 200), 'body' => wp_json_encode(array('rows' => $rows, 'responseAggregationType' => 'byPage')));
}, 10, 3);
erics_site_quality_google_save(array('access'=>'test','refresh'=>'test','expires'=>time()+3000,'property'=>home_url('/')));
expect_pair(erics_site_quality_compete_start(), 'start');
expect_pair((bool) wp_next_scheduled('erics_site_quality_compete'), 'scheduled');
erics_site_quality_compete_tick();
foreach (array('bad','quota') as $mode) {
    erics_site_quality_compete_tick();
    $s = erics_site_quality_compete_state();
    expect_pair($s['wait'] >= time()+895 && $s['offset'] === 0 && !$s['shown'], 'retry without advancing');
    $s['wait'] = 0;
    $wpdb->update($p.'scan', array('body'=>wp_json_encode($s)), array('id'=>1));
}
$mode = 'normal';
$seen = array();
for ($i = 0; $i < 60 && erics_site_quality_compete_tick(); $i++) {
    $s = erics_site_quality_compete_state();
    if ($s['shown']) {
        $seen[$s['shown']['days']] = 1;
    }
}
$s = erics_site_quality_compete_state();
expect_pair(array_keys($seen) === array(1,7,28), 'progressive publication');
expect_pair(count($requests) === 31 && $requests[1]['dataState'] === 'final' && $requests[1]['dimensions'] === array('query','page'), '28 days plus dates and retries');
$list = erics_site_quality_compete_list($s, '');
expect_pair(count($list['rows']) === 11, 'ten combinations plus one pair');
$row = end($list['rows']);
expect_pair((int)$row['a'] === $a && (int)$row['b'] === $b && (int)$row['priority'] === 20 && (int)$row['shared'] === 2, 'thresholds and correct ordering');
expect_pair((float)$row['ao'] === 96.5 && (float)$row['bo'] === 9.8, 'asymmetric overlap including low-volume impressions');
$gen = $s['shown']['gen'];
$request = array('do'=>'compete_detail', 'gen'=>$gen, 'key'=>$s['key'], 'a'=>$a, 'b'=>$b);
$input = function ($key) use (&$request) { return (string) ($request[$key] ?? ''); };
$detail = erics_site_quality_compete_request($input);
$request['key'] = 'expired';
expect_pair(isset(erics_site_quality_compete_request($input)['error']), 'cannot reuse detail after clearing and restarting scan');
$request['key'] = $s['key'];
expect_pair(count($detail['terms']) === 2 && (float)$detail['terms'][0]['ap'] === 5.0, 'weighted position and idempotent URL import');
expect_pair(isset(erics_site_quality_compete_detail($gen,$a,$b,999)['error']), 'invalid direction refused');
expect_pair(isset(erics_site_quality_compete_detail($gen,$b,$a,$b)['error']), 'invalid pair refused');
$wpdb->query("INSERT INTO {$p}out (uh) SELECT uh FROM {$p}pages WHERE pid=$b");
expect_pair(count(erics_site_quality_compete_list($s, '')['rows']) === 10 && isset(erics_site_quality_compete_detail($gen,$a,$b,$b)['error']), 'excluded after publication');
$wpdb->query("DELETE o FROM {$p}out o JOIN {$p}pages x ON o.uh=x.uh WHERE x.pid=$b");
update_post_meta($b, '_esq_noindex', 'own');
expect_pair(count(erics_site_quality_compete_list($s, '')['rows']) === 10, 'explicit noindex hidden from list');
delete_post_meta($b, '_esq_noindex', 'own');
expect_pair(count(erics_site_quality_compete_list($s, '')['rows']) === 11, 'page available again after reindex');
$request['do'] = 'compete_merge';
$request['source'] = $b;
expect_pair(!empty(erics_site_quality_compete_request($input)['ok']), 'merge plan');
$request['source'] = $a;
expect_pair(isset(erics_site_quality_compete_request($input)['error']), 'no reverse plan');
expect_pair((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}plan") === 1, 'single saved direction');
$request['source'] = $b;
expect_pair((int)$wpdb->get_var("SELECT target FROM {$p}plan WHERE pid=$b AND plan=2 AND done=0") === $a && !erics_site_quality_redirect_url($b), 'target saved, no redirect');
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/plan.php';
erics_site_quality_plan($wpdb, array(array($b,$pages[1]->path)), 'set', 1);
expect_pair((int)$wpdb->get_var("SELECT target FROM {$p}plan WHERE pid=$b AND plan=1") === 0, 'editing plan resets target');
$count = count($requests);
$latest = erics_site_quality_compete_date($latest, 1);
$s['wait'] = 0;
$wpdb->update($p.'scan', array('body'=>wp_json_encode($s)), array('id'=>1));
wp_unschedule_hook('erics_site_quality_compete');
do_action('erics_site_quality_compete');
expect_pair((bool) wp_next_scheduled('erics_site_quality_compete') && erics_site_quality_google_background() === 0, 'worker reschedules and restores token policy');
expect_pair(count($requests) === $count+2 && erics_site_quality_compete_state()['shown']['end'] === $latest, 'refresh only missing day');
expect_pair((int)$wpdb->get_var("SELECT COUNT(DISTINCT gen) FROM {$p}shortlist") === 1, 'old evidence gone');
expect_pair(isset(erics_site_quality_compete_request($input)['error']), 'cannot merge using previous generation');
$before = erics_site_quality_compete_state();
$before['wait'] = 0;
$wpdb->update($p.'scan', array('body'=>wp_json_encode($before)), array('id'=>1));
$latest = erics_site_quality_compete_date($latest,1);
erics_site_quality_compete_tick();
$checkpoint = erics_site_quality_compete_state();
$abort = function ($sql) use ($p) {
    if (strpos($sql, 'UPDATE '.$p.'scan SET body') === 0) {
        throw new RuntimeException('Abort after import');
    }
    return $sql;
};
add_filter('query', $abort);
try {
    erics_site_quality_compete_tick();
} catch (RuntimeException $expected) {
    expect_pair($expected->getMessage() === 'Abort after import', 'injected failure');
}
remove_filter('query', $abort);
expect_pair(erics_site_quality_compete_state() === $checkpoint &&
    !$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}query_pages WHERE day=%s", $latest)), 'import and checkpoint roll back together');
erics_site_quality_google_disconnect();
expect_pair(!wp_next_scheduled('erics_site_quality_compete') && !erics_site_quality_compete_state(), 'unscheduled on disconnect');
foreach (array('queries','query_pages','query_totals','shortlist','competing') as $table) {
    expect_pair(!(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}{$table}"), 'cleared '.$table);
}
echo "ok: $checks checks\n";
