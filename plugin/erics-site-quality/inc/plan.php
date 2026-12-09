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
    return is_string($kept) ? $kept : '';
}

/**
 * Sets, changes or clears the plan of pages. A page is [post, address], as for erics_site_quality_exclude().
 *
 * $what  'set' ($value is the plan, 1 to 5; a plan that is marked done is left as it is), 'note' ($value is the
 *        note; an empty one takes the note away), 'done' (keeps today and the page's score), 'undone' (the way
 *        back from 'done'), 'clear' (the page has no plan and no note any more)
 * @return int how many pages were named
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
    $pages = erics_site_quality_pages_table($wpdb);
    $now = time();
    $kind = (int) $value;
    if ($what === 'set' && !isset(erics_site_quality_plans()[$kind])) {
        return 0;
    }
    $note = $what === 'note' ? erics_site_quality_plan_note($wpdb, $value) : '';
    foreach (array_chunk(array_keys($named), 500) as $part) {
        $in = "(UNHEX('" . implode("'), UNHEX('", $part) . "'))";
        if ($what === 'set' || ($what === 'note' && $note !== '')) {
            $rows = array();
            foreach ($part as $uh) {
                $rows[] = $wpdb->prepare('(UNHEX(%s), %d, %s, %d, %s, %d)', $uh, $named[$uh][0], $named[$uh][1], $what === 'set' ? $kind : 6, $note, $now);
            }
            $wpdb->query("INSERT INTO {$plan} (uh, pid, path, plan, note, at) VALUES " . implode(', ', $rows) . ' ON DUPLICATE KEY UPDATE '
                . ($what === 'set' ? 'plan = IF(done = 0, VALUES(plan), plan), at = IF(done = 0, VALUES(at), at)' : 'note = VALUES(note)')
                . ', pid = VALUES(pid), path = VALUES(path)');
        } elseif ($what === 'note') {
            $wpdb->query("DELETE FROM {$plan} WHERE plan = 6 AND uh IN {$in}");
            $wpdb->query("UPDATE {$plan} SET note = '' WHERE uh IN {$in}");
        } elseif ($what === 'done') {
            $wpdb->query("UPDATE {$plan} pl LEFT JOIN {$pages} p ON p.uh = pl.uh SET pl.done = {$now}, pl.was = p.score, pl.gwas = p.gscore WHERE pl.done = 0 AND pl.uh IN {$in}");
        } elseif ($what === 'undone') {
            $wpdb->query("UPDATE {$plan} SET done = 0, was = NULL, gwas = NULL WHERE uh IN {$in}");
        } elseif ($what === 'clear') {
            $wpdb->query("DELETE FROM {$plan} WHERE uh IN {$in}");
        }
    }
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
         LEFT JOIN {$pages} p ON p.uh = pl.uh WHERE p.uh IS NULL ORDER BY pl.at DESC, pl.uh ASC LIMIT 2000",
        ARRAY_N
    );
    $out = array();
    foreach ((array) $rows as $row) {
        $out[] = array_merge(array((int) $row[0], (string) $row[1]), erics_site_quality_plan_values($row[2], $row[3], $row[4], $row[5], $row[6]));
    }
    return $out;
}
