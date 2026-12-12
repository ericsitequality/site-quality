<?php
// Locally generated inventory and edit events. Edit and reader fixtures roll back, and the temporary post table is connection-local.
global $wpdb;
if (DB_NAME !== 'esq_review_021' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') WP_CLI::error('Disposable clone required');
$p=$wpdb->prefix . 'esq_';
$write='erics_site_quality_compete_write';
$write("CREATE TEMPORARY TABLE {$wpdb->posts} (ID bigint unsigned PRIMARY KEY,post_status varchar(20),post_password varchar(255)) ENGINE=InnoDB");
$digits='(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
$write("INSERT INTO {$wpdb->posts}
 SELECT 1000000+a.n+10*b.n+100*c.n+1000*d.n+10000*e.n+100000*f.n,'publish',''
 FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e CROSS JOIN $digits f WHERE f.n<3");
$write('START TRANSACTION');
try {
$write("INSERT INTO {$p}edits (pid,day,path,words_before,words_after,due,prior,later)
 SELECT ID,DATE_SUB(UTC_DATE(), INTERVAL (ID % 90) DAY),CONCAT('/article-',ID,'/'),400,900,0,40,65 FROM {$wpdb->posts}");
$t=microtime(true);
$data=erics_site_quality_edit_list($wpdb,0);
$duration=microtime(true)-$t;
if ((int)$data['summary']['total']!==300000 || count($data['rows'])!==25) WP_CLI::error('bad edit report');
$write("INSERT INTO {$p}readers(pid,day,layout,views,samples,r0,r1,n0) SELECT ID,UTC_DATE(),'abcdef11',25,25,19,12,10 FROM {$wpdb->posts}");
$t=microtime(true);
$result=erics_site_quality_reader_report($wpdb,1000000,'abcdef11');
if ($result['views']!==25) WP_CLI::error('bad reader report');
printf("300k edits on 300k posts, list %.3fs, %d bytes, reader lookup on 300k rows %.2f ms, %.1f MiB PHP peak\n",$duration,strlen(wp_json_encode($data)),1000*(microtime(true)-$t),memory_get_peak_usage(true)/1048576);
} finally {
    $wpdb->query('ROLLBACK');
}
