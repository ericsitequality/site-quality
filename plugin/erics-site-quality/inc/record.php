<?php
/**
 * Site Quality: the collector's one job.
 *
 * Takes the small messages a page sends (one when it is left; on phones up to three check-ins while it is read)
 * and adds them to the tallies for that page and day. Nothing is sent or kept when someone merely arrives: a visit
 * is counted when it reports its time. Nothing about the visitor is stored: no address, no browser, no identifier.
 *
 * Built for sites with tens of thousands of people on them at once. A message is judged without WordPress and
 * without the database (erics_site_quality_judge), and what it says is written as one line to a waiting file on
 * the server's own disk. Every couple of seconds one request folds the waiting lines into the tallies, many at a
 * time, in the order they came (erics_site_quality_fold, erics_site_quality_apply). Where that file cannot be
 * kept, each message is applied to the tallies at once, as before; the counting is the same either way.
 */

if (!defined('ABSPATH') && !defined('ERICS_SITE_QUALITY_LIGHT')) {
    exit;
}

/** Upper edges, in seconds, of the time groups t0..t13. Anything above the last edge goes in t14. */
function erics_site_quality_time_edges()
{
    return array(5, 10, 15, 20, 30, 45, 60, 90, 120, 180, 300, 600, 1200, 1800);
}

function erics_site_quality_time_group($seconds)
{
    foreach (erics_site_quality_time_edges() as $i => $edge) {
        if ($seconds < $edge) {
            return $i;
        }
    }
    return 14;
}

/** The first and the last second a time group holds. The last group ends at the longest visit recorded. */
function erics_site_quality_time_span($i)
{
    $edges = erics_site_quality_time_edges();
    return array($i === 0 ? 0 : $edges[$i - 1], $i < count($edges) ? $edges[$i] - 1 : 7200);
}

function erics_site_quality_tables($wpdb)
{
    return array($wpdb->prefix . 'esq_daily', $wpdb->prefix . 'esq_urls');
}

/**
 * Fills in the seconds per time group (u0..u14) for tallies written before they were kept. A row whose visits
 * all fall in one time group gets its exact seconds. A row with visits in several groups gets its seconds shared
 * out by the groups' middles, an estimate that stays inside each group. Rows that have theirs are left alone.
 * Runs once, with the update that brought the columns.
 */
function erics_site_quality_fill_group_seconds($wpdb)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $none = array();
    $weight = array();
    for ($i = 0; $i <= 14; $i++) {
        list($low, $high) = erics_site_quality_time_span($i);
        $none[] = "u{$i}";
        // Twice the middle, to stay in whole numbers. The last group has no middle worth the name: its start.
        $weight[] = "t{$i} * " . ($i === 14 ? 2 * $low : $low + $high + 1);
    }
    // A row that has its seconds has them add up to the row's own total. One that has none, or only those of
    // the visits that came after the update, does not.
    $short = implode(' + ', $none) . ' <> secs';
    $weights = '(' . implode(' + ', $weight) . ')';
    $set = array();
    for ($i = 0; $i <= 14; $i++) {
        list($low, $high) = erics_site_quality_time_span($i);
        $set[] = "u{$i} = IF(t{$i} = 0, 0, IF(t{$i} = n, secs, LEAST(t{$i} * {$high}, GREATEST(t{$i} * {$low}, ROUND({$weight[$i]} * secs / GREATEST({$weights}, 1))))))";
    }
    // The condition is read before anything is set, and nothing that is set is read again.
    return $wpdb->query("UPDATE {$daily} SET " . implode(', ', $set) . " WHERE n > 0 AND {$short}");
}

/**
 * 0.14.0: a visit is counted when it reports its time, and nothing is kept per page about programs.
 * Arrivals that never reported a time are forgotten, and the programs kept per page so far become one number a
 * day for the whole site. All or nothing; running it again changes nothing.
 */
function erics_site_quality_forget_arrivals($wpdb)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $bots = ERICS_SITE_QUALITY_BOTS_KEY;
    $wpdb->query('START TRANSACTION');
    $ok = $wpdb->query(
        "INSERT INTO {$daily} (day, uh, src, bin, n)
         SELECT x.day, UNHEX('{$bots}'), 0, 3, x.programs FROM (
             SELECT day, SUM(n + a) AS programs FROM {$daily} WHERE bin = 3 AND uh <> UNHEX('{$bots}') GROUP BY day
         ) x
         ON DUPLICATE KEY UPDATE n = n + x.programs"
    ) !== false;
    $ok = $ok && $wpdb->query("DELETE FROM {$daily} WHERE bin = 3 AND uh <> UNHEX('{$bots}')") !== false;
    $ok = $ok && $wpdb->query("UPDATE {$daily} SET a = 0 WHERE a > 0") !== false;
    $ok = $ok && $wpdb->query("DELETE FROM {$daily} WHERE n = 0 AND bin IN (1, 2)") !== false;
    $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
    return $ok;
}

/** Programs that say what they are. Most bots never run the page script at all; this catches the ones that do. */
function erics_site_quality_is_bot($user_agent)
{
    if ($user_agent === '') {
        return true;
    }
    return (bool) preg_match(
        '/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|preview|scrape|fetch|curl|wget|python|httpclient|phantom|selenium|puppeteer|playwright'
        // Crawlers that name themselves without any of those words. "compatible;" is how a program adds its name to a
        // browser's (GoogleOther, Google's inspection tool, Naver's Yeti); the last real browser to write it was Internet Explorer 10.
        . '|compatible;|googleother|mediapartners-google|facebookexternalhit|chatgpt-user|claude-user|perplexity-user/i',
        $user_agent
    );
}

/**
 * The folder holding the lists of data-center networks: the downloaded copy when there is one,
 * else the copy that ships with the plugin.
 */
function erics_site_quality_network_dir()
{
    $fresh = (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : dirname(__DIR__, 3)) . '/uploads/erics-site-quality';
    return is_file($fresh . '/dc4.bin') ? $fresh : dirname(__DIR__) . '/data';
}

/** One list file: the downloaded copy when there is one, else the one that ships with the plugin. */
function erics_site_quality_network_file($name, $dir = null)
{
    if ($dir !== null) {
        return $dir . '/' . $name . '.bin';
    }
    $fresh = (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : dirname(__DIR__, 3)) . '/uploads/erics-site-quality/' . $name . '.bin';
    return is_file($fresh) ? $fresh : dirname(__DIR__) . '/data/' . $name . '.bin';
}

/**
 * True when the address is in one of the lists of networks:
 *   dc  cloud and hosting companies: a machine in a data center, not a home, office or phone connection;
 *   cr  the crawlers and fetchers of search engines and AI companies, from the ranges they publish themselves;
 *   px  content networks that pass visitors on and say who the visitor is (Cloudflare).
 * The lists are sorted ranges (first address, last address) in packed form, so a look-up reads about fifteen
 * small pieces of one file. The address itself is never stored.
 */
function erics_site_quality_in_list($address, $list, $dir = null)
{
    $packed = @inet_pton((string) $address);
    if ($packed === false) {
        return false;
    }
    if (strlen($packed) === 16 && strncmp($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
        $packed = substr($packed, 12);
    }
    $width = strlen($packed);
    $file = erics_site_quality_network_file($list . ($width === 4 ? '4' : '6'), $dir);
    $size = @filesize($file);
    if (!$size || $size % (2 * $width) !== 0 || !($handle = @fopen($file, 'rb'))) {
        return false;
    }
    $low = 0;
    $high = intdiv($size, 2 * $width) - 1;
    $found = false;
    while ($low <= $high) {
        $mid = ($low + $high) >> 1;
        fseek($handle, $mid * 2 * $width);
        $range = (string) fread($handle, 2 * $width);
        if (strcmp($packed, substr($range, 0, $width)) < 0) {
            $high = $mid - 1;
        } elseif (strcmp($packed, substr($range, $width)) > 0) {
            $low = $mid + 1;
        } else {
            $found = true;
            break;
        }
    }
    fclose($handle);
    return $found;
}

function erics_site_quality_is_datacenter($address, $dir = null)
{
    return erics_site_quality_in_list($address, 'dc', $dir);
}

/** An address as a header gives it: "198.51.100.7", "198.51.100.7:4711", "[2001:db8::1]:4711". '' when it is none. */
function erics_site_quality_plain_address($text)
{
    $text = trim((string) $text, " \t\"");
    if ($text !== '' && $text[0] === '[') {
        $text = substr($text, 1, (int) strpos($text, ']') - 1);
    } elseif (substr_count($text, ':') === 1) {
        $text = substr($text, 0, strpos($text, ':'));
    }
    return @inet_pton($text) === false ? '' : $text;
}

/**
 * The visitor's address, '' when it cannot be known. It is only ever looked up in the lists, never stored.
 *
 * A site that sits behind another machine (a load balancer, a content network) sees that machine's address, and
 * the visitor's only in a header that anyone can write. So the header is believed only when the machine that
 * handed the request over is one that can be trusted to have written it: one on the server's own private network,
 * or a content network from the list. From the right, the first address that is not such a machine is the visitor.
 * A request with such a header from any other machine proves nothing either way: then there is no address.
 */
function erics_site_quality_visitor_address($server, $dir = null)
{
    $remote = (string) ($server['REMOTE_ADDR'] ?? '');
    $chain = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
    $named = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($chain === '' && $named === '' && empty($server['HTTP_FORWARDED'])) {
        return $remote;
    }
    $own = function ($address) {
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    };
    $network = erics_site_quality_in_list($remote, 'px', $dir);
    if (!$network && !$own($remote)) {
        return '';
    }
    if ($network && $named !== '') {
        return erics_site_quality_plain_address($named);
    }
    foreach (array_reverse(explode(',', $chain)) as $hop) {
        $hop = erics_site_quality_plain_address($hop);
        if ($hop === '') {
            return '';
        }
        if (!$own($hop) && !erics_site_quality_in_list($hop, 'px', $dir)) {
            return $hop;
        }
    }
    return '';
}

/**
 * One state of a visit as the page reports it: who (1 human, 2 unknown, 3 bot), seconds, how far (0..4), and
 * whether the visitor followed a link to another page or sent a form (1) or not (0). Pages cached before the
 * last of these existed leave it out; then it is 0.
 */
function erics_site_quality_state($value)
{
    if (!is_array($value) || (count($value) !== 3 && count($value) !== 4) || array_keys($value) !== range(0, count($value) - 1)) {
        return null;
    }
    $who = (int) $value[0];
    $seconds = (int) $value[1];
    $far = (int) $value[2];
    if ($who < 1 || $who > 3 || $seconds < 0 || $seconds > 7200 || $far < 0 || $far > 4) {
        return null;
    }
    return array($who, $seconds, $far, empty($value[3]) ? 0 : 1);
}

/** The time groups in which a visit does not yet count in full by its length: the ones under a minute. */
const ERICS_SITE_QUALITY_SHORT_GROUPS = 7;

/**
 * Notes (step 1) or takes back (step -1) that a timed visit followed a link: once in k, and once more in the k of
 * its time group when it lasted under a minute, so that a short visit that led somewhere can be told from one that
 * did not. The row is there already. A table that does not have these columns yet just leaves it.
 * $weight: how many visits this one stands for (more than 1 only while the site is too busy to count every one).
 */
function erics_site_quality_followed($wpdb, $daily, $day, $key, $source, $kind, $seconds, $step, $weight = 1)
{
    $group = erics_site_quality_time_group($seconds);
    $cols = $group < ERICS_SITE_QUALITY_SHORT_GROUPS ? array('k', 'k' . $group) : array('k');
    $weight = max(1, (int) $weight);
    $set = array();
    foreach ($cols as $col) {
        $set[] = $step > 0 ? "{$col} = {$col} + {$weight}" : "{$col} = GREATEST({$col}, {$weight}) - {$weight}";
    }
    $wpdb->query($wpdb->prepare(
        "UPDATE {$daily} SET " . implode(', ', $set) . ' WHERE day = %s AND uh = UNHEX(%s) AND src = %d AND bin = %d',
        $day,
        $key,
        $source,
        $kind
    ));
}

/** The row of esq_daily under which the programs that were turned away are counted, one number a day for the whole site. */
const ERICS_SITE_QUALITY_BOTS_KEY = '0b075b075b075b075b075b075b075b07';

/**
 * Counts $step more (or fewer) programs for a day. Nothing is kept per page about programs. While messages are
 * being folded in, the steps are gathered in $bots and written once per lot (erics_site_quality_bots_flush).
 */
function erics_site_quality_bots($wpdb, $daily, $day, $step, &$bots = null)
{
    $step = (int) $step;
    if (is_array($bots)) {
        $bots[$day] = ($bots[$day] ?? 0) + $step;
        return;
    }
    if ($step > 0) {
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$daily} (day, uh, src, bin, n) VALUES (%s, UNHEX(%s), 0, 3, %d) ON DUPLICATE KEY UPDATE n = n + %d",
            $day,
            ERICS_SITE_QUALITY_BOTS_KEY,
            $step,
            $step
        ));
    } elseif ($step < 0) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$daily} SET n = GREATEST(n, %d) - %d WHERE day = %s AND uh = UNHEX(%s) AND src = 0 AND bin = 3",
            -$step,
            -$step,
            $day,
            ERICS_SITE_QUALITY_BOTS_KEY
        ));
    }
}

function erics_site_quality_bots_flush($wpdb, array &$bots)
{
    list($daily) = erics_site_quality_tables($wpdb);
    foreach ($bots as $day => $step) {
        erics_site_quality_bots($wpdb, $daily, (string) $day, $step);
    }
    $bots = array();
}

/**
 * The secret that signs the collector's notes. It comes from wp-config.php and never leaves the server. The light
 * entrance, which does not load WordPress, uses the copy that WordPress left for it on the server's own disk.
 */
function erics_site_quality_secret()
{
    if (!defined('DB_NAME') && isset($GLOBALS['erics_site_quality_secret'])) {
        return $GLOBALS['erics_site_quality_secret'];
    }
    $seed = '';
    foreach (array('AUTH_KEY', 'SECURE_AUTH_SALT', 'NONCE_SALT', 'DB_PASSWORD', 'DB_NAME') as $name) {
        $seed .= defined($name) ? (string) constant($name) : $name;
    }
    return hash('sha256', 'erics-site-quality|arrival|' . $seed, true);
}

/** The server's own note of when a visit to a page began, signed so the page cannot change it. */
function erics_site_quality_token($start, $key, $day)
{
    $start = (int) $start;
    return $start . '.' . substr(hash_hmac('sha256', $start . '|' . $key . '|' . $day, erics_site_quality_secret()), 0, 24);
}

/** When the visit began, read back from a token; 0 when the token is not ours. */
function erics_site_quality_token_start($token, $key, $day)
{
    // Read the time as plain digits. Reading the whole note as a number would go wrong whenever the
    // signature after the dot happens to look like the rest of a number ("...1234.5e3...").
    $parts = explode('.', (string) $token, 2);
    if (count($parts) !== 2 || $parts[0] === '' || !ctype_digit($parts[0]) || strlen($parts[0]) > 12) {
        return 0;
    }
    $start = (int) $parts[0];
    return $start > 0 && hash_equals(erics_site_quality_token($start, $key, $day), (string) $token) ? $start : 0;
}

/**
 * The collector's signed note of what it holds for a visit. The page keeps it in memory and hands it back with
 * its next send; only a send that carries the note of what was said before can replace it, so nobody can take
 * visits out of the tallies by making messages up.
 *
 * It reads "moment.weight.kind.signature": when the note was written, how many visits this one stands for, and
 * how the visit was filed (1 person who touched the page, 2 person who did not, 3 program; 0 for the arrival of a
 * page cached before 0.14.0). The signature also covers the page, the day, where the visit came from and $state:
 * "seconds,far,went" as the page reported them ('a' for such an arrival).
 */
function erics_site_quality_note($at, $key, $day, $source, $weight, $kind, $state)
{
    $front = (int) $at . '.' . max(1, (int) $weight) . '.' . (int) $kind;
    return $front . '.' . substr(hash_hmac('sha256', $front . '|' . $key . '|' . $day . '|' . (int) $source . '|' . $state, erics_site_quality_secret()), 0, 24);
}

/** Reads a note back: array(moment, weight, kind), or null when it is not ours or not about this state. */
function erics_site_quality_note_read($note, $key, $day, $source, $state)
{
    $parts = explode('.', (string) $note);
    if (count($parts) !== 4 || strlen($parts[0]) > 12 || strlen($parts[1]) > 4 || strlen($parts[2]) !== 1
        || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !ctype_digit($parts[2])) {
        return null;
    }
    $at = (int) $parts[0];
    $weight = (int) $parts[1];
    $kind = (int) $parts[2];
    if ($at < 1 || $weight < 1 || $kind > 3
        || !hash_equals(erics_site_quality_note($at, $key, $day, $source, $weight, $kind, $state), (string) $note)) {
        return null;
    }
    return array($at, $weight, $kind);
}

/**
 * How busy the collector is, as the last fold left it: array(every, check-ins).
 *   every      1: every visit is counted. N: the site is too busy, and on its busy pages (see
 *              erics_site_quality_page_every) as few as one first message in N is taken and counts for N; the
 *              others are told to send no more. Those pages' visit counts are then estimates. Every other page
 *              goes on being counted one visit at a time.
 *   check-ins  1: phones may check in while a page is read. 0: they are told not to.
 * A word older than a minute says nothing any more: then everything is counted.
 */
function erics_site_quality_valve()
{
    if (isset($GLOBALS['erics_site_quality_valve'])) {
        return $GLOBALS['erics_site_quality_valve'];
    }
    return erics_site_quality_valve_read(erics_site_quality_spool_dir());
}

function erics_site_quality_valve_read($dir)
{
    $parts = $dir === '' ? array() : explode(' ', trim((string) @file_get_contents($dir . '/valve')));
    if (count($parts) !== 3 || time() - (int) $parts[2] > 60) {
        return array(1, 1);
    }
    return array(max(1, min(100, (int) $parts[0])), $parts[1] === '1' ? 1 : 0);
}

/**
 * Messages a second above which one visit in several is counted, and above which phones stop checking in.
 * Through the light entrance a message costs next to nothing; through WordPress's own entrance (sites where the
 * light one is blocked) every message starts WordPress. Both pairs are estimates of what each entrance carries with ease.
 */
const ERICS_SITE_QUALITY_BUSY = array('direct' => array(250, 50), 'rest' => array(10, 3));

/**
 * Which pages may be thinned while the site is too busy, and how far. A page's visits of the last half minute or so
 * are kept as one number that fades ('span' seconds); a page is thinned only as far as still leaves it about 'keep'
 * counted visits in that time (12 a minute). So one counted visit never stands for several on a page that few
 * people read: a page thinned to one in N had at least N times 'keep' visits in the last half minute.
 * 'pages' is how many busy pages the collector is told about at most, the busiest first.
 */
const ERICS_SITE_QUALITY_BUSY_PAGE = array('span' => 30, 'keep' => 6, 'pages' => 4096);

/**
 * How many first messages one counted one stands for on this page right now, when the site as a whole is at
 * $every: 1 for a page that is not on the busy list (it is counted one visit at a time, however busy the site),
 * otherwise what the list says, never more than $every.
 * The list is the file "busy" in the waiting folder, written by the fold with the word on how busy the site is:
 * 18 bytes a page, the page's key and its number, in the order of the keys.
 */
function erics_site_quality_page_every($key, $every)
{
    if ($every < 2) {
        return 1;
    }
    if (isset($GLOBALS['erics_site_quality_busy'])) {
        $list = $GLOBALS['erics_site_quality_busy'];
        return isset($list[$key]) ? max(1, min((int) $every, (int) $list[$key])) : 1;
    }
    $dir = erics_site_quality_spool_dir();
    $list = $dir === '' ? '' : (string) @file_get_contents($dir . '/busy');
    $want = (string) @hex2bin((string) $key);
    if (strlen($want) !== 16 || strlen($list) % 18 !== 0) {
        return 1;
    }
    $low = 0;
    $high = intdiv(strlen($list), 18) - 1;
    while ($low <= $high) {
        $mid = ($low + $high) >> 1;
        $order = strcmp(substr($list, $mid * 18, 16), $want);
        if ($order === 0) {
            return max(1, min((int) $every, (ord($list[$mid * 18 + 16]) << 8) | ord($list[$mid * 18 + 17])));
        }
        if ($order < 0) {
            $low = $mid + 1;
        } else {
            $high = $mid - 1;
        }
    }
    return 1;
}

/**
 * Keeps the fading count of each page's visits (the file "rates" in the waiting folder, read and written by the
 * fold alone) and from it writes the list of busy pages for erics_site_quality_page_every().
 * $pages: the first messages this fold saw by page, each counted for what it stands for. $every: how busy the site
 * is. While the site is calm and nothing is remembered, nothing is read or written.
 */
function erics_site_quality_busy_set($dir, array $pages, $every, $near)
{
    $file = $dir . '/rates';
    $had = @is_file($file);
    if (!$had && $every < 2 && !$near) {
        return;
    }
    $rule = ERICS_SITE_QUALITY_BUSY_PAGE;
    $now = time();
    $rates = $had ? json_decode((string) @file_get_contents($file), true) : null;
    $rates = is_array($rates) ? $rates : array();
    $fade = exp(-max(0, $now - (int) ($rates['@'] ?? $now)) / $rule['span']);
    unset($rates['@']);
    foreach ($rates as $key => $count) {
        $count = (float) $count * $fade;
        if ($count < 0.2) {
            unset($rates[$key]);
        } else {
            $rates[$key] = round($count, 2);
        }
    }
    foreach ($pages as $key => $count) {
        $rates[$key] = round((float) ($rates[$key] ?? 0) + $count, 2);
    }
    if (!$rates) {
        @unlink($file);
        @unlink($dir . '/busy');
        return;
    }
    // Never more remembered than a busy site's busy pages could be: the busiest stay.
    if (count($rates) > 5 * $rule['pages']) {
        arsort($rates);
        $rates = array_slice($rates, 0, 4 * $rule['pages'], true);
    }
    $list = array();
    if ($every > 1) {
        foreach ($rates as $key => $count) {
            $n = (int) min($every, floor($count / $rule['keep']));
            if ($n > 1 && strlen((string) $key) === 32 && ctype_xdigit((string) $key)) {
                $list[(string) $key] = $n;
            }
        }
        if (count($list) > $rule['pages']) {
            arsort($list);
            $list = array_slice($list, 0, $rule['pages'], true);
        }
        ksort($list, SORT_STRING);
    }
    $busy = '';
    foreach ($list as $key => $n) {
        $busy .= hex2bin($key) . chr($n >> 8) . chr($n & 255);
    }
    $rates['@'] = $now;
    foreach (array('rates' => json_encode($rates), 'busy' => $busy) as $name => $text) {
        $temp = $dir . '/' . $name . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temp, $text) === false || !@rename($temp, $dir . '/' . $name)) {
            @unlink($temp);
        }
    }
}

/**
 * Sets how busy the collector is from what a fold just saw: $messages (each counted for what it stands for)
 * written down between the moments $from and $to, and whether the fold could not keep up ($behind).
 * Counting drops at once when the site gets busy and comes back a step at a time.
 * $pages: the first messages of that time by page, for the list of busy pages (the only ones that are thinned).
 */
function erics_site_quality_valve_set($dir, $messages, $from, $to, $behind, array $pages = array())
{
    $rest = function_exists('erics_site_quality_mode') && erics_site_quality_mode() === 'rest';
    list($sample_above, $checkins_below) = ERICS_SITE_QUALITY_BUSY[$rest ? 'rest' : 'direct'];
    $rate = $messages / max(2, $to - $from + 1);
    list($every, $checkins) = erics_site_quality_valve_read($dir);
    $want = (int) max(1, min(100, ceil($rate / $sample_above)));
    if ($behind) {
        $want = max($want, min(100, $every * 2));
    }
    $every = $want >= $every ? $want : max($want, $every - 1);
    if ($every > 1 || $rate >= $checkins_below) {
        $checkins = 0;
    } elseif ($rate < 0.7 * $checkins_below) {
        $checkins = 1;
    }
    // The list of busy pages first: the collector looks at it only once the word below says the site is busy.
    erics_site_quality_busy_set($dir, $pages, $every, 4 * $rate >= $sample_above);
    $temp = $dir . '/valve.' . bin2hex(random_bytes(4));
    if (@file_put_contents($temp, $every . ' ' . $checkins . ' ' . time()) === false || !@rename($temp, $dir . '/valve')) {
        @unlink($temp);
    }
    return array($every, $checkins);
}

/** One chance in $every. */
function erics_site_quality_pick($every)
{
    if (isset($GLOBALS['erics_site_quality_pick'])) {
        return (bool) call_user_func($GLOBALS['erics_site_quality_pick'], $every);
    }
    return mt_rand(1, max(1, (int) $every)) === 1;
}

/**
 * Pages cached before the arrival ping existed still send the older message, which carries no proof of
 * time. They are accepted until the moment the plugin noted when it was updated, then no more.
 */
function erics_site_quality_old_messages_allowed($wpdb)
{
    if (empty($wpdb->options)) {
        return true;
    }
    $until = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'erics_site_quality_old_until'");
    return $until === null || time() < (int) $until;
}

/**
 * Reads one message from a page and decides everything that can be decided without the database: whether it is
 * a message at all, which page and day it is about, who sent it (a person, a visitor who touched nothing, a bot),
 * and whether the time it claims fits the server's own clock.
 *
 * A visit's first message says how long, how far, touched or not. It is answered with a signed note of what
 * was kept. A later message of the same visit (a check-in was followed by the leaving, or the reader came back to
 * the tab) hands that note back: only then may it replace what was said before, and only when the time it adds
 * fits the time that has passed. Programs are counted as one number a day; nothing is kept under their pages.
 * While the site is too busy (erics_site_quality_valve), on its busy pages one first message in several is taken and
 * counts for several, and the others are told to send no more. Pages that few people read are always counted one
 * visit at a time.
 * Pages cached before 0.14.0 still say when they arrive; they get their note and nothing is kept of the arrival.
 *
 * @param string $raw    Request body.
 * @param array  $server Request details ($_SERVER).
 * @return array status (the HTTP status to answer with), body (the answer's text: the signed note, with "!" after
 *               it when phones are to stop checking in, or "-" when the visit is not being counted),
 *               entry (what is to be added to the tallies; null when nothing is), and needs: 'check' for the
 *               installation check and 'old' for the older kind of message, which both want the database.
 */
function erics_site_quality_judge($raw, $server)
{
    $none = array('status' => 204, 'body' => '', 'entry' => null, 'needs' => '');
    $data = json_decode($raw, true);
    $version = is_array($data) ? (int) ($data['v'] ?? 0) : 0;
    if ($version < 1 || $version > 3) {
        return $none;
    }
    if (!empty($data['check'])) {
        return array('needs' => 'check') + $none;
    }

    // Messages must come from a page on this site.
    $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
    $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
    if ($origin !== '' && $origin !== 'null') {
        $origin_host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $port = parse_url($origin, PHP_URL_PORT);
        if ($port) {
            $origin_host .= ':' . $port;
        }
        if ($origin_host !== $host) {
            return $none;
        }
    }

    $now = erics_site_quality_state($data['c'] ?? null);
    if ($now === null) {
        return $none;
    }
    // Pages cached before 0.14.0 (version 2) say when they arrive, then send "o":"a" with their first time.
    $arriving = $version === 2 && !empty($data['a']);
    $from_arrival = $version === 2 && ($data['o'] ?? null) === 'a';
    $before = $from_arrival || empty($data['o']) ? null : erics_site_quality_state($data['o']);

    $post_id = max(0, (int) ($data['p'] ?? 0));
    $path = (string) ($data['u'] ?? '');
    // A browser writes a space, a quote mark, angle brackets, a backtick, braces and a backslash as %xx before it
    // sends an address. A path that has one as it is was typed into a message by hand.
    if ($path === '' || $path[0] !== '/' || strlen($path) > 512 || preg_match('/[\x00-\x20\x7f"<>`{}\\\\]/', $path)) {
        return $none;
    }
    // A section sample contains a heading-layout hash and two 20-bit masks, never text.
    $sections = $was = '';
    if ($version === 3 && $post_id > 0 && isset($data['x'])) {
        $sections = is_string($data['x']) ? $data['x'] : '';
        $was = $before && is_string($data['y'] ?? null) ? $data['y'] : '';
        if (!erics_site_quality_section_valid($sections) || ($was !== '' &&
            (!erics_site_quality_section_valid($was) || substr($was, 0, 8) !== substr($sections, 0, 8)))) {
            return $none;
        }
    }
    $source = (int) ($data['r'] ?? 0);
    if ($source < 0 || $source > 5) {
        $source = 0;
    }

    // The page names the day of its first send so later sends land on the same row. Days are UTC.
    $at = time();
    $today = gmdate('Y-m-d', $at);
    $day = (string) ($data['d'] ?? '');
    $allowed = array($today, gmdate('Y-m-d', $at - 86400), gmdate('Y-m-d', $at + 86400));
    if (!in_array($day, $allowed, true)) {
        $day = $today;
    }

    // Who is this? A bot says so, or connects from a network that a search engine or an AI company publishes as
    // its crawlers', or the page caught it pretending. A visitor who never touched the page and sits in a data
    // center is a program in a normal-looking browser. A visitor who did touch the page is a person wherever
    // they connect from (for example through a VPN).
    $named_bot = erics_site_quality_is_bot((string) ($server['HTTP_USER_AGENT'] ?? ''));
    $address = null;
    $crawler = null;
    $in_datacenter = null;
    $kind = function ($who) use ($named_bot, &$address, &$crawler, &$in_datacenter, $server) {
        if ($named_bot || $who === 3) {
            return 3;
        }
        if ($address === null) {
            $address = erics_site_quality_visitor_address($server);
        }
        if ($crawler === null) {
            // The machine that connects is looked up too: a program on a crawler's network stays one when it adds
            // a made-up forwarding header (no content network connects from a search engine's crawler ranges).
            $remote = (string) ($server['REMOTE_ADDR'] ?? '');
            $crawler = ($address !== '' && erics_site_quality_in_list($address, 'cr'))
                || ($remote !== '' && $remote !== $address && erics_site_quality_in_list($remote, 'cr'));
        }
        if ($crawler) {
            return 3;
        }
        if ($who === 2) {
            if ($in_datacenter === null) {
                $in_datacenter = $address !== '' && erics_site_quality_in_list($address, 'dc');
            }
            return $in_datacenter ? 3 : 2;
        }
        return 1;
    };

    $key = md5($post_id > 0 ? 'p:' . $post_id : 'u:' . $path);
    list($every, $checkins) = erics_site_quality_valve();
    // While the site is too busy only its busy pages are thinned, each by its own number; on every other page
    // this is 1 and each visit is counted.
    $every = erics_site_quality_page_every($key, $every);

    if ($arriving) {
        // Nothing is kept of an arrival any more: a visit is counted when it reports its time. The page only
        // gets the note that its later sends need. While the site is too busy, one such page in several gets it.
        if ($every > 1 && !erics_site_quality_pick($every)) {
            return $none;
        }
        return array('status' => 200, 'body' => erics_site_quality_note($at, $key, $day, $source, $every, 0, 'a'), 'entry' => null, 'needs' => '');
    }

    $needs = '';
    $weight = 1;
    $answer = false;
    if ($version === 1) {
        $needs = 'old';
        $now[0] = $kind($now[0]);
        if ($before !== null) {
            $before[0] = $kind($before[0]);
        }
    } elseif ($version === 2) {
        // The time claimed has to fit between the arrival, as this server noted it, and now.
        $held = erics_site_quality_note_read((string) ($data['k'] ?? ''), $key, $day, $source, 'a');
        if ($held === null) {
            // A note written before 0.14.0, by a page that was open while the plugin was updated.
            $start = erics_site_quality_token_start((string) ($data['k'] ?? ''), $key, $day);
            $held = $start > 0 ? array($start, 1, 0) : null;
        }
        if ($held === null) {
            // No note: the visitor left before the arrival was answered. Only believable for a few seconds, and
            // not while one visit in several is being counted (this one may be one of those left out).
            if (!$from_arrival || $now[1] > 5 || $every > 1) {
                return $none;
            }
        } else {
            $weight = $held[1];
            if ($now[1] > $at - $held[0] + 3) {
                // More time claimed than has passed: a browser with a doctored clock, or a made-up message.
                $now[0] = 3;
            }
        }
        $now[0] = $kind($now[0]);
        if ($before !== null) {
            $before[0] = $kind($before[0]);
        }
    } else {
        if ($before === null) {
            if (!empty($data['o'])) {
                return $none;
            }
            // A visit's first word. On a busy page of a site that is too busy, one in several is taken and counts
            // for several; the others are told to send no more.
            if ($every > 1 && !erics_site_quality_pick($every)) {
                return array('status' => 200, 'body' => '-', 'entry' => null, 'needs' => '');
            }
            $weight = $every;
        } else {
            // A later word of a visit: it has to carry the note of exactly what it replaces.
            $held = erics_site_quality_note_read((string) ($data['k'] ?? ''), $key, $day, $source, $before[1] . ',' . $before[2] . ',' . $before[3] . $was);
            if ($held === null || $held[2] < 1) {
                return $none;
            }
            $weight = $held[1];
            $before[0] = $held[2];
            if ($now[1] > $before[1] + ($at - $held[0]) + 3) {
                // More time added than has passed since the note was written.
                $now[0] = 3;
            }
        }
        $claimed = $now[0];
        $now[0] = $kind($claimed);
        // The page gets its note unless the visitor is a program by its name, its network or its own doing. One
        // that is only taken for a program because it has touched nothing and connects from a data center keeps
        // its note: if it touches the page after all, its next send makes a person of it.
        $answer = $now[0] !== 3 || ($claimed === 2 && !$named_bot && !$crawler);
    }

    // c: the visit as it stands now. o: as an earlier message had it. w: how many visits it stands for.
    // fa: the first time of a page cached before 0.14.0. Short names: a line of this is written for every message.
    $entry = array('a' => 0, 'fa' => $from_arrival ? 1 : 0, 'c' => $now, 'o' => $before, 'w' => $weight,
        't' => $at, 'd' => $day, 'k' => $key, 'p' => $post_id, 'u' => $path, 's' => $source);
    if ($sections !== '') {
        $entry['x'] = $sections;
        $entry['y'] = $was;
    }
    if (!$answer) {
        return array('status' => 204, 'body' => '', 'entry' => $entry, 'needs' => $needs);
    }
    $body = erics_site_quality_note($at, $key, $day, $source, $weight, $now[0], $now[1] . ',' . $now[2] . ',' . $now[3] . $sections) . ($checkins ? '' : '!');
    return array('status' => 200, 'body' => $body, 'entry' => $entry, 'needs' => $needs);
}

/**
 * Adds one judged message to the tallies. The same statements whether the message is applied at once or folded
 * in later with many others; $entry['t'] is the moment the server took it, so nothing here asks what time it is.
 *
 * A visit is counted when it first reports its time. A later message of the same visit takes the earlier state
 * out and puts the new one in. Programs are not kept per page: they are one number a day ($bots gathers them
 * while a file of messages is folded in).
 */
function erics_site_quality_apply($wpdb, array $entry, &$bots = null)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    $day = (string) $entry['d'];
    $key = (string) $entry['k'];
    $post_id = (int) $entry['p'];
    $path = (string) $entry['u'];
    $source = (int) $entry['s'];
    $at = (int) $entry['t'];
    $w = max(1, min(1000, (int) ($entry['w'] ?? 1)));
    if (!preg_match('/^[0-9a-f]{32}$/', $key) || !preg_match('/^\d{4}-\d\d-\d\d$/', $day)) {
        return;
    }
    if (!empty($entry['a'])) {
        // An arrival written down by a version before 0.14.0 and still waiting when the plugin was updated.
        // Arrivals are no longer kept: a visit is counted when it reports its time.
        return;
    }

    // A line written before visits said whether they followed a link has three values; then that one is 0.
    $now = array_map('intval', array_values((array) $entry['c'])) + array(3 => 0);
    $before = isset($entry['o']) && is_array($entry['o']) ? array_map('intval', array_values($entry['o'])) + array(3 => 0) : null;
    if (count($now) !== 4 || $now[0] < 1 || $now[0] > 3 || $now[2] < 0 || $now[2] > 4 || ($before !== null && (count($before) !== 4 || $before[2] < 0 || $before[2] > 4))) {
        return;
    }

    if ($before !== null && $before[0] === 3) {
        erics_site_quality_bots($wpdb, $daily, $day, -$w, $bots);
    } elseif ($before !== null) {
        // A later send from the same visit: take the earlier state out before adding the new one.
        $group = erics_site_quality_time_group($before[1]);
        $t = 't' . $group;
        $u = 'u' . $group;
        $d = 'd' . $before[2];
        $secs = $w * $before[1];
        $taken = $wpdb->query($wpdb->prepare(
            "UPDATE {$daily} SET n = GREATEST(n, %d) - %d, secs = GREATEST(secs, %d) - %d,
                {$t} = GREATEST({$t}, %d) - %d, {$u} = GREATEST({$u}, %d) - %d, {$d} = GREATEST({$d}, %d) - %d
             WHERE day = %s AND uh = UNHEX(%s) AND src = %d AND bin = %d",
            $w, $w, $secs, $secs, $w, $w, $secs, $secs, $w, $w,
            $day,
            $key,
            $source,
            $before[0]
        ));
        if ($before[3] === 1) {
            erics_site_quality_followed($wpdb, $daily, $day, $key, $source, $before[0], $before[1], -1, $w);
        }
        if ($taken === false) {
            // See below: the table of a plugin updated a moment ago, before its new columns were added.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$daily} SET n = GREATEST(n, %d) - %d, secs = GREATEST(secs, %d) - %d,
                    {$t} = GREATEST({$t}, %d) - %d, {$d} = GREATEST({$d}, %d) - %d
                 WHERE day = %s AND uh = UNHEX(%s) AND src = %d AND bin = %d",
                $w, $w, $secs, $secs, $w, $w, $w, $w,
                $day,
                $key,
                $source,
                $before[0]
            ));
        }
    }

    if ($now[0] === 3) {
        erics_site_quality_bots($wpdb, $daily, $day, $w, $bots);
        return;
    }

    // Is this the first the tallies hear of this visit as a person's?
    $first = $before === null || $before[0] === 3;
    if ($first) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$urls} (uh, pid, path, first_day) VALUES (UNHEX(%s), %d, %s, %s)",
            $key,
            $post_id,
            $path,
            $day
        ));
    }

    // The visit goes into its time group twice: counted (t) and with its seconds (u), so that the middle visit
    // of a page can later be read to the second.
    $group = erics_site_quality_time_group($now[1]);
    $t = 't' . $group;
    $u = 'u' . $group;
    $d = 'd' . $now[2];
    $secs = $w * $now[1];
    $kept = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$daily} (day, uh, src, bin, n, secs, {$t}, {$u}, {$d}) VALUES (%s, UNHEX(%s), %d, %d, %d, %d, %d, %d, %d)
         ON DUPLICATE KEY UPDATE n = n + %d, secs = secs + %d, {$t} = {$t} + %d, {$u} = {$u} + %d, {$d} = {$d} + %d",
        $day,
        $key,
        $source,
        $now[0],
        $w, $secs, $w, $secs, $w,
        $w, $secs, $w, $secs, $w
    ));
    if ($now[3] === 1 && $kept !== false) {
        erics_site_quality_followed($wpdb, $daily, $day, $key, $source, $now[0], $now[1], 1, $w);
    }
    if ($first) {
        // For the screen's live sign: when a person's visit to this page was last counted and from where, and
        // that many more visits in this five minutes. A table that does not have the columns yet just leaves it.
        $wpdb->query($wpdb->prepare("UPDATE {$urls} SET seen_at = %d, came_at = %d, came_src = %d WHERE uh = UNHEX(%s)", $at, $at, $source, $key));
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}esq_live (slot, n) VALUES (%d, %d) ON DUPLICATE KEY UPDATE n = n + %d", intdiv($at, 300), $w, $w));
    } else {
        // A person's figures on this page changed: the open screen reads them again.
        $wpdb->query($wpdb->prepare("UPDATE {$urls} SET seen_at = %d WHERE uh = UNHEX(%s)", $at, $key));
    }
    if ($kept === false) {
        // The plugin's files were updated and its tables not yet (that happens the next time the dashboard is
        // opened). No visit is lost over it: it is kept the older way, and its seconds are filled in with the update.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$daily} (day, uh, src, bin, n, secs, {$t}, {$d}) VALUES (%s, UNHEX(%s), %d, %d, %d, %d, %d, %d)
             ON DUPLICATE KEY UPDATE n = n + %d, secs = secs + %d, {$t} = {$t} + %d, {$d} = {$d} + %d",
            $day,
            $key,
            $source,
            $now[0],
            $w, $secs, $w, $w,
            $w, $secs, $w, $w
        ));
    }
}

/** How many addresses that are no post's (lists, archives and the like) may become known in one day. */
const ERICS_SITE_QUALITY_NEW_ADDRESSES = 500;

/**
 * Leaves out the messages about pages that may not become known, and returns the rest.
 *
 * A message names its page itself, so anyone can post messages about addresses that do not exist. Without this
 * every made-up address would add a row to the tables and a line to the list, without end.
 *   - A page that says it is a post has to be one of the site's posts.
 *   - Of the addresses that are no post's, only so many new ones are taken in a day
 *     (ERICS_SITE_QUALITY_NEW_ADDRESSES); a real one that is left out is taken on a later day's visit.
 *   - A later word of a visit counts only on a page that is known.
 * Programs are one number a day and are kept under no page: they pass. So does everything when the database
 * cannot say which pages are known, so that a hiccup there never costs a real visit.
 */
function erics_site_quality_admit($wpdb, array $entries)
{
    list(, $urls) = erics_site_quality_tables($wpdb);
    $asks = array();
    foreach ($entries as $entry) {
        $now = (int) (array_values((array) ($entry['c'] ?? array()))[0] ?? 0);
        $before = isset($entry['o']) && is_array($entry['o']) ? (int) (array_values($entry['o'])[0] ?? 0) : null;
        $key = (string) ($entry['k'] ?? '');
        if (($now === 3 && ($before === null || $before === 3)) || !preg_match('/^[0-9a-f]{32}$/', $key)) {
            continue;
        }
        $ask = $asks[$key] ?? array('pid' => (int) ($entry['p'] ?? 0), 'first' => false);
        // The first word of a person's visit is what makes a page known.
        $ask['first'] = $ask['first'] || ($now !== 3 && ($before === null || $before === 3));
        $asks[$key] = $ask;
    }
    if (!$asks) {
        return $entries;
    }
    foreach (array_chunk(array_keys($asks), 200) as $part) {
        $rows = $wpdb->get_results("SELECT LOWER(HEX(uh)) AS k FROM {$urls} WHERE uh IN (UNHEX('" . implode("'), UNHEX('", $part) . "'))", 'ARRAY_A');
        if (!is_array($rows) || (string) $wpdb->last_error !== '') {
            return $entries;
        }
        foreach ($rows as $row) {
            unset($asks[(string) $row['k']]);
        }
    }
    if (!$asks) {
        return $entries;
    }

    // What is left is not known yet. Which of it may become known?
    $posts = array();
    $others = array();
    foreach ($asks as $key => $ask) {
        if ($ask['first'] && $ask['pid'] > 0) {
            $posts[$ask['pid']][] = $key;
        } elseif ($ask['first']) {
            $others[] = $key;
        }
    }
    if ($posts && !empty($wpdb->posts)) {
        foreach (array_chunk(array_keys($posts), 200) as $part) {
            $rows = $wpdb->get_results("SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . implode(', ', array_map('intval', $part)) . ')', 'ARRAY_A');
            if (!is_array($rows) || (string) $wpdb->last_error !== '') {
                return $entries;
            }
            foreach ($rows as $row) {
                foreach ($posts[(int) $row['ID']] ?? array() as $key) {
                    unset($asks[$key]);
                }
            }
        }
    } else {
        foreach ($posts as $keys) {
            foreach ($keys as $key) {
                unset($asks[$key]);
            }
        }
    }
    if ($others) {
        $options = empty($wpdb->options) ? $wpdb->prefix . 'options' : $wpdb->options;
        $today = gmdate('Y-m-d');
        $said = explode(':', (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$options} WHERE option_name = %s", 'erics_site_quality_new')));
        $taken = $said[0] === $today ? (int) ($said[1] ?? 0) : 0;
        $room = max(0, ERICS_SITE_QUALITY_NEW_ADDRESSES - $taken);
        $in = array_slice($others, 0, $room);
        foreach ($in as $key) {
            unset($asks[$key]);
        }
        if ($in) {
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                'erics_site_quality_new',
                $today . ':' . ($taken + count($in))
            ));
        }
    }
    if (!$asks) {
        return $entries;
    }
    $kept = array();
    foreach ($entries as $entry) {
        $now = (int) (array_values((array) ($entry['c'] ?? array()))[0] ?? 0);
        $before = isset($entry['o']) && is_array($entry['o']) ? (int) (array_values($entry['o'])[0] ?? 0) : null;
        if (($now === 3 && ($before === null || $before === 3)) || !isset($asks[(string) ($entry['k'] ?? '')])) {
            $kept[] = $entry;
        }
    }
    return $kept;
}

// ---------- many messages at once: what a lot of them changes is added up first, then written in a few statements
//
// A fold used to make three or four statements for every message. Now the messages of a lot are added up by the
// row they change (erics_site_quality_gather) and each table is written once (erics_site_quality_lot_write), so a
// thousand visits to one page cost the database what one visit does. erics_site_quality_apply() above stays the
// way to add a single message, and the way a lot is added when the tables are not ready for this (see
// erics_site_quality_lot_ready). Both must count the same; tests/spool.test.php holds them to it.

/** An empty lot. */
function erics_site_quality_lot()
{
    return array('bots' => array(), 'rows' => array(), 'pages' => array(), 'live' => array());
}

/** Adds (or with a negative $n takes back) a visit in the state "kind, seconds, how far, followed a link" on a row. */
function erics_site_quality_gather_step(array &$rows, $id, array $state, $n)
{
    $group = erics_site_quality_time_group($state[1]);
    $steps = array('n' => $n, 'secs' => $n * $state[1], 't' . $group => $n, 'u' . $group => $n * $state[1], 'd' . $state[2] => $n);
    if ($state[3] === 1) {
        $steps['k'] = $n;
        if ($group < ERICS_SITE_QUALITY_SHORT_GROUPS) {
            $steps['k' . $group] = $n;
        }
    }
    $row = $rows[$id] ?? array();
    foreach ($steps as $col => $step) {
        $row[$col] = ($row[$col] ?? 0) + $step;
    }
    $rows[$id] = $row;
}

/** Adds what one judged message changes to $lot. The rules are those of erics_site_quality_apply(). */
function erics_site_quality_gather(array $entry, array &$lot)
{
    $day = (string) ($entry['d'] ?? '');
    $key = (string) ($entry['k'] ?? '');
    if (!empty($entry['a']) || !preg_match('/^[0-9a-f]{32}$/', $key) || !preg_match('/^\d{4}-\d\d-\d\d$/', $day)) {
        return;
    }
    $now = array_map('intval', array_values((array) ($entry['c'] ?? array()))) + array(3 => 0);
    $before = isset($entry['o']) && is_array($entry['o']) ? array_map('intval', array_values($entry['o'])) + array(3 => 0) : null;
    if (count($now) !== 4 || $now[0] < 1 || $now[0] > 3 || $now[2] < 0 || $now[2] > 4 || ($before !== null && (count($before) !== 4 || $before[2] < 0 || $before[2] > 4))) {
        return;
    }
    $w = max(1, min(1000, (int) ($entry['w'] ?? 1)));
    $source = (int) ($entry['s'] ?? 0);
    $at = (int) ($entry['t'] ?? 0);
    $row = $day . '|' . $key . '|' . $source . '|';

    if ($before !== null && $before[0] === 3) {
        $lot['bots'][$day] = ($lot['bots'][$day] ?? 0) - $w;
    } elseif ($before !== null) {
        erics_site_quality_gather_step($lot['rows'], $row . $before[0], $before, -$w);
    }
    if ($now[0] === 3) {
        $lot['bots'][$day] = ($lot['bots'][$day] ?? 0) + $w;
        return;
    }
    erics_site_quality_gather_step($lot['rows'], $row . $now[0], $now, $w);

    // The page: when its figures last changed, and for the first word of a person's visit when and from where.
    $page = $lot['pages'][$key] ?? array('pid' => (int) ($entry['p'] ?? 0), 'path' => (string) ($entry['u'] ?? ''), 'day' => '', 'seen' => 0, 'came' => 0, 'src' => 0);
    $page['seen'] = $at;
    if ($before === null || $before[0] === 3) {
        if ($page['day'] === '') {
            // The first of the lot to name the page says what it is, as the first ever does in the table.
            $page['pid'] = (int) ($entry['p'] ?? 0);
            $page['path'] = (string) ($entry['u'] ?? '');
            $page['day'] = $day;
        }
        $page['came'] = $at;
        $page['src'] = $source;
        $slot = intdiv($at, 300);
        $lot['live'][$slot] = ($lot['live'][$slot] ?? 0) + $w;
    }
    $lot['pages'][$key] = $page;
}

/**
 * True when the tables have every column a lot is written to. A plugin whose files were updated a moment ago may
 * still have the tables of the version before (they are brought up to date the next time the dashboard is opened);
 * until then messages are added one at a time, which knows how to do without the newer columns.
 */
function erics_site_quality_lot_ready($wpdb)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    return $wpdb->query("SELECT u14, k6 FROM {$daily} WHERE 1 = 0") !== false
        && $wpdb->query("SELECT seen_at, came_at, came_src FROM {$urls} WHERE 1 = 0") !== false
        && $wpdb->query("SELECT n FROM {$wpdb->prefix}esq_live WHERE 1 = 0") !== false;
}

/**
 * Writes a lot to the tallies. False as soon as the database refuses a statement: the caller then undoes the lot
 * and adds its messages one at a time.
 */
function erics_site_quality_lot_write($wpdb, array $lot)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);

    foreach ($lot['bots'] as $day => $step) {
        $day = (string) $day;
        if ($step > 0) {
            $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$daily} (day, uh, src, bin, n) VALUES (%s, UNHEX(%s), 0, 3, %d) ON DUPLICATE KEY UPDATE n = n + %d", $day, ERICS_SITE_QUALITY_BOTS_KEY, $step, $step));
        } elseif ($step < 0) {
            $ok = $wpdb->query($wpdb->prepare("UPDATE {$daily} SET n = GREATEST(n, %d) - %d WHERE day = %s AND uh = UNHEX(%s) AND src = 0 AND bin = 3", -$step, -$step, $day, ERICS_SITE_QUALITY_BOTS_KEY));
        } else {
            $ok = true;
        }
        if ($ok === false) {
            return false;
        }
    }

    // Pages that a person's visit was first counted on: made known if they are new, and when and from where.
    $new = array();
    $seen = array();
    foreach ($lot['pages'] as $key => $page) {
        if ($page['came'] > 0) {
            $new[] = $wpdb->prepare('(UNHEX(%s), %d, %s, %s, %d, %d, %d)', (string) $key, $page['pid'], $page['path'], $page['day'], $page['seen'], $page['came'], $page['src']);
        } else {
            $seen[$page['seen']][] = "UNHEX('" . $key . "')";
        }
    }
    foreach (array_chunk($new, 100) as $part) {
        $ok = $wpdb->query("INSERT INTO {$urls} (uh, pid, path, first_day, seen_at, came_at, came_src) VALUES " . implode(', ', $part)
            . ' ON DUPLICATE KEY UPDATE seen_at = VALUES(seen_at), came_at = VALUES(came_at), came_src = VALUES(came_src)');
        if ($ok === false) {
            return false;
        }
    }
    // Pages whose figures only changed (a later word of a visit): the open screen reads them again.
    foreach ($seen as $at => $keys) {
        foreach (array_chunk($keys, 500) as $part) {
            if ($wpdb->query("UPDATE {$urls} SET seen_at = " . (int) $at . ' WHERE uh IN (' . implode(', ', $part) . ')') === false) {
                return false;
            }
        }
    }

    // The rows of the tallies. What a row gains goes in with a hundred others; what it loses (a visit that moved
    // to another time group, or from "touched nothing" to "touched") is taken off it right after, never below 0.
    $less = array();
    foreach (array_chunk($lot['rows'], 100, true) as $part) {
        $cols = array();
        foreach ($part as $id => $row) {
            foreach ($row as $col => $step) {
                if ($step > 0) {
                    $cols[$col] = true;
                } elseif ($step < 0) {
                    $less[$id][$col] = -$step;
                }
            }
        }
        if (!$cols) {
            continue;
        }
        $cols = array_keys($cols);
        $values = array();
        foreach ($part as $id => $row) {
            $one = array();
            $any = false;
            foreach ($cols as $col) {
                $step = max(0, (int) ($row[$col] ?? 0));
                $any = $any || $step > 0;
                $one[] = $step;
            }
            if ($any) {
                list($day, $key, $source, $kind) = explode('|', (string) $id);
                $values[] = "('" . $day . "', UNHEX('" . $key . "'), " . (int) $source . ', ' . (int) $kind . ', ' . implode(', ', $one) . ')';
            }
        }
        $set = array();
        foreach ($cols as $col) {
            $set[] = "{$col} = {$col} + VALUES({$col})";
        }
        if ($values && $wpdb->query("INSERT INTO {$daily} (day, uh, src, bin, " . implode(', ', $cols) . ') VALUES ' . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set)) === false) {
            return false;
        }
    }
    foreach ($less as $id => $row) {
        list($day, $key, $source, $kind) = explode('|', (string) $id);
        $set = array();
        foreach ($row as $col => $step) {
            $set[] = "{$col} = GREATEST({$col}, {$step}) - {$step}";
        }
        if ($wpdb->query("UPDATE {$daily} SET " . implode(', ', $set) . " WHERE day = '" . $day . "' AND uh = UNHEX('" . $key . "') AND src = " . (int) $source . ' AND bin = ' . (int) $kind) === false) {
            return false;
        }
    }

    // For the screen's live sign: that many more visits in each five minutes.
    $values = array();
    foreach ($lot['live'] as $slot => $n) {
        $values[] = '(' . (int) $slot . ', ' . (int) $n . ')';
    }
    if ($values && $wpdb->query("INSERT INTO {$wpdb->prefix}esq_live (slot, n) VALUES " . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE n = n + VALUES(n)') === false) {
        return false;
    }
    return true;
}

/**
 * Takes one message with the database at hand (WordPress is loaded). Returns the HTTP status to answer with; when
 * the answer has a body (the installation check, a signed note) it is left in $GLOBALS['erics_site_quality_body'].
 *
 * Where the waiting file is in use, the message goes into it behind the ones already waiting and the file is
 * folded right away, so messages are always applied in the order they came. Otherwise it is applied at once.
 *
 * @param object $wpdb   WordPress database object.
 * @param string $raw    Request body.
 * @param array  $server Request details ($_SERVER).
 */
function erics_site_quality_record($wpdb, $raw, $server)
{
    $GLOBALS['erics_site_quality_body'] = '';
    $told = erics_site_quality_judge($raw, $server);
    $wpdb->suppress_errors(true);
    if ($told['needs'] === 'check') {
        // Installation check: answers 200 only when the tables are there.
        list($daily) = erics_site_quality_tables($wpdb);
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $daily));
        $GLOBALS['erics_site_quality_body'] = 'esq-ok';
        return $found === $daily ? 200 : 204;
    }
    if ($told['entry'] === null) {
        // Nothing to keep; the page may still be owed an answer (a note, or the word to send no more).
        $GLOBALS['erics_site_quality_body'] = $told['body'];
        return $told['status'];
    }
    if ($told['needs'] === 'old' && !erics_site_quality_old_messages_allowed($wpdb)) {
        return 204;
    }
    $dir = erics_site_quality_spool_dir();
    if ($dir !== '' && erics_site_quality_spool_add($dir, $told['entry'])) {
        // Folded when it is time, as the light entrance does: a fold that ran for every message would see one
        // message each time and never notice that the site is busy.
        if (erics_site_quality_fold_due($dir)) {
            erics_site_quality_fold($wpdb, 2.0);
        }
    } else {
        foreach (erics_site_quality_admit($wpdb, array($told['entry'])) as $entry) {
            erics_site_quality_apply($wpdb, $entry);
            erics_site_quality_note_late($wpdb, array($entry));
            erics_site_quality_section_write($wpdb, array($entry));
        }
    }
    $GLOBALS['erics_site_quality_body'] = $told['body'];
    return $told['status'];
}

// ---------- the waiting file: messages are written down at once and folded into the tallies in batches

/**
 * The folder on the server's own disk where messages wait, '' when there is none to use.
 *
 * It sits in the system's temporary folder, outside anything the web server hands out, under a name made from
 * where the plugin is installed, and belongs to the user PHP runs as: a folder of that name owned by anyone else
 * is not touched. WordPress makes it (erics_site_quality_spool_open); the light entrance only ever uses it.
 */
function erics_site_quality_spool_dir()
{
    if (isset($GLOBALS['erics_site_quality_spool'])) {
        return $GLOBALS['erics_site_quality_spool'];
    }
    $path = erics_site_quality_spool_path();
    $mine = $path !== '' && @is_dir($path) && !@is_link($path) && @is_writable($path) && (!function_exists('posix_geteuid') || @fileowner($path) === posix_geteuid());
    return $GLOBALS['erics_site_quality_spool'] = $mine ? $path : '';
}

/** Where the waiting folder is, or would be. '' when it is switched off. Tests name a folder of their own. */
function erics_site_quality_spool_path()
{
    if (defined('ERICS_SITE_QUALITY_SPOOL')) {
        return (string) ERICS_SITE_QUALITY_SPOOL;
    }
    return rtrim((string) sys_get_temp_dir(), '/\\') . '/esq-' . md5(__DIR__);
}

/**
 * Makes the waiting folder, and leaves in it a copy of the secret that signs the collector's notes, for the light
 * entrance to use without loading WordPress. Called with WordPress loaded. Returns the folder, '' when the
 * server does not allow one (the messages are then applied to the tallies one at a time, as before).
 * A network of sites shares one copy of the plugin and so would share one folder: there it is not used.
 */
function erics_site_quality_spool_open()
{
    $path = erics_site_quality_spool_path();
    if ($path === '' || !defined('DB_NAME') || (function_exists('is_multisite') && is_multisite())) {
        return '';
    }
    if (!@is_dir($path) && !@mkdir($path, 0700)) {
        return '';
    }
    unset($GLOBALS['erics_site_quality_spool']);
    $dir = erics_site_quality_spool_dir();
    if ($dir === '') {
        return '';
    }
    $secret = bin2hex(erics_site_quality_secret());
    $file = $dir . '/secret.php';
    $have = @is_file($file) ? (string) @file_get_contents($file) : '';
    if (strpos($have, "'" . $secret . "'") === false) {
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, "<?php return '" . $secret . "';\n", LOCK_EX) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return '';
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
    return $dir;
}

/**
 * Writes one judged message at the end of the waiting file. False when it could not be written (the message is
 * then applied to the tallies directly). Safe while the file is being taken away for folding: a writer that
 * opened the file just before it was renamed sees that and opens the new one.
 */
function erics_site_quality_spool_add($dir, array $entry)
{
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($line) || strlen($line) > 2000) {
        return false;
    }
    $file = $dir . '/spool';
    for ($try = 0; $try < 4; $try++) {
        $handle = @fopen($file, 'ab');
        if (!$handle) {
            return false;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return false;
        }
        $mine = fstat($handle);
        clearstatcache(true, $file);
        $there = @stat($file);
        if ($there && $there['ino'] === $mine['ino'] && $there['dev'] === $mine['dev']) {
            // Folding has fallen far behind (the database is not answering): stop adding to the pile.
            $ok = $mine['size'] < 67108864 && fwrite($handle, $line . "\n") === strlen($line) + 1;
            flock($handle, LOCK_UN);
            fclose($handle);
            return $ok;
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    return false;
}

/** True when the waiting file has gone unfolded for two seconds, or has grown large: time for a request to fold it. */
function erics_site_quality_fold_due($dir)
{
    clearstatcache(true, $dir . '/fold.at');
    $at = (int) @filemtime($dir . '/fold.at');
    if (time() - $at >= 2) {
        return true;
    }
    clearstatcache(true, $dir . '/spool');
    return (int) @filesize($dir . '/spool') > 262144;
}

/**
 * Folds the waiting messages into the tallies, in the order they came, for up to $seconds.
 *
 * One request folds at a time; others leave at once. The waiting file is taken aside under a new name, so pages
 * go on writing to a fresh one. Its lines are applied a few hundred at a time, each lot added up and written in one
 * database transaction that also notes how far the file has been read. So a fold that is cut short carries on where it
 * stopped, and no message is counted twice or left out.
 *
 * $lock  a lock on the folder's "fold.lock" that the caller already holds (the light entrance takes it before it
 *        loads WordPress); null to take it here.
 * Returns how many messages were folded.
 */
function erics_site_quality_fold($wpdb, $seconds = 3.0, $lock = null)
{
    $dir = erics_site_quality_spool_dir();
    if ($dir === '') {
        return 0;
    }
    if ($lock === null) {
        $lock = @fopen($dir . '/fold.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }
            return 0;
        }
    }
    @touch($dir . '/fold.at');
    $deadline = microtime(true) + max(0.0, (float) $seconds);
    $done = 0;
    // What this fold saw, for the word on how busy the site is: messages (each for what it stands for) and when.
    $stood = 0;
    $from = 0;
    $to = 0;
    $behind = false;
    // The first messages by page (each for what it stands for): only pages that are busy themselves are thinned.
    $pages = array();
    $wpdb->suppress_errors(true);
    $options = empty($wpdb->options) ? $wpdb->prefix . 'options' : $wpdb->options;
    // Lots are written a table at a time when the tables are ready for it, otherwise a message at a time.
    $together = null;

    do {
        // A file left by a fold that ran out of time comes first.
        $work = glob($dir . '/work-*') ?: array();
        sort($work);
        if (!$work) {
            clearstatcache(true, $dir . '/spool');
            if (!@filesize($dir . '/spool')) {
                break;
            }
            $name = $dir . '/work-' . sprintf('%012d', (int) (microtime(true) * 100)) . '-' . bin2hex(random_bytes(3));
            if (!@rename($dir . '/spool', $name)) {
                break;
            }
            $work = array($name);
        }
        $file = $work[0];
        $handle = @fopen($file, 'rb');
        if (!$handle) {
            break;
        }
        // Waits for a page that is in the middle of writing its line; after this nothing is added to the file.
        flock($handle, LOCK_EX);
        $mark = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$options} WHERE option_name = %s", 'erics_site_quality_fold'));
        $offset = strpos($mark, basename($file) . ':') === 0 ? (int) substr($mark, strlen(basename($file)) + 1) : 0;
        if ($offset > 0) {
            fseek($handle, $offset);
        }
        $ended = false;
        // At least one lot, however little time there is: a fold always gets somewhere.
        do {
            $entries = array();
            for ($n = 0; $n < 400; $n++) {
                $line = fgets($handle, 4096);
                if ($line === false) {
                    $ended = true;
                    break;
                }
                $entry = json_decode($line, true);
                if (is_array($entry) && isset($entry['k'], $entry['d'], $entry['t'])) {
                    $entries[] = $entry + array('p' => 0, 'u' => '', 's' => 0);
                    $done++;
                    // A program's line costs next to nothing here (one sum a day) and counting fewer people would
                    // not make programs send less, so programs do not count towards how busy the site is.
                    if ((int) ($entry['c'][0] ?? 0) !== 3) {
                        $weight = max(1, (int) ($entry['w'] ?? 1));
                        $stood += $weight;
                        if (empty($entry['o'])) {
                            $pages[(string) $entry['k']] = ($pages[(string) $entry['k']] ?? 0) + $weight;
                        }
                    }
                    $from = $from === 0 ? (int) $entry['t'] : min($from, (int) $entry['t']);
                    $to = max($to, (int) $entry['t']);
                }
            }
            if ($together === null) {
                $together = erics_site_quality_lot_ready($wpdb);
            }
            $entries = erics_site_quality_admit($wpdb, $entries);
            $wpdb->query('START TRANSACTION');
            $written = false;
            if ($together) {
                $lot = erics_site_quality_lot();
                foreach ($entries as $entry) {
                    erics_site_quality_gather($entry, $lot);
                }
                $written = erics_site_quality_lot_write($wpdb, $lot);
                if (!$written) {
                    // The database refused part of the lot: undo it, and add the messages the slower way.
                    $wpdb->query('ROLLBACK');
                    $wpdb->query('START TRANSACTION');
                    $together = false;
                }
            }
            if (!$written) {
                $bots = array();
                foreach ($entries as $entry) {
                    erics_site_quality_apply($wpdb, $entry, $bots);
                }
                erics_site_quality_bots_flush($wpdb, $bots);
            }
            erics_site_quality_note_late($wpdb, $entries);
            erics_site_quality_section_write($wpdb, $entries);
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                'erics_site_quality_fold',
                basename($file) . ':' . ftell($handle)
            ));
            $wpdb->query('COMMIT');
        } while (!$ended && microtime(true) < $deadline);
        flock($handle, LOCK_UN);
        fclose($handle);
        if (!$ended) {
            $behind = true;
            break;
        }
        @unlink($file);
    } while (microtime(true) < $deadline);

    if ($done > 0) {
        erics_site_quality_valve_set($dir, $stood, $from, $to, $behind, $pages);
    }
    @touch($dir . '/fold.at');
    flock($lock, LOCK_UN);
    fclose($lock);
    return $done;
}

function erics_site_quality_section_valid($s)
{
    if (!is_string($s) || !preg_match('/^[a-f0-9]{18}$/D', $s)) {
        return false;
    }
    $seen = hexdec(substr($s, 8, 5));
    $next = hexdec(substr($s, 13, 5));
    return ($next & $seen & ($seen >> 1)) === $next;
}

/** Coalesce check-ins before writing. A reader returning to the same section adds nothing.
 * Keep one layout per post per UTC day. Incompatible cached layouts can never multiply rows. */
function erics_site_quality_section_write($wpdb, $entries)
{
    $groups = array();
    foreach ($entries as $entry) {
        if (empty($entry['x']) || !erics_site_quality_section_valid($entry['x']) || (int) $entry['p'] <= 0) {
            continue;
        }
        $layout = substr($entry['x'], 0, 8);
        $key = (int) $entry['p'] . ':' . $entry['d'] . ':' . $layout;
        foreach (array('x' => 'c', 'y' => 'o') as $field => $visit) {
            if (empty($entry[$field]) || empty($entry[$visit]) || (int) $entry[$visit][0] === 3) {
                continue;
            }
            if (!isset($groups[$key])) {
                $groups[$key] = array_fill(0, 42, 0);
            }
            $sign = $field === 'x' ? 1 : -1;
            $weight = $sign * max(1, (int) $entry['w']);
            $groups[$key][0] += $weight;
            $groups[$key][1] += $sign;
            $seen = hexdec(substr($entry[$field], 8, 5));
            $next = hexdec(substr($entry[$field], 13, 5));
            for ($i = 0; $i < 20 && ($seen || $next); $i++, $seen >>= 1, $next >>= 1) {
                if ($seen & 1) {
                    $groups[$key][2 + 2 * $i] += $weight;
                }
                if ($next & 1) {
                    $groups[$key][3 + 2 * $i] += $weight;
                }
            }
        }
    }
    if (!$groups) {
        return;
    }
    $table = $wpdb->prefix . 'esq_readers';
    $names = array('views', 'samples');
    for ($i = 0; $i < 20; $i++) {
        $names[] = "r$i";
        $names[] = "n$i";
    }
    $values = array();
    foreach ($groups as $key => $delta) {
        if (!array_filter($delta)) {
            continue;
        }
        list($pid, $day, $layout) = explode(':', $key);
        if (min($delta) < 0) {
            // A later message can reclassify a human visit as a bot.
            $set = array();
            foreach ($delta as $i => $n) {
                $col = $names[$i];
                $set[] = "$col=GREATEST(0,CAST($col AS SIGNED)+($n))";
            }
            $wpdb->query($wpdb->prepare("UPDATE $table SET " . implode(',', $set) .
                ' WHERE pid=%d AND day=%s AND layout=%s', $pid, $day, $layout));
            continue;
        }
        $values[] = $wpdb->prepare('(%d,%s,%s,', $pid, $day, $layout) . implode(',', $delta) . ')';
    }
    if ($values) {
        $update = array();
        foreach ($names as $col) {
            $update[] = "$col=IF(layout=VALUES(layout),$col+VALUES($col),$col)";
        }
        $wpdb->query("INSERT INTO $table (pid,day,layout," . implode(',', $names) . ') VALUES ' . implode(',', $values)
            . ' ON DUPLICATE KEY UPDATE ' . implode(',', $update));
    }
}

// Normally only today and yesterday can change. A delayed queue can contain older days.
// Invalidate the saved totals once per affected batch, in the same transaction as the fold.
function erics_site_quality_note_late($wpdb, $entries)
{
    $yesterday = gmdate('Y-m-d', time() - 86400);
    foreach ($entries as $entry) {
        if ($entry['d'] < $yesterday) {
            $table = $wpdb->prefix . 'options';
            $wpdb->query("INSERT INTO $table (option_name,option_value,autoload) VALUES ('erics_site_quality_late','1','no')
                ON DUPLICATE KEY UPDATE option_value=option_value+1");
            break;
        }
    }
}
