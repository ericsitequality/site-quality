<?php
// Disposable local database and mocked Google responses only.
global $wpdb;
if (DB_NAME !== 'esq_review_023' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Disposable database required');
}
$p = $wpdb->prefix . 'esq_';
$checks = 0;
$check = function ($ok, $what) use (&$checks, $wpdb) {
    $checks++;
    if (!$ok) WP_CLI::error($what . ' ' . $wpdb->last_error);
};
$write = 'erics_site_quality_compete_write';
erics_site_quality_coverage_clear();
$write("DELETE FROM {$p}search");
$write("INSERT INTO {$p}search(ph,path,clicks,impr,idx,checked) VALUES(UNHEX(MD5('/known/')),'/known/',21,30,1,UTC_TIMESTAMP())");
update_option('erics_site_quality_search',array('period'=>'7','fetched'=>time()-86400,'start'=>'2026-02-01','end'=>'2026-02-07'),false);
$g = array('access'=>'test','refresh'=>'test','expires'=>time()+3500,'property'=>home_url('/'));
erics_site_quality_google_save($g);
$end = erics_site_quality_coverage_dates('7',false)[1][1];
$requests = array();
$fail = true;
$origin = erics_site_quality_origin();
add_filter('pre_http_request', function ($pre,$args,$url) use (&$requests,&$fail,$end,$origin) {
    if (strpos($url,'/searchAnalytics/query')===false) return new WP_Error('blocked');
    $b = json_decode($args['body'],true);
    if ($b['rowLimit']===25000) {
        $sample = array('keys'=>array($origin.'/sample/'),'clicks'=>2,'impressions'=>9,'position'=>2);
        return array('response'=>array('code'=>200),'body'=>wp_json_encode(array('rows'=>array_fill(0,25000,$sample))));
    }
    if ($b['dimensions']!==array('page') || $b['startDate']!==$b['endDate'] || $b['rowLimit']!==5000 || $b['dataState']!=='final') {
        throw new RuntimeException('Unexpected request');
    }
    $age = (int) round((strtotime($end) - strtotime($b['startDate']))/86400);
    $off = $b['startRow'];
    $requests[] = "$age/$off";
    if ($fail && $off===5000) {
        $fail = false;
        return array('response'=>array('code'=>429),'body'=>'{}');
    }
    $n = $age===0 ? 50000 : ($age<=4 ? 40000 : 2);
    $rows = array();
    for ($i=$off; $i<min($off+5000,$n); $i++) {
        $path = "/large-$age-$i/";
        if ($i===0 || ($age===0 && $i===5000)) $path='/known/';
        if ($i===1) $path='/known/?alias=1';
        $rows[] = array('keys'=>array($origin.$path),'clicks'=>1,'impressions'=>$i===1 ? 30 : 10,'position'=>$i===1 ? 5 : 1);
    }
    return array('response'=>array('code'=>200),'body'=>wp_json_encode(array('rows'=>$rows,'responseAggregationType'=>'byPage')));
},10,3);
$start = microtime(true);
$known = function () use ($wpdb,$p) {
    return array_map('intval',$wpdb->get_row("SELECT clicks,impr,idx,rc,ri,pos,yc,yi FROM {$p}search WHERE ph=UNHEX(MD5('/known/'))",ARRAY_N));
};
$work = erics_site_quality_coverage_slice($g,'7',false,30);
$check(($work['error']??'')==='esq_google_429','quota signal');
$check(erics_site_quality_coverage_state()['offset']===5000 && $known()[0]===21,'old report stays visible');
$check((bool)get_transient('erics_site_quality_analytics_pause'),'backoff');
delete_transient('erics_site_quality_analytics_pause');
$run = function ($key,$year) use ($g,$check) {
    for ($i=0; $i<160; $i++) {
        $work=erics_site_quality_coverage_slice($g,$key,$year,20);
        if (!empty($work['error'])) WP_CLI::error($work['error']);
        if ($work['changed']) break;
    }
    $check($work['changed'], 'eventual publication');
};
$run('7',false);
$check(array_slice($requests,0,3)===array('0/0','0/5000','0/5000'),'resume exact failed offset');
$check($known()===array(14,280,1,0,0,0,0,0),'aliases added, exact URL deduplicated, inspection preserved');
$state = erics_site_quality_search_state();
$check($state['limited']===1 && $state['pages']===209990,'more than 200k paths, one capped day');
$check(count(erics_site_quality_coverage_state()['days'])===7,'all seven days cached');
$check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}gsc_inbox")===0,'staging empty');
printf("210004 input rows, %d paths in %.2fs, %.1f MiB PHP peak\n",$state['pages'],microtime(true)-$start,memory_get_peak_usage(true)/1048576);
$n=count($requests);
$run('7',true);
$check(count($requests)-$n===358,'year shares cached dates');
$check($known()===array(14,280,1,182,3640,40,730,14600),'365 days, annual and 91-day totals, weighted position');
$check(erics_site_quality_search_state()['year_limited']===1,'annual cap tracked');
$days = erics_site_quality_coverage_state()['days'];
$range = array(erics_site_quality_compete_date($end,-27),$end);
$check(erics_site_quality_coverage_clicks($days,$range,array('/known/','/known/'))===56,'28 day planned clicks without a full-site call');
$check(erics_site_quality_coverage_clicks($days,$range,array('/known/','/absent/'))===null,'missing source stays unknown');
$check(erics_site_quality_coverage_clicks(array(),$range,array('/known/'))===false,'unfinished ranges wait');
$n=count($requests);
$run('28',false);
$check(count($requests)===$n && $known()[0]===56,'different date ranges served from cache');
$run('7',false);
$check(count($requests)===$n && $known()[0]===14,'rolling subtraction');
// Exercise the real worker on a large inventory. A new period must reuse cached dates.
if (erics_site_quality_large_search($wpdb)) {
    delete_option('erics_site_quality_range');
    update_option('erics_site_quality_period',28,false);
    for ($i=0;$i<5;$i++) {
        $work=erics_site_quality_search_work(10);
        if ($work['changed']) break;
    }
    $check($work['changed'] && erics_site_quality_search_fresh('28') && count($requests)===$n,'real worker uses cached days');
    $check(erics_site_quality_google_status()['limited']===1,'limit visible in status');
    $check(erics_site_quality_google_status()['daily']===true,'daily mode visible');
}
$state = erics_site_quality_coverage_state();
$before = $state;
erics_site_quality_coverage_trim($state,$end);
$check(!isset($state['days'][$end]) && !isset($state['windows'][1][$end]) && !isset($state['windows'][2][$end]),'retention removes date from every bucket');
try {
    erics_site_quality_coverage_begin($before);
    $check(false,'stale cursor was accepted');
} catch (RuntimeException $e) {
    $wpdb->query('ROLLBACK');
    $check(true,'stale cursor rejected');
}
$paths=$wpdb->get_col("SELECT path FROM {$p}pages ORDER BY path LIMIT 10");
foreach (array_slice($paths,0,2) as $i=>$path) {
    $write($wpdb->prepare("INSERT INTO {$p}search(ph,path,impr,checked) VALUES(UNHEX(MD5(%s)),%s,%d,DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY))
        ON DUPLICATE KEY UPDATE checked=VALUES(checked),impr=VALUES(impr)",$path,$path,$i?1:100000,$i?40:90));
}
$queue=erics_site_quality_inspection_queue($wpdb,1800);
$check($queue[4]===$paths[0] && $queue[9]===$paths[1] && $queue[0]!==$paths[0],'overdue pages get turns, oldest first');
$switch = erics_site_quality_search_ask($g,$range[0],$range[1]);
$check(is_wp_error($switch) && $switch->get_error_code()==='esq_google_daily' && !empty(erics_site_quality_search_state()['large_property']),'full small-site response switches future imports');
erics_site_quality_google_disconnect();
foreach (array('state','inbox','roll','daily') as $suffix) {
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}gsc_{$suffix}")===0,'cleared '.$suffix);
}
echo "ok: $checks coverage checks\n";
