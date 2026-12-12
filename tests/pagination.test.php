<?php
// Run on the disposable loopback copy after the standard WordPress tests.
global $wpdb;
if (DB_NAME !== 'esq_review_023' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Disposable test database required');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';
$p = $wpdb->prefix . 'esq_';
$checks = 0;
$check = function ($ok, $what) use (&$checks) {
    $checks++;
    if (!$ok) WP_CLI::error($what);
};
$get = function ($q) use ($wpdb) {
    $a = erics_site_quality_page($wpdb, $q);
    if (isset($a['error'])) WP_CLI::error($a['error']);
    return $a;
};
$write = 'erics_site_quality_compete_write';
$write('START TRANSACTION');
try {
    $write("DELETE FROM {$p}pages");
    $write("DELETE FROM {$p}plan");
    $write("DELETE FROM {$p}out");
    $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' ORDER BY ID LIMIT 3");
    $write("UPDATE {$wpdb->posts} SET post_title='RareTitle-X' WHERE ID=" . (int) $ids[0]);
    $values = array();
    for ($i = 0; $i < 257; $i++) {
        $id = $ids[$i] ?? (100000 + $i);
        $path = sprintf('/entry/%04d/', $i) . ($i === 129 ? '100%_unique/' : '');
        $values[] = $wpdb->prepare("(UNHEX(MD5(%s)),%d,%s,%d,%d,%d,%d,%d,%d,%d,%d,'2020-03-04','2023-05-05 13:00:00')",
            "p:$id", $id, $path, $i % 4, $i % 5, $i % 6, $i % 10, $i % 3, $i % 9, $i % 6, $i);
    }
    $write("INSERT INTO {$p}pages (uh,pid,path,cls,gcls,why,visits,google,score,gscore,words,pub,modified) VALUES " . implode(',', $values));
    $write("UPDATE {$p}pages SET score=NULL WHERE words>250");
    $write("INSERT INTO {$p}out (uh,at) SELECT uh,1 FROM {$p}pages WHERE words>=255");
    $write("INSERT INTO {$p}plan (uh,pid,path,plan,note,done) SELECT uh,pid,path,2,'priority',1609459200 FROM {$p}pages WHERE words=3");
    update_option('erics_site_quality_list_revision', microtime(true), false);
    $all = array();
    foreach (array(1,2,300) as $n) {
        $a = $get(array('page'=>$n));
        $check(count($a['rows']) === ($n===300 ? 55 : 100), 'bounded result');
        $check($a['about']['counts']['all']===255 && $a['about']['counts']['out']===2 && $a['about']['counts']['scored']===251, 'full summary');
        $all = array_merge($all, array_column($a['rows'],0));
    }
    $check($all === $wpdb->get_col("SELECT path FROM {$p}pages WHERE words<255 ORDER BY visits DESC,BINARY path"),'no gaps across ties');
    $check($a['about']['page']['page']===3,'clamped');
    $check(count($get(array('tab'=>'out'))['rows'])===2,'exclusions');
    $check($get(array('tab'=>'low','google'=>true))['about']['page']['total']===51,'audience');
    $check($get(array('tab'=>'r5'))['about']['page']['total']===42,'reason');
    $check($get(array('q'=>'100%_'))['rows'][0][6]===129,'literal wildcard search');
    $check($get(array('filters'=>array(array('title','has','raretitle-x'))))['rows'][0][6]===0,'title lookup');
    $check($get(array('tab'=>'target','q'=>'raretitle'))['matches'][0][0]==$ids[0],'destination');
    $check($get(array('filters'=>array(array('words','gt',248,248),array('address','not','/0252/'),array('changed','gt',20220101,20221231))))['about']['page']['total']===5,'combined conditions');
    $check($get(array('filters'=>array(array('plan','has','merge'),array('note','has','prio'),array('done','gt',20190101,20191231))))['rows'][0][35]===2,'plan filters');
    $check($get(array('tab'=>'plan'))['rows'][0][6]===3,'planned subset');
    foreach (array('asc','desc') as $dir) {
        $a = $get(array('sort'=>'score','order'=>$dir,'page'=>3));
        $check($a['rows'][54][24]===null && $a['rows'][50][24]!==null,'unknown last');
    }
    foreach (array('address','quality','reason','google','quick','time','end','published','clicks','impact','plan','visits; invalid') as $sort) {
        $check(count($get(array('sort'=>$sort))['rows'])===100, $sort);
    }
} finally {
    $wpdb->query('ROLLBACK');
}
echo "ok: $checks pagination checks\n";
