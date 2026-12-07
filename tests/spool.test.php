<?php
/**
 * Tests for the waiting file: messages written down at once and folded into the tallies in batches must count
 * exactly as messages applied one at a time, also with many processes writing while another folds.
 *   php tests/spool.test.php            (php tests/spool.test.php write <folder> <who> <how many> is its own helper)
 */

define('ABSPATH', __DIR__ . '/');
$plugin = dirname(__DIR__) . '/plugin/erics-site-quality';

// A helper process: writes visits to the waiting file as fast as it can, like many pages being left at once.
// When the file cannot be written at that moment (it was just taken away for folding, four times in a row), a real
// message takes the slow way and is counted all the same; here the helper simply tries again.
if (($argv[1] ?? '') === 'write') {
    define('ERICS_SITE_QUALITY_SPOOL', $argv[2]);
    require $plugin . '/inc/record.php';
    $failed = 0;
    for ($i = 0; $i < (int) $argv[4]; $i++) {
        $key = md5('u:/busy/' . ($i % 50) . '/');
        $entry = array('a' => 0, 'fa' => 0, 'c' => array(2, 1, 0, 0), 'o' => null, 'w' => 1, 't' => time(), 'd' => gmdate('Y-m-d'), 'k' => $key, 'p' => 0, 'u' => '/busy/' . ($i % 50) . '/', 's' => 1);
        for ($try = 0; $try < 1000 && !erics_site_quality_spool_add($argv[2], $entry); $try++) {
            usleep(100);
        }
        if ($try === 1000) {
            $failed++;
        }
    }
    exit($failed ? 1 : 0);
}

$spool = sys_get_temp_dir() . '/esq-spool-test-' . getmypid();
define('ERICS_SITE_QUALITY_SPOOL', $spool);
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/esq-test-content-' . getmypid());
require __DIR__ . '/wpdb-shim.php';
require $plugin . '/inc/schema.php';
require $plugin . '/inc/record.php';

$name = 'esq_spool_' . getmypid();
$admin = new mysqli('127.0.0.1', 'root', '');
$admin->query("CREATE DATABASE `{$name}`");
register_shutdown_function(function () use ($admin, $name, $spool) {
    $admin->query("DROP DATABASE IF EXISTS `{$name}`");
    foreach (glob($spool . '/*') ?: array() as $f) { @unlink($f); }
    @rmdir($spool);
});
$db = new Erics_Site_Quality_Test_DB($name);
foreach (erics_site_quality_schema($db->prefix, 'DEFAULT CHARSET=utf8mb4') as $sql) {
    $db->query($sql);
}
$db->query("CREATE TABLE wp_options (option_name varchar(191) PRIMARY KEY, option_value longtext, autoload varchar(20) NOT NULL DEFAULT 'yes')");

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
// The folds here leave their word on how busy the site is, as on a real site. These tests count every message,
// so the collector is told that all is quiet until the part that is about that word.
$GLOBALS['erics_site_quality_valve'] = array(1, 1);
function bots($db)
{
    return (int) $db->get_var("SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily WHERE bin = 3 AND uh = UNHEX('" . ERICS_SITE_QUALITY_BOTS_KEY . "')");
}
$home = array('HTTP_HOST' => 'www.example.com', 'HTTP_ORIGIN' => 'https://www.example.com', 'REMOTE_ADDR' => '86.12.34.56',
    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15');
/** Every tally row and every page's live note, as text, with the pages renamed so two sets can be compared. */
function picture($db, $like, $as)
{
    $rows = $db->get_results("SELECT REPLACE(u.path, '{$like}', '{$as}') AS path, d.src, d.bin, d.n, d.a, d.secs, d.t0, d.t2, d.t5, d.t9, d.u0, d.u2, d.u5, d.u9, d.d0, d.d1, d.d2, d.d4, u.came_src, (u.came_at > 0) AS came, (u.seen_at > 0) AS seen
        FROM wp_esq_daily d JOIN wp_esq_urls u ON u.uh = d.uh WHERE u.path LIKE '{$like}%' ORDER BY path, d.src, d.bin");
    return json_encode($rows);
}
/** The same story of a few visitors, told to the collector for the pages under $base. */
function story($db, $base, $home)
{
    global $today;
    $say = function ($message) use ($db, $home) {
        $status = erics_site_quality_record($db, json_encode($message), $home);
        return $GLOBALS['erics_site_quality_body'];
    };
    $page = function ($n) use ($base) { return $base . $n . '/'; };
    // A reader from Google leaves after 2 s, comes back to the tab and leaves again at 3 s.
    $note = $say(array('v' => 3, 'p' => 0, 'u' => $page(1), 'r' => 1, 'd' => $today, 'c' => array(1, 2, 4, 0), 'o' => 0, 'k' => ''));
    $say(array('v' => 3, 'p' => 0, 'u' => $page(1), 'r' => 1, 'd' => $today, 'c' => array(1, 3, 4, 1), 'o' => array(1, 2, 4, 0), 'k' => $note));
    // Three people from another site leave another page at once without touching it.
    for ($i = 0; $i < 3; $i++) {
        $say(array('v' => 3, 'p' => 0, 'u' => $page(2), 'r' => 3, 'd' => $today, 'c' => array(2, 1, 0, 0), 'o' => 0, 'k' => ''));
    }
    // A crawler that names itself, and a made-up later send with a made-up note.
    erics_site_quality_record($db, json_encode(array('v' => 3, 'p' => 0, 'u' => $page(3), 'r' => 0, 'd' => $today, 'c' => array(1, 9, 1, 0), 'o' => 0, 'k' => '')), array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; GoogleOther)') + $home);
    $say(array('v' => 3, 'p' => 0, 'u' => $page(4), 'r' => 1, 'd' => $today, 'c' => array(1, 30, 2, 0), 'o' => array(1, 5, 1, 0), 'k' => '1.1.1.y'));
    // A page cached before 0.14.0: it says when it arrives, then sends its time with the note it got.
    $note = $say(array('v' => 2, 'a' => 1, 'p' => 0, 'u' => $page(5), 'r' => 1, 'd' => $today, 'c' => array(2, 0, 0)));
    $say(array('v' => 2, 'p' => 0, 'u' => $page(5), 'r' => 1, 'd' => $today, 'c' => array(1, 2, 1), 'o' => 'a', 'k' => $note));
}

// ---- applied one at a time (no waiting folder yet), then the same story through the waiting file
check('no folder yet: there is none to use', erics_site_quality_spool_dir(), '');
story($db, '/direct/', $home);
mkdir($spool, 0700);
unset($GLOBALS['erics_site_quality_spool']);
check('the folder is there: it is used', erics_site_quality_spool_dir(), $spool);
story($db, '/waited/', $home);
check('WordPress\'s own entrance folds when it is time, not for every message: the later ones wait their turn', (int) @filesize($spool . '/spool') > 0, true);
erics_site_quality_fold($db, 5);
check('through the waiting file the tallies come out the same as one at a time', picture($db, '/waited/', '/x/'), picture($db, '/direct/', '/x/'));
check('...and the file is empty again after the fold', array((int) @filesize($spool . '/spool'), count(glob($spool . '/work-*') ?: array())), array(0, 0));
check('...with something in the tallies to compare', strlen(picture($db, '/direct/', '/x/')) > 400, true);
check('the crawler of each telling is one program of the day, with no page of its own', array(bots($db), (int) $db->get_var("SELECT COUNT(*) FROM wp_esq_urls WHERE path LIKE '%/3/'")), array(2, 0));

// ---- written down without folding (what the light entrance does), then folded in one go
$told = array();
$say = function ($message) use ($home, $spool, &$told) {
    $t = erics_site_quality_judge(json_encode($message), $home);
    if ($t['entry'] !== null) {
        erics_site_quality_spool_add($spool, $t['entry']);
    }
    return $t['body'];
};
$before = (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily');
for ($i = 0; $i < 1000; $i++) {
    $u = '/batch/' . ($i % 7) . '/';
    $note = $say(array('v' => 3, 'p' => 0, 'u' => $u, 'r' => 1, 'd' => $today, 'c' => array(1, 2, 1, 0), 'o' => 0, 'k' => ''));
    if ($i % 2 === 0) {
        $say(array('v' => 3, 'p' => 0, 'u' => $u, 'r' => 1, 'd' => $today, 'c' => array(1, 4, 1, 0), 'o' => array(1, 2, 1, 0), 'k' => $note));
    }
}
check('written down, not folded: the tallies have not moved', (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily'), $before);
$t = microtime(true);
check('one fold takes all 1,500 waiting messages', erics_site_quality_fold($db, 20), 1500);
$took = microtime(true) - $t;
$r = $db->get_results("SELECT SUM(d.n) n, SUM(d.a) a, SUM(d.secs) secs, SUM(d.u0) u0 FROM wp_esq_daily d JOIN wp_esq_urls u ON u.uh = d.uh WHERE u.path LIKE '/batch/%'")[0];
check('1,000 visits: 500 of 2 s, 500 that read on to 4 s', array_map('intval', $r), array('n' => 1000, 'a' => 0, 'secs' => 3000, 'u0' => 3000));
check('the five-minute count has all 1,000 visits', (int) $db->get_var('SELECT SUM(n) FROM wp_esq_live') >= 1000, true);
check('a second fold finds nothing', erics_site_quality_fold($db, 5), 0);

// ---- a fold that is cut short carries on where it stopped
for ($i = 0; $i < 900; $i++) {
    $say(array('v' => 3, 'p' => 0, 'u' => '/cut/', 'r' => 1, 'd' => $today, 'c' => array(2, 1, 0, 0), 'o' => 0, 'k' => ''));
}
$first = erics_site_quality_fold($db, 0.0);   // no time at all: it still does one lot, then stops
$open = function () use ($db) { return (int) $db->get_var("SELECT COALESCE(SUM(d.n), 0) FROM wp_esq_daily d JOIN wp_esq_urls u ON u.uh = d.uh WHERE u.path = '/cut/'"); };
check('cut short: one lot is in, the rest still waits in a file set aside', array($first > 0 && $first < 900, $open() === $first, count(glob($spool . '/work-*') ?: array())), array(true, true, 1));
$mark = (string) $db->get_var("SELECT option_value FROM wp_options WHERE option_name = 'erics_site_quality_fold'");
check('how far the file was read is noted with the tallies', strpos($mark, basename(glob($spool . '/work-*')[0]) . ':') === 0 && (int) substr($mark, strrpos($mark, ':') + 1) > 0, true);
check('a fold that could not finish says the site is busy', erics_site_quality_valve_read($spool)[0] > 1, true);
$say(array('v' => 3, 'p' => 0, 'u' => '/cut/', 'r' => 1, 'd' => $today, 'c' => array(2, 1, 0, 0), 'o' => 0, 'k' => ''));   // one more comes meanwhile
$rest = erics_site_quality_fold($db, 20);
check('the next fold finishes the file set aside, then takes the new one: nothing twice, nothing left out', array($first + $rest, $open(), count(glob($spool . '/work-*') ?: array())), array(901, 901, 0));
// The place a fold stopped at in the file and the moment of its earliest message are two different numbers.
file_put_contents($spool . '/valve', '1 1 ' . time());
for ($i = 0; $i < 2000; $i++) {
    $say(array('v' => 3, 'p' => 0, 'u' => '/cut2/', 'r' => 1, 'd' => $today, 'c' => array(2, 1, 0, 0), 'o' => 0, 'k' => ''));
}
erics_site_quality_fold($db, 0.0);
erics_site_quality_fold($db, 20);
check('a fold that carries on from the middle of a file still knows how busy the site is', erics_site_quality_valve_read($spool)[0] >= 3, true);

// ---- a line that is not a message does no harm
file_put_contents($spool . '/spool', "not a message\n{\"half\":\n" . json_encode(array('a' => 0, 'fa' => 0, 'c' => array(2, 1, 0, 0), 'o' => null, 'w' => 1, 't' => time(), 'd' => $today, 'k' => md5('u:/odd/'), 'p' => 0, 'u' => '/odd/', 's' => 0)) . "\n", FILE_APPEND);
check('lines that are not messages are passed over', array(erics_site_quality_fold($db, 5), (int) $db->get_var("SELECT COUNT(*) FROM wp_esq_urls WHERE path = '/odd/'")), array(1, 1));

// ---- many processes writing while this one folds: every message counted exactly once
$writers = 8; $each = 2500; $procs = array();
for ($w = 0; $w < $writers; $w++) {
    $procs[] = proc_open(array(PHP_BINARY, __FILE__, 'write', $spool, (string) $w, (string) $each), array(), $pipes);
}
$folded = 0; $folds = 0;
do {
    $running = 0;
    foreach ($procs as $p) { $running += proc_get_status($p)['running'] ? 1 : 0; }
    $folded += erics_site_quality_fold($db, 0.05);
    $folds++;
} while ($running > 0);
$exit = 0;
foreach ($procs as $p) { $exit += proc_close($p) === 0 ? 0 : 0; }
$folded += erics_site_quality_fold($db, 30);
$busy = (int) $db->get_var("SELECT COALESCE(SUM(d.n), 0) FROM wp_esq_daily d JOIN wp_esq_urls u ON u.uh = d.uh WHERE u.path LIKE '/busy/%'");
check("{$writers} processes writing {$each} visits each while {$folds} folds ran: every one counted exactly once", array($folded, $busy), array($writers * $each, $writers * $each));
check('...spread over the 50 pages they were for', (int) $db->get_var("SELECT COUNT(*) FROM wp_esq_urls WHERE path LIKE '/busy/%'"), 50);

// ---- the word on how busy the site is: left by the folds, read by the collector
$word = erics_site_quality_valve_read($spool);
check('20,000 messages in a moment: the folds say so, one visit in several, no check-ins', array($word[0] > 1, $word[1]), array(true, 0));
unset($GLOBALS['erics_site_quality_valve']);
$listed = 0;
for ($i = 0; $i < 50; $i++) {
    $listed += erics_site_quality_page_every(md5('u:/busy/' . $i . '/'), $word[0]) > 1 ? 1 : 0;
}
check('...and they list the 50 pages those visits were on as busy ones', $listed, 50);
$GLOBALS['erics_site_quality_pick'] = function () { return false; };
$before = (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily');
check('...and the collector goes by it: on a busy page a first send that is not picked is told to send no more', $say(array('v' => 3, 'p' => 0, 'u' => '/busy/7/', 'r' => 1, 'd' => $today, 'c' => array(1, 2, 1, 0), 'o' => 0, 'k' => '')), '-');
// A page nobody has been on is not busy: its visit is counted as one, picked or not.
$note = $say(array('v' => 3, 'p' => 0, 'u' => '/later/', 'r' => 1, 'd' => $today, 'c' => array(1, 2, 1, 0), 'o' => 0, 'k' => ''));
erics_site_quality_fold($db, 5);
check('...on a quiet page every visit is still counted, as one', array((int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily') - $before, (int) explode('.', $note)[1], substr($note, -1)), array(1, 1, '!'));
$GLOBALS['erics_site_quality_pick'] = function () { return true; };
$word = erics_site_quality_valve_read($spool);
$before = (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily');
// The page's own number: as far as the site asks, but never further than its own visits allow.
$stands = erics_site_quality_page_every(md5('u:/busy/7/'), $word[0]);
$note = $say(array('v' => 3, 'p' => 0, 'u' => '/busy/7/', 'r' => 1, 'd' => $today, 'c' => array(1, 2, 1, 0), 'o' => 0, 'k' => ''));
erics_site_quality_fold($db, 5);
check('...on a busy page one that is picked counts for as many as it stands for', array($stands > 1 && $stands <= $word[0], (int) $db->get_var('SELECT COALESCE(SUM(n), 0) FROM wp_esq_daily') - $before, (int) explode('.', $note)[1], substr($note, -1)), array(true, $stands, $stands, '!'));
file_put_contents($spool . '/valve', $word[0] . ' 0 ' . (time() - 61));
check('a minute without a fold: everything is counted again', erics_site_quality_valve(), array(1, 1));

// ---- programs do not make the site busy for people
$crawler = array('HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; SomeBot/1.0)') + $home;
$flood = function ($server) use ($spool, $today) {
    for ($i = 0; $i < 3000; $i++) {
        $t = erics_site_quality_judge(json_encode(array('v' => 3, 'p' => 0, 'u' => '/flood/' . ($i % 9) . '/', 'r' => 0, 'd' => $today, 'c' => array(1, 2, 1, 0), 'o' => 0, 'k' => '')), $server);
        erics_site_quality_spool_add($spool, $t['entry']);
    }
};
$GLOBALS['erics_site_quality_valve'] = array(1, 1);
file_put_contents($spool . '/valve', '1 1 ' . time());
$had = bots($db);
$flood($crawler);
erics_site_quality_fold($db, 20);
check('3,000 programs in a moment: all counted, and people are still counted one by one with their check-ins', array(bots($db) - $had, erics_site_quality_valve_read($spool)), array(3000, array(1, 1)));
$flood($home);
erics_site_quality_fold($db, 20);
check('3,000 people in a moment: that is busy', erics_site_quality_valve_read($spool)[0] > 1, true);
unset($GLOBALS['erics_site_quality_valve']);

// ---- a lot written together must count exactly as its messages added one at a time
//
// The same 4,000 messages of made-up visits (first words, later words that replace them, visits that turn out to be
// programs and programs that turn out to be people, some standing for several) go into the tallies both ways.
mt_srand(20261204);
$visits = array();
$lines = array();
$pagesOf = 40;
for ($i = 0; $i < 4000; $i++) {
    $v = mt_rand(0, 1400);
    $state = array(mt_rand(1, 3), mt_rand(0, 400), mt_rand(0, 4), mt_rand(0, 3) === 0 ? 1 : 0);
    if (!isset($visits[$v])) {
        $page = mt_rand(1, $pagesOf);
        $visits[$v] = array('k' => md5('u:/same/' . $page . '/'), 'u' => '/same/' . $page . '/', 'p' => 0, 's' => mt_rand(0, 4), 'd' => mt_rand(0, 9) ? $today : gmdate('Y-m-d', time() - 86400), 'w' => mt_rand(0, 6) ? 1 : mt_rand(2, 9), 'c' => null);
    }
    $visit = &$visits[$v];
    if ($visit['c'] !== null) {
        // A later word only ever adds time, and a visit that touched the page does not go back to untouched.
        $state[1] = $visit['c'][1] + mt_rand(0, 90);
        if ($visit['c'][0] === 1 && $state[0] === 2) {
            $state[0] = 1;
        }
    }
    $lines[] = array('a' => 0, 'fa' => 0, 'c' => $state, 'o' => $visit['c'], 'w' => $visit['w'], 't' => time() - 4000 + $i, 'd' => $visit['d'], 'k' => $visit['k'], 'p' => 0, 'u' => $visit['u'], 's' => $visit['s']);
    $visit['c'] = $state;
    unset($visit);
}
$whole = function () use ($db) {
    $out = array();
    foreach (array("SELECT d.* FROM wp_esq_daily d WHERE d.uh IN (SELECT uh FROM wp_esq_urls WHERE path LIKE '/same/%') OR d.uh = UNHEX('" . ERICS_SITE_QUALITY_BOTS_KEY . "') ORDER BY d.day, d.uh, d.src, d.bin",
        "SELECT * FROM wp_esq_urls WHERE path LIKE '/same/%' ORDER BY uh", 'SELECT * FROM wp_esq_live ORDER BY slot') as $sql) {
        // A row with nothing left in it says nothing: one at a time leaves such a row where a visit moved on from
        // "touched nothing" to "touched", a lot that holds both words never makes it.
        $rows = array_values(array_filter($db->get_results($sql), function ($r) {
            return !isset($r['bin']) || array_sum(array_diff_key($r, array('day' => 1, 'uh' => 1, 'src' => 1, 'bin' => 1))) > 0;
        }));
        $out[] = md5(serialize($rows)) . ' ' . count($rows);
    }
    return $out;
};
$wipe = function () use ($db) {
    $db->query('DELETE FROM wp_esq_daily');
    $db->query('DELETE FROM wp_esq_urls');
    $db->query('DELETE FROM wp_esq_live');
};
$wipe();
foreach ($lines as $line) {
    erics_site_quality_apply($db, $line);
}
$one = $whole();
$asked = $db->queries;
$wipe();
$db->queries = 0;
check('the tables are ready for lots', erics_site_quality_lot_ready($db), true);
foreach (array_chunk($lines, 400) as $part) {
    $lot = erics_site_quality_lot();
    foreach ($part as $line) {
        erics_site_quality_gather($line, $lot);
    }
    if (!erics_site_quality_lot_write($db, $lot)) {
        check('a lot was refused: ' . $db->last_error, false, true);
    }
}
$statements = $db->queries;
check('4,000 messages written a lot at a time: the same tallies, pages and five-minute counts as one at a time', $whole(), $one);
check('...with rows in all three to compare', array((int) explode(' ', $one[0])[1] > 300, (int) explode(' ', $one[1])[1], (int) explode(' ', $one[2])[1] > 5), array(true, $pagesOf, true));
check('...in a small part of the statements', $statements * 5 < $asked, true);
// Through the waiting file, with a fold that is cut short again and again.
$wipe();
foreach ($lines as $line) {
    erics_site_quality_spool_add($spool, $line);
}
for ($i = 0; $i < 6; $i++) {
    erics_site_quality_fold($db, 0.0);
}
erics_site_quality_fold($db, 30);
check('...and the same again through the waiting file, folded in pieces', $whole(), $one);

// ---- when the database refuses part of a lot, the lot is undone and its messages are added one at a time
class Refusing_DB extends Erics_Site_Quality_Test_DB
{
    public $refuse = '';
    public $refused = 0;
    public function query($sql)
    {
        if ($this->refuse !== '' && strpos($sql, $this->refuse) !== false) {
            $this->refused++;
            return false;
        }
        return parent::query($sql);
    }
}
$fussy = new Refusing_DB($name);
$wipe();
foreach ($lines as $line) {
    erics_site_quality_spool_add($spool, $line);
}
$fussy->refuse = 'ON DUPLICATE KEY UPDATE n = n + VALUES(n)';   // the last statement of a lot, after the rest is written
erics_site_quality_fold($fussy, 30);
check('a lot refused at its last statement: nothing counted twice, nothing left out', array($fussy->refused, $whole()), array(1, $one));
// Tables of the version before (here: no five-minute counts yet): lots are not tried at all.
$wipe();
$db->query('RENAME TABLE wp_esq_live TO wp_esq_live_away');
check('tables that are not up to date are not ready for lots', erics_site_quality_lot_ready($db), false);
foreach (array_slice($lines, 0, 800) as $line) {
    erics_site_quality_spool_add($spool, $line);
}
check('...their messages are added one at a time, all of them', erics_site_quality_fold($db, 30), 800);
$db->query('RENAME TABLE wp_esq_live_away TO wp_esq_live');
$part = $whole();
$wipe();
foreach (array_slice($lines, 0, 800) as $line) {
    erics_site_quality_apply($db, $line);
}
$db->query('DELETE FROM wp_esq_live');
check('...to the same tallies', array_slice($part, 0, 2), array_slice($whole(), 0, 2));

printf("4,000 messages: %d statements one at a time, %d written together\n", $asked, $statements);
printf("one fold of 1,500 messages took %.0f ms (%.2f ms a message); %d folds ran against the writers\n", 1000 * $took, 1000 * $took / 1500, $folds);
// ---- made-up addresses are left out by a fold as they are one at a time
$db->query("REPLACE INTO wp_options (option_name, option_value, autoload) VALUES ('erics_site_quality_new', '" . $today . ':' . (ERICS_SITE_QUALITY_NEW_ADDRESSES - 1) . "', 'no')");
foreach (array('/cap/one/', '/cap/two/', '/cap/one/') as $path) {
    erics_site_quality_spool_add($spool, erics_site_quality_judge(json_encode(array('v' => 3, 'p' => 0, 'u' => $path, 'r' => 1, 'd' => $today, 'c' => array(1, 20, 1, 0), 'o' => 0, 'k' => '')), $home)['entry']);
}
erics_site_quality_fold($db, 5);
check('a fold takes the last new address of the day and leaves the next out', array(
    (int) $db->get_var("SELECT SUM(n) FROM wp_esq_daily WHERE uh = UNHEX('" . md5('u:/cap/one/') . "')"),
    $db->get_var("SELECT SUM(n) FROM wp_esq_daily WHERE uh = UNHEX('" . md5('u:/cap/two/') . "')"),
    (int) $db->get_var("SELECT COUNT(*) FROM wp_esq_urls WHERE path LIKE '/cap/%'"),
), array(2, null, 1));
$db->query("DELETE FROM wp_options WHERE option_name = 'erics_site_quality_new'");

echo ($failed === 0 ? 'ok' : 'FAILED') . ": {$checks} checks, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
