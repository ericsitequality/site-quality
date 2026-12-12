<?php
// Destructive integration suite, only for the disposable local 0.22 database.
global $wpdb, $storage_checks;
if (DB_NAME !== 'esq_review_022' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Requires a disposable esq_review_022 database on loopback');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/timeline.php';
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
$storage_checks = 0;
function storage_expect($test, $name)
{
    global $storage_checks;
    $storage_checks++;
    if (!$test) {
        WP_CLI::error($name);
    }
}
function storage_date($age)
{
    return gmdate('Y-m-d', time() - $age * DAY_IN_SECONDS);
}
function storage_build($force, $site = false)
{
    $state = erics_site_quality_build_state();
    $state['built'] = 1;
    if ($site) {
        $state['site_to'] = '';
    }
    update_option('erics_site_quality_build', $state, false);
    for ($i=0; $i<50; $i++) {
        $state = erics_site_quality_refresh(5, !$i && $force);
        if (!empty($state['halt'])) {
            WP_CLI::error('refresh failed');
        }
        if ($state['phase']==='done') {
            return $state;
        }
    }
    WP_CLI::error('refresh stalled');
}
$p=$wpdb->prefix.'esq_';
$wpdb->query("DELETE FROM {$p}daily");
$wpdb->query("DELETE FROM {$p}history");
$wpdb->query("DELETE FROM {$p}base");
$wpdb->query("DELETE FROM {$p}sums");
delete_option('erics_site_quality_storage');
delete_option('erics_site_quality_restore');
delete_option('erics_site_quality_pruned');
delete_option('erics_site_quality_range');
wp_unschedule_hook('erics_site_quality_maintain');
wp_clear_scheduled_hook('erics_site_quality_hourly');
wp_schedule_event(time()+3600,'hourly','erics_site_quality_hourly');
update_option('erics_site_quality_period',28);
$pid=(int) $wpdb->get_var("SELECT pid FROM {$p}pages WHERE pid>0 AND kind='post' ORDER BY pid LIMIT 1");
$key=md5('p:'.$pid);
$path=erics_site_quality_post_path($pid);
$wpdb->query($wpdb->prepare("REPLACE INTO {$p}urls(uh,pid,path,first_day,seen_at) VALUES(UNHEX(%s),%d,%s,%s,%d)",$key,$pid,$path,storage_date(370),time()));
$fields=implode(',',array_merge(array('day','uh','src','bin','n'), erics_site_quality_sparse_fields()));
foreach (array(370,120,117,100,91,90,89,28,27,20,6,4,2,1,0) as $age) {
    $day=storage_date($age);
    foreach (array(1,3) as $source) {
        $who=$source===1 ? 1:2;
        $wpdb->query("INSERT INTO {$p}daily (day,uh,src,bin,n,secs,t0,t4,t10,d0,d3,d4,u0,u4,u10,k,k0,k4)
            VALUES ('$day',UNHEX('$key'),$source,$who,13,585,8,3,2,3,3,7,16,69,500,3,2,1)");
    }
    $wpdb->query("INSERT INTO {$p}daily (day,uh,src,bin,n) VALUES ('$day',UNHEX('".ERICS_SITE_QUALITY_BOTS_KEY."'),2,3,23)");
}
$wpdb->query("UPDATE {$p}daily SET u14=4294967295,k6=1000000 WHERE day='".storage_date(370)."' AND src=1");
$raw=function () use ($wpdb,$p,$fields) {
    return $wpdb->get_results("SELECT $fields FROM {$p}daily ORDER BY day,uh,src,bin",ARRAY_A);
};
$all=$raw();
storage_expect(count($all)===45 && erics_site_quality_storage_compatible($wpdb),'storage schema');
$read=function () use ($wpdb,$key,$path,$pid,$p) {
    $span=storage_date(130).':'.storage_date(85);
    $live=erics_site_quality_live($wpdb,0,$span);
    return array(
        'first'=>erics_site_quality_first_day($wpdb,true),
        'timeline'=>erics_site_quality_timeline($wpdb,$pid,$path,$span),
        'activity'=>erics_site_quality_edit_history($wpdb,$pid),
        'live'=>array_values(array_filter($live['pages'],function ($r) use($pid) {return (int)$r[0]===$pid;})),
        'results'=>erics_site_quality_result_local($wpdb,array($key),array(storage_date(121),storage_date(87)),storage_date(370)),
        'bots'=>erics_site_quality_bots_daily($wpdb,storage_date(120),121),
        'pages'=>erics_site_quality_pages($wpdb,390),
    );
};
$summary=function () use ($wpdb,$p,$key) {
    return $wpdb->get_row("SELECT visits,google,med,quick,fin,det,gmed,gquick,gfin,gdet,score,gscore,signs,gsigns
        FROM {$p}pages WHERE uh=UNHEX('$key')",ARRAY_A);
};
$expected=$read();
storage_expect($expected['results']['all']['visits']===156 && count($expected['pages'])>0 && $expected['live'] && $expected['timeline'],'reference reports populated');
update_option('erics_site_quality_range',storage_date(130).':'.storage_date(85));
$build=storage_build(true,true);
$expectedPage=$summary();
storage_expect($expectedPage['visits']==156 && $build['site']['all']['v'],'reference summary');
storage_expect(erics_site_quality_storage_move($wpdb,4)===4,'partial move inside a day');
storage_expect($read()===$expected,'all reports equal during partial move');
$fail=function ($q) use ($p) {
    if (strpos($q,"DELETE FROM {$p}daily WHERE day <")===0) {
        throw new RuntimeException('test interruption');
    }
    return $q;
};
add_filter('query',$fail);
try {
    erics_site_quality_storage_move($wpdb,6);
    storage_expect(false,'failure should interrupt move');
} catch (RuntimeException $ex) {
    storage_expect($ex->getMessage()==='test interruption','interrupted after insert');
}
remove_filter('query',$fail);
storage_expect($read()===$expected && count($raw())===41,'interruption rolled back without duplicating visits');
$wpdb->query("INSERT INTO {$p}history(day,uh,src,bin,n) SELECT day,uh,src,bin,n FROM {$p}daily ORDER BY day,uh,src,bin LIMIT 1");
$quiet=$wpdb->suppress_errors();
try {
    erics_site_quality_storage_move($wpdb,1000);
    storage_expect(false,'conflicting history must stop compaction');
} catch (RuntimeException $ex) {
    storage_expect(count($raw())===41,'conflict preserves source');
}
$wpdb->suppress_errors($quiet);
$wpdb->query("DELETE h FROM {$p}history h INNER JOIN {$p}daily d USING(day,uh,src,bin)");
storage_expect(erics_site_quality_storage_move($wpdb,1000)===14,'only days older than hot range move');
storage_expect(erics_site_quality_storage_move($wpdb,1000)===0,'repeat is idempotent');
storage_expect($wpdb->get_var("SELECT MIN(day) FROM {$p}daily")===storage_date(89),'90-day boundary');
$newReport=$read();
foreach ($newReport as $name=>$value) {
    if ($value !== $expected[$name]) {
        echo "Mismatch in $name, loose equality ".(int)($value == $expected[$name])."\n";
    }
}
storage_expect($newReport===$expected,'same timelines, live rollup, results, bot and CLI totals');
$archived=storage_build(true,true);
storage_expect($summary()===$expectedPage && $archived['site']===$build['site'],'same custom range scores and site series');
$warm=storage_build(false);
storage_expect($warm['reused_days']===44 && $summary()===$expectedPage,'custom date cache');
storage_expect(erics_site_quality_storage_restore($wpdb,2) && $raw()===$all,'lossless full restore including UINT_MAX');
delete_option('erics_site_quality_restore');
delete_option('erics_site_quality_range');
$full=storage_build(false);
$original=$summary();
storage_expect($full['reused_days']===0 && $original['visits']==182,'period change requires full 28-day aggregation');
$wpdb->query("UPDATE {$p}daily SET t0=t0+2,n=n+2 WHERE day='".storage_date(1)."' AND src=1");
$warm=storage_build(false);
$updated=$summary();
storage_expect($warm['reused_days']===26 && $updated['visits']==184,'fresh yesterday plus 26 cached days');
$forced=storage_build(true);
storage_expect($summary()===$updated && $forced['reused_days']===0,'warm and forced match');
$immediate=erics_site_quality_refresh(30,true,true);
storage_expect($immediate['reused_days']===26 && $summary()===$updated,'immediate dashboard refresh reuses settled days');
$wpdb->query("DELETE FROM {$p}base");
$missing=storage_build(false);
storage_expect($missing['reused_days']===0 && $summary()===$updated,'missing cached rows force full rebuild');
storage_build(true);
$wpdb->query("UPDATE {$p}daily SET t0=t0+1,n=n+1 WHERE day='".storage_date(20)."' AND src=1");
erics_site_quality_note_late($wpdb,array(array('d'=>storage_date(20))));
$late=storage_build(false);
storage_expect($late['reused_days']===0 && $summary()['visits']==185,'late fold invalidates snapshot');
storage_expect(erics_site_quality_storage_batch(1000,0.001)===2000 && erics_site_quality_storage_batch(1000,0.9)===500,'batch size reacts to latency');
$wpdb->query("INSERT INTO {$p}daily(day,uh,src,bin,n) VALUES ('".storage_date(401)."',UNHEX('$key'),1,1,8)");
$wpdb->query("INSERT INTO {$p}history(day,uh,src,bin,n) VALUES ('".storage_date(404)."',UNHEX('$key'),1,1,8)");
$wpdb->query("INSERT INTO {$p}readers(pid,day,layout) VALUES (3,'".storage_date(28)."','abcd1234')");
$info=erics_site_quality_storage_info($wpdb);
storage_expect($info['overdueDays']===4 && $info['bytes']>0,'indexed backlog and storage checks');
erics_site_quality_storage_run($wpdb,0);
storage_expect((bool) wp_next_scheduled('erics_site_quality_maintain'),'follow-up scheduled for pending work');
wp_unschedule_hook('erics_site_quality_maintain');
erics_site_quality_storage_run($wpdb,5);
$info=erics_site_quality_storage_info($wpdb);
storage_expect($info['overdueDays']===0 && $info['status']==='healthy' && $info['removed']>=3 && $info['moved']===18,'retention, progress and compaction');
storage_expect((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}history")===18,'archive row count');
wp_clear_scheduled_hook('erics_site_quality_hourly');
storage_expect(erics_site_quality_storage_info($wpdb)['status']==='attention' && erics_site_quality_storage_warning(),'missing cron warning');
wp_schedule_event(time()+3600,'hourly','erics_site_quality_hourly');
erics_site_quality_clear($wpdb);
storage_expect(erics_site_quality_first_day($wpdb)===null && !$wpdb->get_var("SELECT 1 FROM {$p}base LIMIT 1"),'clear drops archived and cached visits');
echo "ok: $storage_checks storage checks\n";
