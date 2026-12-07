<?php
/**
 * Site Quality, light entrance for the dashboard screen: one address over time, and the live sign of visits.
 *
 * WordPress is loaded in short mode (database only, no plugins, no theme) so the answer comes back at once.
 * Only a request that carries a pass made for the dashboard screen is answered. It reads; it never writes.
 */

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(204);
    exit;
}

$erics_site_quality_dir = __DIR__;
$erics_site_quality_load = '';
for ($erics_site_quality_i = 0; $erics_site_quality_i < 6; $erics_site_quality_i++) {
    $erics_site_quality_dir = dirname($erics_site_quality_dir);
    if (is_file($erics_site_quality_dir . '/wp-load.php')) {
        $erics_site_quality_load = $erics_site_quality_dir . '/wp-load.php';
        break;
    }
}
if ($erics_site_quality_load === '') {
    http_response_code(204);
    exit;
}

define('SHORTINIT', true);
require $erics_site_quality_load;
require __DIR__ . '/inc/timeline.php';

$erics_site_quality_in = array();
foreach (array('k', 'pid', 'path', 'period', 'live', 'since') as $erics_site_quality_name) {
    $erics_site_quality_value = $_POST[$erics_site_quality_name] ?? '';
    $erics_site_quality_in[$erics_site_quality_name] = is_scalar($erics_site_quality_value) ? substr((string) $erics_site_quality_value, 0, 600) : '';
}
if (!erics_site_quality_pass_ok($erics_site_quality_in['k'])) {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
if ($erics_site_quality_in['live'] !== '') {
    echo json_encode(erics_site_quality_live($GLOBALS['wpdb'], (int) $erics_site_quality_in['since'], $erics_site_quality_in['period']));
    exit;
}
echo json_encode(erics_site_quality_timeline(
    $GLOBALS['wpdb'],
    (int) $erics_site_quality_in['pid'],
    $erics_site_quality_in['path'],
    $erics_site_quality_in['period']
));
