<?php
// Destructive. Run only on the disposable WordPress installation with a local Google stub.
global $wpdb;
if (DB_NAME !== 'esq_recheck0232' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Disposable loopback copy required.');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/recheck.php';
$p = $wpdb->prefix . 'esq_';
$n = 0;
$check = function ($ok, $label) use (&$n, $wpdb) {
    ++$n;
    if (!$ok) WP_CLI::error("$label " . $wpdb->last_error);
};
$origin = erics_site_quality_origin();
$g = ['access'=>'test', 'refresh'=>'test', 'expires'=>time()+3000, 'property'=>$origin.'/', 'since'=>1];
erics_site_quality_google_save($g);
erics_site_quality_coverage_clear();
delete_option('erics_site_quality_inspected');
delete_transient('erics_site_quality_inspect_pause');
delete_option('erics_site_quality_range');
update_option('erics_site_quality_period', 28, false);
update_option('erics_site_quality_search', ['period'=>'28', 'year'=>time(), 'fetched'=>time(), 'end'=>gmdate('Y-m-d',time()-3*DAY_IN_SECONDS)],false);
update_option('erics_site_quality_build', ['phase'=>'done','period'=>'28','num'=>5,'shown'=>'28','built'=>time(),'said'=>['','Crawled - currently not indexed']],false);
foreach (['pages','search','plan','out'] as $t) $wpdb->query("DELETE FROM {$p}$t");
$seed = function ($id,$path,$idx,$age,$delay=0) use ($wpdb,$p) {
    $hash=md5('p:'.$id);
    $wpdb->query($wpdb->prepare("INSERT INTO {$p}pages(uh,path,pid,idx,pub,kind,signs,gsigns,why,gwhy,cls,gcls,cov,words,clicks,impr,score,gscore)
        VALUES(UNHEX(%s),%s,%d,%d,'2024-01-01','post',1,1,5,5,1,1,1,1000,14,153,63,63)",$hash,$path,$id,$idx));
    if ($age!==null) $wpdb->query($wpdb->prepare("INSERT INTO {$p}search(ph,path,idx,checked,retry_at,coverage,clicks,impr)
        VALUES(UNHEX(MD5(%s)),%s,%d,%s,%d,'Crawled - currently not indexed',14,153)",$path,$path,$idx,gmdate('Y-m-d H:i:s',time()-$age),$delay));
};
$path='/article/';
$seed(1,$path,2,DAY_IN_SECONDS-180);
$seed(2,'/recent-positive/',1,29*DAY_IN_SECONDS);
$seed(3,'/waiting/',2,4*DAY_IN_SECONDS,time()+3600);
$check(!erics_site_quality_search_due($wpdb) && !erics_site_quality_inspection_queue($wpdb,1800),'Fresh and delayed results left alone');
$setAge=function ($age) use ($p,$wpdb) {
    $wpdb->query($wpdb->prepare("UPDATE {$p}search SET checked=%s WHERE path='/article/'",gmdate('Y-m-d H:i:s',time()-$age)));
};
foreach ([1, 2, 8, 29] as $days) {
    $setAge($days*DAY_IN_SECONDS+30);
    $check(!erics_site_quality_search_due($wpdb) && !erics_site_quality_inspection_queue($wpdb,1800),'No early recheck after '.$days.' days');
}
$setAge(30*DAY_IN_SECONDS+60);
$check(erics_site_quality_search_due($wpdb),'Original 30-day scheduler wakes');
$check(erics_site_quality_inspection_queue($wpdb,1800)===[$path],'Only overdue inspection due');
$seed(4,'/positive/',1,31*DAY_IN_SECONDS);
$check(erics_site_quality_inspection_queue($wpdb,1800)===['/positive/',$path],'Old positives retain priority');
for ($i=5;$i<=13;$i++) $seed($i,'/new-'.$i.'/',0,null);
$queue=erics_site_quality_inspection_queue($wpdb,1800);
$check($queue[4]==='/positive/' && $queue[9]===$path && strpos($queue[0],'/new-')===0,'First checks and expired checks share quota');
$wpdb->query("DELETE FROM {$p}pages WHERE pid>3");
$wpdb->query("DELETE FROM {$p}search WHERE path='/positive/'");
$pass=['verdict'=>'PASS','coverageState'=>'Submitted and indexed','lastCrawlTime'=>'2026-01-01T12:00:00Z'];
$neutral=['verdict'=>'NEUTRAL','coverageState'=>'Crawled - currently not indexed','lastCrawlTime'=>'2026-02-01T12:00:00Z'];
$answer=$pass;
$calls=[];
add_filter('pre_http_request',function ($pre,$args,$url) use (&$answer,&$calls) {
    $b=json_decode($args['body']??'',true);
    if (!isset($b['inspectionUrl'])) return new WP_Error('blocked');
    $calls[]=$b['inspectionUrl'];
    $ans=is_callable($answer)?$answer($b['inspectionUrl']):$answer;
    if(is_wp_error($ans))return $ans;
    return ['response'=>['code'=>is_int($ans)?$ans:200],'body'=>wp_json_encode(['inspectionResult'=>['indexStatusResult'=>$ans]])];
},10,3);
$get=function () use($wpdb,$p) {return $wpdb->get_row("SELECT * FROM {$p}search WHERE path='/article/'",ARRAY_A);};
$row=function () use($wpdb,$p) {return $wpdb->get_row("SELECT * FROM {$p}pages WHERE pid=1",ARRAY_A);};
$manual=function () use ($path) {return erics_site_quality_recheck_index(1,$path);};
$before=$get();
foreach (['https://elsewhere.invalid/','//elsewhere.invalid/','/Article/','/article/?test','/absent/','/recent-positive/'] as $bad) {
    $check((erics_site_quality_recheck_index(1,$bad)['error']??'')==='page','Reject '.$bad);
}
$check((erics_site_quality_recheck_index(3,'/waiting/')['error']??'')==='paused','Honor scheduled URL delay');
$check(!$calls && $get()===$before,'No request or write for invalid targets');
$first=erics_site_quality_page($wpdb,['tab'=>'r5']);
$check(count($first['rows'])===3,'Initial Not indexed tab');
$reply=$manual();
$check(($reply['idx']??0)===1 && !empty($reply['published']) && !$reply['recent'],'PASS applied');
$check($calls===[$origin.$path],'Only requested URL inspected');
$screen=$row();
$check($screen['idx']==1 && $screen['why']==0 && $screen['gwhy']==0 && $screen['signs']==0 && $screen['gsigns']==0 && $screen['cls']==3 && $screen['gcls']==3,'Both quality views recover');
$check($screen['clicks']==14 && $screen['impr']==153 && $get()['clicks']==14,'Traffic preserved');
$check($screen['crawled']==='2026-01-01' && erics_site_quality_build_state()['said'][$screen['cov']]==='Submitted and indexed','Coverage reason and crawl date refreshed');
$check(erics_site_quality_build_state()['num']===5,'Manual check skips full rebuild');
$second=erics_site_quality_page($wpdb,['tab'=>'r5']);
$check(count($second['rows'])===2 && $second['about']['counts']['r5']==2, 'Not indexed filter and cached counts refreshed');
$all=erics_site_quality_data($wpdb);
$check(abs(time()-$all['about']['checked'][$path])<10,'Inspection time separate from crawl');
$check(!empty($manual()['recent']) && count($calls)===1,'Duplicate check within a minute reuses recent verdict');
$setAge(180);
$answer=$neutral;
$reply=$manual();
$check($reply['idx']===2 && $row()['why']==5 && $row()['gwhy']==5,'Real negative preserved despite clicks');
$setAge(180);
$before=$get();
foreach ([new WP_Error('offline'),['verdict'=>'VERDICT_UNSPECIFIED'],400,503] as $answer) {
    $check(($manual()['error']??'')==='unavailable' && $get()===$before,'Error preserves saved inspection');
}
set_transient('erics_site_quality_inspect_pause',1,30);
$check(($manual()['error']??'')==='paused','Worker pause');
delete_transient('erics_site_quality_inspect_pause');
$answer=429;
$check(($manual()['error']??'')==='quota' && erics_site_quality_inspect_budget()===0 && $before===$get(),'Quota signal shared');
$count=count($calls);
$check($manual()['error']==='quota' && count($calls)===$count,'Exhausted budget does not call Google');
delete_option('erics_site_quality_inspected');
erics_site_quality_inspect_budget(1799);
$setAge(31*DAY_IN_SECONDS);
$answer=$pass;
erics_site_quality_inspect_some(1,$changed);
$check($changed && count($calls)===$count+1 && erics_site_quality_inspect_budget()===0,'Worker still has access to the last inspection');
$setAge(180);
$check($manual()['error']==='quota' && count($calls)===$count+1,'Manual inspection shares the same limit');
delete_option('erics_site_quality_inspected');
$seed(14,'/%c2%a7-15/',2,3600);
$answer=function($u)use($pass){return strpos($u,'%C2%A7')!==false?$pass:['verdict'=>'NEUTRAL','coverageState'=>'URL is unknown to Google'];};
$check(erics_site_quality_recheck_index(14,'/%c2%a7-15/')['idx']===1 && erics_site_quality_inspect_budget()===1798,'Encoded fallback counts each API call');
$seed(15,'/first-check/',0,null);
$answer=$pass;
$check(erics_site_quality_recheck_index(15,'/first-check/')['idx']===1,'First manual inspection');
$setAge(31*DAY_IN_SECONDS);
$wpdb->query("UPDATE {$p}search SET idx=2 WHERE path='/article/'");
$answer=$pass;
$work=erics_site_quality_search_work(1);
$check(!empty($work['changed']) && $get()['idx']==1 && !erics_site_quality_search_due($wpdb),'Background recovery');
$seed(0,'/category/articles/page/7/',2,8*DAY_IN_SECONDS);
$before=$get();
$count=count($calls);
$archive=erics_site_quality_recheck_index(0,'/category/articles/page/7/');
$check(($archive['idx']??0)===1 && !empty($archive['published']) && count($calls)===$count+1 && end($calls)===$origin.'/category/articles/page/7/','Check an archive with no post ID');
$check($get()===$before,'Checking an archive leaves the article alone');
delete_option('erics_site_quality_google');
$count=count($calls);
$check(($manual()['error']??'')==='disconnected','Disconnected account');
$check(erics_site_quality_inspection_times($wpdb,null)===[] && count($calls)===$count,'Disconnected sites skip inspections and inspection times');
echo "$n index recheck checks passed\n";
