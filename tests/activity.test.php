<?php
// Exercises two real WordPress article saves, the collector and the background comparisons.
// Only run on a disposable loopback clone after tests/search.test.sh.
global $wpdb, $activity_checks;
if (DB_NAME !== 'esq_review_021' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Requires esq_review_021 on loopback');
}
$activity_checks = 0;
function activity_expect($condition,$name) {
    global $activity_checks;
    $activity_checks++;
    if (!$condition) WP_CLI::error($name);
}
$p = $wpdb->prefix.'esq_';
$wpdb->query("DELETE FROM {$p}edits");
$wpdb->query("DELETE FROM {$p}readers");
$plans = $wpdb->get_var("SELECT COUNT(*) FROM {$p}plan");
$html = '<p>Every reader starts here.</p><h2>First section</h2><p>'.str_repeat('A measured paragraph with several words. ',50).'</p><h2>Second section</h2><p>End.</p>';
$id = wp_insert_post(array('post_status'=>'publish','post_type'=>'post','post_title'=>'Reader activity test','post_content'=>$html));
$path = erics_site_quality_post_path($id);
$count = function () use ($wpdb,$p) { return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}edits"); };
activity_expect($count() === 0, 'new publication ignored');
wp_update_post(array('ID'=>$id,'post_content'=>str_replace('reader','<em>reader</em>',$html)));
wp_update_post(array('ID'=>$id,'post_content'=>str_replace('starts','begins',$html)));
activity_expect($count() === 0, 'format and small edits skipped');
wp_update_post(array('ID'=>$id,'post_content'=>$html.str_repeat(' This is a real update.',18)));
activity_expect($count() === 1, 'material update captured');
wp_update_post(array('ID'=>$id,'post_content'=>$html.str_repeat(' This is a real update.',35)));
activity_expect($count() === 1, 'same day coalesced');
$row = $wpdb->get_row("SELECT * FROM {$p}edits");
activity_expect($row->words_after-$row->words_before===175, 'first and last word counts');
activity_expect((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}plan")===(int)$plans, 'manual plan unchanged');
activity_expect(erics_site_quality_edit_list($wpdb,0)['summary']['pending']==1,'gathering');
$now=time();
$day=gmdate('Y-m-d',$now-34*86400);
$wpdb->update($p.'edits',array('day'=>$day,'due'=>0),array('pid'=>$id));
$start=strtotime($day.' UTC');
$w=erics_site_quality_result_windows($start);
foreach(array(-28,0,28) as $n){
    $field=$n===28?'t14':'t0';
    $wpdb->query($wpdb->prepare("INSERT INTO {$p}daily (day,uh,src,bin,n,$field) VALUES (%s,UNHEX(%s),1,1,20,20)",
        gmdate('Y-m-d',$start+$n*86400),md5('p:'.$id)));
}
add_filter('pre_http_request',function($pre,$args,$url) use ($path,$w) {
    if(strpos($url,'/searchAnalytics/query')===false) return new WP_Error('blocked');
    $b=json_decode($args['body'],true);
    $regex=$b['dimensionFilterGroups'][0]['filters'][0]['expression'];
    activity_expect((bool)preg_match('~'.$regex.'~',erics_site_quality_origin().$path),'bounded page filter');
    $clicks=$b['startDate']===$w['before'][0]?50:90;
    return array('response'=>array('code'=>200),'body'=>wp_json_encode(array('rows'=>array(array('keys'=>array(erics_site_quality_origin().$path),'clicks'=>$clicks)))));
},10,3);
erics_site_quality_google_save(array('access'=>'test','refresh'=>'test','expires'=>time()+3500,'property'=>home_url('/')));
erics_site_quality_edit_work($wpdb,$now);
$data = erics_site_quality_edit_list($wpdb,0);
activity_expect($data['summary']['improved']==1 && $data['summary']['delta']==40,'complete comparison');
activity_expect($data['rows'][0]['old_visits']==20 && $data['rows'][0]['new_visits']==20,'edit date omitted');
activity_expect(erics_site_quality_edit_history($wpdb,$id)['edits']===array($day),'marker on report');
require_once WP_PLUGIN_DIR.'/erics-site-quality/inc/timeline.php';
activity_expect(erics_site_quality_timeline($wpdb,$id,$path,28)['all']['edits']===array($day),'marker on URL');
$wpdb->query("UPDATE {$p}edits SET prior=80,later=40,old_clicks=60,new_clicks=4");
$data=erics_site_quality_edit_list($wpdb,0);
activity_expect($data['summary']['declined']==1 && $data['summary']['delta']==-56,'negative clicks');
$wpdb->query("UPDATE {$p}edits SET prior=80,later=82,old_clicks=NULL,new_clicks=NULL");
$data=erics_site_quality_edit_list($wpdb,0);
activity_expect($data['summary']['matched']==0 && $data['rows'][0]['trend']==='flat','missing clicks do not become zero');
wp_update_post(array('ID'=>$id,'post_content'=>$html));
activity_expect($count()===2 && erics_site_quality_edit_list($wpdb,0)['summary']['total']==1,'multiple edits counted once');
$day=gmdate('Y-m-d');
$raw=array('v'=>3,'p'=>$id,'u'=>$path,'r'=>1,'d'=>$day,'c'=>array(1,3,2,0),'x'=>'abcdef010000100000');
$server=array('HTTP_USER_AGENT'=>'Mozilla/5.0 (Macintosh) Chrome/132.0.0.0 Safari/537.36','HTTP_HOST'=>'127.0.0.1:8793');
$first=erics_site_quality_judge(wp_json_encode($raw),$server);
activity_expect($first['status']===200,'first sample accepted');
$raw['o']=$raw['c']; $raw['k']=$first['body']; $raw['y']=$raw['x'];
$raw['x']='abcdef010000300001';
$raw['c'][1]++;
$second=erics_site_quality_judge(wp_json_encode($raw),$server);
activity_expect($second['status']===200,'check-in accepted');
$raw['y']='abcdef010000000000';
activity_expect(!erics_site_quality_judge(wp_json_encode($raw),$server)['entry'],'changed previous mask rejected');
activity_expect(!erics_site_quality_section_valid('123456780000100001'),'invalid continuation refused');
erics_site_quality_section_write($wpdb,array($first['entry']));
erics_site_quality_section_write($wpdb,array($second['entry']));
$read=erics_site_quality_reader_report($wpdb,$id,'abcdef01');
activity_expect($read['views']===1 && $read['sections'][0]===array(1,1) && $read['sections'][1]===array(1,0),'check-ins add only new sections');
$bot=$first['entry'];$bot['c'][0]=3;
$other=$first['entry'];$other['x']='bbbbbbbb0000100000';
erics_site_quality_section_write($wpdb,array($bot,$other));
activity_expect(erics_site_quality_reader_report($wpdb,$id,'bbbbbbbb')['views']===0,'incompatible layout excluded');
activity_expect(erics_site_quality_reader_report($wpdb,$id,'abcdef01')['views']===1,'bot and incompatible layout ignored');
$weighted=$first['entry'];$weighted['w']=4;
erics_site_quality_section_write($wpdb,array($weighted));
$read=erics_site_quality_reader_report($wpdb,$id,'abcdef01');
activity_expect($read['views']===5 && $read['samples']===2,'sampling weight and sample size');
$wpdb->query("UPDATE {$p}edits SET new_visits=0 WHERE day=UTC_DATE()");
activity_expect(erics_site_quality_edit_list($wpdb,0)['summary']['limited']==1,'insufficient baseline distinct from pending');
$wpdb->query("INSERT INTO {$p}readers(pid,day,layout) VALUES ($id,UTC_DATE()-INTERVAL 28 DAY,'abcdef01'),($id,UTC_DATE()-INTERVAL 27 DAY,'abcdef01')");
$wpdb->query("INSERT INTO {$p}edits(pid,day,path,words_before,words_after,due) VALUES ($id,UTC_DATE()-INTERVAL 400 DAY,'/example/',100,200,0)");
erics_site_quality_activity_prune($wpdb);
activity_expect((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}readers WHERE pid=$id")===2,'28-day reader retention');
activity_expect($count()===2,'400-day edit retention');
// Do not leave a pretend connection behind for suites that start disconnected.
erics_site_quality_google_disconnect();
echo "ok: $activity_checks activity checks\n";
