<?php
// Destructive test on the separate local database. Never run on a live installation.
global $wpdb;
if (DB_NAME !== 'esq_review_022' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    WP_CLI::error('Requires a disposable esq_review_022 database on loopback');
}
$p = $wpdb->prefix . 'esq_';
$write = function ($q) use ($wpdb) { return erics_site_quality_storage_query($wpdb, $q); };
$write('SET SESSION information_schema_stats_expiry=0'); // MySQL 8+ test host
foreach (array('daily', 'history', 'sums', 'base') as $table) {
    $write("TRUNCATE TABLE {$p}{$table}");
}
delete_option('erics_site_quality_restore');
$size = function ($table) use ($p, $wpdb) {
    $wpdb->get_results("ANALYZE TABLE {$p}{$table}");
    return (int) $wpdb->get_var($wpdb->prepare('SELECT data_length+index_length FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=%s', $p.$table));
};
$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
$write("CREATE TEMPORARY TABLE fixture (i int PRIMARY KEY, uh binary(16) NOT NULL, KEY uh(uh)) ENGINE=InnoDB");
$write("INSERT INTO fixture SELECT i, UNHEX(MD5(CONCAT('p:',i))) FROM
    (SELECT a.n+10*b.n+100*c.n+1000*d.n+10000*e.n+100000*f.n i
     FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e CROSS JOIN $digits f WHERE f.n<3) x");
$seed = function ($days,$limit) use ($p,$write) {
    // Variable volumes across source categories, with both quick visits and longer visits.
    $write("INSERT INTO {$p}daily (day,uh,src,bin,n,secs,t0,t6,t10,u0,u6,u10,d0,d2,d4,k,k0)
        SELECT UTC_DATE()-INTERVAL $days DAY, uh, i%6, 1+i%2, 1+i%5+IF(i%7=0,2,0),
            2+75*(i%5)+IF(i%7=0,480,0),1,i%5,IF(i%7=0,2,0),2,75*(i%5),IF(i%7=0,480,0),
            1,i%5,IF(i%7=0,2,0),i%2,i%2 FROM fixture WHERE i<$limit ORDER BY uh");
};
$seed(150,300000);
$raw=$size('daily');
echo "300000 keys, $raw allocated bytes in daily\n";
$run = function () use ($wpdb) {
    wp_unschedule_hook('erics_site_quality_maintain');
    delete_option('erics_site_quality_storage');
    $start=microtime(true);
    $peak=0;
    for ($call=1;$call<=100;$call++) {
        $t=microtime(true);
        erics_site_quality_storage_run($wpdb,2);
        $peak=max($peak,microtime(true)-$t);
        $state=get_option('erics_site_quality_storage');
        if (!empty($state['error']) || !empty($state['blocked'])) {
            WP_CLI::error('Maintenance failed');
        }
        if ($state['phase']==='done') {
            printf("maintenance: %d slices, %.2fs active, longest %.2fs, %d compacted, %d removed\n",
                $call,microtime(true)-$start,$peak,$state['moved'],$state['removed']);
            return;
        }
        if (!wp_next_scheduled('erics_site_quality_maintain')) WP_CLI::error('Missing follow-up');
        wp_unschedule_hook('erics_site_quality_maintain');
    }
    WP_CLI::error('Did not drain');
};
$run();
$history=$size('history');
if ($wpdb->get_var("SELECT COUNT(*) FROM {$p}history")!=300000 || !$raw || !$history || $history>=$raw) WP_CLI::error('Compaction assertion failed');
printf("300000 compressed rows, %d bytes, %.1f%% smaller including indexes\n",$history,100*(1-$history/$raw));
$write("TRUNCATE TABLE {$p}daily");
for ($age=27;$age>=0;$age--) {
    $seed($age,20000);
}
echo "28 days, 20000 active pages every day, 560000 daily rows\n";
$pass = function ($previous) use ($wpdb,$p) {
    $s=array('phase'=>'visits','since'=>gmdate('Y-m-d',time()-27*86400),'until'=>gmdate('Y-m-d'),'cursor'=>'')+$previous;
    $start=microtime(true);
    $times=0;
    while ($s['phase']==='visits' && $times++<100) {
        $s=erics_site_quality_step_visits($wpdb,$s);
        if (!empty($s['halt'])) WP_CLI::error('Build failed');
    }
    if ($s['phase']!=='site') WP_CLI::error('Build stalled');
    printf("visit phase: %.3f s, %d days reused\n",microtime(true)-$start,$s['reused_days']);
    $checksum=$wpdb->get_row("CHECKSUM TABLE {$p}sums",ARRAY_A);
    if (empty($checksum['Checksum'])) WP_CLI::error('Missing checksum');
    return array($s,$checksum['Checksum']);
};
list($full,$original)=$pass(array());
list($warm,$actual)=$pass($full);
if ($warm['reused_days']!==26 || $original!==$actual) WP_CLI::error('Totals differ');
echo "Every aggregate matches by table checksum\n";
$write("TRUNCATE TABLE {$p}daily");
$seed(501,300000);
$seed(502,300000);
$run();
if ($wpdb->get_var("SELECT COUNT(*) FROM {$p}daily")!=0) WP_CLI::error('Cleanup incomplete');
echo 'peak PHP memory ',round(memory_get_peak_usage(true)/1048576,1)," MiB\n";
