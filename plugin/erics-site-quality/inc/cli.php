<?php
/**
 * Site Quality: the numbers read on the command line.
 *
 *   wp erics-site-quality check
 *   wp erics-site-quality days  [--days=14]
 *   wp erics-site-quality pages [--days=28] [--limit=40] [--with-unknown]
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/stats.php';

class Erics_Site_Quality_CLI
{
    /** Says how pages reach the collector and whether the light entrance answers. */
    public function check()
    {
        $direct = erics_site_quality_check();
        WP_CLI::line('light entrance answers: ' . ($direct ? 'yes' : 'no'));
        WP_CLI::line('pages post to: ' . erics_site_quality_endpoint());
        if ($direct && erics_site_quality_mode() === 'rest' && !defined('ERICS_SITE_QUALITY_MODE')) {
            update_option('erics_site_quality_mode', 'direct', false);
            WP_CLI::line('switched to the light entrance');
        }
    }

    /** Visits per day by kind of visitor. */
    public function days($args, $assoc)
    {
        global $wpdb;
        list($daily) = erics_site_quality_tables($wpdb);
        $since = gmdate('Y-m-d', time() - 86400 * max(1, (int) ($assoc['days'] ?? 14)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT day,
                    SUM(IF(bin = 1, n, 0)) AS humans,
                    SUM(IF(bin = 2, n, 0)) AS unknown,
                    SUM(IF(bin = 3, n, 0)) AS bots,
                    SUM(IF(bin IN (1, 2) AND src = 1, n, 0)) AS google
             FROM {$daily} WHERE day >= %s GROUP BY day ORDER BY day",
            $since
        ), ARRAY_A);
        WP_CLI\Utils\format_items('table', (array) $rows, array('day', 'humans', 'unknown', 'bots', 'google'));
    }

    /** Pages with their figures, most visits first. */
    public function pages($args, $assoc)
    {
        global $wpdb;
        $kinds = isset($assoc['with-unknown']) ? array(1, 2) : array(1);
        $rows = erics_site_quality_pages($wpdb, (int) ($assoc['days'] ?? 28), $kinds);
        $rows = array_slice($rows, 0, max(1, (int) ($assoc['limit'] ?? 40)));
        $table = array();
        foreach ($rows as $row) {
            $table[] = array(
                'path'        => $row['path'],
                'visits'      => $row['visits'],
                'google'      => $row['google'],
                'time'        => erics_site_quality_clock($row['median']),
                'quick exits' => $row['quick'] === null ? '' : round($row['quick'] * 100) . '%',
                'reached end' => $row['end'] === null ? '' : round($row['end'] * 100) . '%',
                'unknown'     => $row['unknown'],
                'bots'        => $row['bots'],
            );
        }
        WP_CLI\Utils\format_items(
            'table',
            $table,
            array('path', 'visits', 'google', 'time', 'quick exits', 'reached end', 'unknown', 'bots')
        );
    }
}

/**
 * Fetches from Google now instead of waiting for the hourly task: clicks and impressions, then index checks
 * for up to --seconds (default 60). Then brings the summary up to date.
 *
 *   wp erics-site-quality-google [--seconds=60]
 */
WP_CLI::add_command('erics-site-quality-google', function ($args, $assoc) {
    global $wpdb;
    if (!erics_site_quality_google()) {
        WP_CLI::error('Search Console is not connected.');
    }
    $days = erics_site_quality_span()['key'];
    $got = erics_site_quality_search_fetch($days);
    if (is_wp_error($got)) {
        WP_CLI::error('Clicks and impressions: ' . $got->get_error_message());
    }
    $state = erics_site_quality_search_state();
    WP_CLI::line("clicks and impressions: {$got} pages, {$state['start']} to {$state['end']}");
    $year = erics_site_quality_search_fetch_year();
    if (is_wp_error($year)) {
        WP_CLI::error('The last 12 months: ' . $year->get_error_message());
    }
    $state = erics_site_quality_search_state();
    WP_CLI::line("the last 12 months: {$year} pages, {$state['year_from']} to {$state['year_to']}");
    $left = erics_site_quality_inspect_some((int) ($assoc['seconds'] ?? 60));
    $table = erics_site_quality_search_table($wpdb);
    WP_CLI::line('index checks done: ' . $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE checked IS NOT NULL") . ", still waiting: {$left}, left for today: " . erics_site_quality_inspect_budget());
    do {
        $build = erics_site_quality_refresh(20, !isset($build));
    } while (($build['phase'] ?? '') !== 'done');
    WP_CLI::success('Summary rebuilt.');
});

WP_CLI::add_command('erics-site-quality', 'Erics_Site_Quality_CLI');
