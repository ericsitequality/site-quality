<?php
/**
 * Site Quality: a plan for a page.
 *
 * In the list a person can say what they will do with a page (update it, merge it into another, redirect it,
 * remove it, keep it), add a note of their own, and mark the plan done once the work is finished. The plan is a
 * mark and nothing more: it changes nothing about the page, and no figure or level is read from it. A plan that
 * is marked done keeps the day and the score the page had then, so the score can be compared with it later.
 * All of it stays in the site's own database (esq_plan).
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/pages.php';

/** The plans a page can carry, by the number kept for each. 6 is kept for a page that has a note and no plan. */
function erics_site_quality_plans()
{
    return array(1 => 'Update', 2 => 'Merge', 3 => 'Redirect', 4 => 'Remove', 5 => 'Keep');
}

/** A note as it is kept: one line of plain words, 190 characters at most. */
function erics_site_quality_plan_note($wpdb, $text)
{
    $text = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $text)));
    $text = function_exists('mb_substr') ? mb_substr($text, 0, 190) : substr($text, 0, 190);
    $kept = $wpdb->strip_invalid_text_for_column($wpdb->prefix . 'esq_plan', 'note', $text);
    return is_string($kept) ? $kept : false;
}

// Keep the display-period figures before a management action removes the summary row.
// Keep Google's own start/end separately, since its last available day can be earlier.
function erics_site_quality_capture_plan($wpdb, $in, $now)
{
    $state = erics_site_quality_build_state();
    $search = get_option('erics_site_quality_search', array());
    $dates = array('from' => $state['shown_from'] ?? null, 'to' => $state['shown_to'] ?? null);
    if (isset($state['shown']) && ($search['period'] ?? '') === $state['shown']) {
        $dates += array('googleFrom' => $search['start'] ?? null, 'googleTo' => $search['end'] ?? null);
    }
    $prefix = $wpdb->prepare('%s', substr(wp_json_encode($dates), 0, -1));
    $plan = $wpdb->prefix . 'esq_plan';
    $pages = erics_site_quality_pages_table($wpdb);
    return $wpdb->query("UPDATE {$plan} pl JOIN {$pages} p ON p.uh = pl.uh
        SET pl.was = p.score, pl.gwas = p.gscore, pl.captured = " . (int) $now . ",
            pl.path = p.path, pl.snapshot = CONCAT({$prefix}, ',\"visits\":', p.visits, ',\"google\":', p.google,
                ',\"clicks\":', IFNULL(CAST(p.clicks AS CHAR), 'null'), '}')
        WHERE pl.done = 0 AND pl.captured = 0 AND pl.uh IN {$in}") !== false;
}

/**
 * Sets, changes or clears the plan of pages. A page is [post, address], as for erics_site_quality_exclude().
 *
 * $what  'set' ($value is the plan, 1 to 5; a plan that is marked done is left as it is), 'note' ($value is the
 *        note; an empty one takes the note away), 'done' (keeps today and the page's score), 'undone' (the way
 *        back from 'done'), 'clear' (the page has no plan and no note any more)
 * @return int|false how many pages were named, or false on a write failure
 */
function erics_site_quality_plan($wpdb, array $items, $what, $value = '')
{
    $named = array();
    foreach ($items as $item) {
        if (!is_array($item) || count($item) < 2) {
            continue;
        }
        $pid = (int) $item[0];
        $path = substr((string) $item[1], 0, 512);
        if ($path === '' || $path[0] !== '/') {
            continue;
        }
        $named[md5($pid > 0 ? 'p:' . $pid : 'u:' . $path)] = array(max(0, $pid), $path);
    }
    $plan = $wpdb->prefix . 'esq_plan';
    $now = time();
    $kind = (int) $value;
    if ($what === 'set' && !isset(erics_site_quality_plans()[$kind])) {
        return 0;
    }
    $note = $what === 'note' ? erics_site_quality_plan_note($wpdb, $value) : '';
    if ($note === false || !$named || !erics_site_quality_plan_ready($wpdb) || $wpdb->query('START TRANSACTION') === false) {
        return false;
    }
    $write = function ($sql) use ($wpdb) {
        if ($wpdb->query($sql) === false) {
            throw new RuntimeException('Plan write failed');
        }
    };
    try {
        foreach (array_chunk(array_keys($named), 500) as $part) {
            $in = "(UNHEX('" . implode("'), UNHEX('", $part) . "'))";
            if ($what === 'set' || ($what === 'note' && $note !== '')) {
                $rows = array();
                foreach ($part as $uh) {
                    $rows[] = $wpdb->prepare('(UNHEX(%s), %d, %s, %d, %s, %d)', $uh, $named[$uh][0], $named[$uh][1], $what === 'set' ? $kind : 6, $note, $now);
                }
                $write("INSERT INTO {$plan} (uh, pid, path, plan, note, at) VALUES " . implode(', ', $rows) . ' ON DUPLICATE KEY UPDATE '
                    . ($what === 'set' ? 'target = IF(done = 0 AND captured = 0 AND plan <> VALUES(plan), 0, target), plan = IF(done = 0, VALUES(plan), plan), at = IF(done = 0, VALUES(at), at)' : 'note = VALUES(note)')
                    . ', pid = VALUES(pid), path = VALUES(path)');
            } elseif ($what === 'note') {
                $write("DELETE FROM {$plan} WHERE plan = 6 AND uh IN {$in}");
                $write("UPDATE {$plan} SET note = '' WHERE uh IN {$in}");
            } elseif ($what === 'done') {
                if (!erics_site_quality_capture_plan($wpdb, $in, $now)) {
                    throw new RuntimeException('Plan snapshot failed');
                }
                $target = max(0, (int) $value);
                if ($target && (get_post_status($target) !== 'publish' || !is_post_type_viewable(get_post_type($target)))) {
                    throw new RuntimeException('Destination is unavailable');
                }
                $write("UPDATE {$plan} SET done = {$now}, due = 0, outcome = NULL,
                    target = IF(target = 0 AND {$target} > 0 AND pid <> {$target} AND plan IN (2,3), {$target}, target)
                    WHERE done = 0 AND uh IN {$in}");
            } elseif ($what === 'undone') {
                $write("UPDATE {$plan} pl LEFT JOIN {$wpdb->prefix}esq_pages p ON p.uh = pl.uh
                    SET pl.done = 0, pl.was = IF(p.uh IS NULL,pl.was,NULL), pl.gwas = IF(p.uh IS NULL,pl.gwas,NULL),
                    pl.captured = IF(p.uh IS NULL,pl.captured,0), pl.snapshot = IF(p.uh IS NULL,pl.snapshot,NULL),
                    pl.target = IF(p.uh IS NULL,pl.target,0), pl.outcome = NULL, pl.due = 0 WHERE pl.uh IN {$in}");
            } elseif ($what === 'clear') {
                $write("DELETE FROM {$plan} WHERE uh IN {$in}");
            }
        }
        $write('COMMIT');
    } catch (Throwable $e) {
        $wpdb->query('ROLLBACK');
        return false;
    }
    update_option('erics_site_quality_list_revision', microtime(true), false);
    return count($named);
}

/** A plan as the screen takes it, after the page it belongs to: the plan, the note, the day it was done (20261112), the scores then. */
function erics_site_quality_plan_values($plan, $note, $done, $was, $gwas)
{
    return array((int) $plan, (string) $note, (int) $done > 0 ? (int) gmdate('Ymd', (int) $done) : null, $was === null ? null : (int) $was, $gwas === null ? null : (int) $gwas);
}

/**
 * The plans of pages that are not in the summary (removed, merged into another, set to draft, redirected), newest
 * first: [post, address, plan, note, day done, score then, Google's score then]. The plans of the other pages
 * travel with their rows.
 */
function erics_site_quality_plans_apart($wpdb)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $rows = $wpdb->get_results(
        "SELECT pl.pid, pl.path, pl.plan, pl.note, pl.done, pl.was, pl.gwas FROM {$wpdb->prefix}esq_plan pl
         LEFT JOIN {$pages} p ON p.uh = pl.uh WHERE p.uh IS NULL ORDER BY pl.at DESC, pl.uh ASC",
        ARRAY_N
    );
    $out = array();
    foreach ((array) $rows as $row) {
        $out[] = array_merge(array((int) $row[0], (string) $row[1]), erics_site_quality_plan_values($row[2], $row[3], $row[4], $row[4] ? $row[5] : null, $row[4] ? $row[6] : null));
    }
    return $out;
}
