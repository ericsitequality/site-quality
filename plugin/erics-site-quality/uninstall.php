<?php
/**
 * Site Quality: deleting the plugin removes everything it stored.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_daily");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_urls");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_pages");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_sums");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_site");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_live");
delete_option('erics_site_quality_version');
delete_option('erics_site_quality_period');
delete_option('erics_site_quality_range');
delete_option('erics_site_quality_welcomed');
delete_option('erics_site_quality_cache_note');
delete_option('erics_site_quality_console_note');
delete_option('erics_site_quality_menu');
delete_option('erics_site_quality_pruned');
delete_option('erics_site_quality_fold');
delete_option('erics_site_quality_build');
delete_option('erics_site_quality_google');
delete_option('erics_site_quality_search');
delete_option('erics_site_quality_list_revision');
delete_transient('erics_site_quality_page_counts');
delete_transient('erics_site_quality_page_countsg');
delete_transient('erics_site_quality_analytics_pause');
delete_transient('erics_site_quality_backfill_checks');
foreach (array('state', 'inbox', 'daily', 'roll') as $suffix) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_gsc_{$suffix}");
}
delete_option('erics_site_quality_networks');
delete_option('erics_site_quality_old_until');
delete_option('erics_site_quality_release');
delete_option('erics_site_quality_new');
foreach (array('dc4.bin', 'dc6.bin', 'cr4.bin', 'cr6.bin', 'px4.bin', 'px6.bin') as $esq_file) {
    @unlink(WP_CONTENT_DIR . '/uploads/erics-site-quality/' . $esq_file);
}
@rmdir(WP_CONTENT_DIR . '/uploads/erics-site-quality');
delete_option('erics_site_quality_inspected');
delete_transient('erics_site_quality_inspect_pause');
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_search");
wp_clear_scheduled_hook('erics_site_quality_hourly');
wp_unschedule_hook('erics_site_quality_recheck');
wp_unschedule_hook('erics_site_quality_google_more');
wp_unschedule_hook('erics_site_quality_updated');
// The folder on the server's own disk where messages wait (see erics_site_quality_spool_path in inc/record.php):
// what is in it goes too, with the copy of the key that signs the collector's notes.
$esq_wait = rtrim((string) sys_get_temp_dir(), '/\\') . '/esq-' . md5(__DIR__ . '/inc');
if (@is_dir($esq_wait) && !@is_link($esq_wait) && (!function_exists('posix_geteuid') || @fileowner($esq_wait) === posix_geteuid())) {
    foreach ((array) glob($esq_wait . '/*') as $esq_file) {
        if (@is_file($esq_file) && !@is_link($esq_file)) {
            @unlink($esq_file);
        }
    }
    @rmdir($esq_wait);
}
delete_option('erics_site_quality_mode');
delete_option('erics_site_quality_key');
delete_option('erics_site_quality_cleared');
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_out");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_plan");
delete_option('erics_site_quality_out');
delete_option('erics_site_quality_levels');
// What "Manage page" noted on pages: the redirects end and this plugin's own noindex tag goes. Pages set to
// draft stay drafts, and a noindex set through an SEO plugin's switch stays with that plugin.
delete_option('erics_site_quality_moved');
delete_post_meta_by_key('_esq_path');
delete_post_meta_by_key('_esq_to');
delete_post_meta_by_key('_esq_noindex');

wp_unschedule_hook('erics_site_quality_compete');
wp_unschedule_hook('erics_site_quality_more_edits');
wp_unschedule_hook('erics_site_quality_maintain');
foreach (array('storage', 'late', 'restore') as $name) {
    delete_option('erics_site_quality_' . $name);
}
foreach (array('scan', 'queries', 'query_pages', 'query_totals', 'shortlist', 'competing', 'edits', 'readers', 'history', 'base') as $name) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}esq_{$name}");
}
