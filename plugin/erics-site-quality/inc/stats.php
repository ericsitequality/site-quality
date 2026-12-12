<?php
/**
 * Site Quality: reading the tallies back.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/record.php';
require_once __DIR__ . '/history.php';

/**
 * The time, in 64ths of a second, of the visit at place $place (1 is the shortest) among the $count visits of one
 * time group whose seconds add up to $seconds.
 *
 * A visit alone in its group is its own exact time. Several visits are spread evenly around their real average,
 * as far to each side as the nearer end of the group allows, so two of them have that average as their middle and
 * no guess ever leaves the group. Whole numbers only: the database works out the very same value
 * (erics_site_quality_median_sql()).
 */
function erics_site_quality_place_time($place, $count, $seconds, $low, $high)
{
    // Seconds that do not fit the group (they cannot, unless a row was written wrongly) leave no room to spread.
    $room = $seconds < $count * $low || $seconds > $count * $high ? 0 : min($seconds - $count * $low, $count * $high - $seconds);
    $over = $seconds * ($count + 1) + $room * (2 * $place - $count - 1);
    $under = $count * ($count + 1);
    return max(64 * $low, min(64 * $high, intdiv(128 * $over + $under, 2 * $under)));
}

/**
 * The middle visit's time in whole seconds: the middle one of an odd number of visits, halfway between the two
 * middle ones of an even number. Read from the 15 time groups ($groups: how many visits in each, $seconds: their
 * seconds added up). Exact whenever the middle visits are alone in their time group, and for two visits always.
 * Null when there are no visits.
 */
function erics_site_quality_median(array $groups, array $seconds)
{
    $total = array_sum($groups);
    if ($total <= 0) {
        return null;
    }
    $times = array();
    foreach (array(intdiv($total + 1, 2), intdiv($total, 2) + 1) as $place) {
        $seen = 0;
        foreach ($groups as $i => $count) {
            if ($count > 0 && $seen + $count >= $place) {
                list($low, $high) = erics_site_quality_time_span($i);
                $times[] = erics_site_quality_place_time($place - $seen, $count, (int) ($seconds[$i] ?? 0), $low, $high);
                break;
            }
            $seen += $count;
        }
    }
    return intdiv($times[0] + $times[1] + 64, 128);
}

/**
 * The score. Every timed visit by a person counts between 0 and 100:
 *   by how long the person used the page: under 5 s 0, 5 to 10 s 10, 10 to 15 s 25, 15 to 20 s 40, 20 to 30 s 55,
 *   30 to 45 s 75, 45 to 60 s 90, a minute or more 100 (one value per time group; the groups from a minute up are 100);
 *   or 100 whatever its length when it ended with a link followed to another page or a form sent.
 * The score of a page, or of the whole site, is the average of what its visits count, where a visit counts for
 * less the older it is: half after ERICS_SITE_QUALITY_HALF_LIFE days. How long the page is plays no part.
 * Recent visitors weigh more; a click through to another page is a good visit; a 600-word page
 * and a 3,000-word page that hold people equally long are equally good.
 */
const ERICS_SITE_QUALITY_CREDIT = array(0, 10, 25, 40, 55, 75, 90);
const ERICS_SITE_QUALITY_HALF_LIFE = 30;

/** What a day's visits weigh in the score, out of 1000, when $last is the last of the days read. */
function erics_site_quality_weight($day, $last)
{
    $age = max(0, (int) round((strtotime($last . ' 00:00:00 UTC') - strtotime($day . ' 00:00:00 UTC')) / 86400));
    return (int) round(1000 * pow(0.5, $age / ERICS_SITE_QUALITY_HALF_LIFE));
}

/** What the timed visits of a tally count together (100 for each at most). */
function erics_site_quality_tally_points(array $tally)
{
    $points = 0;
    foreach ($tally['t'] as $i => $count) {
        $by_length = ERICS_SITE_QUALITY_CREDIT[$i] ?? 100;
        $points += $by_length * $count + (100 - $by_length) * min($count, (int) ($tally['kg'][$i] ?? 0));
    }
    return $points;
}

/**
 * The same, written for the database, of one row of esq_daily (or of a table with the same columns, $pre in front
 * of each). Written without taking anything away, because the columns are unsigned.
 */
function erics_site_quality_points_sql($pre = '')
{
    $parts = array();
    for ($i = 0; $i <= 14; $i++) {
        $by_length = ERICS_SITE_QUALITY_CREDIT[$i] ?? 100;
        if ($by_length > 0) {
            $parts[] = "{$by_length} * {$pre}t{$i}";
        }
        if ($by_length < 100) {
            $parts[] = (100 - $by_length) . " * LEAST({$pre}t{$i}, {$pre}k{$i})";
        }
    }
    return '(' . implode(' + ', $parts) . ')';
}

/**
 * A tally with nothing in it: n visits that reported their time, a that did not, t the 15 time groups, u their
 * seconds added up, d the 5 depths, k the timed visits that followed a link and kg those of them under a minute by
 * time group.
 */
function erics_site_quality_tally()
{
    return array('n' => 0, 'a' => 0, 't' => array_fill(0, 15, 0), 'u' => array_fill(0, 15, 0), 'd' => array_fill(0, 5, 0), 'k' => 0, 'kg' => array_fill(0, count(ERICS_SITE_QUALITY_CREDIT), 0));
}

/** Reads a tally from a table row whose columns are n, a, t0..t14, u0..u14, d0..d4, k, k0..k6, each with $pre in front. */
function erics_site_quality_tally_read(array $row, $pre = '')
{
    $tally = erics_site_quality_tally();
    $tally['n'] = (int) ($row[$pre . 'n'] ?? 0);
    $tally['a'] = (int) ($row[$pre . 'a'] ?? 0);
    $tally['k'] = (int) ($row[$pre . 'k'] ?? 0);
    foreach ($tally['kg'] as $i => $none) {
        $tally['kg'][$i] = (int) ($row[$pre . 'k' . $i] ?? 0);
    }
    for ($i = 0; $i <= 14; $i++) {
        $tally['t'][$i] = (int) ($row[$pre . 't' . $i] ?? 0);
        $tally['u'][$i] = (int) ($row[$pre . 'u' . $i] ?? 0);
    }
    for ($i = 0; $i <= 4; $i++) {
        $tally['d'][$i] = (int) ($row[$pre . 'd' . $i] ?? 0);
    }
    return $tally;
}

function erics_site_quality_tally_add(array $sum, array $more)
{
    $sum['n'] += $more['n'];
    $sum['a'] += $more['a'];
    foreach ($more['t'] as $i => $count) {
        $sum['t'][$i] += $count;
        $sum['u'][$i] += $more['u'][$i];
    }
    foreach ($more['d'] as $i => $count) {
        $sum['d'][$i] += $count;
    }
    $sum['k'] += $more['k'] ?? 0;
    foreach ($sum['kg'] as $i => $count) {
        $sum['kg'][$i] += $more['kg'][$i] ?? 0;
    }
    return $sum;
}

/**
 * A tally's figures, read the way the list's columns are: visits, the middle visit's time in seconds,
 * quick exits (percent: the visits under 15 seconds that did not follow a link), reached the end (percent), the score (every visit weighing the same), the visits that
 * followed a link (percent), and how many visits reported their time. With fewer than $min visits only the first
 * and the last are given.
 */
function erics_site_quality_tally_figures(array $sum, $min = 0)
{
    $visits = $sum['n'] + $sum['a'];
    if ($visits < $min || $sum['n'] <= 0) {
        return array($visits, null, null, null, null, null, $sum['n']);
    }
    $median = erics_site_quality_median($sum['t'], $sum['u']);
    $known = array_sum($sum['d']);
    $quick = 0;
    for ($i = 0; $i <= 2; $i++) {
        $quick += $sum['t'][$i] - min($sum['t'][$i], (int) ($sum['kg'][$i] ?? 0));
    }
    return array(
        $visits,
        $median,
        (int) round(100 * $quick / $sum['n']),
        $known > 0 ? (int) round(100 * $sum['d'][4] / $known) : null,
        min(100, (int) round(erics_site_quality_tally_points($sum) / $sum['n'])),
        (int) round(100 * min($sum['k'], $sum['n']) / $sum['n']),
        $sum['n'],
    );
}

/**
 * A timeline from per-day tallies.
 *
 * By day while fewer than 8 weeks have been measured (never fewer than 28 days are shown), by week after that,
 * up to a year. Every step ends on a whole day and the last one ends today. A step with fewer than $min visits
 * has its visits and nothing else.
 *
 * $days       'Y-m-d' => tally; days without visits may be missing
 * $first      the first day anything was measured on the site
 * $from, $to  the chosen days, first and last: "now" is read from them, "was" from the same number of days
 *             just before them, given only when the measuring covers all of those
 *
 * Returns step (1 or 7 days), start (first day of the first step), v, t, q, e, s, k (visits, middle time, quick
 * exits, reached end, score, followed a link; one value per step), now, was and dist (the chosen days' timed visits
 * per time group under a minute, then the ones of a minute or more). In now and was the score weighs
 * recent visits more (see erics_site_quality_weight()); a step's score is that of its own days, each visit the same.
 * dv is the visits of every single day the steps cover, first day first, whatever the step.
 */
function erics_site_quality_series(array $days, $first, $today, $from, $to, $min)
{
    $end = strtotime($today . ' 00:00:00 UTC');
    $began = strtotime($first . ' 00:00:00 UTC');
    $measured = max(1, (int) round(($end - $began) / 86400) + 1);
    $step = $measured < 56 ? 1 : 7;
    // Whole weeks only: a first week with a day or two in it would look like a drop.
    $count = $step === 1 ? max(28, $measured) : min(52, intdiv($measured, 7));
    $start = $end - ($count * $step - 1) * 86400;
    $since = strtotime($from . ' 00:00:00 UTC');
    $until = strtotime($to . ' 00:00:00 UTC');
    $before = $since - ($until - $since + 86400);

    $steps = array_fill(0, $count, erics_site_quality_tally());
    $daily = array_fill(0, $count * $step, 0);
    $now = erics_site_quality_tally();
    $was = erics_site_quality_tally();
    // For the score of the chosen days and of the ones before: points and visits, each day by its weight.
    $weighed = array('now' => array(0, 0), 'was' => array(0, 0));
    $last = array('now' => $to, 'was' => gmdate('Y-m-d', $since - 86400));
    foreach ($days as $day => $tally) {
        $at = strtotime($day . ' 00:00:00 UTC');
        if ($at > $end) {
            continue;
        }
        if ($at >= $start) {
            $nth = (int) round(($at - $start) / 86400);
            $i = intdiv($nth, $step);
            $steps[$i] = erics_site_quality_tally_add($steps[$i], $tally);
            $daily[$nth] += $tally['n'] + $tally['a'];
        }
        $which = $at >= $since && $at <= $until ? 'now' : ($at >= $before && $at < $since ? 'was' : '');
        if ($which === 'now') {
            $now = erics_site_quality_tally_add($now, $tally);
        } elseif ($which === 'was') {
            $was = erics_site_quality_tally_add($was, $tally);
        }
        if ($which !== '') {
            $weight = erics_site_quality_weight((string) $day, $last[$which]);
            $weighed[$which][0] += $weight * erics_site_quality_tally_points($tally);
            $weighed[$which][1] += $weight * $tally['n'];
        }
    }

    $out = array('step' => $step, 'start' => gmdate('Y-m-d', $start), 'v' => array(), 't' => array(), 'q' => array(), 'e' => array(), 's' => array(), 'k' => array());
    foreach ($steps as $tally) {
        $figures = erics_site_quality_tally_figures($tally, $min);
        $out['v'][] = $figures[0];
        $out['t'][] = $figures[1];
        $out['q'][] = $figures[2];
        $out['e'][] = $figures[3];
        $out['s'][] = $figures[4];
        $out['k'][] = $figures[5];
    }
    $out['dv'] = $daily;
    $out['now'] = erics_site_quality_tally_figures($now, $min);
    // The chosen days' timed visits by what they count: one figure for each time group under a minute, then all the rest.
    $short = count(ERICS_SITE_QUALITY_CREDIT);
    $out['dist'] = array_merge(array_slice($now['t'], 0, $short), array(array_sum(array_slice($now['t'], $short))));
    $out['was'] = $began <= $before ? erics_site_quality_tally_figures($was, $min) : null;
    foreach ($weighed as $which => $sum) {
        if ($out[$which] !== null && $out[$which][4] !== null && $sum[1] > 0) {
            $out[$which][4] = min(100, (int) round($sum[0] / $sum[1]));
        }
    }
    return $out;
}

/** The first day a timeline has to read to draw its steps and to compare the chosen days with the ones before. */
function erics_site_quality_series_from($today, $from, $to)
{
    $since = strtotime($from . ' 00:00:00 UTC');
    $before = $since - (strtotime($to . ' 00:00:00 UTC') - $since + 86400);
    return gmdate('Y-m-d', min(strtotime($today . ' 00:00:00 UTC') - 52 * 7 * 86400, $before));
}

/** Seconds as m:ss. */
function erics_site_quality_clock($seconds)
{
    if ($seconds === null) {
        return '';
    }
    $seconds = (int) round($seconds);
    return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
}

/**
 * Per-page figures for the last $days days.
 *
 * @param int[] $kinds Which visitors to read time and depth from: 1 human (input seen), 2 unknown (no input).
 * @return array[] One row per page, most visits first.
 */
function erics_site_quality_pages($wpdb, $days, array $kinds = array(1, 2))
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    $since = gmdate('Y-m-d', time() - 86400 * max(1, (int) $days));
    $kinds = array_values(array_intersect(array(1, 2), array_map('intval', $kinds))) ?: array(1, 2);
    $in = implode(',', $kinds);

    $sums = array('SUM(IF(x.bin IN (' . $in . '), x.n, 0)) AS visits');
    $sums[] = 'SUM(IF(x.bin IN (' . $in . ') AND x.src = 1, x.n, 0)) AS google';
    $sums[] = 'SUM(IF(x.bin = 1, x.n, 0)) AS humans';
    $sums[] = 'SUM(IF(x.bin = 2, x.n, 0)) AS unknown';
    $sums[] = 'SUM(IF(x.bin = 3, x.n, 0)) AS bots';
    for ($i = 0; $i <= 14; $i++) {
        $sums[] = "SUM(IF(x.bin IN ({$in}), x.t{$i}, 0)) AS t{$i}";
        $sums[] = "SUM(IF(x.bin IN ({$in}), x.u{$i}, 0)) AS u{$i}";
    }
    for ($i = 0; $i <= 4; $i++) {
        $sums[] = "SUM(IF(x.bin IN ({$in}), x.d{$i}, 0)) AS d{$i}";
    }
    // Of the visits under 15 seconds, the ones that followed a link: they are not quick exits.
    $sums[] = "SUM(IF(x.bin IN ({$in}), LEAST(x.t0, x.k0) + LEAST(x.t1, x.k1) + LEAST(x.t2, x.k2), 0)) AS kq";

    $source = erics_site_quality_daily_source($wpdb, $wpdb->prepare('day >= %s', $since), $since);
    $rows = $wpdb->get_results(
        'SELECT u.pid, u.path, ' . implode(', ', $sums) . "
         FROM {$source} x JOIN {$urls} u ON u.uh = x.uh
         GROUP BY x.uh, u.pid, u.path
         ORDER BY visits DESC, u.path ASC", ARRAY_A);

    $out = array();
    foreach ((array) $rows as $row) {
        $groups = array();
        $seconds = array();
        for ($i = 0; $i <= 14; $i++) {
            $groups[] = (int) $row['t' . $i];
            $seconds[] = (int) $row['u' . $i];
        }
        $visits = (int) $row['visits'];
        $quick = max(0, $groups[0] + $groups[1] + $groups[2] - (int) $row['kq']);
        $out[] = array(
            'pid'     => (int) $row['pid'],
            'path'    => $row['path'],
            'visits'  => $visits,
            'google'  => (int) $row['google'],
            'humans'  => (int) $row['humans'],
            'unknown' => (int) $row['unknown'],
            'bots'    => (int) $row['bots'],
            'median'  => erics_site_quality_median($groups, $seconds),
            'quick'   => $visits > 0 ? $quick / $visits : null,
            'end'     => $visits > 0 ? ((int) $row['d4']) / $visits : null,
        );
    }
    return $out;
}
