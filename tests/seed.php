<?php
/**
 * Made-up visits for the local test copy, so the URL browser has something to show.
 * Never run this against a real site: it empties the tallies first.
 *
 *   bash .local/wp.sh eval-file tests/seed.php            made-up visits for the posts that are there
 *   bash .local/wp.sh eval-file tests/seed.php big 100000  first replaces the posts with 100,000 made-up ones
 *   bash .local/wp.sh eval-file tests/seed.php empty       no visits at all (the first day after installing)
 */

global $wpdb;
if (strpos((string) get_option('home'), '127.0.0.1') === false) {
    WP_CLI::error('This is not the local test copy.');
}

$mode = $args[0] ?? 'visits';
$daily = $wpdb->prefix . 'esq_daily';
$urls = $wpdb->prefix . 'esq_urls';
$wpdb->query("TRUNCATE {$daily}");
$wpdb->query("TRUNCATE {$urls}");
$wpdb->query("TRUNCATE {$wpdb->prefix}esq_pages");
delete_option('erics_site_quality_build');

if ($mode === 'empty') {
    WP_CLI::success('No visits.');
    return;
}

if ($mode === 'big') {
    $count = max(1000, (int) ($args[1] ?? 100000));
    $wpdb->query("TRUNCATE {$wpdb->posts}");
    update_option('permalink_structure', '/%year%/%monthnum%/%postname%/');
    update_option('show_on_front', 'posts');
    // Numbers 0..999 from a small cross join, then as many thousands as needed.
    $wpdb->query('DROP TEMPORARY TABLE IF EXISTS esq_d');
    $wpdb->query('CREATE TEMPORARY TABLE esq_d (d int)');
    $wpdb->query('INSERT INTO esq_d VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $wpdb->query('DROP TEMPORARY TABLE IF EXISTS esq_k');
    $wpdb->query('CREATE TEMPORARY TABLE esq_k (k int primary key)');
    foreach (array('esq_d1', 'esq_d2') as $copy) {
        $wpdb->query("DROP TEMPORARY TABLE IF EXISTS {$copy}");
        $wpdb->query("CREATE TEMPORARY TABLE {$copy} SELECT d FROM esq_d");
    }
    $wpdb->query('INSERT INTO esq_k SELECT a.d + 10 * b.d + 100 * c.d FROM esq_d a, esq_d1 b, esq_d2 c');
    $words = 'reading people stay longer when the page answers what they came for and leave when it does not ';
    for ($base = 0; $base < $count; $base += 1000) {
        // Length from about 60 words to about 3,700, dates from 2016 to today.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status,
                post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_type)
             SELECT 1, d, d, REPEAT(%s, 3 + CRC32(CONCAT('w', n)) %% 200), CONCAT('Post ', n), '', 'publish',
                CONCAT('made-up-post-', n), '', '', d, d, '', 'post'
             FROM (SELECT %d + k AS n, DATE_SUB(NOW(), INTERVAL (CRC32(CONCAT('d', %d + k)) %% 3900) DAY) AS d FROM esq_k) x
             WHERE n < %d",
            $words,
            $base,
            $base,
            $count
        ));
    }
    WP_CLI::log('posts: ' . $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}"));
}

// Visits: every published post gets a kind of life decided by its number, so a run always gives the same picture.
//   15 in 100  hardly any visits            35 in 100  read well
//   12 in 100  visits but none from Google  20 in 100  readers leave fast      18 in 100  barely read
$shapes = array(
    //            t0  t1  t2  t3  t4  t5  t6  t7  t8  t9 t10 t11 t12 t13 t14   end
    'good'   => array(4,  5,  5,  6,  8, 10, 10, 12, 10, 12, 10,  5,  2,  1,  0,   45),
    'fast'   => array(30, 22, 12, 8,  7,  6,  5,  4,  3,  2,  1,  0,  0,  0,  0,   6),
    'barely' => array(10, 14, 16, 18, 16, 10,  6,  4,  3,  2,  1,  0,  0,  0,  0,   8),
);
$days = array(0, 1, 3, 6, 9, 13, 18, 22, 27, 31, 34);
$weight = array(9, 10, 9, 10, 9, 9, 8, 10, 9, 9, 8);

$last = 0;
$made = 0;
do {
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') AND ID > %d ORDER BY ID LIMIT 2000",
        $last
    ));
    $rows = array();
    $names = array();
    foreach ($ids as $id) {
        $id = (int) $id;
        $last = $id;
        $roll = crc32('life' . $id) % 100;
        $shape = $roll < 15 ? 'good' : ($roll < 27 ? 'good' : ($roll < 62 ? 'good' : ($roll < 82 ? 'fast' : 'barely')));
        $total = $roll < 15 ? crc32('n' . $id) % 9 : (int) round(pow(10, 1.3 + (crc32('n' . $id) % 240) / 100));
        $google = ($roll >= 15 && $roll < 27) ? 0 : (55 + crc32('g' . $id) % 35) / 100;
        if ($total === 0) {
            continue;
        }
        $names[] = $wpdb->prepare('(UNHEX(%s), %d, %s, %s)', md5('p:' . $id), $id, '', gmdate('Y-m-d', time() - 86400 * 34));
        foreach ($days as $k => $ago) {
            $n = (int) round($total * $weight[$k] / 100);
            foreach (array(1 => (int) round($n * $google), 3 => $n - (int) round($n * $google)) as $src => $visits) {
                if ($visits < 1) {
                    continue;
                }
                $t = array();
                $given = 0;
                for ($i = 0; $i <= 14; $i++) {
                    $t[$i] = (int) floor($visits * $shapes[$shape][$i] / 100);
                    $given += $t[$i];
                }
                $t[$shape === 'good' ? 7 : ($shape === 'fast' ? 0 : 3)] += $visits - $given;
                $end = (int) round($visits * $shapes[$shape][15] / 100);
                $rows[] = "(DATE_SUB(UTC_DATE(), INTERVAL {$ago} DAY), UNHEX('" . md5('p:' . $id) . "'), {$src}, 1, {$visits}, " . ($visits * 40) . ', '
                    . implode(', ', $t) . ', ' . ($visits - $end) . ", 0, 0, 0, {$end})";
            }
            // A few visits with no input seen, and a few bots, so those columns are not empty.
            if ($k % 4 === 0 && $n > 20) {
                $rows[] = "(DATE_SUB(UTC_DATE(), INTERVAL {$ago} DAY), UNHEX('" . md5('p:' . $id) . "'), 0, 2, " . (int) ($n / 10) . ', 0, ' . (int) ($n / 10) . ', 0,0,0,0,0,0,0,0,0,0,0,0,0,0, ' . (int) ($n / 10) . ', 0,0,0,0)';
            }
        }
        $made++;
    }
    foreach (array_chunk($names, 1000) as $part) {
        $wpdb->query("INSERT IGNORE INTO {$urls} (uh, pid, path, first_day) VALUES " . implode(',', $part));
    }
    $cols = 'day, uh, src, bin, n, secs';
    for ($i = 0; $i <= 14; $i++) {
        $cols .= ", t{$i}";
    }
    $cols .= ', d0, d1, d2, d3, d4';
    foreach (array_chunk($rows, 1000) as $part) {
        $wpdb->query("INSERT INTO {$daily} ({$cols}) VALUES " . implode(',', $part));
    }
} while ($ids);

// Two addresses that are not posts, as a list page and the blog index would be.
foreach (array('/category/dating/' => 310, '/page/2/' => 44) as $path => $visits) {
    $uh = md5('u:' . $path);
    $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$urls} (uh, pid, path, first_day) VALUES (UNHEX(%s), 0, %s, UTC_DATE())", $uh, $path));
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$daily} (day, uh, src, bin, n, secs, t3, t5, d1, d4) VALUES (DATE_SUB(UTC_DATE(), INTERVAL 2 DAY), UNHEX(%s), 1, 1, %d, %d, %d, %d, %d, %d)",
        $uh, $visits, $visits * 30, (int) ($visits / 2), $visits - (int) ($visits / 2), $visits - (int) ($visits / 5), (int) ($visits / 5)
    ));
}

// Each made-up visit lasted the middle of its time group.
require_once __DIR__ . '/middles.php';
esq_test_fill_middles($wpdb, $daily);

WP_CLI::success("Made-up visits for {$made} pages, " . $wpdb->get_var("SELECT COUNT(*) FROM {$daily}") . ' rows of tallies.');
