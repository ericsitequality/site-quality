<?php
// Destructive. Only run with wp eval-file on a fresh disposable copy with /%postname%/.
global $wpdb;
if (DB_NAME !== 'esq_urlcase023' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Requires a disposable esq_urlcase023 on loopback.');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/search.php';
$p = $wpdb->prefix . 'esq_';
$origin = erics_site_quality_origin();
$lower = '/%c2%a7-15-test/';
$upper = '/%C2%A7-15-test/';
$literal = '/§-15-test/';
$checks = 0;
$check = function ($ok, $message) use (&$checks, $wpdb) {
    $checks++;
    if (!$ok) WP_CLI::error($message . ' ' . $wpdb->last_error);
};
$id = (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_name=%s", trim($lower, '/')));
if (!$id) {
    $id = wp_insert_post(array('post_name'=>trim($lower,'/'), 'post_title'=>'§ 15 test',
        'post_content'=>str_repeat('hello ',400), 'post_date'=>'2025-01-15 12:00:00', 'post_status'=>'publish'));
}
$check(get_permalink($id) === $origin . $lower, 'WordPress escaped permalink');
$build = function () use ($check) {
    $i = 0;
    do { $state = erics_site_quality_refresh(10, $i++ === 0); } while ($state['phase'] !== 'done' && $i < 10);
    $check($state['phase'] === 'done', 'Summary built');
};
$g = array('access'=>'test', 'refresh'=>'test', 'expires'=>time()+3000, 'property'=>$origin.'/');
erics_site_quality_google_save($g);
erics_site_quality_coverage_clear();
erics_site_quality_compete_clear();
$wpdb->query("DELETE FROM {$p}search");
$build();
$only = function () use ($wpdb, $p, $id) { $wpdb->query("DELETE FROM {$p}pages WHERE pid<>$id"); };
$only();
$check(erics_site_quality_search_forms($lower) === array($lower, $upper, $literal), 'Three equivalent spellings');
$check(erics_site_quality_search_aliases(array('/%C2%a7-15-test/', $literal)) === array('/%C2%a7-15-test/'=>$lower, $literal=>$lower), 'Mixed escape case');
$check(!erics_site_quality_search_aliases(array($literal), array($upper, $lower)), 'No ambiguous match');
$check(!erics_site_quality_search_aliases(array($upper), array($upper, $lower)), 'Exact wins');
$check(!erics_site_quality_search_aliases(array('/§-15-Test/')), 'Ordinary letters keep case');
$check(!erics_site_quality_search_aliases(array('/%25c2%25a7-15-test/')), 'No double decoding');
$check(erics_site_quality_search_path('https://elsewhere.invalid' . $upper) === null, 'Different domain ignored');
foreach (array('/A%2FB/'=>'/A/B/', '/a%3Fb/'=>'/a?b/', '/a%23/'=>'/a#/', '/a+b/'=>'/a b/', '/a%20b/'=>'/a+b/') as $encoded=>$bad) {
    $check(!in_array($bad, erics_site_quality_search_forms($encoded), true), 'Separate paths ' . $encoded);
}
foreach (array('/café/', '/日本語/', '/über/', '/الصفحة/', '/раздел/') as $example) {
    $wp = '/' . strtolower(rawurlencode(trim($example, '/'))) . '/';
    $check((erics_site_quality_search_aliases(array($example), array($wp))[$example] ?? null) === $wp, 'UTF-8 ' . $example);
}
$rows = array();
foreach (array($upper=>array(17,250,4), $literal=>array(2,20,1), $lower=>array(1,30,6)) as $path=>$m) {
    $rows[] = array('keys'=>array($origin.$path), 'clicks'=>$m[0], 'impressions'=>$m[1], 'position'=>$m[2]);
}
$calls = $answers = array();
$pattern = '';
add_filter('pre_http_request', function ($pre, $args, $url) use (&$calls, &$answers, &$pattern, &$rows, $origin) {
    $b = json_decode($args['body'] ?? '', true);
    $code = 200;
    if (isset($b['inspectionUrl'])) {
        $calls[] = substr($b['inspectionUrl'], strlen($origin));
        $answer = array_shift($answers);
        if (!$answer) WP_CLI::error('Unexpected inspection');
        if (is_int($answer)) $code = $answer;
        $reply = array('inspectionResult'=>array('indexStatusResult'=>$answer));
    } elseif (isset($b['dimensions'])) {
        $pattern = $b['dimensionFilterGroups'][0]['filters'][0]['expression'] ?? '';
        $reply = array('responseAggregationType'=>'byPage','rows'=>$rows);
    } else {
        return new WP_Error('blocked');
    }
    return array('response'=>array('code'=>$code), 'body'=>wp_json_encode($reply));
}, 10, 3);
$day = '2026-01-15';
$report = erics_site_quality_search_ask($g, $day, $day);
$check($report === array($lower=>array(20,300,1200.0)), 'Selected period and weighted position');
$check(erics_site_quality_search_fetch('28') === 1 && erics_site_quality_search_fetch_year() === 1, 'One URL in both reports');
$check(erics_site_quality_edit_clicks($g, array($day,$day), array($id=>$lower)) === array($lower=>20), 'Article edit comparisons');
foreach ($rows as $row) {
    $check(preg_match('~'.$pattern.'~', $row['keys'][0]) === 1, 'Google filter permits returned spelling');
}
$batch = array();
foreach ($rows as $row) {
    array_unshift($row['keys'], 'example query');
    $batch[] = $row;
}
erics_site_quality_compete_import($day, $batch);
$check((int)$wpdb->get_var("SELECT SUM(clicks) FROM {$p}query_pages WHERE pid=$id") === 20, 'Keyword report');
$state = erics_site_quality_coverage_state();
$rows[] = $rows[0];
$check(erics_site_quality_coverage_read($g, $state, $day) === true, 'Daily import');
$check($wpdb->get_var("SELECT CONCAT(clicks,'/',impr) FROM {$p}gsc_daily WHERE ph=UNHEX('" . md5($lower) . "')") === '20/300', 'Daily import de-duplicates replayed URL');
$pass = array('verdict'=>'PASS', 'coverageState'=>'Submitted and indexed');
$unknown = array('verdict'=>'NEUTRAL', 'coverageState'=>'URL is unknown to Google');
$test = function ($mock, $expected, $idx, $remaining=1800) use (&$answers, &$calls, $check, $wpdb, $p, $only) {
    $only();
    $answers = $mock;
    $calls = array();
    delete_transient('erics_site_quality_inspect_pause');
    delete_option('erics_site_quality_inspected');
    erics_site_quality_inspect_budget(1800-$remaining);
    $wpdb->query("UPDATE {$p}search SET checked='2020-01-01', idx=1, retry_at=0");
    erics_site_quality_inspect_some(3, $changed);
    $check($calls === $expected, 'Inspection count and order ' . wp_json_encode($calls));
    $check((int)$wpdb->get_var("SELECT idx FROM {$p}search") === $idx && ($changed === !in_array(429,$mock,true) && $remaining > 1 || !$changed && $remaining === 1), 'Index verdict and error preservation');
    $check(erics_site_quality_inspect_budget() === (in_array(429,$mock,true) ? 0 : $remaining-count($expected)), 'Quota');
};
$test(array($pass), array($lower), 1);
$test(array($unknown,$pass), array($lower,$upper), 1);
$test(array($unknown,$unknown,$pass), array($lower,$upper,$literal), 1);
$build();
$row = $wpdb->get_row("SELECT idx,clicks,impr,why,signs FROM {$p}pages WHERE pid=$id");
$check((int)$row->idx===1 && (int)$row->clicks===20 && (int)$row->impr===300 && !((int)$row->signs & 1), 'Dashboard shows indexed with traffic');
$test(array($unknown,$unknown,$unknown), array($lower,$upper,$literal), 2);
$test(array(array('verdict'=>'NEUTRAL','coverageState'=>'Crawled - currently not indexed','lastCrawlTime'=>'2026-01-15T00:00:00Z')), array($lower), 2);
$test(array(array('verdict'=>'FAIL','indexingState'=>'BLOCKED_BY_META_TAG')), array($lower), 2);
$test(array($unknown+array('robotsTxtState'=>'DISALLOWED')), array($lower), 2);
$test(array($unknown,429), array($lower,$upper), 1);
$test(array($unknown), array($lower), 1, 1);
echo "Encoded URL checks passed: $checks\n";
