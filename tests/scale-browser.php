<?php
// Replaces the URL summary with synthetic rows on the disposable 0.23 loopback site.
global $wpdb;
if (DB_NAME !== 'esq_review_023' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Disposable test database required');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
$p=$wpdb->prefix . 'esq_';
$write='erics_site_quality_compete_write';
if ((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}pages")!==300000) {
    $digits='(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
    foreach (array('pages','plan','out') as $table) $write("DELETE FROM {$p}{$table}");
    $write("INSERT INTO {$p}pages(uh,pid,path,visits,google,words,cls,gcls,score,gscore,why,gwhy,med,pub)
        SELECT UNHEX(MD5(CONCAT('p:',id))),id,CONCAT('/guides/article-',id,'/'),id%500,FLOOR((id%500)*0.4),100+id%900,
          id%4, id%5,IF(id%4=0,NULL,id%101),id%91,IF(id%4=1,2,0),IF(id%5=1,4,0),id%100,'2022-04-01'
        FROM (SELECT 1000000+a.n+10*b.n+100*c.n+1000*d.n+10000*e.n+100000*f.n AS id
          FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e CROSS JOIN $digits f WHERE f.n<3) x");
}
$state=erics_site_quality_build_state();
$state['built']=time();
$state['phase']='done';
$state['num']=($state['num'] ?? 0)+1;
$state['shown']=$state['period']=erics_site_quality_span()['key'];
$state['site_out']=erics_site_quality_out_mark($wpdb);
update_option('erics_site_quality_build',$state,false);
if (!erics_site_quality_paged($wpdb) || !erics_site_quality_large_search($wpdb)) WP_CLI::error('Large site detection failed');
foreach (array(
    'first'=>array(),
    'next'=>array('page'=>2),
    'last'=>array('page'=>3000),
    'quality'=>array('tab'=>'low','sort'=>'quality','order'=>'asc'),
    'words'=>array('filters'=>array(array('words','lt',300,300)), 'sort'=>'words'),
    'search'=>array('q'=>'1299999'),
    'audience'=>array('google'=>true,'tab'=>'good','sort'=>'impact'),
) as $name=>$q) {
    $t=microtime(true);
    $a=erics_site_quality_page($wpdb,$q);
    $info=$a['about']['page'];
    if (count($a['rows'])!==($name==='search'?1:100) || $a['about']['counts']['all']!==300000
        || ($name==='quality' && $info['total']!==75000) || ($name==='audience' && $info['total']!==60000)
        || ($name==='last' && $info['offset']!==299900)) WP_CLI::error('Bad result for '.$name);
    printf("%-10s %.3fs %d bytes, %d matches, %.1f MiB PHP peak\n",$name,microtime(true)-$t,strlen(wp_json_encode($a)),$info['total'],memory_get_peak_usage(true)/1048576);
}
