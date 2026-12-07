<?php
/**
 * Made-up figures for Google's last 12 months on the local test copy, so the screen has every sign to show
 * (no clicks in a year, never shown, lost its clicks, a good place). Never run against a real site.
 *
 *   bash .local/wp.sh eval-file tests/seed-year.php
 */
global $wpdb;
if (strpos((string) get_option('home'), '127.0.0.1') === false) {
    WP_CLI::error('This is not the local test copy.');
}
if (!erics_site_quality_google()) {
    WP_CLI::error('Not connected to Search Console (pretend a connection first).');
}
$table = erics_site_quality_search_table($wpdb);
foreach ($wpdb->get_results("SELECT path, clicks, impr FROM {$table}", ARRAY_A) as $r) {
    $n = crc32($r['path']) % 100;
    $clicks = (int) $r['clicks'];
    $impr = (int) $r['impr'];
    if ($clicks > 0) {
        list($rc, $ri, $pos, $yc, $yi) = array($clicks * 3, max($impr, $clicks) * 3, 30 + $n, $clicks * 11, max($impr, $clicks) * 11);
    } elseif ($n < 30) {
        // Shown at a good place, nobody clicked.
        list($rc, $ri, $pos, $yc, $yi) = array(0, 120 + $n * 9, 50 + $n * 5, 0, 500 + $n * 30);
    } elseif ($n < 62) {
        // Shown far down, no click in a year.
        list($rc, $ri, $pos, $yc, $yi) = array(0, 8 + $n, 240 + $n * 6, 0, 30 + $n * 3);
    } elseif ($n < 74) {
        // Never shown at all.
        list($rc, $ri, $pos, $yc, $yi) = array(0, 0, 0, 0, 0);
    } elseif ($n < 88) {
        // Had clicks earlier in the year, none in the last 3 months.
        list($rc, $ri, $pos, $yc, $yi) = array(0, 20 + $n, 300 + $n * 2, 6 + $n % 30, 400 + $n * 10);
    } else {
        // A click now and then.
        list($rc, $ri, $pos, $yc, $yi) = array(1, 60 + $n, 140 + $n, 4, 300 + $n * 4);
    }
    $wpdb->query($wpdb->prepare("UPDATE {$table} SET rc = %d, ri = %d, pos = %d, yc = %d, yi = %d WHERE ph = UNHEX(MD5(%s))", $rc, $ri, $pos, $yc, $yi, $r['path']));
}
$end = time() - 3 * DAY_IN_SECONDS;
update_option('erics_site_quality_search', array('year' => time(), 'year_from' => gmdate('Y-m-d', $end - 364 * DAY_IN_SECONDS), 'year_to' => gmdate('Y-m-d', $end)) + erics_site_quality_search_state(), false);
$n = 0;
do {
    $s = erics_site_quality_refresh(30, $n++ === 0);
} while ($s['phase'] !== 'done');
$pages = erics_site_quality_pages_table($wpdb);
foreach ($wpdb->get_results("SELECT cls, why, signs, COUNT(*) n FROM {$pages} GROUP BY cls, why, signs ORDER BY cls, why, signs", ARRAY_A) as $r) {
    echo "level {$r['cls']}  reason {$r['why']}  signs {$r['signs']}  pages {$r['n']}\n";
}
