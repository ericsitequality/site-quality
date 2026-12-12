<?php
/** Lossless daily history. Also used by t.php under SHORTINIT. */
if (!defined('ABSPATH')) {
    exit;
}

// Retain the full 90-day dashboard range in the collector's original format. Older daily
// histograms are usually sparse. InnoDB can represent a zero as one NULL bit instead of
// reserving four bytes. Positive values retain their full unsigned width.
const ERICS_SITE_QUALITY_HOT_DAYS = 90;

function erics_site_quality_sparse_fields()
{
    static $fields = null;
    if ($fields === null) {
        $fields = array('secs', 'a');
        foreach (array('t' => 15, 'd' => 5, 'u' => 15, 'k' => 7) as $name => $count) {
            for ($i = 0; $i < $count; $i++) {
                $fields[] = $name . $i;
            }
        }
        $fields[] = 'k';
    }
    return $fields;
}

function erics_site_quality_history_cut()
{
    return gmdate('Y-m-d', time() - (ERICS_SITE_QUALITY_HOT_DAYS - 1) * 86400);
}

/** Both sides of a move must be read in the same statement, including when a day is half compacted.
 * $where is a prepared predicate on the key columns. Push it down on both sides for indexed reads.
 * $countsOnly is for reports needing just n, without the time and depth distributions. */
function erics_site_quality_daily_source($wpdb, $where, $from, $countsOnly = false)
{
    $p = $wpdb->prefix . 'esq_';
    if ($from >= erics_site_quality_history_cut()) {
        return "(SELECT * FROM {$p}daily WHERE $where)";
    }
    $raw = $sparse = 'day,uh,src,bin,n';
    if (!$countsOnly) {
        foreach (erics_site_quality_sparse_fields() as $col) {
            $raw .= ",$col";
            $sparse .= ",COALESCE($col,0) AS $col";
        }
    }
    return "(SELECT $raw FROM {$p}daily WHERE $where UNION ALL SELECT $sparse FROM {$p}history WHERE $where)";
}

function erics_site_quality_first_day($wpdb, $human = false)
{
    $p = $wpdb->prefix . 'esq_';
    $where = $human ? 'WHERE bin IN (1,2) AND n>0' : '';
    return $wpdb->get_var("SELECT MIN(day) FROM (
        (SELECT day FROM {$p}daily FORCE INDEX (PRIMARY) $where ORDER BY day LIMIT 1)
        UNION ALL (SELECT day FROM {$p}history FORCE INDEX (PRIMARY) $where ORDER BY day LIMIT 1)) days_seen");
}

/** Bound a single visit-aggregation statement even when hundreds of thousands of addresses
 * were active that day. Finish the last address including all of its sources and kinds.
 * Keys are read separately from each table, never by offsetting from the start of a large day. */
function erics_site_quality_visit_slice($wpdb, $day, $after)
{
    $where = $wpdb->prepare('day=%s', $day);
    if ($after !== '') {
        $where .= $wpdb->prepare(' AND uh>UNHEX(%s)', $after);
    }
    $tables = $day >= erics_site_quality_history_cut() ? array('daily') : array('daily','history');
    $last = null;
    foreach ($tables as $name) {
        $boundary = $wpdb->get_var("SELECT HEX(uh) FROM {$wpdb->prefix}esq_$name FORCE INDEX (PRIMARY)
            WHERE $where ORDER BY uh LIMIT 7999,1");
        if ($wpdb->last_error) {
            return false;
        }
        if ($boundary !== null && ($last === null || strcmp($boundary, $last) < 0)) {
            $last = $boundary;
        }
    }
    if ($last !== null) {
        $where .= $wpdb->prepare(' AND uh<=UNHEX(%s)', $last);
    }
    return array(erics_site_quality_daily_source($wpdb, "$where AND bin IN (1,2)", $day), $last);
}
