<?php
/**
 * Tests for the collector and the reports, against a scratch database that is made and dropped here.
 *   php tests/record.test.php
 */

define('ABSPATH', __DIR__ . '/');
// The waiting file is tested by tests/spool.test.php. Here every message is applied to the tallies at once.
define('ERICS_SITE_QUALITY_SPOOL', '');
// A made-up list of data-center networks for these tests, where the collector looks for the downloaded copy.
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/esq-test-content-' . getmypid());
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
require __DIR__ . '/wpdb-shim.php';
$plugin = dirname(__DIR__) . '/plugin/erics-site-quality';
require $plugin . '/inc/schema.php';
require $plugin . '/inc/record.php';
require $plugin . '/inc/stats.php';
require $plugin . '/inc/networks.php';
mkdir(WP_CONTENT_DIR . '/uploads/erics-site-quality', 0777, true);
$lists = erics_site_quality_pack_ranges(array(
    '203.0.113.0/24', '198.51.100.64/26', '198.51.100.0/25', '192.0.2.7', '2001:db8:aa::/48', 'not an address', '10.0.0.0/33',
));
file_put_contents(WP_CONTENT_DIR . '/uploads/erics-site-quality/dc4.bin', $lists['4']);
file_put_contents(WP_CONTENT_DIR . '/uploads/erics-site-quality/dc6.bin', $lists['6']);
register_shutdown_function(function () {
    @unlink(WP_CONTENT_DIR . '/uploads/erics-site-quality/dc4.bin');
    @unlink(WP_CONTENT_DIR . '/uploads/erics-site-quality/dc6.bin');
    @rmdir(WP_CONTENT_DIR . '/uploads/erics-site-quality');
    @rmdir(WP_CONTENT_DIR . '/uploads');
    @rmdir(WP_CONTENT_DIR);
});

$name = 'esq_test_' . getmypid();
$admin = new mysqli('127.0.0.1', 'root', '');
$admin->query("CREATE DATABASE `{$name}`");
register_shutdown_function(function () use ($admin, $name) {
    $admin->query("DROP DATABASE IF EXISTS `{$name}`");
});

$db = new Erics_Site_Quality_Test_DB($name);
foreach (erics_site_quality_schema($db->prefix, 'DEFAULT CHARSET=utf8mb4') as $sql) {
    $db->query($sql);
}

$checks = 0;
$failed = 0;
function check($label, $got, $want)
{
    global $checks, $failed;
    $checks++;
    if ($got !== $want) {
        $failed++;
        echo "FAIL  {$label}\n      got  " . var_export($got, true) . "\n      want " . var_export($want, true) . "\n";
    }
}

$today = gmdate('Y-m-d');
$browser = array(
    'HTTP_HOST'       => 'www.example.com',
    'HTTP_ORIGIN'     => 'https://www.example.com',
    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15',
);
function post(array $message, array $server)
{
    global $db;
    return erics_site_quality_record($db, json_encode($message), $server);
}
function row($post_id, $source, $who, $path = '')
{
    global $db, $today;
    $key = md5($post_id > 0 ? 'p:' . $post_id : 'u:' . $path);
    $rows = $db->get_results($db->prepare(
        'SELECT * FROM wp_esq_daily WHERE day = %s AND uh = UNHEX(%s) AND src = %d AND bin = %d',
        $today,
        $key,
        $source,
        $who
    ));
    return $rows ? array_map('intval', array_diff_key($rows[0], array('day' => 1, 'uh' => 1))) : null;
}
function total()
{
    global $db;
    return (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily');
}
/** Programs turned away today: one number for the whole site. */
function bots()
{
    global $db, $today;
    return (int) $db->get_var($db->prepare('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily WHERE day = %s AND uh = UNHEX(%s) AND bin = 3', $today, ERICS_SITE_QUALITY_BOTS_KEY));
}

// The time groups.
check('group 0 s', erics_site_quality_time_group(0), 0);
check('group 4 s', erics_site_quality_time_group(4), 0);
check('group 5 s', erics_site_quality_time_group(5), 1);
check('group 14 s', erics_site_quality_time_group(14), 2);
check('group 15 s', erics_site_quality_time_group(15), 3);
check('group 1799 s', erics_site_quality_time_group(1799), 13);
check('group 1800 s', erics_site_quality_time_group(1800), 14);
check('group 7200 s', erics_site_quality_time_group(7200), 14);

// Installation check.
check('check answers 200', post(array('v' => 1, 'check' => 1), $browser), 200);

// A first send from a human who came from Google and read for 42 seconds to the end.
$first = array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'r' => 1, 'd' => $today, 'c' => array(1, 42, 4), 'o' => 0);
check('first send status', post($first, $browser), 204);
$r = row(12, 1, 1);
check('first send: one visit', $r['n'], 1);
check('first send: seconds', $r['secs'], 42);
check('first send: 30-45 s group', $r['t5'], 1);
check('first send: its seconds are kept with its time group', $r['u5'], 42);
check('first send: reached end', $r['d4'], 1);
check('first send: page is listed', (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls WHERE pid = 12'), 1);
check('first send: path is kept', $db->get_var('SELECT path FROM wp_esq_urls WHERE pid = 12'), '/a-post/');

// The same visitor comes back to the tab and reads on: the visit moves, it is not counted twice.
$second = array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'r' => 1, 'd' => $today, 'c' => array(1, 130, 4), 'o' => array(1, 42, 4));
post($second, $browser);
$r = row(12, 1, 1);
check('second send: still one visit', $r['n'], 1);
check('second send: seconds replaced', $r['secs'], 130);
check('second send: old group emptied', $r['t5'], 0);
check('second send: new group filled', $r['t9'], 1);
check('second send: the seconds moved with it', array($r['u5'], $r['u9']), array(0, 130));
check('second send: depth still one', $r['d4'], 1);

// A visitor first seen with no input, who then scrolls with a finger: unknown becomes human.
post(array('v' => 1, 'p' => 13, 'u' => '/b/', 'r' => 0, 'd' => $today, 'c' => array(2, 8, 0), 'o' => 0), $browser);
post(array('v' => 1, 'p' => 13, 'u' => '/b/', 'r' => 0, 'd' => $today, 'c' => array(1, 20, 2), 'o' => array(2, 8, 0)), $browser);
$unknown = row(13, 0, 2);
$human = row(13, 0, 1);
check('kind change: unknown row emptied', array($unknown['n'], $unknown['secs'], $unknown['t1'], $unknown['d0']), array(0, 0, 0, 0));
check('kind change: human row filled', array($human['n'], $human['secs'], $human['t4'], $human['d2']), array(1, 20, 1, 1));

// Several visitors add up.
for ($i = 0; $i < 5; $i++) {
    post(array('v' => 1, 'p' => 14, 'u' => '/c/', 'r' => 1, 'd' => $today, 'c' => array(1, 3, 0), 'o' => 0), $browser);
}
post(array('v' => 1, 'p' => 14, 'u' => '/c/', 'r' => 3, 'd' => $today, 'c' => array(1, 400, 4), 'o' => 0), $browser);
$r = row(14, 1, 1);
check('five quick Google visits', array($r['n'], $r['secs'], $r['t0'], $r['u0'], $r['d0']), array(5, 15, 5, 15, 5));
check('other source kept apart', row(14, 3, 1)['n'], 1);
check('one page row for many visits', (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls WHERE pid = 14'), 1);

// A page that is not a single post is keyed by its path.
post(array('v' => 1, 'p' => 0, 'u' => '/category/dating/', 'r' => 4, 'd' => $today, 'c' => array(1, 9, 1), 'o' => 0), $browser);
check('path page recorded', row(0, 4, 1, '/category/dating/')['n'], 1);

// A program that says what it is counts as a bot, whatever the page said.
$bot = $browser;
$bot['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
post(array('v' => 1, 'p' => 15, 'u' => '/d/', 'r' => 0, 'd' => $today, 'c' => array(1, 12, 4), 'o' => 0), $bot);
check('bot: counted, as one more program of the day', bots(), 1);
check('bot: nothing is kept under its page', array(row(15, 0, 3), row(15, 0, 1), (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls WHERE pid = 15')), array(null, null, 0));
check('bot: empty user agent', erics_site_quality_is_bot(''), true);
check('bot: curl', erics_site_quality_is_bot('curl/8.5.0'), true);
check('bot: headless browser', erics_site_quality_is_bot('Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/140.0.0.0 Safari/537.36'), true);
check('bot: GoogleOther, Google\'s second crawler, names itself without the word bot', erics_site_quality_is_bot('Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.8103.78 Mobile Safari/537.36 (compatible; GoogleOther)'), true);
check('bot: Naver\'s Yeti', erics_site_quality_is_bot('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko; compatible; Yeti/1.1; +https://naver.me/spd) Chrome/140.0.0.0 Safari/537.36'), true);
check('bot: Google\'s inspection tool', erics_site_quality_is_bot('Mozilla/5.0 (compatible; Google-InspectionTool/1.0;)'), true);
check('bot: the Google app on an iPhone is a person\'s browser', erics_site_quality_is_bot('Mozilla/5.0 (iPhone; CPU iPhone OS 27_2_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) GSA/448.4.1021463781 Mobile/15E148 Safari/604.1'), false);
check('bot: Edge and Brave are people\'s browsers', array(erics_site_quality_is_bot('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0'), erics_site_quality_is_bot('Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.0.1 Mobile/15E148 Safari/604.1 Brave')), array(false, false));
check('bot: iPhone is not one', erics_site_quality_is_bot('Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1'), false);
check('bot: Android Chrome is not one', erics_site_quality_is_bot('Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36'), false);

// Things that must be dropped without a trace.
$before = total();
$elsewhere = $browser;
$elsewhere['HTTP_ORIGIN'] = 'https://another-site.example';
post($first, $elsewhere);
check('dropped: posted from another site', total(), $before);
check('dropped: not JSON', erics_site_quality_record($db, 'hello', $browser), 204);
post(array('v' => 2, 'p' => 12, 'u' => '/a-post/', 'c' => array(1, 5, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => 'a-post', 'c' => array(1, 5, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => '/' . str_repeat('x', 600), 'c' => array(1, 5, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => "/a\npost/", 'c' => array(1, 5, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'c' => array(4, 5, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'c' => array(1, 99999, 0)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'c' => array(1, 5, 9)), $browser);
post(array('v' => 1, 'p' => 12, 'u' => '/a-post/', 'c' => 'x'), $browser);
check('dropped: malformed messages', total(), $before);

// A missing origin header is accepted (some browsers leave it out on same-site posts).
$plain = $browser;
unset($plain['HTTP_ORIGIN']);
post(array('v' => 1, 'p' => 16, 'u' => '/e/', 'r' => 0, 'd' => $today, 'c' => array(1, 5, 0), 'o' => 0), $plain);
check('no origin header: recorded', row(16, 0, 1)['n'], 1);

// A day far from today is replaced by today; an unknown source becomes "none".
post(array('v' => 1, 'p' => 17, 'u' => '/f/', 'r' => 9, 'd' => '2001-01-01', 'c' => array(1, 5, 0), 'o' => 0), $browser);
check('odd day and source: stored under today, source none', row(17, 0, 1)['n'], 1);

// A visit from an AI assistant is kept under its own source.
post(array('v' => 1, 'p' => 19, 'u' => '/h/', 'r' => 5, 'd' => $today, 'c' => array(1, 5, 0), 'o' => 0), $browser);
check('source 5, an AI assistant: stored as such', row(19, 5, 1)['n'], 1);

// Taking out more than is there never goes below zero.
post(array('v' => 1, 'p' => 18, 'u' => '/g/', 'r' => 0, 'd' => $today, 'c' => array(1, 5, 0), 'o' => 0), $browser);
post(array('v' => 1, 'p' => 18, 'u' => '/g/', 'r' => 0, 'd' => $today, 'c' => array(1, 6, 0), 'o' => array(1, 900, 3)), $browser);
$r = row(18, 0, 1);
check('no negative tallies', array($r['n'], $r['secs'], $r['d3']), array(1, 6, 0));

// A SQL quote in a path is stored as text.
post(array('v' => 1, 'p' => 0, 'u' => "/it's/", 'r' => 0, 'd' => $today, 'c' => array(1, 5, 0), 'o' => 0), $browser);
check('quote in path', $db->get_var($db->prepare('SELECT path FROM wp_esq_urls WHERE uh = UNHEX(%s)', md5("u:/it's/"))), "/it's/");

// The middle visit, read to the second.
/** Visits given as their seconds, put into the time groups the way the collector does. */
function middle(array $visits)
{
    $groups = array_fill(0, 15, 0);
    $seconds = array_fill(0, 15, 0);
    foreach ($visits as $v) {
        $groups[erics_site_quality_time_group($v)]++;
        $seconds[erics_site_quality_time_group($v)] += $v;
    }
    return erics_site_quality_median($groups, $seconds);
}
check('median: none', middle(array()), null);
check('median: one visit is its own time, not the middle of its group', array(middle(array(13)), middle(array(11)), middle(array(0)), middle(array(455))), array(13, 11, 0, 455));
check('median: one very long visit', middle(array(5000)), 5000);
check('median: two visits in different groups, halfway between them', middle(array(50, 400)), 225);
check('median: two visits in the same group, halfway between them', middle(array(46, 58)), 52);
check('median: middle of three in three groups', middle(array(12, 150, 700)), 150);
check('median: four visits, halfway between the two middle ones', middle(array(3, 21, 100, 900)), 61);
check('median: five visits, each alone in its group', middle(array(2, 7, 33, 64, 2000)), 33);
check('median: three in one group, near their average and inside the group', middle(array(46, 47, 58)), 50);
check('median: ten visits under 5 s, their average', middle(array(0, 1, 1, 2, 2, 3, 3, 4, 4, 4)), 2);
check('median: two visits at the start of a group stay there', middle(array(45, 46)), 46);
check('median: three over 30 min', middle(array(2000, 3000, 7200)), 4067);
$wrong = 0;
mt_srand(11);
for ($k = 0; $k < 2000; $k++) {
    // Visits that never share a time group: the answer has to be the true middle, to the second.
    $picked = array_rand(array_flip(range(0, 14)), mt_rand(1, 9));
    $visits = array();
    foreach ((array) $picked as $i) {
        list($low, $high) = erics_site_quality_time_span($i);
        $visits[] = mt_rand($low, $high);
    }
    sort($visits);
    $n = count($visits);
    $true = $n % 2 ? $visits[intdiv($n, 2)] : intdiv($visits[$n / 2 - 1] + $visits[$n / 2] + 1, 2);
    $wrong += middle($visits) === $true ? 0 : 1;
}
check('median: exact for 2,000 made-up pages whose visits each have a time group to themselves', $wrong, 0);
$off = 0;
for ($k = 0; $k < 2000; $k++) {
    // Any visits at all: the answer stays inside the time group the true middle is in.
    $visits = array();
    for ($v = mt_rand(1, 40); $v > 0; $v--) {
        $visits[] = mt_rand(0, 9) < 7 ? mt_rand(0, 200) : mt_rand(0, 7200);
    }
    sort($visits);
    $n = count($visits);
    $low = erics_site_quality_time_span(erics_site_quality_time_group($visits[intdiv($n - 1, 2)]))[0];
    $high = erics_site_quality_time_span(erics_site_quality_time_group($visits[intdiv($n, 2)]))[1];
    $got = middle($visits);
    $off += $got >= $low && $got <= $high ? 0 : 1;
}
check('median: never outside the time groups of the middle visits, on 2,000 made-up pages', $off, 0);
check('clock 0:13', erics_site_quality_clock(13.2), '0:13');
check('clock 11:20', erics_site_quality_clock(680), '11:20');

// The per-page report.
$pages = erics_site_quality_pages($db, 28);
$by = array();
foreach ($pages as $p) {
    $by[$p['pid'] > 0 ? $p['pid'] : $p['path']] = $p;
}
check('report: most visited first', $pages[0]['pid'], 14);
check('report: visits', $by[14]['visits'], 6);
check('report: Google visits', $by[14]['google'], 5);
check('report: quick exits', round($by[14]['quick'], 3), round(5 / 6, 3));
check('report: reached end', round($by[14]['end'], 3), round(1 / 6, 3));
check('report: median of mostly quick visits', $by[14]['median'], 3);
check('report: a page only programs came to is not listed', isset($by[15]), false);
check('report: path page', $by['/category/dating/']['visits'], 1);
check('report: page 12 time', erics_site_quality_clock($by[12]['median']), '2:10');
$with_unknown = erics_site_quality_pages($db, 28, array(1, 2));
check('report: unknown can be included', count($with_unknown) >= count($pages), true);

// Data-center networks.
check('lists: overlapping ranges are joined, nonsense is dropped', array($lists['n4'], $lists['n6'], strlen($lists['4']), strlen($lists['6'])), array(3, 1, 24, 32));
check('range: a /24', array_map('inet_ntop', erics_site_quality_cidr_range('203.0.113.77/24')), array('203.0.113.0', '203.0.113.255'));
check('range: an IPv6 /48', array_map('inet_ntop', erics_site_quality_cidr_range('2001:db8:aa::1/48')), array('2001:db8:aa::', '2001:db8:aa:ffff:ffff:ffff:ffff:ffff'));
foreach (array(
    '203.0.113.0' => true, '203.0.113.255' => true, '203.0.112.255' => false, '203.0.114.0' => false,
    '198.51.100.0' => true, '198.51.100.127' => true, '198.51.100.128' => false, '192.0.2.7' => true, '192.0.2.8' => false,
    '2001:db8:aa:1::5' => true, '2001:db8:ab::1' => false, '::ffff:203.0.113.9' => true, '8.8.8.8' => false, 'nonsense' => false, '' => false,
) as $address => $want) {
    check('data center? ' . ($address === '' ? '(empty)' : $address), erics_site_quality_is_datacenter($address), $want);
}
check('data center: no list, no verdict', erics_site_quality_is_datacenter('203.0.113.5', '/nonexistent'), false);

$cloud = $browser + array('REMOTE_ADDR' => '203.0.113.50');
$home = $browser + array('REMOTE_ADDR' => '86.12.34.56');
$had = bots();
post(array('v' => 1, 'p' => 70, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 4, 0), 'o' => 0), $cloud);
check('never touched the page, from a data center: a bot', array(bots() - $had, row(70, 1, 3), row(70, 1, 2)), array(1, null, null));
post(array('v' => 1, 'p' => 71, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 4, 0), 'o' => 0), $home);
check('never touched the page, from a home connection: a person', array(row(71, 1, 2)['n'] ?? 0, row(71, 1, 3)), array(1, null));
post(array('v' => 1, 'p' => 72, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(1, 40, 2), 'o' => 0), $cloud);
check('touched the page, from a data center (a person on a VPN): a person', array(row(72, 1, 1)['n'] ?? 0, row(72, 1, 3)), array(1, null));
post(array('v' => 1, 'p' => 73, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $cloud);
post(array('v' => 1, 'p' => 73, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(1, 25, 1), 'o' => array(2, 3, 0)), $cloud);
check('from a data center: first no touch, then a touch, ends as one person', array(bots() - $had, row(73, 1, 1)['n'] ?? 0, row(73, 1, 1)['secs'] ?? 0), array(1, 1, 25));
post(array('v' => 1, 'p' => 75, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $cloud + array('HTTP_X_FORWARDED_FOR' => '86.12.34.56'));
check('site behind a load balancer (its address is the data center one): visitors are not called bots', array(row(75, 1, 2)['n'] ?? 0, row(75, 1, 3)), array(1, null));
post(array('v' => 1, 'p' => 74, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $browser);
check('no address known: left as a person', row(74, 1, 2)['n'] ?? 0, 1);

// Who the visitor is when another machine hands the request over.
$data = $plugin . '/data';
check('address: nobody in between', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '86.12.34.56'), $data), '86.12.34.56');
check('address: a header from a machine nobody vouches for proves nothing', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '203.0.113.50', 'HTTP_X_FORWARDED_FOR' => '86.12.34.56'), $data), '');
check('address: the server\'s own proxy hands on the visitor', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '86.12.34.56'), $data), '86.12.34.56');
check('address: a made-up first entry is not believed, the last machine\'s word is', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.50'), $data), '203.0.113.50');
check('address: Cloudflare names the visitor', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '173.245.48.9', 'HTTP_CF_CONNECTING_IP' => '2001:db8:aa::7', 'HTTP_X_FORWARDED_FOR' => '2001:db8:aa::7'), $data), '2001:db8:aa::7');
check('address: Cloudflare, then the server\'s own proxy', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '9.9.9.9', 'HTTP_X_FORWARDED_FOR' => '86.12.34.56, 173.245.48.9'), $data), '86.12.34.56');
check('address: a Cloudflare header from a machine that is not Cloudflare proves nothing', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '203.0.113.50', 'HTTP_CF_CONNECTING_IP' => '86.12.34.56'), $data), '');
check('address: only private machines in the chain', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.1.1.1, 192.168.0.9'), $data), '');
check('address: nonsense in the chain', erics_site_quality_visitor_address(array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'unknown'), $data), '');
check('address: written with a port, or in brackets', array(erics_site_quality_plain_address('86.12.34.56:4711'), erics_site_quality_plain_address('[2001:db8::1]:443'), erics_site_quality_plain_address(' 86.12.34.56 '), erics_site_quality_plain_address('x')), array('86.12.34.56', '2001:db8::1', '86.12.34.56', ''));
$had = bots();
post(array('v' => 1, 'p' => 76, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $browser + array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50'));
check('behind the server\'s own proxy, a no-touch visitor from a data center is a bot', array(bots() - $had, row(76, 1, 2)), array(1, null));
post(array('v' => 1, 'p' => 77, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $browser + array('REMOTE_ADDR' => '173.245.48.9', 'HTTP_CF_CONNECTING_IP' => '203.0.113.50'));
post(array('v' => 1, 'p' => 77, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(2, 3, 0), 'o' => 0), $browser + array('REMOTE_ADDR' => '173.245.48.9', 'HTTP_CF_CONNECTING_IP' => '86.12.34.56'));
check('behind Cloudflare: the data center one is a bot, the home one a person', array(bots() - $had, row(77, 1, 2)['n'] ?? 0), array(2, 1));
// The crawlers' own published networks: a program whatever the browser says, touch or no touch.
check('crawler lists ship with the plugin', array(erics_site_quality_in_list('66.249.66.1', 'cr', $data), erics_site_quality_in_list('86.12.34.56', 'cr', $data), erics_site_quality_in_list('8.8.8.8', 'cr', $data)), array(true, false, false));
post(array('v' => 1, 'p' => 78, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(1, 30, 2), 'o' => 0), $browser + array('REMOTE_ADDR' => '66.249.66.1'));
check('from a search engine\'s own crawler network: a bot even when it claims a touch', array(bots() - $had, row(78, 1, 1)), array(3, null));
// A made-up forwarding header does not hide the crawler's network; a home connection with such a header stays a person.
post(array('v' => 1, 'p' => 79, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(1, 30, 2), 'o' => 0), $browser + array('REMOTE_ADDR' => '66.249.66.1', 'HTTP_X_FORWARDED_FOR' => '86.12.34.56'));
post(array('v' => 1, 'p' => 79, 'u' => '/n/', 'r' => 1, 'd' => $today, 'c' => array(1, 30, 2), 'o' => 0), $browser + array('REMOTE_ADDR' => '86.12.34.56', 'HTTP_X_FORWARDED_FOR' => '10.1.2.3'));
check('a crawler\'s network with a made-up forwarding header: still a bot; a home connection with one: a person', array(bots() - $had, row(79, 1, 1)['n'] ?? 0), array(4, 1));

// Pages cached before 0.14.0: they say when they arrive, then send their time with the note they got.
$db->query("CREATE TABLE wp_options (option_name varchar(191) PRIMARY KEY, option_value longtext, autoload varchar(20) NOT NULL DEFAULT 'yes')");
function arrive($id, $server, $kind = 2)
{
    global $today;
    $status = post(array('v' => 2, 'a' => 1, 'p' => $id, 'u' => '/v2/', 'r' => 1, 'd' => $today, 'c' => array($kind, 0, 0)), $server);
    return array($status, $GLOBALS['erics_site_quality_body']);
}
function leave($id, $server, array $state, $note, $before = 'a')
{
    global $today;
    return post(array('v' => 2, 'p' => $id, 'u' => '/v2/', 'r' => 1, 'd' => $today, 'c' => $state, 'o' => $before, 'k' => $note), $server);
}
/** For one page and kind of visitor: arrivals without a time (none are kept any more), visits, seconds. */
function tally($id, $who)
{
    $r = row($id, 1, $who);
    return $r ? array($r['a'], $r['n'], $r['secs']) : null;
}
/** A note as versions before 0.14.0 wrote it. */
function note_from($seconds_ago, $id)
{
    global $today;
    return erics_site_quality_token(time() - $seconds_ago, md5('p:' . $id), $today);
}

$unread = 0;
for ($moment = 1795800000; $moment < 1795805000; $moment++) {
    if (erics_site_quality_token_start(erics_site_quality_token($moment, md5('p:80'), $today), md5('p:80'), $today) !== $moment) {
        $unread++;
    }
    $read = erics_site_quality_note_read(erics_site_quality_note($moment, md5('p:80'), $today, 1, 1 + $moment % 7, 1 + $moment % 3, '12,3,1'), md5('p:80'), $today, 1, '12,3,1');
    if ($read !== array($moment, 1 + $moment % 7, 1 + $moment % 3)) {
        $unread++;
    }
}
check('both kinds of signed note read back for every one of 5,000 moments', $unread, 0);
$n = erics_site_quality_note(time(), md5('p:80'), $today, 1, 1, 2, '12,3,1');
check('a note is about one page, day, source and state, and nothing else', array(
    erics_site_quality_note_read($n, md5('p:81'), $today, 1, '12,3,1'),
    erics_site_quality_note_read($n, md5('p:80'), gmdate('Y-m-d', time() - 86400), 1, '12,3,1'),
    erics_site_quality_note_read($n, md5('p:80'), $today, 3, '12,3,1'),
    erics_site_quality_note_read($n, md5('p:80'), $today, 1, '13,3,1'),
    erics_site_quality_note_read(preg_replace('/^(\d+)\.1\.2\./', '$1.9.2.', $n), md5('p:80'), $today, 1, '12,3,1'),
    erics_site_quality_note_read(preg_replace('/^(\d+)\.1\.2\./', '$1.1.1.', $n), md5('p:80'), $today, 1, '12,3,1'),
    erics_site_quality_note_read('', md5('p:80'), $today, 1, '12,3,1'),
    erics_site_quality_note_read('1.1.1.x', md5('p:80'), $today, 1, '12,3,1'),
), array_fill(0, 8, null));

list($status, $note) = arrive(80, $home);
check('arrival of an older page: answered with a signed note', array($status, erics_site_quality_note_read($note, md5('p:80'), $today, 1, 'a') !== null), array(200, true));
check('arrival: nothing is counted yet', array(tally(80, 2), (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls WHERE pid = 80')), array(null, 0));
leave(80, $home, array(1, 2, 1), $note);
check('its first time: a visit', tally(80, 1), array(0, 1, 2));
leave(80, $home, array(1, 3, 2), $note, array(1, 2, 1));
check('a later send from the same visit replaces the earlier one', tally(80, 1), array(0, 1, 3));

$had = bots();
list(, $note) = arrive(81, $home);
leave(81, $home, array(1, 600, 4), $note);
check('ten minutes claimed seconds after arriving: a bot', array(tally(81, 1), bots() - $had), array(null, 1));

arrive(82, $home);
leave(82, $home, array(1, 600, 4), note_from(640, 82));
check('ten minutes claimed eleven minutes after arriving, on a note from before the update: a person', tally(82, 1), array(0, 1, 600));

arrive(83, $home);
leave(83, $home, array(2, 3, 0), '');
check('left before the arrival was answered, three seconds: counted', tally(83, 2), array(0, 1, 3));
arrive(84, $home);
leave(84, $home, array(1, 30, 2), '');
check('no note and thirty seconds claimed: not believed', array(tally(84, 2), tally(84, 1)), array(null, null));
leave(84, $home, array(1, 30, 2), '1795800000.aaaaaaaaaaaaaaaaaaaaaaaa');
check('a made-up note: not believed', tally(84, 1), null);
leave(84, $home, array(1, 30, 2), note_from(60, 80));
check('a note from another page: not believed', tally(84, 1), null);
leave(84, $home, array(1, 30, 2), '', array(1, 10, 1));
check('a later send without a note: not believed', tally(84, 1), null);

$had = bots();
arrive(86, $cloud);
leave(86, $cloud, array(1, 20, 2), note_from(30, 86));
check('from a data center, with a touch: a person', array(bots() - $had, tally(86, 1)), array(0, array(0, 1, 20)));
arrive(87, $cloud);
leave(87, $cloud, array(2, 4, 0), note_from(10, 87));
check('from a data center, never touched: a bot, nothing under its page', array(bots() - $had, tally(87, 3), tally(87, 2)), array(1, null, null));
arrive(88, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; SomeBot/1.0)') + $home);
check('a bot that only arrives leaves no trace at all', array(bots() - $had, tally(88, 3)), array(1, null));

$before = total();
$db->query("INSERT INTO wp_options (option_name, option_value) VALUES ('erics_site_quality_old_until', '" . (time() - 10) . "')");
post(array('v' => 1, 'p' => 89, 'u' => '/old/', 'r' => 1, 'd' => $today, 'c' => array(1, 500, 4), 'o' => 0), $home);
check('older message after the cut-off: dropped', total(), $before);
$db->query("UPDATE wp_options SET option_value = '" . (time() + 3600) . "'");
post(array('v' => 1, 'p' => 89, 'u' => '/old/', 'r' => 1, 'd' => $today, 'c' => array(1, 500, 4), 'o' => 0), $home);
check('older message before the cut-off: still accepted', total(), $before + 1);

// The live sign: when a person's visit to a page was last counted and from where, and visits per five minutes.
$seen = function ($id) use ($db) {
    $r = $db->get_results($db->prepare('SELECT seen_at, came_at, came_src FROM wp_esq_urls WHERE uh = UNHEX(%s)', md5('p:' . $id)));
    return $r ? array_map('intval', $r[0]) : null;
};
$slots = function () use ($db) {
    return (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_live');
};
$before = $slots();
$start = time();
list(, $note) = arrive(96, $home);
check('an arrival alone lights nothing', array($seen(96), $slots() - $before), array(null, 0));
leave(96, $home, array(1, 2, 1), $note);
$s = $seen(96);
check('a person\'s visit is counted: the page notes when and from where', array($s['came_at'] >= $start, $s['seen_at'] === $s['came_at'], $s['came_src'], $slots() - $before), array(true, true, 1, 1));
$db->query("UPDATE wp_esq_urls SET seen_at = 5, came_at = 5 WHERE uh = UNHEX('" . md5('p:96') . "')");
leave(96, $home, array(1, 3, 1), $note, array(1, 2, 1));
$s = $seen(96);
check('the reader reads on: the page is marked as changed, and it is not a new visit', array($s['seen_at'] >= $start, $s['came_at'], $slots() - $before), array(true, 5, 1));
list(, $note) = arrive(97, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; GoogleOther)') + $home);
leave(97, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; GoogleOther)') + $home, array(1, 9, 1), $note);
list(, $note) = arrive(98, $cloud);
leave(98, $cloud, array(2, 9, 1), $note);
check('a crawler and a program in a data center: no live sign', array($seen(97), $seen(98), $slots() - $before), array(null, null, 1));

// Tallies from before the seconds were kept per time group get them filled in.
$db->query('DELETE FROM wp_esq_daily');
$old = function ($id, $n, $secs, array $groups) use ($db, $today) {
    $t = array_replace(array_fill(0, 15, 0), $groups);
    $db->query("INSERT INTO wp_esq_daily (day, uh, src, bin, n, secs, t" . implode(', t', range(0, 14)) . ") VALUES ('{$today}', UNHEX('" . md5('p:' . $id) . "'), 1, 1, {$n}, {$secs}, " . implode(', ', $t) . ')');
};
$old(90, 1, 13, array(2 => 1));               // one visit of 13 s
$old(91, 3, 36, array(2 => 3));               // three visits in one group, 36 s together
$old(92, 2, 413, array(2 => 1, 10 => 1));     // 13 s and 400 s, which the older tally cannot tell apart exactly
$old(93, 2, 0, array(0 => 2));                // two visits of 0 s
erics_site_quality_fill_group_seconds($db);
check('older tally, one visit: its exact seconds', row(90, 1, 1)['u2'], 13);
check('older tally, one group: its exact seconds', row(91, 1, 1)['u2'], 36);
$r = row(92, 1, 1);
check('older tally, two groups: shared out, each share inside its group', array($r['u2'] >= 10 && $r['u2'] <= 14, $r['u10'] >= 180 && $r['u10'] <= 299), array(true, true));
check('older tally of 0 s visits: stays 0', row(93, 1, 1)['u0'], 0);
$db->query("UPDATE wp_esq_daily SET u2 = 11, u10 = 402 WHERE uh = UNHEX('" . md5('p:92') . "')");
erics_site_quality_fill_group_seconds($db);
check('a tally that has its seconds is left alone', array(row(92, 1, 1)['u2'], row(92, 1, 1)['u10']), array(11, 402));
$db->query("UPDATE wp_esq_daily SET u2 = 0 WHERE uh = UNHEX('" . md5('p:91') . "')");
$db->query("UPDATE wp_esq_daily SET n = 2, secs = 27, t2 = 2, u2 = 14 WHERE uh = UNHEX('" . md5('p:90') . "')");
erics_site_quality_fill_group_seconds($db);
check('a tally with only part of its seconds (a visit before the update, one after) is made whole', array(row(91, 1, 1)['u2'], row(90, 1, 1)['u2']), array(36, 27));

// The plugin's files are newer than its tables (updated, dashboard not opened yet): no visit is lost.
$db->query('ALTER TABLE wp_esq_daily DROP COLUMN u' . implode(', DROP COLUMN u', range(0, 14)));
post(array('v' => 1, 'p' => 95, 'u' => '/gap/', 'r' => 1, 'd' => $today, 'c' => array(1, 13, 1), 'o' => 0), $home);
post(array('v' => 1, 'p' => 95, 'u' => '/gap/', 'r' => 1, 'd' => $today, 'c' => array(1, 48, 2), 'o' => array(1, 13, 1)), $home);
$r = row(95, 1, 1);
check('table without the new columns: the visit and its later send are still kept', array($r['n'], $r['secs'], $r['t2'], $r['t6']), array(1, 48, 0, 1));

// Following a link. The table has its columns back for these.
$db->query('DROP TABLE wp_esq_daily');
foreach (erics_site_quality_schema('wp_', '') as $sql) {
    if (strpos($sql, 'wp_esq_daily') !== false) {
        $db->query($sql);
    }
}
/** For one page: finished visits, visits that followed a link, and those of them under a minute by time group. */
function followed($id, $who = 1)
{
    $r = row($id, 1, $who);
    return $r ? array((int) $r['n'], (int) $r['k'], array_filter(array_map('intval', array($r['k0'], $r['k1'], $r['k2'], $r['k3'], $r['k4'], $r['k5'], $r['k6'])))) : null;
}
arrive(101, $home); $note = note_from(120, 101);
leave(101, $home, array(1, 3, 0, 1), $note);
check('a 3 s visit that followed a link: counted, and noted in its time group', followed(101), array(1, 1, array(0 => 1)));
check('it is still a 3 s visit in the time figures', array(row(101, 1, 1)['t0'], row(101, 1, 1)['secs']), array(1, 3));
arrive(101, $home); $note = note_from(120, 101);
leave(101, $home, array(1, 4, 0), $note);
check('a visit that followed nothing adds nothing to it', followed(101), array(2, 1, array(0 => 1)));
// The same visitor reads on in the other tab: the later send takes the first one's place.
arrive(102, $home); $note = note_from(120, 102);
leave(102, $home, array(1, 8, 1, 1), $note);
leave(102, $home, array(1, 52, 3, 1), $note, array(1, 8, 1, 1));
check('a later send moves the followed link to its new time group', followed(102), array(1, 1, array(6 => 1)));
leave(102, $home, array(1, 75, 4, 1), $note, array(1, 52, 3, 1));
check('from a minute on the visit counts in full by its length: only the total keeps it', followed(102), array(1, 1, array()));
// A link followed only after the first send.
arrive(103, $home); $note = note_from(120, 103);
leave(103, $home, array(1, 12, 1, 0), $note);
leave(103, $home, array(1, 14, 1, 1), $note, array(1, 12, 1, 0));
check('a link followed after an earlier send is noted once', followed(103), array(1, 1, array(2 => 1)));
// A page cached before this existed sends three values.
arrive(104, $home); $note = note_from(120, 104);
leave(104, $home, array(1, 9, 2), $note);
leave(104, $home, array(1, 20, 2), $note, array(1, 9, 2));
check('a page that sends the older three values is taken as before', array(followed(104), row(104, 1, 1)['t4']), array(array(1, 0, array()), 1));
check('a state with a fifth value, or one that is not a list, is no message', array(erics_site_quality_state(array(1, 2, 3, 1, 1)), erics_site_quality_state(array('a' => 1, 'b' => 2, 'c' => 3))), array(null, null));
check('anything but 0 in the fourth place reads as followed', array(erics_site_quality_state(array(1, 2, 3, 7))[3], erics_site_quality_state(array(1, 2, 3, 0))[3], erics_site_quality_state(array(1, 2, 3))[3]), array(1, 0, 0));
// A line that waited in the file from before the update holds three values.
erics_site_quality_apply($db, array('t' => time(), 'd' => $today, 'k' => md5('p:105'), 'p' => 105, 'u' => '/v2/', 's' => 1, 'ak' => 2, 'a' => 0, 'fa' => 0, 'c' => array(1, 30, 2), 'o' => null));
check('a waiting line from before the update is still added', followed(105), array(1, 0, array()));
erics_site_quality_apply($db, array('t' => time(), 'd' => $today, 'k' => md5('p:107'), 'p' => 107, 'u' => '/v2/', 's' => 1, 'ak' => 2, 'a' => 1));
check('an arrival that was still waiting when the plugin was updated is not kept', array(row(107, 1, 2), (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls WHERE pid = 107')), array(null, 0));
erics_site_quality_apply($db, array('t' => time(), 'd' => $today, 'k' => md5('p:107'), 'p' => 107, 'u' => '/v2/', 's' => 1, 'ak' => 2, 'a' => 0, 'fa' => 1, 'c' => array(2, 8, 1, 0), 'o' => null));
check('the time that closed such an arrival is a visit', array(row(107, 1, 2)['n'], row(107, 1, 2)['secs']), array(1, 8));
// The files are newer than the table: the visit is kept, the followed link is left out, nothing fails.
$db->query('ALTER TABLE wp_esq_daily DROP COLUMN k, DROP COLUMN k' . implode(', DROP COLUMN k', range(0, 6)));
arrive(106, $home); $note = note_from(120, 106);
leave(106, $home, array(1, 6, 0, 1), $note);
check('table without the columns for followed links: the visit is still kept', array(row(106, 1, 1)['n'], row(106, 1, 1)['t1']), array(1, 1));

// ---------- 0.14.0: nothing is sent on arrival; a visit is counted when it first reports its time.
$db->query('DROP TABLE wp_esq_daily');
foreach (erics_site_quality_schema('wp_', '') as $sql) {
    if (strpos($sql, 'wp_esq_daily') !== false) {
        $db->query($sql);
    }
}
/** The note the collector would have written $ago seconds ago for a visit filed as $kind in $state. */
function past($id, $kind, $state, $weight = 1, $ago = 600, $source = 1)
{
    global $today;
    return erics_site_quality_note(time() - $ago, md5('p:' . $id), $today, $source, $weight, $kind, $state);
}
/** One send of a page as it is printed now. Returns array(status, answer). */
function say($id, $server, array $state, $before = 0, $note = '', $source = 1)
{
    global $today;
    $status = post(array('v' => 3, 'p' => $id, 'u' => '/v3/', 'r' => $source, 'd' => $today, 'c' => $state, 'o' => $before, 'k' => $note), $server);
    return array($status, $GLOBALS['erics_site_quality_body']);
}
$before = $slots();
list($status, $note) = say(110, $home, array(2, 12, 1, 0));
check('a first send: answered with the note of what was kept', array($status, erics_site_quality_note_read($note, md5('p:110'), $today, 1, '12,1,0')[2] ?? null), array(200, 2));
check('a first send: one visit with its time, and the live sign', array(tally(110, 2), $seen(110)['came_src'], $slots() - $before), array(array(0, 1, 12), 1, 1));
list($status, $note2) = say(110, $home, array(1, 40, 3, 0), array(2, 12, 1, 0), past(110, 2, '12,1,0'));
check('a later send with its note: the visit moves, it is not counted twice', array($status, tally(110, 2), tally(110, 1), $slots() - $before), array(200, array(0, 0, 0), array(0, 1, 40), 1));
check('...and gets the note of its new state', erics_site_quality_note_read($note2, md5('p:110'), $today, 1, '40,3,0')[2] ?? null, 1);
list($status) = say(110, $home, array(1, 55, 3, 0), array(1, 40, 3, 0), '');
check('a later send without a note: dropped, answered with nothing', array($status, tally(110, 1)), array(204, array(0, 1, 40)));
say(110, $home, array(1, 55, 3, 0), array(1, 41, 3, 0), $note2);
check('a later send whose "before" is not what the note is about: dropped', tally(110, 1), array(0, 1, 40));
say(110, $home, array(1, 55, 3, 0), array(1, 40, 3, 0), $note2, 3);
check('...or that names another source: dropped', array(tally(110, 1), row(110, 3, 1)), array(array(0, 1, 40), null));
say(111, $home, array(1, 55, 3, 0), array(1, 40, 3, 0), $note2);
check('...or another page: dropped', tally(111, 1), null);
list($status) = say(112, $home, array(1, 20, 1, 0), 'x');
check('a "before" that is no state: no message', array($status, tally(112, 1)), array(204, null));
say(113, $home, array(1, 8, 1, 1));
say(113, $home, array(1, 52, 3, 1), array(1, 8, 1, 1), past(113, 1, '8,1,1'));
check('a followed link moves with the visit', followed(113), array(1, 1, array(6 => 1)));

// The time added has to fit the time that passed since the note was written.
$had = bots();
list(, $note) = say(114, $home, array(2, 10, 0, 0));
list($status) = say(114, $home, array(1, 500, 4, 0), array(2, 10, 0, 0), $note);
check('eight minutes added seconds after the last send: a bot, and the visit is taken out', array($status, tally(114, 2), tally(114, 1), bots() - $had), array(204, array(0, 0, 0), null, 1));
say(115, $home, array(2, 10, 0, 0));
$old = erics_site_quality_note(time() - 600, md5('p:115'), $today, 1, 1, 2, '10,0,0');
say(115, $home, array(1, 500, 4, 0), array(2, 10, 0, 0), $old);
check('eight minutes added ten minutes after the last send: a person', tally(115, 1), array(0, 1, 500));

// Programs: one number a day, nothing under their pages.
$had = bots();
list($status, $note) = say(116, $cloud, array(2, 10, 0, 0));
check('from a data center, nothing touched: a bot, but it keeps its note', array($status, $note !== '', bots() - $had, tally(116, 2), $seen(116)), array(200, true, 1, null, null));
check('...a note that says how it was filed', erics_site_quality_note_read($note, md5('p:116'), $today, 1, '10,0,0')[2] ?? null, 3);
list($status) = say(116, $cloud, array(1, 30, 2, 0), array(2, 10, 0, 0), past(116, 3, '10,0,0'));
check('...then it touches the page: one person, and one program fewer', array($status, bots() - $had, tally(116, 1), $seen(116)['came_src'] ?? null), array(200, 0, array(0, 1, 30), 1));
list($status, $note) = say(117, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; SomeBot/1.0)') + $home, array(1, 30, 2, 0));
check('a bot by name: counted as a program, answered with nothing', array($status, $note, bots() - $had, tally(117, 1)), array(204, '', 1, null));
list($status, $note) = say(118, $browser + array('REMOTE_ADDR' => '66.249.66.1'), array(1, 30, 2, 0));
check('from a crawler\'s network: counted as a program, answered with nothing', array($status, $note, bots() - $had, tally(118, 1)), array(204, '', 2, null));
list($status) = say(119, $home, array(3, 30, 2, 0));
check('a page that says it is a program', array($status, bots() - $had, tally(119, 3)), array(204, 3, null));
list($status, $note) = say(119, $home, array(3, 0, 0, 0));
check('...and the one send a program makes on arrival, with no time in it: one more program, answered with nothing', array($status, $note, bots() - $had, tally(119, 3)), array(204, '', 4, null));

// Too busy to count every visit: on the site's busy pages one first send in several is taken and counts for several.
$GLOBALS['erics_site_quality_valve'] = array(4, 0);
$GLOBALS['erics_site_quality_busy'] = array(md5('p:120') => 9, md5('p:121') => 9, md5('p:122') => 9, md5('p:123') => 9, md5('p:126') => 2);
$GLOBALS['erics_site_quality_pick'] = function () { return false; };
$before = total();
list($status, $word) = say(120, $home, array(1, 20, 1, 0));
check('busy, not picked: told to send no more, nothing counted', array($status, $word, total() - $before), array(200, '-', 0));
list($status, $word) = arrive(121, $home);
check('busy, an older page not picked: no note', array($status, $word), array(204, ''));
leave(121, $home, array(2, 3, 0), '');
check('busy: an older page without a note is not counted, however short', tally(121, 2), null);
$GLOBALS['erics_site_quality_pick'] = function () { return true; };
$programs = bots();
say(123, $home, array(3, 0, 0, 0));
check('busy, a program picked on arrival: it stands for four programs', bots() - $programs, 4);
$GLOBALS['erics_site_quality_pick'] = function () { return false; };
list($status, $word) = say(123, $home, array(3, 0, 0, 0));
check('busy, a program not picked: told to send no more, nothing counted', array($status, $word, bots() - $programs), array(200, '-', 4));
$GLOBALS['erics_site_quality_pick'] = function () { return true; };
$slot = $slots();
list($status, $note) = say(120, $home, array(1, 20, 1, 1));
check('busy, picked: counts for four, and is told not to check in', array($status, substr($note, -1), tally(120, 1), followed(120), $slots() - $slot), array(200, '!', array(0, 4, 80), array(4, 4, array(4 => 4)), 4));
$r = row(120, 1, 1);
check('...in its time group and its depth as well', array($r['t4'], $r['u4'], $r['d1']), array(4, 80, 4));
$GLOBALS['erics_site_quality_valve'] = array(1, 1);
check('...and its note says so', erics_site_quality_note_read(rtrim($note, '!'), md5('p:120'), $today, 1, '20,1,1'), array(time(), 4, 1));
list($status, $note2) = say(120, $home, array(1, 50, 2, 1), array(1, 20, 1, 1), past(120, 1, '20,1,1', 4));
check('quiet again: its later send still counts for four', array($status, substr($note2, -1) === '!', tally(120, 1), followed(120)), array(200, false, array(0, 4, 200), array(4, 4, array(6 => 4))));
$r = row(120, 1, 1);
check('...and leaves nothing behind in the old groups', array($r['t4'], $r['u4'], $r['d1'], $r['t6'], $r['u6'], $r['d2']), array(0, 0, 0, 4, 200, 4));
$GLOBALS['erics_site_quality_valve'] = array(3, 0);
list(, $note) = arrive(122, $home);
leave(122, $home, array(1, 3, 1), $note);
check('busy, an older page picked: its visit counts for three', tally(122, 1), array(0, 3, 9));
$had = bots();
say(123, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; SomeBot/1.0)') + $home, array(1, 30, 2, 0));
check('busy: a program that is picked counts for three too', bots() - $had, 3);
// A page that few people read is counted one visit at a time, however busy the site is.
$GLOBALS['erics_site_quality_pick'] = function () { return false; };
list($status, $note) = say(125, $home, array(1, 20, 1, 0));
check('busy site, quiet page: its visit is counted, as one', array($status, substr($note, -1), tally(125, 1), erics_site_quality_note_read(rtrim($note, '!'), md5('p:125'), $today, 1, '20,1,0')[1] ?? null), array(200, '!', array(0, 1, 20), 1));
list(, $note) = arrive(127, $home);
leave(127, $home, array(1, 3, 1), $note);
check('busy site, quiet page, an older page: counted as one too', tally(127, 1), array(0, 1, 3));
$had = bots();
say(128, array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; SomeBot/1.0)') + $home, array(1, 30, 2, 0));
check('busy site, quiet page: a program is one program', bots() - $had, 1);
$GLOBALS['erics_site_quality_pick'] = function () { return true; };
say(126, $home, array(1, 20, 1, 0));
check('a page that is only a little busy is thinned by its own number, not the site\'s', tally(126, 1), array(0, 2, 40));
$GLOBALS['erics_site_quality_valve'] = array(100, 0);
say(126, $home, array(2, 5, 0, 0));
check('...however busy the site gets', tally(126, 2), array(0, 2, 10));
$GLOBALS['erics_site_quality_valve'] = array(1, 0);
say(126, $home, array(1, 7, 0, 0));
check('...and not at all once the site is calm', tally(126, 1), array(0, 3, 47));
$GLOBALS['erics_site_quality_valve'] = array(1, 0);
list(, $note) = say(124, $home, array(1, 20, 1, 0));
check('check-ins off, everything counted', array(substr($note, -1), tally(124, 1)), array('!', array(0, 1, 20)));
unset($GLOBALS['erics_site_quality_valve'], $GLOBALS['erics_site_quality_pick'], $GLOBALS['erics_site_quality_busy']);

// The word on how busy the site is, as a fold leaves it.
$valve = sys_get_temp_dir() . '/esq-test-valve-' . getmypid();
mkdir($valve, 0700);
check('no word yet: everything is counted, phones check in', erics_site_quality_valve_read($valve), array(1, 1));
$t = time();
check('20 messages a second: as before', erics_site_quality_valve_set($valve, 40, $t - 1, $t, false), array(1, 1));
check('60 a second: phones stop checking in', erics_site_quality_valve_set($valve, 120, $t - 1, $t, false), array(1, 0));
check('40 a second: not yet back on', erics_site_quality_valve_set($valve, 80, $t - 1, $t, false), array(1, 0));
check('30 a second: back on', erics_site_quality_valve_set($valve, 60, $t - 1, $t, false), array(1, 1));
check('600 a second: one visit in three', erics_site_quality_valve_set($valve, 1200, $t - 1, $t, false), array(3, 0));
check('...and the collector reads it', erics_site_quality_valve_read($valve), array(3, 0));
check('quiet again: back one step at a time', array(erics_site_quality_valve_set($valve, 10, $t - 1, $t, false), erics_site_quality_valve_set($valve, 10, $t - 1, $t, false), erics_site_quality_valve_set($valve, 10, $t - 1, $t, false)), array(array(2, 0), array(1, 1), array(1, 1)));
check('a fold that cannot keep up halves what is taken, whatever the rate', array(erics_site_quality_valve_set($valve, 10, $t - 1, $t, true), erics_site_quality_valve_set($valve, 10, $t - 1, $t, true)), array(array(2, 0), array(4, 0)));
check('never fewer than one in a hundred', erics_site_quality_valve_set($valve, 10000000, $t - 1, $t, true), array(100, 0));
file_put_contents($valve . '/valve', '5 0 ' . (time() - 120));
check('a word older than a minute says nothing', erics_site_quality_valve_read($valve), array(1, 1));
file_put_contents($valve . '/valve', 'nonsense');
check('nonsense says nothing', erics_site_quality_valve_read($valve), array(1, 1));

// Which pages are thinned: only the ones that are busy themselves, each as far as leaves it 12 counted visits a minute.
array_map('unlink', glob($valve . '/*'));
$kept = $GLOBALS['erics_site_quality_spool'] ?? null;
$GLOBALS['erics_site_quality_spool'] = $valve;
list($hot, $warm, $mild, $quiet) = array(md5('u:/hot/'), md5('u:/warm/'), md5('u:/mild/'), md5('u:/quiet/'));
erics_site_quality_valve_set($valve, 40, $t - 1, $t, false, array($quiet => 3));
check('a calm site: nothing is remembered about its pages', array(file_exists($valve . '/rates'), file_exists($valve . '/busy')), array(false, false));
check('600 a second, most of it on one page', erics_site_quality_valve_set($valve, 1200, $t - 1, $t, false, array($hot => 1100, $warm => 83, $mild => 13, $quiet => 3)), array(3, 0));
check('the busy pages are listed in the order of their keys, 18 bytes each', array(strlen(file_get_contents($valve . '/busy')), str_split(bin2hex(file_get_contents($valve . '/busy')), 36) === (function ($a) { sort($a); return $a; })(array($hot . '0003', $warm . '0003', $mild . '0002'))), array(54, true));
check('the busy page is thinned as far as the site asks, a page that is a little busy by less, a quiet page not at all', array(erics_site_quality_page_every($hot, 3), erics_site_quality_page_every($warm, 3), erics_site_quality_page_every($mild, 3), erics_site_quality_page_every($quiet, 3), erics_site_quality_page_every(md5('u:/never-seen/'), 3)), array(3, 3, 2, 1, 1));
check('a calm site thins no page, listed or not', erics_site_quality_page_every($hot, 1), 1);
check('a key that is not one is not on the list', array(erics_site_quality_page_every('zz', 3), erics_site_quality_page_every('', 3)), array(1, 1));
// A minute later with nobody new on them: the counts have faded, the little-busy pages are off the list.
$rates = json_decode(file_get_contents($valve . '/rates'), true);
$rates['@'] = time() - 60;
file_put_contents($valve . '/rates', json_encode($rates));
erics_site_quality_valve_set($valve, 1200, $t - 1, $t, false, array());
check('a minute on: the page that was very busy is still thinned, the others are counted one by one again', array(erics_site_quality_page_every($hot, 3), erics_site_quality_page_every($warm, 3), erics_site_quality_page_every($mild, 3)), array(3, 1, 1));
// The site calms down: the list empties with the word, and once the counts have faded nothing is kept.
file_put_contents($valve . '/valve', '1 0 ' . time());
erics_site_quality_valve_set($valve, 10, $t - 1, $t, false, array());
check('calm again: no page is listed', array(filesize($valve . '/busy'), file_exists($valve . '/rates')), array(0, true));
$rates = json_decode(file_get_contents($valve . '/rates'), true);
$rates['@'] = time() - 900;
file_put_contents($valve . '/rates', json_encode($rates));
erics_site_quality_valve_set($valve, 10, $t - 1, $t, false, array());
check('...and a quarter of an hour on nothing is remembered', array(file_exists($valve . '/rates'), file_exists($valve . '/busy')), array(false, false));
// Never more pages listed than the collector is to look through.
$many = array();
for ($i = 0; $i < 6000; $i++) {
    $many[md5('u:/many/' . $i . '/')] = $i < 4096 ? 60 : 13;
}
erics_site_quality_valve_set($valve, 4000000, $t - 1, $t, false, $many);
check('6,000 busy pages: the 4,096 busiest are listed, and found', array(strlen(file_get_contents($valve . '/busy')) / 18, erics_site_quality_page_every(md5('u:/many/6/'), 100), erics_site_quality_page_every(md5('u:/many/5000/'), 100)), array(4096, 10, 1));
file_put_contents($valve . '/busy', 'damaged');
check('a list that is damaged thins nothing', erics_site_quality_page_every($hot, 3), 1);
if ($kept === null) {
    unset($GLOBALS['erics_site_quality_spool']);
} else {
    $GLOBALS['erics_site_quality_spool'] = $kept;
}
array_map('unlink', glob($valve . '/*'));
rmdir($valve);

// The update to 0.14.0: arrivals without a time are forgotten, programs become one number a day.
$db->query('DELETE FROM wp_esq_daily');
$yesterday = gmdate('Y-m-d', time() - 86400);
$put = function ($day, $id, $bin, $n, $a) use ($db) {
    $db->query("INSERT INTO wp_esq_daily (day, uh, src, bin, n, a, secs, t3) VALUES ('{$day}', UNHEX('" . md5('p:' . $id) . "'), 1, {$bin}, {$n}, {$a}, " . (15 * $n) . ", {$n})");
};
$put($today, 130, 3, 2, 5);
$put($today, 131, 3, 0, 4);
$put($yesterday, 130, 3, 1, 0);
$put($today, 130, 2, 0, 3);
$put($today, 130, 1, 6, 0);
$put($today, 131, 2, 4, 1);
check('the update runs', erics_site_quality_forget_arrivals($db), true);
$left = $db->get_results("SELECT day, LOWER(HEX(uh)) AS uh, bin, n, a FROM wp_esq_daily ORDER BY day, bin, uh");
$short = array();
foreach ($left as $r) {
    $short[] = ($r['day'] === $today ? 'today' : 'yesterday') . ' ' . ($r['uh'] === ERICS_SITE_QUALITY_BOTS_KEY ? 'programs' : array_search($r['uh'], array(130 => md5('p:130'), 131 => md5('p:131')))) . ' kind ' . $r['bin'] . ': ' . $r['n'] . ' + ' . $r['a'];
}
sort($short);
check('after the update', $short, array('today 130 kind 1: 6 + 0', 'today 131 kind 2: 4 + 0', 'today programs kind 3: 11 + 0', 'yesterday programs kind 3: 1 + 0'));
erics_site_quality_forget_arrivals($db);
check('running it again changes nothing', (int) $db->get_var('SELECT SUM(n) FROM wp_esq_daily'), 22);

// ---------- made-up addresses: what a message may name
$named = function ($path, $id = 0, $state = array(1, 20, 1, 0), $before = 0, $note = '') use ($home, $today) {
    return post(array('v' => 3, 'p' => $id, 'u' => $path, 'r' => 1, 'd' => $today, 'c' => $state, 'o' => $before, 'k' => $note), $home);
};
$known = function () use ($db) { return (int) $db->get_var('SELECT COUNT(*) FROM wp_esq_urls'); };
$was = $known();
$bad = array('/a<b/', '/a>b/', '/a"b/', '/a`b/', '/a b/', '/a{b}/', '/a\\b/', "/a\tb/");
$took = array();
foreach ($bad as $path) {
    $took[] = $named($path);
}
check('a path with a character no browser sends as it is: no message', array($took, $known() - $was), array(array_fill(0, count($bad), 204), 0));
check('an apostrophe and %xx are what browsers do send: taken', array($named("/it's-here/"), $named('/caf%C3%A9/'), $known() - $was), array(200, 200, 2));

// A page that says it is a post has to be one of the site's posts.
$db->query('CREATE TABLE wp_posts (ID bigint unsigned NOT NULL PRIMARY KEY)');
$db->query('INSERT INTO wp_posts VALUES (301)');
$db->posts = 'wp_posts';
$was = $known();
$named('/real/', 301);
$named('/made-up/', 302);
check('a post that exists is counted, one that does not is not', array(tally(301, 1), tally(302, 1), $known() - $was), array(array(0, 1, 20), null, 1));
$named('/made-up/', 302, array(1, 60, 2, 0), array(1, 20, 1, 0), erics_site_quality_note(time() - 50, md5('p:302'), $today, 1, 1, 1, '20,1,0'));
check('...nor does a later word about it leave anything', array(tally(302, 1), $known() - $was), array(null, 1));
$had = bots();
post(array('v' => 3, 'p' => 302, 'u' => '/made-up/', 'r' => 1, 'd' => $today, 'c' => array(3, 0, 0, 0)), $home);
check('a program on such a page is still one more program', bots() - $had, 1);
$db->posts = '';

// Of the addresses that are no post's, only so many new ones a day.
$db->query("REPLACE INTO wp_options (option_name, option_value) VALUES ('erics_site_quality_new', '" . $today . ':' . (ERICS_SITE_QUALITY_NEW_ADDRESSES - 1) . "')");
$was = $known();
$named('/list/one/');
$named('/list/two/');
$named('/list/one/');
check('the last new address of the day is taken, the next is not, a known one goes on counting',
    array(row(0, 1, 1, '/list/one/')['n'] ?? null, row(0, 1, 1, '/list/two/'), $known() - $was), array(2, null, 1));
check('...and the day\'s count stands at its limit', (string) $db->get_var("SELECT option_value FROM wp_options WHERE option_name = 'erics_site_quality_new'"), $today . ':' . ERICS_SITE_QUALITY_NEW_ADDRESSES);
$named('/real-again/', 303);
check('a post is not held to that limit', tally(303, 1), array(0, 1, 20));
$db->query("REPLACE INTO wp_options (option_name, option_value) VALUES ('erics_site_quality_new', '2000-01-01:" . ERICS_SITE_QUALITY_NEW_ADDRESSES . "')");
$named('/list/two/');
check('a new day starts the count again', array(row(0, 1, 1, '/list/two/')['n'] ?? null, (string) $db->get_var("SELECT option_value FROM wp_options WHERE option_name = 'erics_site_quality_new'")), array(1, $today . ':1'));
$db->query("DELETE FROM wp_options WHERE option_name = 'erics_site_quality_new'");

echo ($failed === 0 ? 'ok' : 'FAILED') . ": {$checks} checks, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
