<?php
/**
 * Times the summary build and the screen's questions on the local test copy.
 *   bash .local/wp.sh eval-file tests/scale.php
 */
global $wpdb;
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/browse.php';

$start = microtime(true);
$calls = 0;
$peak = 0;
do {
    $t = microtime(true);
    $state = erics_site_quality_refresh(6, $calls === 0);
    $calls++;
    $peak = max($peak, microtime(true) - $t);
} while (($state['phase'] ?? '') !== 'done' && $calls < 400);
printf("build: %s in %.1f s over %d calls, longest call %.1f s, memory peak %d MB\n", $state['phase'], microtime(true) - $start, $calls, $peak, memory_get_peak_usage(true) / 1048576);

$time = function ($label, $fn) {
    $t = microtime(true);
    $out = $fn();
    printf("%-46s %6.0f ms   %s\n", $label, 1000 * (microtime(true) - $t), $out);
};
// One address over time, as the bottom pane asks for it: the busiest page of the site.
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/timeline.php';
$busy = $wpdb->get_row("SELECT pid, path FROM {$wpdb->prefix}esq_pages ORDER BY visits DESC LIMIT 1");
$time('one address over time', function () use ($wpdb, $busy) {
    $line = erics_site_quality_timeline($wpdb, (int) $busy->pid, (string) $busy->path, 28);
    return count($line['all']['v']) . ' steps of ' . $line['all']['step'] . ' day(s), ' . $line['all']['now'][0] . ' visits in the period';
});
$time('the whole site over time, from the kept days', function () use ($wpdb) {
    $site = erics_site_quality_site_series($wpdb, 28);
    return count($site['all']['v']) . ' steps, ' . $site['all']['now'][0] . ' visits in the period';
});
// The screen takes the whole summary in one answer and does the rest itself (timed in tests/list.test.mjs).
$json = '';
$time('the whole summary, sent a part at a time', function () use ($wpdb, &$json) {
    ob_start();
    erics_site_quality_data_send($wpdb);
    $json = ob_get_clean();
    return sprintf('%.1f MB', strlen($json) / 1048576);
});
printf("squeezed for the trip: %.1f MB, memory peak %d MB\n", strlen(gzencode($json, 6)) / 1048576, memory_get_peak_usage(true) / 1048576);

$t = microtime(true);
$state = erics_site_quality_refresh(60, true);
printf("second build (nothing changed): %.1f s\n", microtime(true) - $t);
