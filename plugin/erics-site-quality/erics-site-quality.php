<?php
/**
 * Plugin Name: Site Quality by Eric Lancheres
 * Plugin URI: https://ericsitequality.com/
 * Author: Eric Lancheres
 * Author URI: https://ericsitequality.com/
 * Description: Measures how long real people stay on each page. No cookies, no visitor IDs.
 * Version: 0.23.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: erics-site-quality
 * Update URI: https://ericsitequality.com/
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ERICS_SITE_QUALITY_VERSION', '0.23.2');
define('ERICS_SITE_QUALITY_FILE', __FILE__);

require_once __DIR__ . '/inc/schema.php';
require_once __DIR__ . '/inc/record.php';
require_once __DIR__ . '/inc/manage.php';
require_once __DIR__ . '/inc/activity.php';

/**
 * How the plugin names itself on the calls it makes to other servers: its name and version. WordPress's own
 * name for such calls carries the site's address, which no other server needs.
 */
function erics_site_quality_agent()
{
    return 'SiteQuality/' . ERICS_SITE_QUALITY_VERSION;
}

function erics_site_quality_plan_ready($wpdb)
{
    if (get_option('erics_site_quality_version') === ERICS_SITE_QUALITY_VERSION) {
        return true;
    }
    $columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}esq_plan");
    return $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}esq_search LIKE 'retry_at'")
        && !array_diff(array('uh', 'pid', 'path', 'plan', 'note', 'at', 'done', 'was', 'gwas', 'captured', 'target', 'snapshot', 'due', 'outcome'), (array) $columns);
}

function erics_site_quality_install()
{
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $had = (string) get_option('erics_site_quality_version', '');
    // MariaDB can report existing integer types differently to dbDelta. Avoid rebuilding the
    // historical tables when only the new report tables and one path index are needed.
    if (in_array($had, array('0.19.0', '0.20.0', '0.21.0', '0.22.0', '0.23.0', '0.23.1', '0.23.2-beta1'), true) && ERICS_SITE_QUALITY_VERSION === '0.23.2' && erics_site_quality_plan_ready($wpdb)) {
        if (version_compare($had, '0.23.0', '<')) {
            dbDelta(erics_site_quality_coverage_schema($wpdb->prefix, $wpdb->get_charset_collate()));
        }
        if (version_compare($had, '0.22.0', '<')) {
            dbDelta(erics_site_quality_storage_schema($wpdb->prefix, $wpdb->get_charset_collate()));
        }
        if (version_compare($had, '0.21.0', '<')) {
            dbDelta(erics_site_quality_activity_schema($wpdb->prefix, $wpdb->get_charset_collate()));
        }
        if ($had === '0.19.0') {
            dbDelta(erics_site_quality_report_schema($wpdb->prefix, $wpdb->get_charset_collate()));
        }
        if (!$wpdb->get_var("SHOW INDEX FROM {$wpdb->prefix}esq_pages WHERE Key_name = 'path'")) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}esq_pages ADD KEY path (path(150))");
        }
    } else {
        dbDelta(erics_site_quality_schema($wpdb->prefix, $wpdb->get_charset_collate()));
    }
    // Pages cached before 0.5.0 send the oldest kind of message. After an update from such a version they are
    // accepted for two more days, by which time every cached page has been replaced. A new site has no such pages.
    if ($had === '' || version_compare($had, '0.5.0', '<')) {
        update_option('erics_site_quality_old_until', $had === '' ? time() : time() + 2 * DAY_IN_SECONDS, false);
    }
    // An update from a version before 0.14.0: what was kept then is brought to today's form, and the summary and
    // the site's days are worked out again from it.
    if ($had !== '' && version_compare($had, '0.14.0', '<')) {
        if (version_compare($had, '0.7.1', '<')) {
            // Time on page is read to the second from the seconds kept per time group: older tallies get theirs.
            erics_site_quality_fill_group_seconds($wpdb);
        }
        // A visit is counted when it reports its time: arrivals that never did are forgotten, and programs become
        // one number a day.
        erics_site_quality_forget_arrivals($wpdb);
        $build = get_option('erics_site_quality_build', array());
        if (is_array($build)) {
            $build['built'] = 0;
            $build['full_at'] = 0;
            $build['shown'] = '';
            $build['site_to'] = '';
            update_option('erics_site_quality_build', $build, false);
        }
    }
    // An update from a version before 0.17.11: the length of every page is counted again at the next summary, now
    // from everything stored for the page. Forgetting when each page was last changed is what asks for it.
    if ($had !== '' && version_compare($had, '0.14.0', '>=') && version_compare($had, '0.17.11', '<')) {
        $wpdb->query('UPDATE ' . erics_site_quality_pages_table($wpdb) . ' SET modified = NULL');
        $build = get_option('erics_site_quality_build', array());
        if (is_array($build)) {
            $build['built'] = 0;
            update_option('erics_site_quality_build', $build, false);
        }
    }
    // Retry a failed migration on the next admin/cron request. Do not mark a partial install current.
    $reports = $wpdb->get_col($wpdb->prepare(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME LIKE %s",
        $wpdb->esc_like($wpdb->prefix . 'esq_') . '%'
    ));
    $expected = array_map(function ($name) use ($wpdb) {
        return $wpdb->prefix . 'esq_' . $name;
    }, array('scan', 'queries', 'query_pages', 'query_totals', 'shortlist', 'competing', 'edits', 'readers', 'history', 'base', 'gsc_state', 'gsc_inbox', 'gsc_daily', 'gsc_roll'));
    if (erics_site_quality_plan_ready($wpdb) && !array_diff($expected, $reports)
        && $wpdb->get_var("SHOW INDEX FROM {$wpdb->prefix}esq_pages WHERE Key_name = 'path'")) {
        // Let the usual quota-limited worker revisit negative inspections of Unicode paths once.
        // Preserve the actual inspection and its date until Google returns a replacement.
        $queued = true;
        if ($had !== '' && version_compare($had, '0.23.1', '<')) {
            $queued = $wpdb->query("UPDATE {$wpdb->prefix}esq_search SET retry_at=UNIX_TIMESTAMP()
                WHERE idx=2 AND checked IS NOT NULL AND retry_at=0
                AND (LENGTH(path)<>CHAR_LENGTH(path) OR path REGEXP '%[C-Fc-f][0-9A-Fa-f]%[89ABab][0-9A-Fa-f]')");
        }
        if ($queued !== false) {
            update_option('erics_site_quality_version', ERICS_SITE_QUALITY_VERSION, false);
        }
    }
    if ($had === '') {
        // A new site: pages a cache saved before today do not carry the measuring script. The screen says so once,
        // and the site's owner clears the cache. The plugin never clears a site's cache itself.
        update_option('erics_site_quality_cache_note', 1, false);
        // And once, a line that recommends connecting Search Console, until it is connected or closed.
        update_option('erics_site_quality_console_note', 1, false);
    }
    if ($had === '' || get_option('erics_site_quality_mode', '') === '') {
        // A new site: find out now which entrance its pages can post to.
        update_option('erics_site_quality_mode', erics_site_quality_check() ? 'direct' : 'rest', false);
    } else {
        wp_unschedule_hook('erics_site_quality_recheck');
        // An update keeps the entrance the site already uses, so the dashboard never waits on the check: a host that
        // cannot call itself would wait out its whole limit. The check runs a minute later, in the background.
        wp_schedule_single_event(time() + 60, 'erics_site_quality_recheck');
    }
    if (!wp_next_scheduled('erics_site_quality_hourly')) {
        wp_schedule_event(time() + 300, 'hourly', 'erics_site_quality_hourly');
    }
}
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('erics_site_quality_hourly');
    wp_unschedule_hook('erics_site_quality_recheck');
    wp_unschedule_hook('erics_site_quality_google_more');
    wp_unschedule_hook('erics_site_quality_compete');
    wp_unschedule_hook('erics_site_quality_more_edits');
    wp_unschedule_hook('erics_site_quality_maintain');
    wp_unschedule_hook('erics_site_quality_updated');
});
// After an update, away from any page a person is waiting for: does the light entrance still answer?
// One check that fails proves little (the server may only be busy for a moment), so the entrance in use is given
// up only after three failed checks ten minutes apart.
add_action('erics_site_quality_recheck', function ($failed = 0) {
    if (erics_site_quality_check()) {
        update_option('erics_site_quality_mode', 'direct', false);
    } elseif ((int) $failed >= 2) {
        update_option('erics_site_quality_mode', 'rest', false);
    } else {
        wp_schedule_single_event(time() + 600, 'erics_site_quality_recheck', array((int) $failed + 1));
    }
});
register_activation_hook(__FILE__, 'erics_site_quality_install');

// A newer copy of the plugin over an older one: bring the tables up to date the first time the dashboard is opened.
add_action('admin_init', function () {
    if (get_option('erics_site_quality_version') !== ERICS_SITE_QUALITY_VERSION && current_user_can('manage_options') && !wp_doing_ajax()) {
        erics_site_quality_install();
    }
});
// An update that nobody is at the dashboard for (WordPress's automatic updates, or one from the command line):
// the tables are brought up to date by the site's next scheduled task or command, never by a visitor's request.
add_action('init', function () {
    if ((wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) && get_option('erics_site_quality_version') !== ERICS_SITE_QUALITY_VERSION) {
        erics_site_quality_install();
    }
});
// The update itself still runs the older copy, so it only asks for a scheduled task to run at once. WordPress
// names one updated plugin under 'plugin' and several under 'plugins'.
add_action('upgrader_process_complete', function ($upgrader, $done) {
    $done = is_array($done) ? $done : array();
    $plugins = array_merge((array) ($done['plugins'] ?? array()), (array) ($done['plugin'] ?? array()));
    if (($done['type'] ?? '') === 'plugin' && in_array(plugin_basename(ERICS_SITE_QUALITY_FILE), $plugins, true)) {
        wp_schedule_single_event(time(), 'erics_site_quality_updated');
    }
}, 10, 2);

/** Ask the light entrance whether it answers. True means pages can post straight to it. */
function erics_site_quality_check()
{
    $answer = wp_remote_post(plugins_url('c.php', ERICS_SITE_QUALITY_FILE), array(
        'timeout' => 8,
        'headers' => array('Content-Type' => 'text/plain'),
        'body'    => '{"v":1,"check":1}',
    ));
    return !is_wp_error($answer)
        && wp_remote_retrieve_response_code($answer) === 200
        && trim(wp_remote_retrieve_body($answer)) === 'esq-ok';
}

/** 'direct' posts to the light entrance; 'rest' posts through WordPress for hosts that block the light one. */
function erics_site_quality_mode()
{
    if (defined('ERICS_SITE_QUALITY_MODE')) {
        return ERICS_SITE_QUALITY_MODE === 'rest' ? 'rest' : 'direct';
    }
    return get_option('erics_site_quality_mode', 'direct') === 'rest' ? 'rest' : 'direct';
}

/** Where pages post to, as a path on this site. */
function erics_site_quality_endpoint()
{
    $url = erics_site_quality_mode() === 'rest' ? rest_url('esq/v1/c') : plugins_url('c.php', ERICS_SITE_QUALITY_FILE);
    $parts = wp_parse_url($url);
    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/** The page script with its comment lines and indentation removed. */
function erics_site_quality_script()
{
    static $script = null;
    if ($script === null) {
        $lines = array();
        foreach (preg_split('/\R/', (string) file_get_contents(__DIR__ . '/assets/esq.js')) as $line) {
            $line = trim($line);
            if ($line !== '' && strpos($line, '//') !== 0) {
                $lines[] = $line;
            }
        }
        $script = implode("\n", $lines);
    }
    return $script;
}

/** Pages that are measured: what visitors see, never the dashboard, feeds, previews or the site's own editors. */
function erics_site_quality_should_measure()
{
    if (is_admin() || is_feed() || is_preview() || is_customize_preview() || is_404() || is_search()) {
        return false;
    }
    if (is_user_logged_in() && current_user_can('edit_posts')) {
        return false;
    }
    return true;
}

add_action('wp_head', function () {
    if (!erics_site_quality_should_measure()) {
        return;
    }
    $config = array(
        'u' => erics_site_quality_endpoint(),
        'p' => is_singular() ? (int) get_queried_object_id() : 0,
    );
    if ($config['p']) {
        $config['sections'] = true;
    }
    // The attributes keep speed plugins from postponing the script until the first click.
    echo '<script nowprocket data-no-optimize="1" data-cfasync="false">window.__esq='
        . wp_json_encode($config) . ';' . ($config['p'] ? file_get_contents(__DIR__ . '/assets/sections.js') : '') . erics_site_quality_script() . "</script>\n";
}, 5);

add_filter('rocket_delay_js_exclusions', function ($patterns) {
    $patterns = (array) $patterns;
    $patterns[] = 'window.__esq';
    return $patterns;
});

// An invisible marker at the end of the content, so "reached the end" means the end of the writing.
add_filter('the_content', function ($content) {
    if (is_singular() && in_the_loop() && is_main_query() && !is_feed() && (erics_site_quality_should_measure() || erics_site_quality_reader_view())) {
        $content = '<span id="esq-start" aria-hidden="true" style="display:block;height:0"></span>' . $content;
        $content .= '<span id="esq-end" aria-hidden="true" style="display:block;height:0"></span>';
    }
    return $content;
}, 9999);

add_action('rest_api_init', function () {
    register_rest_route('esq/v1', '/c', array(
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => function ($request) {
            global $wpdb;
            $status = erics_site_quality_record($wpdb, substr((string) $request->get_body(), 0, 800), $_SERVER);
            $answer = new WP_REST_Response($status === 200 ? $GLOBALS['erics_site_quality_body'] : null, $status);
            $answer->header('Cache-Control', 'no-store');
            return $answer;
        },
    ));
});

if (is_admin()) {
    require_once __DIR__ . '/inc/admin.php';
}

// Updates come from the plugin's own site, named in the header above ("Update URI"): WordPress asks here when
// it looks for plugin updates, and for what "View details" shows. See inc/update.php.
add_filter('update_plugins_ericsitequality.com', function ($update, $data, $file) {
    if ($file !== plugin_basename(ERICS_SITE_QUALITY_FILE)) {
        return $update;
    }
    require_once __DIR__ . '/inc/update.php';
    return erics_site_quality_update_offer($file);
}, 10, 3);
// WordPress is about to download a zip. When it is an update of this plugin, whatever address it was given, the
// plugin fetches the zip itself and hands it over only if it carries the newest release's signature.
add_filter('upgrader_pre_download', function ($reply, $package, $upgrader = null, $extra = array()) {
    $release = get_option('erics_site_quality_release');
    $release = is_array($release) ? $release : array();
    $ours = is_array($extra) && ($extra['plugin'] ?? '') === plugin_basename(ERICS_SITE_QUALITY_FILE);
    if ($reply !== false || !is_string($package) || $package === '' || (!$ours && ($release['package'] ?? '') !== $package)) {
        return $reply;
    }
    require_once __DIR__ . '/inc/update.php';
    return erics_site_quality_update_fetch($release, $package);
}, 10, 4);
add_filter('plugins_api', function ($result, $action, $args) {
    $file = plugin_basename(ERICS_SITE_QUALITY_FILE);
    if ($action !== 'plugin_information' || !is_object($args) || ($args->slug ?? '') !== dirname($file)) {
        return $result;
    }
    require_once __DIR__ . '/inc/update.php';
    $details = erics_site_quality_update_details($file);
    return $details ? $details : $result;
}, 10, 3);

if (wp_doing_cron()) {
    require_once __DIR__ . '/inc/search.php';
}

if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/inc/pages.php';
    require_once __DIR__ . '/inc/google.php';
    require_once __DIR__ . '/inc/search.php';
    require_once __DIR__ . '/inc/cli.php';
}
