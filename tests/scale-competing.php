<?php
// Run after competing.test.php, ONLY against a disposable WordPress clone. Fake API, real MySQL and WP.
global $wpdb;
if (DB_NAME !== 'esq_review_020' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Use the disposable esq_review_020 database on loopback.');
}
$p = $wpdb->prefix . 'esq_';
erics_site_quality_compete_clear();
$write = 'erics_site_quality_compete_write';
$write("DELETE FROM {$p}pages WHERE pid BETWEEN 1000000 AND 1299999");
$write("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN 1000000 AND 1299999");
$write('CREATE TEMPORARY TABLE digits (n int primary key)');
$write('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
$write("INSERT INTO {$p}pages (uh,pid,path,kind)
    SELECT UNHEX(MD5(CONCAT('p:',id))),id,CONCAT('/scale/',id,'/'),'post'
    FROM (SELECT 1000000+a.n+10*b.n+100*c.n+1000*d.n+10000*e.n+100000*f.n id
        FROM digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e CROSS JOIN $digits f WHERE f.n<3) n");
$write("INSERT INTO {$wpdb->posts} (ID,post_title,post_content,post_excerpt,post_status,to_ping,pinged,post_content_filtered)
    SELECT pid,path,'','','publish','','','' FROM {$p}pages WHERE pid BETWEEN 1000000 AND 1299999");
$end = gmdate('Y-m-d',time()-3*86400);
$origin = erics_site_quality_origin();
$n = 0;
add_filter('pre_http_request', function ($pre, $args, $url) use ($end,$origin,&$n) {
    $b = json_decode($args['body'],true);
    if ($b['dimensions'] === array('date')) {
        $rows = array(array('keys'=>array($end)));
    } else {
        $day = (int) round((strtotime($end)-strtotime($b['startDate']))/86400);
        $rows = array();
        // 6 capped days spread one qualifying query over each pair. Day 7 exercises a very broad phrase.
        if ($day < 7) {
            for ($i=0; $i<$b['rowLimit']; $i++) {
                $id = 1000000+($day%6)*50000+$b['startRow']+$i;
                $rows[] = array('keys'=>array($day === 6 ? 'broad' : 'phrase '.intdiv($id,2),$origin.'/scale/'.$id.'/'),
                    'impressions'=>100+($id%500),'clicks'=>6,'position'=>7.3);
                $n++;
            }
        }
    }
    return array('response'=>array('code'=>200),'body'=>wp_json_encode(array('rows'=>$rows)));
}, 10, 3);
erics_site_quality_google_save(array('access'=>'test','refresh'=>'test','expires'=>time()+3000,'property'=>home_url('/')));
erics_site_quality_compete_start();
$start = microtime(true);
$max = 0;
for ($i=0; $i<500; $i++) {
    $t = microtime(true);
    $more = erics_site_quality_compete_tick();
    $max = max($max, microtime(true)-$t);
    if ($i%50 === 0) {
        echo "$i ticks, $n rows\n";
    }
    if (!$more) {
        break;
    }
}
$state = erics_site_quality_compete_state();
$t = microtime(true);
$page = erics_site_quality_compete_list($state,'');
$latency = microtime(true)-$t;
$next = erics_site_quality_compete_list($state,$page['next']);
$gen = (int) $state['shown']['gen'];
$terms = $wpdb->get_var("SELECT COUNT(*) FROM {$p}shortlist WHERE gen=$gen AND qh=UNHEX(MD5('broad'))");
$total = $wpdb->get_var("SELECT COUNT(*) FROM {$p}query_totals WHERE gen=$gen");
$pairs = $wpdb->get_var("SELECT COUNT(*) FROM {$p}competing WHERE gen=$gen");
if ($total != 300000 || $terms != 5 || $n !== 350000 || $state['shown']['days'] !== 28 || $state['shown']['capped'] !== 7
    || count($page['rows']) !== 25 || count($next['rows']) !== 25 || array_intersect(array_column($page['rows'],'a'),array_column($next['rows'],'a'))) {
    WP_CLI::error('Scale or paging assertion failed');
}
printf("OK %d pages, %d observations, %d pairs, broad query retained %d, %.2fs total, %.3fs max step, %.1f MiB PHP peak, %.1fms list, %d JSON bytes\n",
    $total,$n,$pairs,$terms,$t-$start,$max,memory_get_peak_usage(true)/1048576,1000*$latency,strlen(wp_json_encode($page)));
