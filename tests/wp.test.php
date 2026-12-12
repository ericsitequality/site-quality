<?php
require_once __DIR__ . '/middles.php';
/**
 * The summary and the screen's questions, checked inside the local WordPress test copy.
 * Empties the tallies of that copy first. Never run it against a real site.
 *
 *   bash .local/wp.sh eval-file tests/wp.test.php
 */

global $wpdb;
if (strpos((string) get_option('home'), '127.0.0.1') === false) {
    WP_CLI::error('This is not the local test copy.');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';

$GLOBALS['checks'] = 0;
$GLOBALS['failed'] = 0;
function check($name, $got, $want)
{
    $GLOBALS['checks']++;
    if ($got !== $want) {
        $GLOBALS['failed']++;
        echo "FAIL  {$name}: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n";
    }
}

$p = $wpdb->prefix;
$daily = "{$p}esq_daily";
$urls = "{$p}esq_urls";
$pages = "{$p}esq_pages";

// ---- small pieces
check('words: plain', erics_site_quality_words('<p>One two <b>three</b></p><!-- wp:x --> four'), 4);
check('words: caption tag does not count, its text does', erics_site_quality_words('[caption id="a"]<img src="x"> A photo[/caption] ' . str_repeat('word ', 300)), 302);
check('words: short text drawn by a builder is unknown', erics_site_quality_words('[vc_row][vc_column text="hello there"][/vc_column][/vc_row] hi'), null);
check('words: long text with a builder tag is counted', erics_site_quality_words('[quiz id="3"] ' . str_repeat('word ', 400)), 400);
check('words: accents', erics_site_quality_words('café déjà vu'), 3);
check('words: paragraphs stored on one line do not run together', erics_site_quality_words('<p>One two.</p><p>Three <b>f</b>our</p><ul><li>five</li><li>six</li></ul>'), 6);
// Text kept for a page beside its main text: a product's short description, custom fields, a builder's field.
$field = 'Plenty of power behind the play button, and room to grow later.';
check('words: text in other fields is added to the main text', erics_site_quality_words('<p>One two three.</p>', array('<ul><li>Four words right here</li></ul>', $field)), 3 + 4 + 12);
check('words: a copy of what is already counted is not counted twice', erics_site_quality_words('<p>' . $field . '</p>', array($field, strtoupper($field), 'Another piece of real text')), 12 + 5);
check('words: settings, addresses and code are not text', erics_site_quality_words('Hi there', array('Open Sans', 'top left', 'https://example.com/a b c d', '2024-05-07 10:00:00', 'a{color:red} b c d e', 'display: flex; margin: auto; color: red')), 2);
check('words: text inside a list kept as JSON is found, its styling is not', erics_site_quality_words('', array(wp_json_encode(array(array('settings' => array('title' => 'A heading of five words', 'custom_css' => 'four plain words here', 'link' => array('url' => 'one two three four')), 'elements' => array(array('settings' => array('editor' => '<p>Body text of five words</p>')))))))), 10);
check('words: text inside a serialized list is found', erics_site_quality_words('', array(serialize(array('a' => array('text' => 'Five plain words in here', 'id' => 'abcdefghijklmnop'))))), 5);
check('words: short text on a page a builder keeps is unknown', erics_site_quality_words('Two words', array(), true), null);
check('words: a builder page with enough text in its field is counted', erics_site_quality_words('', array(wp_json_encode(array('text' => 'A sentence of six words here. ' . str_repeat('word ', 300)))), true), 306);
check('words: a short page with a block drawn by code is unknown', erics_site_quality_words('<!-- wp:latest-posts {"postsToShow":3} /--> hi'), null);
check('words: a short page of plain blocks is counted', erics_site_quality_words("<!-- wp:paragraph {\"align\":\"center\"} --><p>hi there</p><!-- /wp:paragraph -->\n\n<!-- wp:paragraph --><p>again</p><!-- /wp:paragraph -->"), 3);
$pattern = (int) wp_insert_post(array('post_title' => 'Esq Pattern', 'post_status' => 'publish', 'post_type' => 'wp_block', 'post_content' => '<p>Five words in the pattern</p>'));
check('words: a saved pattern the page points to is read', erics_site_quality_words('<!-- wp:block {"ref":' . $pattern . '} /--> hi'), 6);
wp_delete_post($pattern, true);
// Through the summary's own first step: fields are read, a builder page with no text is unknown, and the daily
// pass over every address keeps the count of a page that was not changed.
$field_page = (int) wp_insert_post(array('post_title' => 'Esq Field Page', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => 'Two words'));
$built_page = (int) wp_insert_post(array('post_title' => 'Esq Built Elsewhere', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => ''));
update_post_meta($field_page, 'main_content_0_text', '<p>' . $field . '</p>');
update_post_meta($field_page, '_main_content_0_text', 'field_0123456789abc and three more words');
update_post_meta($field_page, 'rank_math_description', 'A description written for the search results only.');
update_post_meta($built_page, '_bricks_page_content_2', array(array('id' => 'a', 'name' => 'image')));
$lengths = function () use ($wpdb, $pages, $field_page, $built_page) {
    return array_map(function ($w) {
        return $w === null ? null : (int) $w;
    }, $wpdb->get_col("SELECT words FROM {$pages} WHERE pid IN ({$field_page}, {$built_page}) ORDER BY pid"));
};
erics_site_quality_step_posts($wpdb, array('phase' => 'posts', 'cursor' => $field_page - 1, 'full' => false, 'num' => 1, 'posts' => 0));
check('fields: a named field counts, a hidden one and a search plugin\'s do not; a builder page with no text is unknown', $lengths(), array(2 + 12, null));
update_post_meta($field_page, 'main_content_1_text', 'Six more words, added without saving.');
erics_site_quality_step_posts($wpdb, array('phase' => 'posts', 'cursor' => $field_page - 1, 'full' => true, 'num' => 2, 'posts' => 0));
check('fields: the daily pass keeps the count of a page that was not changed', $lengths(), array(2 + 12, null));
$wpdb->query("UPDATE {$pages} SET modified = NULL WHERE pid = {$field_page}");
erics_site_quality_step_posts($wpdb, array('phase' => 'posts', 'cursor' => $field_page - 1, 'full' => false, 'num' => 3, 'posts' => 0));
check('fields: a page whose date was forgotten is counted again', $lengths(), array(2 + 12 + 6, null));
$wpdb->query("DELETE FROM {$pages} WHERE pid IN ({$field_page}, {$built_page})");
wp_delete_post($field_page, true);
wp_delete_post($built_page, true);
check('folder of /2021/03/audit/', erics_site_quality_dir('/2021/03/audit/'), '/2021/03/');
check('folder of /about/', erics_site_quality_dir('/about/'), '/');
check('folder of /', erics_site_quality_dir('/'), '/');
check('folder of /a/b', erics_site_quality_dir('/a/b'), '/a/');

// ---- the database's middle time agrees with the PHP one
$wpdb->query("DELETE FROM {$p}esq_sums");
mt_srand(7);
$cases = array();
for ($k = 0; $k < 300; $k++) {
    $g = array();
    for ($i = 0; $i <= 14; $i++) {
        $g[] = mt_rand(0, 9) < 4 ? 0 : mt_rand(0, $k % 3 === 0 ? 3 : 400);
    }
    if (array_sum($g) === 0) {
        $g[mt_rand(0, 14)] = 1;
    }
    // Every visit gets a time of its own inside its group, so the seconds are as uneven as real ones.
    $u = array();
    foreach ($g as $i => $count) {
        list($low, $high) = erics_site_quality_time_span($i);
        $u[$i] = 0;
        for ($v = 0; $v < $count; $v++) {
            $u[$i] += mt_rand($low, $high);
        }
        // Now and then seconds that cannot be right for the group: both readings have to treat them alike.
        if ($k % 15 === 7 && $count > 0) {
            $u[$i] = mt_rand(0, 2) * $count * 4000;
        }
    }
    $cases[md5('m' . $k)] = array($g, $u);
    $wpdb->query("INSERT INTO {$p}esq_sums (uh, h, t" . implode(', t', range(0, 14)) . ', u' . implode(', u', range(0, 14)) . ', gt' . implode(', gt', range(0, 14)) . ', gu' . implode(', gu', range(0, 14)) . ")
        VALUES (UNHEX('" . md5('m' . $k) . "'), " . array_sum($g) . ', ' . implode(', ', $g) . ', ' . implode(', ', $u) . ', ' . implode(', ', $g) . ', ' . implode(', ', $u) . ')');
}
$differ = 0;
$some = 0;
foreach ($wpdb->get_results("SELECT LOWER(HEX(s.uh)) AS uh, " . erics_site_quality_median_sql('s') . " AS m, " . erics_site_quality_median_sql('s', 'g') . " AS gm FROM {$p}esq_sums s", ARRAY_A) as $row) {
    $want = erics_site_quality_median($cases[$row['uh']][0], $cases[$row['uh']][1]);
    $some += $want > 0 ? 1 : 0;
    if ((int) $row['m'] !== $want || (int) $row['gm'] !== $want) {
        $differ++;
    }
}
check('middle time: database and PHP agree to the second on 300 made-up pages', array($differ, $some > 250), array(0, true));
$wpdb->query("INSERT INTO {$p}esq_sums (uh) VALUES (UNHEX('" . md5('nothing') . "'))");
check('middle time: no visits, no figure', $wpdb->get_var("SELECT " . erics_site_quality_median_sql('s') . " FROM {$p}esq_sums s WHERE uh = UNHEX('" . md5('nothing') . "')"), null);
$wpdb->query("DELETE FROM {$p}esq_sums");

// ---- a known set of visits on real posts of the copy
$wpdb->query("TRUNCATE {$daily}");
$wpdb->query("TRUNCATE {$urls}");
$wpdb->query("TRUNCATE {$pages}");
delete_option('erics_site_quality_build');
update_option('erics_site_quality_period', 28, false);

// Seven long posts of one length, so that they are similar pages and are judged against each other.
$length = function ($words) {
    foreach (array(600, 1500, 3000) as $n => $edge) {
        if ($words < $edge) {
            return $n + 1;
        }
    }
    return 4;
};
$sets = array();
foreach ($wpdb->get_results("SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'post' AND LENGTH(post_content) > 12000 AND post_content NOT LIKE '%[%' AND post_date < '2026-01-01' ORDER BY ID LIMIT 120") as $candidate) {
    $sets[$length(erics_site_quality_words($candidate->post_content))][] = (int) $candidate->ID;
}
usort($sets, function ($a, $b) {
    return count($b) - count($a);
});
$alike = array_slice($sets[0], 0, 7);
check('seven long posts of one length found', count($alike), 7);
$long = array_slice($alike, 0, 5);
$short = (int) $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_name = 'contact-us'");
check('test posts found', count($long) === 5 && $short > 0, true);
list($noGoogle, $fast, $barely, $good, $few) = $long;

/** $groups: visits per time group t0..t14; $end: how many reached the end. */
$visit = function ($uh, $ago, $src, $bin, array $groups, $end = 0) use ($wpdb, $daily) {
    $n = array_sum($groups);
    $t = array_replace(array_fill(0, 15, 0), $groups);
    $wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, n, secs, t" . implode(', t', range(0, 14)) . ", d0, d4)
        VALUES (DATE_SUB(UTC_DATE(), INTERVAL {$ago} DAY), UNHEX('{$uh}'), {$src}, {$bin}, {$n}, 0, " . implode(', ', $t) . ', ' . ($n - $end) . ", {$end})");
    // Each of these made-up visits lasted the middle of its time group.
    esq_test_fill_middles($wpdb, $daily);
};
$name = function ($uh, $pid, $path) use ($wpdb, $urls) {
    $wpdb->query($wpdb->prepare("INSERT INTO {$urls} (uh, pid, path, first_day) VALUES (UNHEX(%s), %d, %s, UTC_DATE())", $uh, $pid, $path));
};
$key = function ($id) {
    return md5('p:' . $id);
};

$visit($key($noGoogle), 2, 3, 1, array(7 => 30), 20);              // 30 people from other sites, none from Google
$visit($key($fast), 2, 1, 1, array(0 => 15, 1 => 9, 7 => 16), 4);  // 40 from Google, 24 gone inside 15 seconds
$visit($key($barely), 2, 1, 1, array(4 => 40), 2);                 // 40 from Google, all between 20 and 30 seconds on a long piece
$visit($key($good), 1, 1, 1, array(10 => 20), 15);                 // 20 today-ish and 20 a week ago, 3 to 5 minutes each
$visit($key($good), 8, 1, 1, array(10 => 20), 15);
$visit($key($good), 1, 1, 3, array(0 => 500));                     // bots do not count
$visit($key($good), 1, 1, 2, array(4 => 10), 0);                   // 10 people who read the first screen for 20 to 30 seconds and never touched it: they count
$visit($key($few), 2, 1, 1, array(7 => 3), 1);                     // 3 visits: too few to judge
$visit($key($short), 2, 1, 1, array(6 => 40), 30);                 // the short contact page, read fine
$visit($key($few), 40, 1, 1, array(7 => 3));                       // 40 days ago: outside the period, and it makes the measuring older than the period
// A second short page with three visits from Google: too few to score, and short, so it is called thin.
$thin = (int) $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_name = 'disclosure'");
check('a second short page found', $thin > 0, true);
$visit($key($thin), 2, 1, 1, array(7 => 3), 1);
foreach (array($noGoogle, $fast, $barely, $good, $few, $short, $thin) as $id) {
    $name($key($id), $id, '/whatever-the-page-said/');
}
// The case this tool exists for: people arrive from Google, look for a few seconds and go back without
// touching the page. Twelve of them, plus four who stayed and scrolled.
$glance = $alike[5];
$visit($key($glance), 2, 1, 2, array(0 => 9, 1 => 3));
$visit($key($glance), 2, 1, 1, array(9 => 4), 2);
$name($key($glance), $glance, '/whatever/');
// Twelve people arrived from Google on another page and their leaving messages never came (browser closed
// by the phone, connection lost). They came, so they count as visits; nothing is claimed about their time.
$lost = $alike[6];
$wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, a) VALUES (DATE_SUB(UTC_DATE(), INTERVAL 2 DAY), UNHEX('" . $key($lost) . "'), 1, 2, 12)");
$name($key($lost), $lost, '/whatever/');
$name(md5('u:/category/a/'), 0, '/category/a/');
$visit(md5('u:/category/a/'), 2, 1, 1, array(7 => 12), 3);
$name(md5('u:/category/b/x/'), 0, '/category/b/x/');
$visit(md5('u:/category/b/x/'), 2, 4, 1, array(7 => 3));
$name(md5('u:/only-bots/'), 0, '/only-bots/');
$visit(md5('u:/only-bots/'), 2, 0, 3, array(0 => 99));
$name($key(999999), 999999, '/a-post-that-is-gone/');
$visit($key(999999), 2, 1, 1, array(7 => 50));

$build = function () use ($wpdb) {
    $calls = 0;
    do {
        $state = erics_site_quality_refresh(30, $calls === 0);
        $calls++;
    } while ($state['phase'] !== 'done' && $calls < 50);
    check('build: no database error', (string) $wpdb->last_error, '');
    return $state;
};
$row = function ($uh) use ($wpdb, $pages) {
    return $wpdb->get_row("SELECT * FROM {$pages} WHERE uh = UNHEX('{$uh}')", ARRAY_A);
};
$verdict = function ($uh) use ($row) {
    $r = $row($uh);
    return $r ? $r['cls'] . '/' . $r['why'] : 'missing';
};

$state = $build();
$total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page')");
check('build: finished', $state['phase'], 'done');
check('build: measuring covers the period', (int) $state['covered'], 1);
// The copy has a post and a page that both claim /about/. Only the one that really opens there is listed.
$total--;
check('listed: every published page plus the two lists', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages}"), $total + 2);
check('listed: one entry for an address two entries claim, the one that opens there', array_map('intval', $wpdb->get_col("SELECT pid FROM {$pages} WHERE path = '/about/'")), array((int) url_to_postid(home_url('/about/'))));
check('listed: bot-only address is not', $verdict(md5('u:/only-bots/')), 'missing');
check('listed: unpublished post is not', $verdict($key(999999)), 'missing');
check('listed: a post keeps its real address, not the one a browser sent', $row($key($good))['path'], (string) wp_parse_url(get_permalink($good), PHP_URL_PATH));

check('verdict: read well by people from other sites, none from Google: good', $verdict($key($noGoogle)), '2/0');
// The levels come from the score: under 50 is low quality (readers leave fast), 50 to 69 is fair, 70 and over is good.
check('verdict: a score of 42 is low quality', $verdict($key($fast)), '1/2');
check('verdict: a score of 55 is fair, whatever the page\'s length', $verdict($key($barely)), '3/0');
check('kind: the kind of page is noted', array($row($key($good))['kind'], $row($key($short))['kind'], $row(md5('u:/category/a/'))['kind']), array('post', 'page', ''));
check('verdict: good', $verdict($key($good)), '2/0');

// ---- the titles the filter asks for: one for every post in the list, as plain words
$was = (string) get_post_field('post_title', $good, 'raw');
$wpdb->update($wpdb->posts, array('post_title' => 'Tom &amp; Jerry&#8217;s <em>first</em> date'), array('ID' => $good));
ob_start();
erics_site_quality_titles_send($wpdb);
$titles = json_decode(ob_get_clean(), true)['titles'];
$wpdb->update($wpdb->posts, array('post_title' => $was), array('ID' => $good));
check('titles: one for every post in the list, none for an address that is not a post', count($titles), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE pid > 0"));
check('titles: plain words, no tags, no entities', array_column($titles, 1, 0)[$good] ?? null, "Tom & Jerry\u{2019}s first date");
check('verdict: not enough visits', $verdict($key($few)), '0/0');
// ---- the score: every timed visit counts 0 to 100 by its length, recent days weigh more
$score = function ($id) use ($row, $key) {
    $r = $row($key($id));
    return array($r['score'] === null ? null : (int) $r['score'], $r['gscore'] === null ? null : (int) $r['gscore']);
};
check('score: 15 visits under 5 s (0), 9 of 5 to 10 s (10) and 16 of a minute or more (100)', $score($fast), array(42, 42));
check('score: every visit between 20 and 30 s counts 55', $score($barely), array(55, 55));
check('score: a minute or more counts in full, whatever the page\'s length', array($score($noGoogle)[0], $score($short)[0]), array(100, 90));
// 20 visits of 3 to 5 minutes and 10 of 20 to 30 s yesterday (weight 977), 20 of 3 to 5 minutes eight days ago (weight 831):
// (977 * 2550 + 831 * 2000) / (977 * 30 + 831 * 20) = 90.4. With every visit weighing the same it would be 91.
check('score: a day counts for less the older it is', $score($good), array(90, 90));
check('score: the weight halves every 30 days', array(erics_site_quality_weight(gmdate('Y-m-d'), gmdate('Y-m-d')), erics_site_quality_weight(gmdate('Y-m-d', time() - 30 * 86400), gmdate('Y-m-d')), erics_site_quality_weight(gmdate('Y-m-d', time() - 90 * 86400), gmdate('Y-m-d'))), array(1000, 500, 125));
check('score: a page with fewer than 5 timed visits has none', $score($few), array(null, null));
check('score: visits that never reported a time do not make one', $score($lost), array(null, null));
check('score: a page nobody visited has none', $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE visits = 0 AND score IS NOT NULL"), '0');
check('verdict: a short page that people read is good; its length is not held against it', $verdict($key($short)), '2/0');
check('verdict: a short page with too few visits to score is thin', array($verdict($key($thin)), $score($thin)), array('1/4', array(null, null)));
// A page every site has, known by the last part of its address, is never called thin, in any of the five languages.
$usual = $wpdb->get_row("SELECT words, signs & 32 AS thin FROM {$pages} WHERE kind = 'page' AND path LIKE '%/disclaimer/'", ARRAY_A);
check('verdict: a short page every site has is not called thin', array((int) $usual['words'] > 0 && (int) $usual['words'] < 300, (int) $usual['thin']), array(true, 0));
$names = erics_site_quality_short_by_nature();
check('usual pages: the list has no name twice, and only small letters, digits, hyphens and underscores', array(count($names) === count(array_unique($names)), preg_grep('/^[a-z0-9_-]+$/', $names, PREG_GREP_INVERT)), array(true, array()));
check('usual pages: one from each language is in it', array_values(array_intersect(array('contact-us', 'aviso-legal', 'mentions-legales', 'impressum', 'fale-conosco'), $names)), array('contact-us', 'aviso-legal', 'mentions-legales', 'impressum', 'fale-conosco'));
check('usual pages: a page about the site is not in the list', array_values(array_intersect(array('about', 'about-us', 'blog', 'news', 'home', 'faq'), $names)), array());
// A page the site's settings name is not called thin either, whatever its address; without the setting it is again.
update_option('woocommerce_terms_page_id', $thin);
$build();
check('usual pages: a page named in the settings is not thin', array((int) $wpdb->get_var("SELECT signs & 32 FROM {$pages} WHERE pid = {$thin}"), in_array($thin, erics_site_quality_named_pages(), true)), array(0, true));
delete_option('woocommerce_terms_page_id');
$build();
check('usual pages: without the setting it is thin again', (int) $wpdb->get_var("SELECT signs & 32 FROM {$pages} WHERE pid = {$thin}"), 32);
check('verdict: nothing is called barely read any more', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE why = 3 OR gwhy = 3"), 0);
$lo = $row($key($lost));
check('arrived, never reported: counted as visits from Google, no time claimed', array((int) $lo['visits'], (int) $lo['google'], $lo['med'], $lo['quick']), array(12, 12, null, null));
check('arrived, never reported: not called good or bad on reading', $lo['cls'] . '/' . $lo['why'], '0/0');
$gl = $row($key($glance));
check('glance and leave: the visitors who never touched the page are counted', array((int) $gl['visits'], (int) $gl['google'], (int) $gl['quick']), array(16, 16, 75));
check('glance and leave: the page is marked, readers leave fast', $gl['cls'] . '/' . $gl['why'], '1/2');
check('verdict: a list with visits from Google is good', $verdict(md5('u:/category/a/')), '2/0');
check('verdict: without Search Console a list with no visits from Google is not judged on that', $verdict(md5('u:/category/b/x/')), '0/0');

$g = $row($key($good));
check('figures: people who touched the page and people who did not, never bots', (int) $g['visits'], 50);
check('figures: Google visits', (int) $g['google'], 50);
check('figures: middle time between 3 and 5 minutes', (int) $g['med'], 226);
check('figures: quick exits', (int) $g['quick'], 0);
check('figures: reached end', (int) $g['fin'], 60);
$f = $row($key($fast));
check('figures: quick exits of the fast page', (int) $f['quick'], 60);
check('figures: outside the period does not count', (int) $row($key($few))['visits'], 3);
$quiet = $wpdb->get_row("SELECT * FROM {$pages} WHERE visits = 0 AND pid > 0 AND words >= 300 AND pub < DATE_SUB(UTC_DATE(), INTERVAL 28 DAY) LIMIT 1", ARRAY_A);
check('verdict: a page nobody visited is not low for that: no sign, no level yet', $quiet['cls'] . '/' . $quiet['why'] . '/' . $quiet['signs'], '0/0/0');

// ---- a build that was cut off does not count a day twice
$again = erics_site_quality_build_state();
$again['phase'] = 'visits';
$again['cursor'] = gmdate('Y-m-d', time() - 86400);
$again['open'] = 1;
$again['num']++;
$wpdb->query("INSERT INTO {$p}esq_sums (uh, h, t10) VALUES (UNHEX('" . $key($good) . "'), 40, 40)");
update_option('erics_site_quality_build', $again, false);
$wpdb->query($wpdb->prepare("UPDATE {$pages} SET seen = %d", $again['num']));
do {
    $state = erics_site_quality_refresh(30);
} while ($state['phase'] !== 'done');
check('cut off build: visits counted once', (int) $row($key($good))['visits'], 50);
check('cut off build: working table left empty', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_sums"), 0);

// ---- what the screen is handed: the whole summary, one short row per address
$data = erics_site_quality_data($wpdb);
$by = array();
foreach ($data['rows'] as $r) {
    $by[$r[0]] = $r;
}
check('data: one row per address', array(count($data['rows']), count($by)), array($total + 2, $total + 2));
check('data: about the summary', array($data['about']['period'], $data['about']['from'], $data['about']['to'], $data['about']['collecting'], $data['about']['today'], $data['about']['num'] > 0), array('28', gmdate('Y-m-d', time() - 27 * 86400), gmdate('Y-m-d'), true, gmdate('Y-m-d'), true));
check('data: the first day anything was measured', $data['about']['first'], gmdate('Y-m-d', time() - 40 * 86400));
$g = $by[(string) wp_parse_url(get_permalink($good), PHP_URL_PATH)];
check('data: a row carries verdict, reason, from Google, visits, middle time, words, quick exits, reached end', array($g[1], $g[2], $g[3], $g[4], $g[5], $g[6] > 300, $g[7], $g[8]), array(2, 0, 50, 50, 226, true, 0, 60));
check('data: published as a number that sorts by date', $g[9], (int) get_the_date('Ymd', $good));
check('data: without Search Console the Google figures are missing', array($g[10], $g[11], $g[12], $g[13]), array(null, null, null, null));
check('data: a good page carries no sign', $g[14], 0);
check('data: the score and the followed links, of all visits and of Google\'s', array_slice($g, 24, 4), array(90, 0, 90, 0));
$f = $by[(string) wp_parse_url(get_permalink($fast), PHP_URL_PATH)];
check('data: the bottom pane, six time groups, five depths, six sources', $f[15], '15,9,0,0,16,0,36,0,0,0,4,0,40,0,0,0,0');
$lo = $by[(string) wp_parse_url(get_permalink($lost), PHP_URL_PATH)];
check('data: arrived and never reported has visits and empty bars', array($lo[4], $lo[15]), array(12, '0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0'));
check('data: an address nobody visited has no bars', $by[$quiet['path']][15], null);
check('data: a list that is not a post is in it', isset($by['/category/a/']), true);
ob_start();
erics_site_quality_data_send($wpdb);
check('data: sent a part at a time it reads the same', json_decode(ob_get_clean(), true), $data);

// ---- the same reading from the visits that came from Google alone
// A list that people from other sites read at length and people from Google leave at once: good for everyone, low for Google's visitors.
$mixed = md5('u:/mixed/');
$name($mixed, 0, '/mixed/');
$visit($mixed, 2, 3, 1, array(10 => 40), 30);
$visit($mixed, 2, 1, 1, array(0 => 12), 0);
// The site's days are kept once read, and a real visit never lands on a day older than yesterday. This test
// just wrote one two days back, so the kept days are dropped and all of them are read again.
$again = erics_site_quality_build_state();
$again['site_to'] = '';
update_option('erics_site_quality_build', $again, false);
$build();
$m = $row($mixed);
check('Google visitors: the page as everyone reads it is good', array($m['cls'] . '/' . $m['why'], (int) $m['visits'], (int) $m['google'], (int) $m['quick']), array('2/0', 52, 12, 23));
check('Google visitors: read by them alone, readers leave fast', $m['gcls'] . '/' . $m['gwhy'], '1/2');
check('Google visitors: their middle time, quick exits and reached end', array((int) $m['gmed'], (int) $m['gquick'], (int) $m['gfin']), array(3, 100, 0));
check('Google visitors: their bars, six time groups and five depths', $m['gdet'], '12,0,0,0,0,0,12,0,0,0,0');
$g = $row($key($good));
check('Google visitors: a page all of whose visits came from Google reads the same both ways', array((int) $g['gmed'], (int) $g['gquick'], (int) $g['gfin'], $g['gcls'] . '/' . $g['gwhy']), array((int) $g['med'], (int) $g['quick'], (int) $g['fin'], '2/0'));
$n = $row($key($noGoogle));
check('Google visitors: a page with none of them has no figures and no level', array($n['gmed'], $n['gquick'], $n['gcls'] . '/' . $n['gwhy']), array(null, null, '0/0'));
check('Google visitors: too few of them is not enough visits', $row($key($few))['gcls'] . '/' . $row($key($few))['gwhy'], '0/0');
check('Google visitors: a page read the same by both has the same level', array($row($key($barely))['cls'] . '/' . $row($key($barely))['why'], $row($key($barely))['gcls'] . '/' . $row($key($barely))['gwhy']), array('3/0', '3/0'));

$data = erics_site_quality_data($wpdb);
$by = array();
foreach ($data['rows'] as $r) {
    $by[$r[0]] = $r;
}
check('data: a row has 28 values', count($by['/mixed/']), 28);
check('data: the post behind an address, 0 for a list', array($by['/mixed/'][16], $by[(string) wp_parse_url(get_permalink($good), PHP_URL_PATH)][16]), array(0, (int) $good));
check('data: the reading from Google\'s visitors', array_slice($by['/mixed/'], 17, 7), array(1, 2, 3, 100, 0, 2, '12,0,0,0,0,0,12,0,0,0,0'));
ob_start();
erics_site_quality_data_send($wpdb);
check('data: sent a part at a time it still reads the same', json_decode(ob_get_clean(), true), $data);
// ---- the whole site over time
$site = $data['about']['site'];
$people = function ($where) use ($wpdb, $daily) {
    return (int) $wpdb->get_var("SELECT COALESCE(SUM(n + a), 0) FROM {$daily} WHERE bin IN (1, 2) AND {$where}");
};
check('site timeline: by day, from the first measured day to today', array($site['all']['step'], count($site['all']['v']), $site['all']['start']), array(1, 41, gmdate('Y-m-d', time() - 40 * 86400)));
check('site timeline: every visit by a person is in it once', array_sum($site['all']['v']), $people('1 = 1'));
check('site timeline: the visits from Google', array_sum($site['google']['v']), $people('src = 1'));
// The programs kept out of the figures: one number for each day the visits cover, on its own day.
$programs = array();
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT day, SUM(n) AS n FROM {$daily} WHERE bin = 3 AND uh = UNHEX(%s) GROUP BY day", ERICS_SITE_QUALITY_BOTS_KEY), ARRAY_A) as $r) {
    if ((int) $r['n'] > 0 && $r['day'] >= $site['all']['start']) {
        $programs[(string) $r['day']] = (int) $r['n'];
    }
}
$botDays = array();
foreach ($site['bots'] as $nth => $n) {
    if ($n) {
        $botDays[gmdate('Y-m-d', strtotime($site['all']['start'] . ' 00:00:00 UTC') + $nth * 86400)] = $n;
    }
}
ksort($programs);
check('site timeline: the programs kept out, a number for every day the visits cover', array(count($site['bots']), $botDays), array(count($site['all']['dv']), $programs));
$botDay = gmdate('Y-m-d', time() - 3 * 86400);
$botHad = $wpdb->get_var($wpdb->prepare("SELECT n FROM {$daily} WHERE day = %s AND bin = 3 AND uh = UNHEX(%s)", $botDay, ERICS_SITE_QUALITY_BOTS_KEY));
erics_site_quality_bots($wpdb, $daily, $botDay, 7);
$botList = erics_site_quality_bots_daily($wpdb, $site['all']['start'], count($site['all']['dv']));
check('...seven more programs three days ago sit on that day and on no other', array($botList[count($botList) - 4] - $site['bots'][count($botList) - 4], array_sum($botList) - array_sum($site['bots'])), array(7, 7));
if ($botHad === null) {
    $wpdb->query($wpdb->prepare("DELETE FROM {$daily} WHERE day = %s AND bin = 3 AND uh = UNHEX(%s)", $botDay, ERICS_SITE_QUALITY_BOTS_KEY));
} else {
    erics_site_quality_bots($wpdb, $daily, $botDay, -7);
}
check('site timeline: the period to today', $site['all']['now'][0], $people('day > DATE_SUB(UTC_DATE(), INTERVAL 28 DAY)'));
check('site timeline: no period before it while the measuring is younger than two periods', $site['all']['was'], null);
check('site timeline: a day with nobody has visits 0 and no figures', array($site['all']['v'][40 - 5], $site['all']['t'][40 - 5]), array(0, null));
check('site timeline: a day with too few visits has its visits and no figures', array($site['all']['v'][0], $site['all']['t'][0]), array(3, null));
$two = 40 - 2;
check('site timeline: two days ago, the figures of that day', array($site['all']['v'][$two], $site['all']['q'][$two] !== null, $site['all']['e'][$two] !== null), array($people('day = DATE_SUB(UTC_DATE(), INTERVAL 2 DAY)'), true, true));
check('site timeline: the smallest number of visits a step is read from', $data['about']['min'], 5);

// A day that is over is not read again; yesterday and today are.
$site_table = "{$p}esq_site";
$wpdb->query("UPDATE {$site_table} SET n = 777 WHERE day IN (DATE_SUB(UTC_DATE(), INTERVAL 30 DAY), DATE_SUB(UTC_DATE(), INTERVAL 1 DAY))");
$build();
check('site days: an old day is kept as it was, yesterday is read again', array(
    (int) $wpdb->get_var("SELECT n FROM {$site_table} WHERE day = DATE_SUB(UTC_DATE(), INTERVAL 30 DAY)"),
    (int) $wpdb->get_var("SELECT n FROM {$site_table} WHERE day = DATE_SUB(UTC_DATE(), INTERVAL 1 DAY)"),
), array(777, $people('day = DATE_SUB(UTC_DATE(), INTERVAL 1 DAY)')));
$again = erics_site_quality_build_state();
$again['site_to'] = '';
update_option('erics_site_quality_build', $again, false);
$build();
check('site days: asked to, every day is read again', (int) $wpdb->get_var("SELECT n FROM {$site_table} WHERE day = DATE_SUB(UTC_DATE(), INTERVAL 30 DAY)"), 0);
check('site days: one row per day since the first', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$site_table}"), 41);

// ---- one address over time
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/timeline.php';
$line = erics_site_quality_timeline($wpdb, $good, '', 28);
$g = $row($key($good));
check('page timeline: the period\'s figures are the list\'s', $line['all']['now'], array((int) $g['visits'], (int) $g['med'], (int) $g['quick'], (int) $g['fin'], (int) $g['score'], (int) $g['went'], 50));
check('page timeline: and for Google\'s visitors', $line['google']['now'], array((int) $g['google'], (int) $g['gmed'], (int) $g['gquick'], (int) $g['gfin'], (int) $g['gscore'], (int) $g['gwent'], 50));
check('page timeline: the same steps as the site\'s', array($line['all']['step'], count($line['all']['v']), $line['all']['start']), array($site['all']['step'], count($site['all']['v']), $site['all']['start']));
check('page timeline: bots are not in it', array_sum($line['all']['v']), 50);
check('page timeline: yesterday and a week ago', array($line['all']['v'][39], $line['all']['v'][32], $line['all']['t'][32]), array(30, 20, 240));
$line = erics_site_quality_timeline($wpdb, 0, '/mixed/', 28);
check('page timeline: a list is found by its address', array($line['all']['now'][0], $line['google']['now']), array(52, array(12, 3, 100, 0, 0, 0, 12)));
$line = erics_site_quality_timeline($wpdb, $few, '', 28);
check('page timeline: too few visits gives the visits and no figures', $line['all']['now'], array(3, null, null, null, null, null, 3));
$line = erics_site_quality_timeline($wpdb, 0, '/nobody-was-here/', 28);
check('page timeline: an address without visits is all zeros', array(array_sum($line['all']['v']), $line['all']['now']), array(0, array(0, null, null, null, null, null, 0)));
check('page timeline: a period that is not offered falls back on 28 days', erics_site_quality_timeline($wpdb, $good, '', 5)['all']['now'][0], 50);
$pass = erics_site_quality_pass();
check('pass: the one just made is good', erics_site_quality_pass_ok($pass), true);
check('pass: a changed one, an old one and an empty one are not', array(
    erics_site_quality_pass_ok($pass . '0'),
    erics_site_quality_pass_ok('9' . $pass),
    erics_site_quality_pass_ok('1000000000.' . substr($pass, strpos($pass, '.') + 1)),
    erics_site_quality_pass_ok(''),
), array(false, false, false, false));

// ---- timelines by week, with a period before
$days = array();
for ($d = 0; $d < 130; $d++) {
    // 14 visits a day, 20 to 30 seconds each; in the last 28 days 1 to 1.5 minutes each.
    $tally = erics_site_quality_tally();
    $tally['n'] = 14;
    $tally['t'][$d < 28 ? 7 : 4] = 14;
    $tally['u'][$d < 28 ? 7 : 4] = 14 * ($d < 28 ? 75 : 25);
    $tally['d'][0] = 7;
    $tally['d'][4] = 7;
    $days[gmdate('Y-m-d', time() - $d * 86400)] = $tally;
}
$weeks = erics_site_quality_series($days, gmdate('Y-m-d', time() - 129 * 86400), gmdate('Y-m-d'), gmdate('Y-m-d', time() - 27 * 86400), gmdate('Y-m-d'), 10);
check('by week: whole weeks only, the last ending today', array($weeks['step'], count($weeks['v']), $weeks['start']), array(7, 18, gmdate('Y-m-d', time() - (18 * 7 - 1) * 86400)));
check('by week: 98 visits a week', array_values(array_unique($weeks['v'])), array(98));
check('by week: the middle time rises in the last four weeks', array($weeks['t'][13], $weeks['t'][14], $weeks['t'][17]), array(25, 75, 75));
check('by week: now and the period before', array($weeks['now'], $weeks['was']), array(array(392, 75, 0, 50, 100, 0, 392), array(392, 25, 0, 50, 55, 0, 392)));
$dayByDay = array();
foreach ($weeks['v'] as $nth => $total) {
    $dayByDay[] = array_sum(array_slice($weeks['dv'], $nth * 7, 7)) === $total;
}
check('by week: the visits of every single day are there too, and add up to each week', array(count($weeks['dv']), in_array(false, $dayByDay, true)), array(count($weeks['v']) * 7, false));
$young = erics_site_quality_series($days, gmdate('Y-m-d', time() - 40 * 86400), gmdate('Y-m-d'), gmdate('Y-m-d', time() - 27 * 86400), gmdate('Y-m-d'), 10);
check('by day: measuring younger than two periods has no period before', array($young['step'], $young['was']), array(1, null));
check('by day: never fewer than 28 days are shown', count(erics_site_quality_series(array(), gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d'), gmdate('Y-m-d', time() - 27 * 86400), gmdate('Y-m-d'), 10)['v']), 28);

// ---- a shorter period
update_option('erics_site_quality_period', 7, false);
$build();
check('7 days: only this week counts', (int) $row($key($good))['visits'], 30);
update_option('erics_site_quality_period', 28, false);

// ---- the live sign: what changed since the screen last asked
$build();
$wpdb->query("UPDATE {$urls} SET seen_at = 0, came_at = 0, came_src = 0");
$wpdb->query("DELETE FROM {$p}esq_live");
$quiet_now = erics_site_quality_live($wpdb, time() - 60, '28');
check('live: nothing arrived, nothing to say', array($quiet_now['hour'], $quiet_now['latest'], $quiet_now['pages'], abs($quiet_now['now'] - time()) < 3), array(0, null, array(), true));
$wpdb->query($wpdb->prepare("UPDATE {$urls} SET seen_at = %d, came_at = %d, came_src = 1 WHERE uh = UNHEX(%s)", time() - 5, time() - 5, $key($good)));
$wpdb->query($wpdb->prepare("UPDATE {$urls} SET seen_at = %d WHERE uh = UNHEX(%s)", time() - 400, $key($fast)));
$wpdb->query($wpdb->prepare("INSERT INTO {$p}esq_live (slot, n) VALUES (%d, 2), (%d, 5), (%d, 9)", intdiv(time(), 300), intdiv(time(), 300) - 6, intdiv(time(), 300) - 20));
$now = erics_site_quality_live($wpdb, time() - 60, '28');
$g = $row($key($good));
check('live: the page that changed comes with the figures the list holds', $now['pages'], array(array((int) $good, (string) $wpdb->get_var($wpdb->prepare("SELECT path FROM {$urls} WHERE uh = UNHEX(%s)", $key($good))), $now['pages'][0][2] ?? 0, 1, (int) $g['visits'], (int) $g['google'], (int) $g['med'], (int) $g['quick'], (int) $g['fin'], (int) $g['gmed'], (int) $g['gquick'], (int) $g['gfin'], 50, 50)));
check('live: people in the last hour (older arrivals are left out), and the latest arrival', array($now['hour'], $now['latest']['pid'], $now['latest']['src'], time() - $now['latest']['at'] < 10), array(7, (int) $good, 1, true));
check('live: asked from further back, the earlier change comes too', count(erics_site_quality_live($wpdb, time() - 900, '28')['pages']), 2);
check('live: never further back than an hour', count(erics_site_quality_live($wpdb, 0, '28')['pages']), 2);
$about = erics_site_quality_data_about($wpdb);
check('data: when the summary was made, the latest arrival, and what counts as thin', array($about['built'] > time() - 600, $about['latest']['pid'], $about['thin']), array(true, (int) $good, 300));
check('data: where the levels begin, what the site needs, and what a visit counts', array($about['low'], $about['good'], $about['site_min'], $about['credit'], $about['half']), array(50, 70, 30, array(0, 10, 25, 40, 55, 75, 90), 30));
check('data: every timed visit by a person that is kept', $about['timed'], (int) $wpdb->get_var("SELECT SUM(n) FROM {$daily} WHERE bin IN (1, 2)"));
check('data: the site\'s visits of the chosen days by time group, seven groups and the rest', array(count($about['site']['all']['dist']), array_sum($about['site']['all']['dist']), array_sum($about['site']['google']['dist'])), array(8, $about['site']['all']['now'][6], $about['site']['google']['now'][6]));

// ---- a range of the person's own choosing
$ago = function ($n) {
    return gmdate('Y-m-d', time() - $n * 86400);
};
check('days: the last 28 by default', array_slice(erics_site_quality_span(), 0, 5), array('key' => '28', 'from' => $ago(27), 'to' => $ago(0), 'days' => 28, 'custom' => false));
check('days: a range is read from its two days', erics_site_quality_span($ago(10) . ':' . $ago(5)), array('key' => $ago(10) . ':' . $ago(5), 'from' => $ago(10), 'to' => $ago(5), 'days' => 6, 'custom' => true));
check('days: one day is a range too', erics_site_quality_span($ago(3) . ':' . $ago(3))['days'], 1);
foreach (array(
    'ends after today' => $ago(3) . ':' . $ago(-1), 'last day before the first' => $ago(3) . ':' . $ago(5), 'begins before the days that are kept' => $ago(500) . ':' . $ago(5),
    'not a day' => '2026-02-30:' . $ago(0), 'nonsense' => "x' OR 1=1", 'a number that is not offered' => '13',
) as $what => $wrong) {
    check('days: ' . $what . ' is read as the last 28 days', erics_site_quality_span($wrong)['key'], '28');
}
$sweep = erics_site_quality_series($days, $ago(129), $ago(0), $ago(40), $ago(29), 10);
check('range: now is read from its days, was from as many days before', array($sweep['now'], $sweep['was'], count($sweep['v'])), array(array(168, 25, 0, 50, 55, 0, 168), array(168, 25, 0, 50, 55, 0, 168), 18));
$across = erics_site_quality_series($days, $ago(129), $ago(0), $ago(30), $ago(25), 10);
check('range: across the change, the middle time moves', array($across['now'][0], $across['was'][0], $across['now'][1] > $across['was'][1]), array(84, 84, true));
check('range: the first day a timeline reads reaches back to the days before the range', erics_site_quality_series_from($ago(0), $ago(380), $ago(370)) <= $ago(391), true);
check('range: a recent one still reads a year for the steps', erics_site_quality_series_from($ago(0), $ago(10), $ago(5)), $ago(364));

update_option('erics_site_quality_range', $ago(10) . ':' . $ago(5), false);
check('range: chosen, the summary is due again', erics_site_quality_is_stale(), true);
$build();
$inside = function ($uh, $from, $to) use ($wpdb, $daily) {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(n + a), 0) FROM {$daily} WHERE uh = UNHEX(%s) AND bin IN (1, 2) AND day BETWEEN %s AND %s", $uh, $from, $to));
};
check('range: only the visits of its days count', array((int) $row($key($good))['visits'], $inside($key($good), $ago(10), $ago(5)) > 0), array($inside($key($good), $ago(10), $ago(5)), true));
check('range: visits after its last day are left out', (int) $row($key($good))['visits'] < $inside($key($good), $ago(10), $ago(0)), true);
$about = erics_site_quality_data_about($wpdb);
check('range: the summary says which days it covers', array($about['period'], $about['from'], $about['to']), array($ago(10) . ':' . $ago(5), $ago(10), $ago(5)));
$line = erics_site_quality_timeline($wpdb, (int) $good, '', $ago(10) . ':' . $ago(5));
check('range: a page\'s timeline reads the same days as the list', $line['all']['now'][0], (int) $row($key($good))['visits']);
check('range: the site\'s timeline too', $about['site']['all']['now'][0], (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(n + a), 0) FROM {$daily} WHERE bin IN (1, 2) AND day BETWEEN %s AND %s", $ago(10), $ago(5))));
delete_option('erics_site_quality_range');
check('range: dropped, the last 28 days are back', erics_site_quality_span()['key'], '28');

// ---- measuring younger than the period: the build says so, and nobody is told "no Google visits"
$wpdb->query("DELETE FROM {$daily} WHERE day < DATE_SUB(UTC_DATE(), INTERVAL 20 DAY)");
$state = $build();
check('young measuring: not covered', (int) $state['covered'], 0);
check('young measuring: the page without Google visits is read on its merits', $verdict($key($noGoogle)), '2/0');
check('young measuring: nobody has that reason', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE why = 1"), 0);

// ---- depth figures cleared for a day
// A day whose depth figures were cleared (they could not be trusted): those visits still count as visits and
// keep their times, but "reached end" is worked out from the visits whose depth is known.
$visit(md5('u:/depth/part/'), 3, 1, 1, array(7 => 10), 10);
$visit(md5('u:/depth/part/'), 2, 1, 1, array(7 => 10), 5);
$visit(md5('u:/depth/none/'), 3, 1, 1, array(7 => 10), 10);
$wpdb->query("UPDATE {$daily} SET d0 = 0, d1 = 0, d2 = 0, d3 = 0, d4 = 0 WHERE day = DATE_SUB(UTC_DATE(), INTERVAL 3 DAY) AND uh IN (UNHEX('" . md5('u:/depth/part/') . "'), UNHEX('" . md5('u:/depth/none/') . "'))");
$name(md5('u:/depth/part/'), 0, '/depth/part/');
$name(md5('u:/depth/none/'), 0, '/depth/none/');
$build();
$dp = $row(md5('u:/depth/part/'));
check('depth cleared for one day: all 20 visits count, reached end comes from the 10 with a known depth', array((int) $dp['visits'], (int) $dp['fin']), array(20, 50));
$dn = $row(md5('u:/depth/none/'));
check('depth cleared for every visit: reached end is left empty, the rest stays', array((int) $dn['visits'], $dn['fin'], (int) $dn['quick']), array(10, null, 0));

// ---- visits that followed a link count in full, however short
// Of the fast page's 40 visits, 10 of the 15 under 5 s and 2 of the 9 of 5 to 10 s ended with a link followed:
// 10 * 100 + 5 * 0 + 2 * 100 + 7 * 10 + 16 * 100 = 2870 over 40 visits = 71.75.
$wpdb->query("UPDATE {$daily} SET k = 12, k0 = 10, k1 = 2 WHERE uh = UNHEX('" . $key($fast) . "') AND bin = 1");
// A day that is over is not read again for the site's timeline, so say that it has to be (as an update of the plugin does).
update_option('erics_site_quality_build', array('site_to' => '') + (array) get_option('erics_site_quality_build'), false);
$build();
$f = $row($key($fast));
check('followed a link: the short visits that led somewhere count in full', array((int) $f['score'], (int) $f['went'], (int) $f['gscore'], (int) $f['gwent']), array(72, 30, 72, 30));
check('followed a link: those short visits are not quick exits (12 of the 24 under 15 s led somewhere)', array((int) $f['quick'], (int) $f['gquick'], (int) $f['visits']), array(30, 30, 40));
$line = erics_site_quality_timeline($wpdb, (int) $fast, '', 28);
check('followed a link: the page\'s timeline reads the same', array($line['all']['now'][4], $line['all']['now'][5], $line['all']['s'][count($line['all']['s']) - 3], $line['all']['k'][count($line['all']['k']) - 3]), array(72, 30, 72, 30));
$site = erics_site_quality_data($wpdb)['about']['site'];
$all = $wpdb->get_row("SELECT SUM(n) n, SUM(k) k FROM {$daily} WHERE bin IN (1, 2) AND day > DATE_SUB(UTC_DATE(), INTERVAL 28 DAY)", ARRAY_A);
check('followed a link: the whole site counts them too', array($site['all']['now'][5], $site['all']['now'][6]), array((int) round(100 * $all['k'] / $all['n']), (int) $all['n']));
// A tally that claims more followed links than visits in a group (it cannot, unless a row was written wrongly) never lifts a score over 100.
$wpdb->query("UPDATE {$daily} SET k = 99, k0 = 99 WHERE uh = UNHEX('" . $key($fast) . "') AND bin = 1");
$build();
check('followed a link: never more than the visits there are', array((int) $row($key($fast))['score'] <= 100, (int) $row($key($fast))['went']), array(true, 100));

// ---- quick exits of 60% or more: low quality, whatever the score
// Five visits: three of 10 to 15 s, two of 3 to 5 minutes. The score is (25 + 25 + 25 + 100 + 100) / 5 = 55, which
// alone would be fair; three of the five left at once.
$quitMost = md5('u:/quit/most/');
$visit($quitMost, 2, 3, 1, array(2 => 3, 10 => 2));
$name($quitMost, 0, '/quit/most/');
// Under the line: seven visits, four of 10 to 15 s, three long. 4 in 7 is 57%. (100 + 300) / 7 = 57.
$quitUnder = md5('u:/quit/under/');
$visit($quitUnder, 2, 5, 1, array(2 => 4, 10 => 3));  // these seven came from an AI assistant
$name($quitUnder, 0, '/quit/under/');
// A page people pass through: three of five under 5 s, one of them by following a link. Two in five left
// without doing anything. (100 + 0 + 0 + 100 + 100) / 5 = 60.
$quitThrough = md5('u:/quit/through/');
$visit($quitThrough, 2, 3, 1, array(0 => 3, 10 => 2));
$name($quitThrough, 0, '/quit/through/');
$wpdb->query("UPDATE {$daily} SET k = 1, k0 = 1 WHERE uh = UNHEX('{$quitThrough}') AND bin = 1");
$build();
$q = $row($quitMost);
check('quick exits: three of five is low quality, on a score that would be fair', array((int) $q['score'], (int) $q['quick'], (int) $q['signs'], $verdict($quitMost)), array(55, 60, 2, '1/2'));
check('quick exits: nobody came from Google, so that reading says nothing', array($q['gscore'], $q['gquick'], (int) $q['gsigns']), array(null, null, 0));
$q = $row($quitUnder);
check('quick exits: four of seven is under the line', array((int) $q['score'], (int) $q['quick'], $verdict($quitUnder)), array(57, 57, '3/0'));
check('sources: visits from an AI assistant are counted as their own source, the last of the six', array_slice(explode(',', (string) $q['det']), 11), array('0', '0', '0', '0', '0', '7'));
$q = $row($quitThrough);
check('quick exits: a short visit that followed a link is not one', array((int) $q['score'], (int) $q['quick'], $verdict($quitThrough)), array(60, 40, '3/0'));
$line = erics_site_quality_timeline($wpdb, 0, '/quit/through/', 28);
check('quick exits: the page\'s timeline reads them the same way', $line['all']['now'][2], 40);
// The fast page: 24 of 40 under 15 s, and by now its tally says 17 of those followed a link (all 15 under 5 s, 2 of 5 to 10 s).
check('quick exits: the fast page is good now, its short visits led somewhere', array((int) $row($key($fast))['quick'], $verdict($key($fast))), array(18, '2/0'));
foreach (array($quitMost, $quitUnder, $quitThrough) as $uh) {
    $wpdb->query("DELETE FROM {$daily} WHERE uh = UNHEX('{$uh}')");
    $wpdb->query("DELETE FROM {$urls} WHERE uh = UNHEX('{$uh}')");
}

// ---- with Search Console: a page is low quality only on a sign that it is
$state = $build();
$pick = function ($where, $n = 1) use ($wpdb, $pages) {
    return $wpdb->get_results("SELECT path, HEX(uh) uh, pid FROM {$pages} WHERE {$where} ORDER BY path LIMIT {$n}", ARRAY_A);
};
$quietOld = $pick("visits = 0 AND pid > 0 AND words >= 300 AND pub < DATE_SUB(UTC_DATE(), INTERVAL 400 DAY)", 9);
$readWell = $pick('cls = 2 AND pid > 0');
$readSoSo = $pick('cls = 3 AND pid > 0');
$leftFast = $pick('why = 2 AND pid > 0');
check('signs: pages to try them on were found', array(count($quietOld), count($readWell), count($readSoSo), count($leftFast)), array(9, 1, 1, 1));
// The two that people read: their visitors from Google become visitors from another site. A page with a visit from
// Google is never said to get none, whatever Search Console counts, and these two are to show what is said of a
// page that is read and not found.
foreach (array($readWell[0], $readSoSo[0]) as $page) {
    $wpdb->query("UPDATE {$daily} SET src = 3 WHERE uh = UNHEX('{$page['uh']}') AND src = 1");
}
check('signs: the two read pages have no visit from Google left', array((string) $wpdb->last_error, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE src = 1 AND uh IN (UNHEX('{$readWell[0]['uh']}'), UNHEX('{$readSoSo[0]['uh']}'))")), array('', 0));
// One of the quiet pages becomes three months old.
$youngId = (int) $quietOld[8]['pid'];
$wasDate = $wpdb->get_row($wpdb->prepare("SELECT post_date, post_date_gmt FROM {$wpdb->posts} WHERE ID = %d", $youngId), ARRAY_A);
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = DATE_SUB(NOW(), INTERVAL 90 DAY), post_date_gmt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY), post_modified_gmt = UTC_TIMESTAMP() WHERE ID = %d", $youngId));
clean_post_cache($youngId);
erics_site_quality_google_save(array('refresh' => 'rt-1', 'access' => 'at-1', 'expires' => time() + 3000, 'property' => home_url('/'), 'since' => time()));
$span = erics_site_quality_span();
update_option('erics_site_quality_search', array('period' => $span['key'], 'fetched' => time(), 'start' => gmdate('Y-m-d', time() - 30 * 86400), 'end' => gmdate('Y-m-d', time() - 3 * 86400), 'pages' => 9, 'year' => time(), 'year_from' => gmdate('Y-m-d', time() - 367 * 86400), 'year_to' => gmdate('Y-m-d', time() - 3 * 86400)), false);
$wpdb->query("DELETE FROM {$p}esq_search");
// What Google says about each: in its index or not (idx 1, 2), clicks and impressions of the last 3 months,
// its average place times ten, clicks and impressions of the 12 months.
$google = function ($path, $idx, $rc, $ri, $pos, $yc, $yi) use ($wpdb, $p) {
    $wpdb->query($wpdb->prepare("INSERT INTO {$p}esq_search (ph, path, checked, idx, coverage, rc, ri, pos, yc, yi) VALUES (UNHEX(MD5(%s)), %s, UTC_TIMESTAMP(), %d, %s, %d, %d, %d, %d, %d)", $path, $path, $idx, $idx === 2 ? 'Crawled - currently not indexed' : 'Submitted and indexed', $rc, $ri, $pos, $yc, $yi));
};
$google($quietOld[0]['path'], 1, 0, 0, 0, 0, 40);       // over a year old, shown 40 times in the year, never clicked
$google($quietOld[1]['path'], 1, 0, 0, 0, 0, 0);        // the same, and never shown either
$google($quietOld[2]['path'], 1, 0, 30, 110, 0, 30);    // never clicked, but Google places it 11th
$google($quietOld[3]['path'], 1, 0, 12, 455, 9, 300);   // 9 clicks earlier in the year, none in the last 3 months
$google($quietOld[4]['path'], 1, 0, 12, 150, 9, 300);   // the same, placed 15th
$google($quietOld[5]['path'], 2, 0, 0, 0, 0, 0);        // Google keeps it out of its index
$google($quietOld[6]['path'], 1, 1, 50, 300, 3, 200);   // a few clicks in the year
$google($quietOld[7]['path'], 1, 0, 9, 320, 4, 90);     // 4 clicks earlier, none lately: too few to say it lost them
$google($quietOld[8]['path'], 1, 0, 0, 0, 0, 0);        // three months old, no clicks yet
$google($readWell[0]['path'], 2, 0, 0, 0, 0, 0);        // read well by people, kept out of the index (a sales page)
$google($readSoSo[0]['path'], 1, 0, 0, 0, 0, 5);        // read so-so, over a year old, no click in the year
$google($leftFast[0]['path'], 1, 0, 80, 50, 0, 80);     // readers leave fast, and Google places it 5th
// The day Google last read one of them, as its inspection told.
$wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET crawled = '2026-11-12 08:30:00' WHERE path = %s", $quietOld[3]['path']));
$build();
$sign = function (array $page) use ($wpdb, $pages) {
    $r = $wpdb->get_row("SELECT cls, why, signs FROM {$pages} WHERE uh = UNHEX('{$page['uh']}')", ARRAY_A);
    return $r['cls'] . '/' . $r['why'] . '/' . $r['signs'];
};
check('signs: over a year old and no click from Google in 12 months is "No Google visits": noted, and not low quality', $sign($quietOld[0]), '4/1/4');
check('signs: never shown by Google either is a second sign', $sign($quietOld[1]), '4/1/12');
check('signs: a place of 20 or better keeps a page from being low for missing clicks', $sign($quietOld[2]), '0/0/0');
check('signs: clicks earlier in the year and none in the last 3 months: it lost them', $sign($quietOld[3]), '4/1/16');
check('signs: a good place protects from that too', $sign($quietOld[4]), '0/0/0');
check('signs: kept out of Google\'s index', $sign($quietOld[5]), '1/5/1');
check('signs: a page with clicks in the year carries none', $sign($quietOld[6]), '0/0/0');
check('signs: a handful of clicks earlier is not "lost"', $sign($quietOld[7]), '0/0/0');
check('signs: a page younger than a year is not judged on missing clicks', $sign($quietOld[8]), '0/0/0');
check('signs: a page people read well is good whatever Google does with it', $sign($readWell[0]), '2/0/0');
check('signs: a page read so-so with no Google visits in a year stays fair, and says so', $sign($readSoSo[0]), '3/1/4');
check('signs: a good place does not excuse readers who leave fast', $sign($leftFast[0]), '1/2/2');
// Search Console counts no click, yet this site timed people arriving from Google: its own count is believed.
$arrivals = array();
$arrived = function (array $page, $ago, $src, $bin) use ($wpdb, $p, &$arrivals) {
    $day = gmdate('Y-m-d', time() - $ago * 86400);
    $arrivals[] = (int) $wpdb->query($wpdb->prepare("INSERT INTO {$p}esq_daily (day, uh, src, bin, n, secs) VALUES (%s, UNHEX(%s), %d, %d, 1, 40)", $day, $page['uh'], $src, $bin));
    return array($day, $page['uh'], $src, $bin);
};
$put = array(
    $arrived($quietOld[0], 200, 1, 1),   // a person from Google, 200 days ago
    $arrived($quietOld[1], 200, 2, 1),   // a person from another search engine
    $arrived($quietOld[1], 201, 1, 3),   // a program that named Google
    $arrived($quietOld[3], 200, 1, 1),   // a person from Google, before the last 3 months
);
$build();
check('signs: a visit from Google this site timed itself ends "No Google visits"', $sign($quietOld[0]), '0/0/0');
check('signs: a visit from another search engine or from a program does not', $sign($quietOld[1]), '4/1/12');
check('signs: a visit from Google before the last 3 months leaves "Lost its Google visits"', $sign($quietOld[3]), '4/1/16');
$put[] = $arrived($quietOld[3], 60, 1, 2);
$build();
check('signs: one in the last 3 months ends it', $sign($quietOld[3]), '0/0/0');
check('signs: each of those visits was a new line', $arrivals, array(1, 1, 1, 1, 1));
foreach ($put as $one) {
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}esq_daily WHERE day = %s AND uh = UNHEX(%s) AND src = %d AND bin = %d", $one[0], $one[1], $one[2], $one[3]));
}
// The whole site's days are read afresh, so none of them keeps a visit that is gone.
$wpdb->query("DELETE FROM {$p}esq_site");
$build();
check('signs: without those visits the signs are back', array($sign($quietOld[0]), $sign($quietOld[1]), $sign($quietOld[3])), array('4/1/4', '4/1/12', '4/1/16'));
// A page people read well that is in the index and gets no click: still good, and the missing visits are noted.
$wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET idx = 1, coverage = '' WHERE path = %s", $readWell[0]['path']));
$wellPub = (string) $wpdb->get_var("SELECT pub FROM {$pages} WHERE uh = UNHEX('{$readWell[0]['uh']}')");
$build();
check('signs: a page people read well keeps its level and says when Google sends nobody', $sign($readWell[0]), $wellPub < gmdate('Y-m-d', time() - 365 * 86400) ? '2/1/12' : '2/0/0');
check('signs: the site score leaves out the pages Google sends nobody to', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE cls = 4 AND (score IS NOT NULL OR signs & 35)"), 0);
$wpdb->query($wpdb->prepare("UPDATE {$p}esq_search SET idx = 2, coverage = 'Crawled - currently not indexed' WHERE path = %s", $readWell[0]['path']));
$build();
check('signs: the rows the screen takes carry them', (int) (array_column(erics_site_quality_data($wpdb)['rows'], 14, 0)[$quietOld[1]['path']] ?? -1), 12);
// The figures behind the signs go to the screen too, after the columns: when the page last changed, the clicks of
// the last 3 months, the clicks and impressions of the 12 months, the average place times ten, the day Google
// last read it. A row ends where its last known figure is.
$screenRow = function ($path) use ($wpdb) {
    foreach (erics_site_quality_data($wpdb)['rows'] as $one) {
        if ($one[0] === $path) {
            return $one;
        }
    }
    return array();
};
$changedDay = (int) $wpdb->get_var("SELECT DATE_FORMAT(modified, '%Y%m%d') FROM {$pages} WHERE uh = UNHEX('{$quietOld[3]['uh']}')");
check('figures: a page\'s last change, its Google figures and the day Google read it reach the screen', array($changedDay > 20000000, array_slice($screenRow($quietOld[3]['path']), 28)), array(true, array($changedDay, 0, 9, 300, 455, 20261112)));
check('figures: a page Google was never asked to read ends at its average place', array(count($screenRow($quietOld[4]['path'])), array_slice($screenRow($quietOld[4]['path']), 29)), array(33, array(0, 9, 300, 150)));
// A page Google refused only days ago is given its week.
$wasRefused = $wpdb->get_row($wpdb->prepare("SELECT post_date, post_date_gmt FROM {$wpdb->posts} WHERE ID = %d", (int) $quietOld[5]['pid']), ARRAY_A);
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = DATE_SUB(NOW(), INTERVAL 3 DAY), post_date_gmt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY), post_modified_gmt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE ID = %d", (int) $quietOld[5]['pid']));
clean_post_cache((int) $quietOld[5]['pid']);
$build();
check('signs: not indexed counts from a week after publishing', $sign($quietOld[5]), '0/0/0');
// Back to how it was: no Search Console, the posts' own dates.
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = %s, post_date_gmt = %s, post_modified_gmt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 SECOND) WHERE ID = %d", $wasDate['post_date'], $wasDate['post_date_gmt'], $youngId));
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_date = %s, post_date_gmt = %s, post_modified_gmt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 SECOND) WHERE ID = %d", $wasRefused['post_date'], $wasRefused['post_date_gmt'], (int) $quietOld[5]['pid']));
clean_post_cache($youngId);
clean_post_cache((int) $quietOld[5]['pid']);
delete_option('erics_site_quality_google');
delete_option('erics_site_quality_search');
$wpdb->query("DELETE FROM {$p}esq_search");
$build();
check('signs: without Search Console nothing is said in Google\'s name', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE signs & 29 OR gsigns & 29 OR yclicks IS NOT NULL OR crawled IS NOT NULL"), 0);
check('figures: without Search Console a row ends at the day the page last changed', count($screenRow($quietOld[3]['path'])), 29);

// ---- excluding a page: it is still measured, and counts towards nothing
$wpdb->query("DELETE FROM {$p}esq_out");
delete_option('erics_site_quality_out');
$build();
$siteN = function () use ($wpdb, $p) {
    return (int) $wpdb->get_var("SELECT COALESCE(SUM(n), 0) FROM {$p}esq_site");
};
$ofPage = function ($uh) use ($wpdb, $daily) {
    return (int) $wpdb->get_var("SELECT COALESCE(SUM(n), 0) FROM {$daily} WHERE uh = UNHEX('{$uh}') AND bin IN (1, 2)");
};
$flag = function ($path) use ($wpdb) {
    foreach (erics_site_quality_data($wpdb)['rows'] as $one) {
        if ($one[0] === $path) {
            // An excluded page's row runs to place 34, which says so; any other row ends before it.
            return (count($one) > 34 ? 'full' : 'short') . '/' . (int) ($one[34] ?? 0);
        }
    }
    return 'not listed';
};
$allBefore = $siteN();
$goodPath = (string) $row($key($good))['path'];
$goodVisits = (int) $row($key($good))['visits'];
check('exclude: the page has visits to leave out', $ofPage($key($good)) > 0 && $allBefore > $ofPage($key($good)), true);
check('exclude: nothing is excluded to begin with', array($flag($goodPath), erics_site_quality_is_stale()), array('short/0', false));
check('exclude: a post and a list are named', erics_site_quality_exclude($wpdb, array(array($good, $goodPath), array(0, '/category/a/'), array(0, 'no-slash'), 'junk'), true), 2);
check('exclude: both are kept by their key', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_out WHERE uh IN (UNHEX('" . $key($good) . "'), UNHEX('" . md5('u:/category/a/') . "'))"), 2);
check('exclude: the summary is due again', erics_site_quality_is_stale(), true);
check('exclude: the screen is told at once, before any build', array($flag($goodPath), $flag('/category/a/')), array('full/1', 'full/1'));
$build();
check('exclude: the whole site\'s days are read without them', $siteN(), $allBefore - $ofPage($key($good)) - $ofPage(md5('u:/category/a/')));
check('exclude: the page keeps its own figures', (int) $row($key($good))['visits'], $goodVisits);
check('exclude: the summary is up to date after the build', erics_site_quality_is_stale(), false);
// A visit to an excluded page is still measured, and still left out of the site's days.
$visit($key($good), 0, 1, 1, array(10 => 5), 5);
$build();
check('exclude: a new visit to the page is measured and left out', array($ofPage($key($good)) > 0, $siteN()), array(true, $allBefore - ($ofPage($key($good)) - 5) - $ofPage(md5('u:/category/a/'))));
// Clearing the collected data keeps the person's choice.
check('include: one of the two comes back', erics_site_quality_exclude($wpdb, array(array(0, '/category/a/')), false), 1);
$build();
check('include: its visits count again', array($flag('/category/a/'), $siteN()), array('short/0', $allBefore + 5 - $ofPage($key($good))));
erics_site_quality_exclude($wpdb, array(array($good, $goodPath)), false);
$build();
check('include: everything counts again', array($flag($goodPath), $siteN(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_out")), array('short/0', $allBefore + 5, 0));

// ---- a plan for a page: the person's own mark, kept beside the page
$wpdb->query("DELETE FROM {$p}esq_plan");
// What the screen is told about a page's plan: the values after place 33 of its row, or how long a row without one is.
$planOf = function ($path) use ($wpdb) {
    foreach (erics_site_quality_data($wpdb)['rows'] as $one) {
        if ($one[0] === $path) {
            return count($one) > 35 ? array_slice($one, 34) : 'none';
        }
    }
    return 'not listed';
};
$apart = function () use ($wpdb) {
    return erics_site_quality_data_about($wpdb)['plans'];
};
$goodScores = array((int) $row($key($good))['score'], (int) $row($key($good))['gscore']);
$today = (int) gmdate('Ymd');
$refuse = function ($query) use ($p) {
    return strpos($query, "INSERT INTO {$p}esq_plan ") === 0 ? '' : $query;
};
add_filter('query', $refuse);
check('plan: a failed insert is reported', erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'set', 1), false);
remove_filter('query', $refuse);
check('plan: nothing is planned to begin with', array($planOf($goodPath), $apart()), array('none', array()));
check('plan: a post and a list are named', erics_site_quality_plan($wpdb, array(array($good, $goodPath), array(0, '/category/a/'), array(0, 'no-slash'), 'junk'), 'set', 2), 2);
check('plan: the screen has it with the page\'s row, and the summary is not due again', array($planOf($goodPath), $planOf('/category/a/'), erics_site_quality_is_stale()), array(array(0, 2, '', null, null, null), array(0, 2, '', null, null, null), false));
check('plan: what is not a plan changes nothing', array(erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'set', 9), erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'set', 6), $planOf($goodPath)[1]), array(0, 0, 2));
erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'note', "  Add the <b>2026</b>\n figures  ");
check('plan: a note is one line of plain words, and leaves the plan', $planOf($goodPath), array(0, 2, 'Add the 2026 figures', null, null, null));
erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'note', str_repeat('é', 300));
check('plan: a note is 190 characters at most', mb_strlen($planOf($goodPath)[2]), 190);
erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'note', 'Add the 2026 figures');
erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'set', 1);
check('plan: another plan takes its place and the note stays', $planOf($goodPath), array(0, 1, 'Add the 2026 figures', null, null, null));
erics_site_quality_plan($wpdb, array(array($good, $goodPath), array(0, '/never-planned/')), 'done');
check('plan: done keeps today and the two scores of that day', $planOf($goodPath), array(0, 1, 'Add the 2026 figures', $today, $goodScores[0], $goodScores[1]));
check('plan: done is for pages with a plan only', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_plan"), 2);
$wpdb->query("UPDATE {$pages} SET score = 3 WHERE uh = UNHEX('" . $key($good) . "')");
erics_site_quality_plan($wpdb, array(array($good, $goodPath), array(0, '/category/a/')), 'done');
erics_site_quality_plan($wpdb, array(array($good, $goodPath), array(0, '/category/a/')), 'set', 4);
check('plan: a plan that is done is left as it was, by "done" again and by a new plan', array($planOf($goodPath), $planOf('/category/a/')[1]), array(array(0, 1, 'Add the 2026 figures', $today, $goodScores[0], $goodScores[1]), 2));
$wpdb->query("UPDATE {$pages} SET score = {$goodScores[0]} WHERE uh = UNHEX('" . $key($good) . "')");
erics_site_quality_exclude($wpdb, array(array($good, $goodPath)), true);
check('plan: an excluded page says both', $planOf($goodPath)[0], 1);
erics_site_quality_exclude($wpdb, array(array($good, $goodPath)), false);
erics_site_quality_plan($wpdb, array(array($good, $goodPath)), 'undone');
check('plan: the way back from done', $planOf($goodPath), array(0, 1, 'Add the 2026 figures', null, null, null));
// A page that is not in the summary (removed, merged into another): its plan is told apart from the rows.
erics_site_quality_plan($wpdb, array(array(0, '/gone/')), 'note', 'Ask the author');
erics_site_quality_plan($wpdb, array(array(987654, '/gone-post/')), 'set', 3);
erics_site_quality_plan($wpdb, array(array(987654, '/gone-post/')), 'done');
$told = $apart();
usort($told, function ($x, $y) { return strcmp($x[1], $y[1]); });
check('plan: the plan of a page outside the summary is told apart, a note alone too', $told, array(array(987654, '/gone-post/', 3, '', $today, null, null), array(0, '/gone/', 6, 'Ask the author', null, null, null)));
erics_site_quality_plan($wpdb, array(array(0, '/gone/'), array($good, $goodPath)), 'note', '');
check('plan: an empty note takes the note away, and the page with nothing else', array(count($apart()), $planOf($goodPath)), array(1, array(0, 1, '', null, null, null)));
erics_site_quality_plan($wpdb, array(array($good, $goodPath), array(987654, '/gone-post/')), 'clear');
check('plan: cleared', array($planOf($goodPath), $apart(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_plan")), array('none', array(), 1));
check('plan: a row without one ends where it did before', count($screenRow($goodPath)) <= 34, true);

// ---- the pages by level, kept day by day so the site score can be drawn over time
$levelsOf = function ($where = '1 = 1') use ($wpdb, $pages) {
    return array_map('intval', $wpdb->get_row("SELECT SUM(cls = 2), SUM(cls = 3), SUM(cls = 1), SUM(score IS NOT NULL), SUM(gcls = 2), SUM(gcls = 3), SUM(gcls = 1), SUM(gscore IS NOT NULL) FROM {$pages} p WHERE {$where}", ARRAY_N));
};
$dayKey = gmdate('Y-m-d');
$choice = erics_site_quality_span()['key'];
$keptLevels = get_option('erics_site_quality_levels');
check('levels: today is kept with the summary, as the pages stand', $keptLevels[$choice][$dayKey], $levelsOf());
$siteNow = erics_site_quality_build_state()['site'];
check('levels: the timeline carries today at its last step, for all visits and for Google\'s', array(end($siteNow['all']['p']), end($siteNow['google']['p']), count($siteNow['all']['p']) === count($siteNow['all']['v'])), array(array_slice($levelsOf(), 0, 4), array_slice($levelsOf(), 4, 4), true));
check('levels: a step takes the last day kept within it, and days outside the timeline are left out',
    erics_site_quality_levels_steps(array('2026-01-09' => array(5, 5, 5, 15, 6, 6, 6, 18), '2026-01-01' => array(1, 1, 1, 3, 2, 2, 2, 6), '2026-01-03' => array(3, 3, 3, 9, 4, 4, 4, 12), '2025-12-31' => array(9, 9, 9, 27, 9, 9, 9, 27), '2026-01-22' => array(9, 9, 9, 27, 9, 9, 9, 27)), '2026-01-01', 7, 3, 0),
    array(array(3, 3, 3, 9), array(5, 5, 5, 15), null));
check('levels: the same for the visits from Google', erics_site_quality_levels_steps(array('2026-01-02' => array(1, 1, 1, 3, 2, 2, 2, 6)), '2026-01-01', 1, 3, 4), array(null, array(2, 2, 2, 6), null));
check('levels: with today kept, the hourly job leaves the summary alone', erics_site_quality_levels_daily(), false);
$keptLevels[$choice] = array(gmdate('Y-m-d', time() - 500 * 86400) => array(9, 9, 9, 27, 9, 9, 9, 27), gmdate('Y-m-d', time() - 3 * 86400) => array(1, 2, 3, 6, 0, 1, 2, 3));
update_option('erics_site_quality_levels', $keptLevels, false);
$numBefore = (int) erics_site_quality_build_state()['num'];
check('levels: without today, the hourly job has the summary made again', array(erics_site_quality_levels_daily(), (int) erics_site_quality_build_state()['num'] > $numBefore), array(true, true));
$keptLevels = get_option('erics_site_quality_levels');
check('levels: earlier days stay, days older than 400 are dropped', array_keys($keptLevels[$choice]), array(gmdate('Y-m-d', time() - 3 * 86400), $dayKey));
// A page the person excluded is left out, as on the screen.
erics_site_quality_exclude($wpdb, array(array($good, $goodPath)), true);
$build();
$without = $levelsOf("NOT EXISTS (SELECT 1 FROM {$p}esq_out o WHERE o.uh = p.uh)");
check('levels: an excluded page is left out', array(get_option('erics_site_quality_levels')[$choice][$dayKey], $without !== $levelsOf()), array($without, true));
// Days chosen by hand do not end today: nothing is kept for them.
$choicesKept = array_keys(get_option('erics_site_quality_levels'));
update_option('erics_site_quality_range', gmdate('Y-m-d', time() - 10 * 86400) . ':' . gmdate('Y-m-d', time() - 5 * 86400), false);
$build();
check('levels: days chosen by hand are not kept', array(array_keys(get_option('erics_site_quality_levels')), array_filter(erics_site_quality_build_state()['site']['all']['p']), erics_site_quality_levels_daily()), array($choicesKept, array(), false));
delete_option('erics_site_quality_range');
$build();

// ---- clearing the data, and starting over
$stale = erics_site_quality_build_state();
update_option('erics_site_quality_period', 7, false);
update_option('erics_site_quality_welcomed', 1, false);
erics_site_quality_clear($wpdb);
$cleared = erics_site_quality_build_state();
check('clear: every measured visit is gone', array((int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily}"), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$urls}"), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_sums"), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_site"), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_live")), array(0, 0, 0, 0, 0));
check('clear: the summary on screen is withdrawn and a new one is due', array($cleared['phase'], $cleared['num'] > $stale['num'], (string) $cleared['shown'], erics_site_quality_is_stale()), array('done', true, '', true));
check('clear: an excluded page stays excluded', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_out"), 1);
check('clear: a page\'s plan stays', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_plan"), 1);
check('clear: the settings stay', array((int) get_option('erics_site_quality_period'), (int) get_option('erics_site_quality_welcomed')), array(7, 1));
check('clear: the pages by level of past days are forgotten', get_option('erics_site_quality_levels', 'none'), 'none');
$build();
check('clear: the pages are still listed, with no visits and no score', array((int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages}") > 100, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE visits > 0 OR score IS NOT NULL OR cls > 1")), array(true, 0));
$about = erics_site_quality_data_about($wpdb);
check('clear: the screen is told nothing is measured yet', array($about['first'], $about['timed'], $about['collecting'], $about['latest']), array(null, 0, false, null));
// The data is cleared while a summary is being made (here: at the moment it first writes to its working table).
// What that summary worked out is of visits that are gone, so it is not shown; the next one starts from nothing.
$visit($key($good), 1, 1, 1, array(10 => 20), 15);
$name($key($good), $good, '/whatever/');
$fired = false;
$midway = function ($query) use (&$fired, $wpdb, $p) {
    if (!$fired && strpos($query, "{$p}esq_sums") !== false && stripos($query, 'INSERT') !== false) {
        $fired = true;
        erics_site_quality_clear($wpdb);
    }
    return $query;
};
add_filter('query', $midway);
$late = erics_site_quality_refresh(30, true);
remove_filter('query', $midway);
$after = erics_site_quality_build_state();
check('clear: it landed while a summary was being made', $fired, true);
check('clear: that summary keeps no pages by level', get_option('erics_site_quality_levels', 'none'), 'none');
check('clear: that summary is not shown and a new one is due', array($after['phase'], (string) $after['shown'], (int) $after['built'], get_transient('erics_site_quality_building'), erics_site_quality_is_stale()), array('done', '', 0, false, true));
$build();
check('clear: the next summary has none of the cleared visits', array((int) $row($key($good))['visits'], (int) $wpdb->get_var("SELECT COUNT(*) FROM {$pages} WHERE visits > 0"), (int) $wpdb->get_var("SELECT COALESCE(SUM(n), 0) FROM {$p}esq_site")), array(0, 0, 0));
update_option('erics_site_quality_search', array('at' => time()), false);
$wpdb->query("INSERT INTO {$p}esq_search (uh) VALUES (UNHEX('" . $key($good) . "'))");
update_option('erics_site_quality_menu', 'tools', false);
erics_site_quality_reset($wpdb);
check('reset: the menu entry is back where it was on the day of install', get_option('erics_site_quality_menu', 'none'), 'none');
check('reset: the visits, what Google sent and the settings are gone', array((int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily}"), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_search"), get_option('erics_site_quality_period', 'none'), get_option('erics_site_quality_welcomed', 'none'), get_option('erics_site_quality_search', 'none'), get_option('erics_site_quality_google', 'none')), array(0, 0, 'none', 'none', 'none', 'none'));
check('reset: no page is excluded any more', array((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_out"), get_option('erics_site_quality_out', 'none')), array(0, 'none'));
check('reset: no page has a plan any more', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_plan"), 0);
check('reset: the key the collector signs with stays, so measuring goes on', (string) get_option('erics_site_quality_key', '') !== '', true);

// ---- an update never makes the dashboard wait on the self-check
$calls = 0;
$answer = 'esq-ok';
$stand_in = function ($pre, $args, $url) use (&$calls, &$answer) {
    if (strpos($url, '/erics-site-quality/c.php') === false) {
        return $pre;
    }
    $calls++;
    return $answer === null ? new WP_Error('http_request_failed', 'no answer') : array('headers' => array(), 'body' => $answer, 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
add_filter('pre_http_request', $stand_in, 10, 3);
wp_clear_scheduled_hook('erics_site_quality_recheck');
update_option('erics_site_quality_version', '0.13.0', false);
update_option('erics_site_quality_mode', 'direct', false);
$answer = null;
erics_site_quality_install();
check('update: the self-check is not made while the person waits', $calls, 0);
check('update: the entrance in use is kept', get_option('erics_site_quality_mode'), 'direct');
check('update: the check is set for a minute later', (bool) wp_next_scheduled('erics_site_quality_recheck'), true);
check('update: the version is the new one', get_option('erics_site_quality_version'), ERICS_SITE_QUALITY_VERSION);
check('update: no line about the page cache on a site that already had the plugin', (bool) get_option('erics_site_quality_cache_note'), false);
check('update: nor the line that recommends Search Console', (bool) get_option('erics_site_quality_console_note'), false);
wp_unschedule_hook('erics_site_quality_recheck');
do_action('erics_site_quality_recheck');
check('update: one check that fails changes nothing, another is set for ten minutes later', array($calls, get_option('erics_site_quality_mode'), (bool) wp_next_scheduled('erics_site_quality_recheck', array(1))), array(1, 'direct', true));
do_action('erics_site_quality_recheck', 1);
check('update: nor does a second', array($calls, get_option('erics_site_quality_mode'), (bool) wp_next_scheduled('erics_site_quality_recheck', array(2))), array(2, 'direct', true));
do_action('erics_site_quality_recheck', 2);
check('update: after three failed checks the entrance is given up', array($calls, get_option('erics_site_quality_mode')), array(3, 'rest'));
$answer = 'esq-ok';
do_action('erics_site_quality_recheck');
check('update: an entrance that answers is used', array($calls, get_option('erics_site_quality_mode')), array(4, 'direct'));
wp_unschedule_hook('erics_site_quality_recheck');
delete_option('erics_site_quality_version');
delete_option('erics_site_quality_mode');
erics_site_quality_install();
check('new site: the self-check is made at once', array($calls, get_option('erics_site_quality_mode'), (bool) wp_next_scheduled('erics_site_quality_recheck')), array(5, 'direct', false));
check('new site: the line about the page cache is set to show', (bool) get_option('erics_site_quality_cache_note'), true);
delete_option('erics_site_quality_cache_note');
// The line that recommends Search Console, and where the entry sits in the menu (both live in the dashboard's code).
require_once dirname(ERICS_SITE_QUALITY_FILE) . '/inc/admin.php';
check('new site: the line that recommends Search Console is set to show', (bool) get_option('erics_site_quality_console_note'), true);
check('new site: it shows while the button is offered and unused', erics_site_quality_console_note(array('offered' => true, 'connected' => false)), true);
check('new site: not where the button is not offered, and it is kept for later', array(erics_site_quality_console_note(array('offered' => false, 'connected' => false)), (bool) get_option('erics_site_quality_console_note')), array(false, true));
check('new site: once connected the line is done with for good', array(erics_site_quality_console_note(array('offered' => true, 'connected' => true)), (bool) get_option('erics_site_quality_console_note')), array(false, false));
check('new site: nothing to show once it is done with', erics_site_quality_console_note(array('offered' => true, 'connected' => false)), false);
check('menu: at the top as installed', erics_site_quality_menu_place(), 'top');
update_option('erics_site_quality_menu', 'tools', false);
check('menu: under Tools when chosen', erics_site_quality_menu_place(), 'tools');
update_option('erics_site_quality_menu', 'somewhere', false);
check('menu: anything else means the top', erics_site_quality_menu_place(), 'top');
delete_option('erics_site_quality_menu');

// ---- days older than the screen can show are deleted, once a day
$oldDay = gmdate('Y-m-d', time() - (ERICS_SITE_QUALITY_RANGE_DAYS + 2) * DAY_IN_SECONDS);
$keptDay = gmdate('Y-m-d', time() - (ERICS_SITE_QUALITY_RANGE_DAYS - 1) * DAY_IN_SECONDS);
$goneKey = md5('esq-test-gone');
$stayKey = md5('esq-test-stays');
$postKey = md5('esq-test-post');
$wpdb->query("INSERT INTO {$p}esq_urls (uh, pid, path, first_day) VALUES (UNHEX('{$goneKey}'), 0, '/esq-test-gone/', '{$oldDay}'), (UNHEX('{$stayKey}'), 0, '/esq-test-stays/', '{$oldDay}'), (UNHEX('{$postKey}'), 987654321, '/esq-test-post/', '{$oldDay}')");
$wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, n) VALUES ('{$oldDay}', UNHEX('{$goneKey}'), 3, 1, 2), ('{$oldDay}', UNHEX('{$stayKey}'), 3, 1, 2), ('{$keptDay}', UNHEX('{$stayKey}'), 3, 1, 2), ('{$oldDay}', UNHEX('{$postKey}'), 3, 1, 2)");
$due = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE day < '" . gmdate('Y-m-d', time() - ERICS_SITE_QUALITY_RANGE_DAYS * DAY_IN_SECONDS) . "'");
$others = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily}") - $due;
delete_option('erics_site_quality_pruned');
$went = erics_site_quality_prune($wpdb);
check('old days: every row older than the screen reaches is deleted, and no other', array($due >= 3, $went, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily}")), array(true, $due, $others));
check('old days: the last day the screen can still show stays', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE day = '{$keptDay}' AND uh = UNHEX('{$stayKey}')"), 1);
check('old days: an address that is not a post goes with its last day; one still seen, and a post, stay', array(
    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_urls WHERE uh = UNHEX('{$goneKey}')"),
    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_urls WHERE uh = UNHEX('{$stayKey}')"),
    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}esq_urls WHERE uh = UNHEX('{$postKey}')"),
), array(0, 1, 1));
$wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, n) VALUES ('{$oldDay}', UNHEX('{$goneKey}'), 3, 1, 2)");
check('old days: only once a day', array(erics_site_quality_prune($wpdb), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE day = '{$oldDay}'")), array(null, 1));
check('old days: the hourly task is the one that does it', has_action('erics_site_quality_hourly') !== false, true);
// A great many at once: a run takes so many and no more, and the next run goes on where it stopped.
$wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, n) VALUES ('{$oldDay}', UNHEX('{$stayKey}'), 3, 1, 2), ('{$oldDay}', UNHEX('{$postKey}'), 3, 1, 2)");
delete_option('erics_site_quality_pruned');
check('old days: a run deletes at most as many as it is allowed, and is not done for the day', array(erics_site_quality_prune($wpdb, 2), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE day = '{$oldDay}'"), get_option('erics_site_quality_pruned', 'none')), array(2, 1, 'none'));
check('old days: the next run takes the rest, and then it is done for the day', array(erics_site_quality_prune($wpdb, 2), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$daily} WHERE day = '{$oldDay}'"), get_option('erics_site_quality_pruned', 'none'), erics_site_quality_prune($wpdb, 2)), array(1, 0, gmdate('Y-m-d'), null));
$wpdb->query("DELETE FROM {$daily} WHERE uh IN (UNHEX('{$goneKey}'), UNHEX('{$stayKey}'), UNHEX('{$postKey}'))");
$wpdb->query("DELETE FROM {$p}esq_urls WHERE uh IN (UNHEX('{$goneKey}'), UNHEX('{$stayKey}'), UNHEX('{$postKey}'))");
delete_option('erics_site_quality_pruned');
remove_filter('pre_http_request', $stand_in, 10);

// ---- "Manage page": set to draft, noindex, redirect to another page, and the way back from each
$had_user = get_current_user_id();
wp_set_current_user(1);
delete_option('erics_site_quality_moved');
$mk = function ($title) {
    return (int) wp_insert_post(array('post_title' => $title, 'post_name' => sanitize_title($title), 'post_status' => 'publish', 'post_type' => 'post', 'post_content' => 'Words.'));
};
$weak = $mk('Esq Manage Weak Page');
$strong = $mk('Esq Manage Strong Page');
$other = $mk('Esq Manage Other Page');
$weak_path = erics_site_quality_post_path($weak);
$strong_path = erics_site_quality_post_path($strong);
$mine = function () use ($wpdb, $weak, $strong, $other) {
    return array_values(array_filter(erics_site_quality_changed($wpdb), function ($c) use ($weak, $strong, $other) {
        return in_array($c[0], array($weak, $strong, $other), true);
    }));
};
check('manage: the address key ignores the last slash, the case and the encoding', array(erics_site_quality_address_key('/A/B%C3%A9/'), erics_site_quality_address_key(''), erics_site_quality_address_key('/')), array('/a/bé', '/', '/'));
check('manage: nothing is changed to begin with', $mine(), array());
$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$pages} (uh, pid, path, dir) VALUES (UNHEX(MD5(%s)), %d, %s, '/')", 'p:' . $weak, $weak, $weak_path));

// set to draft
$wpdb->query("UPDATE {$pages} SET score=29, gscore=30, visits=44 WHERE pid={$weak}");
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'set', 4);
check('draft: done', erics_site_quality_manage($wpdb, 'draft', array($weak), 0), array('done' => 1, 'refused' => 0));
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'done');
$oldPlan = $wpdb->get_row("SELECT was, gwas, snapshot FROM {$p}esq_plan WHERE pid = {$weak}", ARRAY_A);
check('draft: both scores and visits were saved', array((int) $oldPlan['was'], (int) $oldPlan['gwas'], json_decode($oldPlan['snapshot'], true)['visits']), array(29,30,44));
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'clear');
check('draft: the page is a draft, keeps its name, and its address is noted', array(get_post_status($weak), get_post($weak)->post_name, get_post_meta($weak, '_esq_path', true)), array('draft', 'esq-manage-weak-page', $weak_path));
check('draft: the page leaves the summary at once', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$pages} WHERE pid = %d", $weak)), 0);
check('draft: it is listed as changed, in WordPress\'s own word', $mine(), array(array($weak, $weak_path, 1, 'Draft', '')));
check('draft: nothing redirects', erics_site_quality_moved(), array());
check('draft: a second time changes nothing and is not refused', erics_site_quality_manage($wpdb, 'draft', array($weak), 0), array('done' => 1, 'refused' => 0));

// publish again
$date = get_post($weak)->post_date;
check('publish again: done', erics_site_quality_manage($wpdb, 'publish', array($weak), 0), array('done' => 1, 'refused' => 0));
check('publish again: published at its old address and date, and no note is left', array(get_post_status($weak), erics_site_quality_post_path($weak), get_post($weak)->post_date, get_post_meta($weak, '_esq_path', true), $mine()), array('publish', $weak_path, $date, '', array()));
check('publish again: a page that was not set to draft here is refused', erics_site_quality_manage($wpdb, 'publish', array($strong), 0), array('done' => 0, 'refused' => 1));

// redirect to another page: the page is left as it is in WordPress, and only its address leads on
$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$pages} (uh, pid, path, dir) VALUES (UNHEX(MD5(%s)), %d, %s, '/')", 'p:' . $weak, $weak, $weak_path));
$weak_key = erics_site_quality_address_key($weak_path);
$wpdb->query("UPDATE {$pages} SET score=32, gscore=43, visits=89, clicks=27 WHERE pid={$weak}");
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'set', 3);
check('redirect: done', erics_site_quality_manage($wpdb, 'redirect', array($weak), $strong), array('done' => 1, 'refused' => 0));
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'done');
$captured = $wpdb->get_row("SELECT * FROM {$p}esq_plan WHERE pid = {$weak}", ARRAY_A);
$snapshot = json_decode($captured['snapshot'], true);
check('redirect, then done preserves both scores and metrics', array((int) $captured['was'], (int) $captured['gwas'], (int) $captured['target'], $snapshot['visits'], $snapshot['clicks']), array(32,43,$strong,89,27));
erics_site_quality_plan($wpdb, array(array($weak, $weak_path)), 'clear');
check('redirect: the page stays published, is not noted as a draft, and remembers where it points', array(get_post_status($weak), get_post_meta($weak, '_esq_path', true), (int) get_post_meta($weak, '_esq_to', true), erics_site_quality_moved()), array('publish', '', $strong, array($weak_key => $weak)));
check('redirect: its address leads to the other page', erics_site_quality_redirect_url($weak), get_permalink($strong));
check('redirect: the page leaves the summary at once', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$pages} WHERE pid = %d", $weak)), 0);
check('redirect: it is listed as a published page with where it leads', $mine(), array(array($weak, $weak_path, 3, '', $strong_path)));
check('redirect: it is left out of Yoast\'s sitemap and of WordPress\'s own', array(
    apply_filters('wpseo_exclude_from_sitemap_by_post_ids', array(7)),
    apply_filters('wp_sitemaps_posts_query_args', array('post__not_in' => array(7)), 'post')['post__not_in'],
), array(array(7, $weak), array(7, $weak)));
// the summary's own list of published pages passes it by
$step = erics_site_quality_step_posts($wpdb, array('cursor' => $weak - 1, 'num' => 424242, 'posts' => 0, 'total' => 0, 'full' => 1, 'phase' => 'posts'));
check('redirect: a build of the summary does not list the page, and lists the one it leads to', array(
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$pages} WHERE pid = %d", $weak)),
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$pages} WHERE pid = %d", $strong)),
    (int) $step['cursor'] >= $other,
), array(0, 1, true));
$wpdb->query($wpdb->prepare("DELETE FROM {$pages} WHERE pid IN (%d, %d)", $strong, $other));
wp_update_post(array('ID' => $other, 'post_status' => 'draft'));
check('redirect: to itself, to a page that redirects, to a draft, or to nothing is refused', array(
    erics_site_quality_manage($wpdb, 'redirect', array($strong), $strong),
    erics_site_quality_manage($wpdb, 'redirect', array($strong), $weak),
    erics_site_quality_manage($wpdb, 'redirect', array($strong), $other),
    erics_site_quality_manage($wpdb, 'redirect', array($strong), 0),
), array_fill(0, 4, array('done' => 0, 'refused' => 1)));
wp_update_post(array('ID' => $other, 'post_status' => 'publish'));
check('redirect: a refused one changed nothing', array(get_post_status($strong), get_post_meta($strong, '_esq_to', true), count(erics_site_quality_moved())), array('publish', '', 1));
// the page it points to is itself redirected later: the address follows to the end
erics_site_quality_manage($wpdb, 'redirect', array($strong), $other);
check('redirect: a chain is followed to the page people reach', array(erics_site_quality_redirect_url($weak), erics_site_quality_redirect_url($strong), erics_site_quality_redirected()), array(get_permalink($other), get_permalink($other), array($weak, $strong)));
// the last page goes offline in WordPress itself: the second page leads nowhere, so it shows, and the first leads to it
wp_update_post(array('ID' => $other, 'post_status' => 'draft'));
check('redirect: with nothing online at the end, the page shows again and is not listed', array(erics_site_quality_redirect_url($strong), erics_site_quality_redirect_url($weak), erics_site_quality_redirected(), $mine()), array('', get_permalink($strong), array($weak), array(array($weak, $weak_path, 3, '', $strong_path))));
wp_update_post(array('ID' => $other, 'post_status' => 'publish'));

// remove redirect: the redirect goes and nothing else changes
check('remove redirect: done, and the page is as it was', array(erics_site_quality_manage($wpdb, 'unredirect', array($strong), 0), get_post_status($strong), get_post_meta($strong, '_esq_to', true), erics_site_quality_moved(), count($mine())), array(array('done' => 1, 'refused' => 0), 'publish', '', array($weak_key => $weak), 1));
check('remove redirect: a page without one is refused', erics_site_quality_manage($wpdb, 'unredirect', array($strong), 0), array('done' => 0, 'refused' => 1));

// set to draft and publish again leave the redirect alone
check('draft: a page that redirects keeps its redirect', array(erics_site_quality_manage($wpdb, 'draft', array($weak), 0), get_post_status($weak), erics_site_quality_moved(), $mine()), array(array('done' => 1, 'refused' => 0), 'draft', array($weak_key => $weak), array(array($weak, $weak_path, 1, 'Draft', $strong_path))));
check('redirect: a draft can be pointed elsewhere, and stays a draft', array(erics_site_quality_manage($wpdb, 'redirect', array($weak), $other), erics_site_quality_redirect_url($weak), get_post_status($weak)), array(array('done' => 1, 'refused' => 0), get_permalink($other), 'draft'));
check('remove redirect: a draft stays a draft, with no redirect', array(erics_site_quality_manage($wpdb, 'unredirect', array($weak), 0), get_post_status($weak), erics_site_quality_moved(), $mine()), array(array('done' => 1, 'refused' => 0), 'draft', array(), array(array($weak, $weak_path, 1, 'Draft', ''))));
erics_site_quality_manage($wpdb, 'redirect', array($weak), $strong);
check('publish again: the page is published and its redirect stays', array(erics_site_quality_manage($wpdb, 'publish', array($weak), 0), get_post_status($weak), get_post_meta($weak, '_esq_path', true), erics_site_quality_moved(), $mine()), array(array('done' => 1, 'refused' => 0), 'publish', '', array($weak_key => $weak), array(array($weak, $weak_path, 3, '', $strong_path))));
// published again in WordPress itself, not from the menu: the same
erics_site_quality_manage($wpdb, 'draft', array($weak), 0);
wp_update_post(array('ID' => $weak, 'post_status' => 'publish'));
check('redirect: publishing the page in WordPress leaves its redirect too', array(get_post_meta($weak, '_esq_path', true), (int) get_post_meta($weak, '_esq_to', true), erics_site_quality_moved(), $mine()), array('', $strong, array($weak_key => $weak), array(array($weak, $weak_path, 3, '', $strong_path))));
// taken offline in WordPress itself while it redirects: its address still leads on, and it is listed
wp_update_post(array('ID' => $weak, 'post_status' => 'draft'));
check('redirect: a page set to draft in WordPress still leads on, and is listed as a draft', array(erics_site_quality_redirect_url($weak), $mine()), array(get_permalink($strong), array(array($weak, $weak_key, 1, 'Draft', $strong_path))));
check('publish again: such a page can be published from the menu', array(erics_site_quality_manage($wpdb, 'publish', array($weak), 0), get_post_status($weak), $mine()), array(array('done' => 1, 'refused' => 0), 'publish', array(array($weak, $weak_path, 3, '', $strong_path))));
// the trash, then publish again from the menu
wp_trash_post($weak);
check('redirect: a page in the trash still leads on, and says where it is', array(erics_site_quality_redirect_url($weak), $mine()[0][3]), array(get_permalink($strong), 'Trash'));
check('publish again: from the trash too, with its redirect', array(erics_site_quality_manage($wpdb, 'publish', array($weak), 0), get_post_status($weak), erics_site_quality_moved(), $mine()), array(array('done' => 1, 'refused' => 0), 'publish', array($weak_key => $weak), array(array($weak, $weak_path, 3, '', $strong_path))));
// deleted for good
$gone = $mk('Esq Manage Gone Page');
erics_site_quality_manage($wpdb, 'redirect', array($gone), $strong);
wp_delete_post($gone, true);
check('redirect: a page deleted for good takes its redirect with it', erics_site_quality_moved(), array($weak_key => $weak));
check('remove redirect: the last one, and nothing is listed', array(erics_site_quality_manage($wpdb, 'unredirect', array($weak), 0), erics_site_quality_moved(), $mine()), array(array('done' => 1, 'refused' => 0), array(), array()));

// the front page stays online
$front = array(get_option('show_on_front'), get_option('page_on_front'));
$home_page = (int) wp_insert_post(array('post_title' => 'Esq Manage Front', 'post_status' => 'publish', 'post_type' => 'page'));
update_option('show_on_front', 'page');
update_option('page_on_front', $home_page);
check('draft: the front page is refused', array(erics_site_quality_manage($wpdb, 'draft', array($home_page), 0), get_post_status($home_page)), array(array('done' => 0, 'refused' => 1), 'publish'));
update_option('show_on_front', $front[0]);
update_option('page_on_front', $front[1]);
wp_delete_post($home_page, true);

// someone who may not edit the page
wp_set_current_user(0);
check('manage: refused for someone who may not edit the page', array(erics_site_quality_manage($wpdb, 'draft', array($weak), 0), erics_site_quality_manage($wpdb, 'noindex', array($weak), 0), get_post_status($weak)), array(array('done' => 0, 'refused' => 1), array('done' => 0, 'refused' => 1), 'publish'));
wp_set_current_user(1);

// noindex: this plugin's own tag on a site without an SEO plugin
check('noindex: this copy has no SEO plugin, so the tag is the plugin\'s own', erics_site_quality_noindex_kind(), 'own');
check('noindex: done', erics_site_quality_manage($wpdb, 'noindex', array($weak), 0), array('done' => 1, 'refused' => 0));
check('noindex: noted and listed', array(get_post_meta($weak, '_esq_noindex', true), $mine()), array('own', array(array($weak, $weak_path, 2, 'Noindex', ''))));
check('noindex: removed, and no note is left', array(erics_site_quality_manage($wpdb, 'index', array($weak), 0), get_post_meta($weak, '_esq_noindex', true), $mine()), array(array('done' => 1, 'refused' => 0), '', array()));
check('noindex: removing it from a page that has none is refused', erics_site_quality_manage($wpdb, 'index', array($weak), 0), array('done' => 0, 'refused' => 1));
// noindex through an SEO plugin's own switch
erics_site_quality_noindex_set($weak, true, 'yoast');
check('noindex: with Yoast its own switch is set', array(get_post_meta($weak, '_yoast_wpseo_meta-robots-noindex', true), erics_site_quality_noindex_is($weak, 'yoast'), $mine()[0][2]), array('1', true, 2));
delete_post_meta($weak, '_yoast_wpseo_meta-robots-noindex');
check('noindex: switched off in the SEO plugin itself, the page is no longer listed and the note goes', array($mine(), get_post_meta($weak, '_esq_noindex', true)), array(array(), ''));
erics_site_quality_noindex_set($weak, true, 'yoast');
check('noindex: removed here, Yoast is back on the site\'s default', array(erics_site_quality_manage($wpdb, 'index', array($weak), 0)['done'], metadata_exists('post', $weak, '_yoast_wpseo_meta-robots-noindex')), array(1, false));
update_post_meta($weak, 'rank_math_robots', array('nofollow', 'index'));
erics_site_quality_noindex_set($weak, true, 'rankmath');
check('noindex: with Rank Math its own list is changed and the rest is kept', array(get_post_meta($weak, 'rank_math_robots', true), erics_site_quality_noindex_is($weak, 'rankmath')), array(array('nofollow', 'noindex'), true));
erics_site_quality_noindex_set($weak, false, 'rankmath');
check('noindex: removed from Rank Math, the rest is kept', get_post_meta($weak, 'rank_math_robots', true), array('nofollow', 'index'));
delete_post_meta($weak, 'rank_math_robots');
erics_site_quality_noindex_set($weak, true, 'seopress');
check('noindex: with SEOPress its own switch is set, and removed', array(get_post_meta($weak, '_seopress_robots_index', true), erics_site_quality_noindex_is($weak, 'seopress')), array('yes', true));
erics_site_quality_noindex_set($weak, false, 'seopress');
check('noindex: nothing is left on the page', array(metadata_exists('post', $weak, '_seopress_robots_index'), metadata_exists('post', $weak, '_esq_noindex')), array(false, false));
// noindex that the SEO plugin's own switch already carried, not given here: it is listed for the menu and can be removed
update_post_meta($weak, '_yoast_wpseo_meta-robots-noindex', '1');
update_post_meta($weak, '_yoast_wpseo_meta-robots-nofollow', '1');
check('noindex set in the SEO plugin: none is listed on a site without one', erics_site_quality_noindex_elsewhere($wpdb, 'own'), array());
check('noindex set in the SEO plugin: the page is listed for the menu, and is not under "Changed"', array(erics_site_quality_noindex_elsewhere($wpdb, 'yoast'), $mine()), array(array($weak), array()));
check('noindex set in the SEO plugin: without that plugin here, removing is refused', array(erics_site_quality_manage($wpdb, 'index', array($weak), 0), get_post_meta($weak, '_yoast_wpseo_meta-robots-noindex', true)), array(array('done' => 0, 'refused' => 1), '1'));
update_post_meta($strong, 'rank_math_robots', array('nofollow', 'noindex'));
update_post_meta($other, 'rank_math_robots', array('index'));
check('noindex set in Rank Math: only the page that says noindex is listed', erics_site_quality_noindex_elsewhere($wpdb, 'rankmath'), array($strong));
delete_post_meta($strong, 'rank_math_robots');
delete_post_meta($other, 'rank_math_robots');
update_post_meta($strong, '_seopress_robots_index', 'yes');
check('noindex set in SEOPress: listed', erics_site_quality_noindex_elsewhere($wpdb, 'seopress'), array($strong));
delete_post_meta($strong, '_seopress_robots_index');
define('WPSEO_VERSION', 'test');  // from here on this copy answers as a site with Yoast
check('noindex set in the SEO plugin: with that plugin here it is removed, and only that', array(erics_site_quality_manage($wpdb, 'index', array($weak), 0), metadata_exists('post', $weak, '_yoast_wpseo_meta-robots-noindex'), get_post_meta($weak, '_yoast_wpseo_meta-robots-nofollow', true), erics_site_quality_noindex_elsewhere($wpdb, 'yoast'), $mine()), array(array('done' => 1, 'refused' => 0), false, '1', array(), array()));
check('noindex set in the SEO plugin: the way back is "Add noindex", which notes it as given here', array(erics_site_quality_manage($wpdb, 'noindex', array($weak), 0)['done'], get_post_meta($weak, '_yoast_wpseo_meta-robots-noindex', true), erics_site_quality_noindex_elsewhere($wpdb, 'yoast'), $mine()[0][2]), array(1, '1', array(), 2));
erics_site_quality_manage($wpdb, 'index', array($weak), 0);
delete_post_meta($weak, '_yoast_wpseo_meta-robots-nofollow');
check('manage: the summary carries the changed pages', isset(erics_site_quality_data_about($wpdb)['changed'], erics_site_quality_data_about($wpdb)['noindex']), true);

foreach (array($weak, $strong, $other) as $made) {
    wp_delete_post($made, true);
}
check('manage: nothing is left behind', array(erics_site_quality_moved(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('_esq_path', '_esq_to', '_esq_noindex')")), array(array(), 0));
delete_option('erics_site_quality_moved');
wp_set_current_user($had_user);

echo ($GLOBALS['failed'] ? 'FAILED' : 'ok') . ": {$GLOBALS['checks']} checks, {$GLOBALS['failed']} failed\n";
if ($GLOBALS['failed']) {
    exit(1);
}
