<?php
/** Incremental refresh of the visit aggregates. */
if (!defined('ABSPATH')) {
    exit;
}

// Read this directly. A SHORTINIT collector can fold delayed messages without WordPress's option cache.
function erics_site_quality_late_version($wpdb)
{
    $version = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='erics_site_quality_late'");
    return $wpdb->last_error ? null : (int) $version;
}

/** Start a new visit pass. Frozen days use exactly the same weights as a full build.
 * A different end date changes rounded weights and invalidates the entire prefix. */
function erics_site_quality_baseline_start($wpdb, &$state)
{
    $until = $state['until'] ?? gmdate('Y-m-d');
    $cut = gmdate('Y-m-d', strtotime($until . ' UTC') - DAY_IN_SECONDS);
    $state['cursor'] = $state['since'];
    $state['reused_days'] = 0;
    unset($state['copy'], $state['base_cut'], $state['base_key']);
    $late = erics_site_quality_late_version($wpdb);
    if ($late === null || ($state['late'] ?? -1) !== $late) {
        $state['site_to'] = '';
    }
    $state['late'] = $late;
    if ($state['since'] >= $cut || $late === null || !empty($state['skip_cache'])) {
        unset($state['baseline']);
        return;
    }
    $key = implode('/', array(ERICS_SITE_QUALITY_VERSION, $state['since'], $until, $late,
        ERICS_SITE_QUALITY_HALF_LIFE, implode(',', ERICS_SITE_QUALITY_CREDIT)));
    $state['base_key'] = $key;
    $state['base_cut'] = $cut;
    if (($state['baseline']['key'] ?? '') === $key && empty($state['force_full'])) {
        $state['cursor'] = $cut;
        $state['copy'] = array('load' => true, 'rows' => 0);
    } else {
        unset($state['baseline']);
    }
}

/** Copy in bounded primary-key order and publish only a complete baseline.
 * A failed save loses only the optimization. A failed load must discard all partial sums. */
function erics_site_quality_baseline_step($wpdb, &$state, $columns)
{
    $p = $wpdb->prefix . 'esq_';
    if (!isset($state['copy'])) {
        $state['copy'] = array('load' => false, 'rows' => 0, 'clean' => true);
    }
    $copy = &$state['copy'];
    $load = $copy['load'];
    $src = $load ? $p . 'base' : $p . 'sums';
    $dst = $load ? $p . 'sums' : $p . 'base';
    $limit = 4000;
    if (!empty($copy['clean'])) {
        $deleted = $wpdb->query("DELETE FROM {$dst} ORDER BY uh LIMIT $limit");
        if ($deleted === $limit) {
            return;
        }
        if ($deleted === false) {
            unset($state['copy'], $state['base_cut'], $state['baseline']);
            return;
        }
        $copy['clean'] = false;
    }
    $where = isset($copy['after']) ? $wpdb->prepare('WHERE uh>UNHEX(%s)', $copy['after']) : '';
    $fields = 'uh,' . implode(',', $columns);
    $rows = $wpdb->query("INSERT INTO $dst ($fields) SELECT $fields FROM $src $where ORDER BY uh LIMIT $limit");
    if ($rows !== false) {
        $copy['rows'] += $rows;
        if ($rows === $limit) {
            $copy['after'] = $wpdb->get_var("SELECT HEX(uh) FROM $dst ORDER BY uh DESC LIMIT 1");
            if ($copy['after'] !== null) {
                return;
            }
            $rows = false;
        }
    }
    if ($load) {
        if ($rows === false || $state['baseline']['rows'] !== $copy['rows']) {
            $state['cursor'] = '';
            $state['skip_cache'] = true;
            unset($state['baseline']);
        } else {
            $state['reused_days'] = (int) round((strtotime($state['base_cut'] . ' UTC') - strtotime($state['since'] . ' UTC')) / DAY_IN_SECONDS);
        }
    } elseif ($rows !== false) {
        $state['baseline'] = array('key' => $state['base_key'], 'rows' => $copy['rows']);
    }
    unset($state['copy'], $state['base_cut'], $state['base_key']);
}
