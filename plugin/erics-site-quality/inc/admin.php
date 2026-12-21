<?php
/**
 * Site Quality: the URL browser screen in the dashboard.
 *
 * The page is an empty frame; assets/browser.js draws it and asks this file for its data.
 * Only people who can manage the site's settings can open it.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/browse.php';
require_once __DIR__ . '/google.php';
require_once __DIR__ . '/search.php';
require_once __DIR__ . '/timeline.php';

const ERICS_SITE_QUALITY_SCREEN = 'erics-site-quality';

/** Where the entry sits in WordPress's menu: 'top' (as installed) or 'tools', chosen in Settings. */
function erics_site_quality_menu_place()
{
    return get_option('erics_site_quality_menu') === 'tools' ? 'tools' : 'top';
}

/**
 * True while the one-time line that recommends connecting Search Console is to be shown: a new install, not yet
 * connected, the line not yet closed. Once the site is connected the line is done with for good.
 */
function erics_site_quality_console_note(array $google)
{
    if (!get_option('erics_site_quality_console_note')) {
        return false;
    }
    if (!empty($google['connected'])) {
        delete_option('erics_site_quality_console_note');
        return false;
    }
    return !empty($google['offered']);
}

add_action('admin_menu', function () {
    // The plugin is "Site Quality by Eric Lancheres"; the menu and the browser tab say "Site Quality".
    add_menu_page(
        'Site Quality',
        'Site Quality',
        'manage_options',
        ERICS_SITE_QUALITY_SCREEN,
        function () {
            echo '<div id="esq"></div>';
        },
        'dashicons-chart-bar',
        3
    );
    // "Under Tools": the entry is listed there instead. The screen itself keeps its address, so the way back from
    // Google's sign-in, and any bookmark, stay good wherever the entry sits.
    if (erics_site_quality_menu_place() === 'tools') {
        remove_menu_page(ERICS_SITE_QUALITY_SCREEN);
        add_submenu_page('tools.php', 'Site Quality', 'Site Quality', 'manage_options', 'admin.php?page=' . ERICS_SITE_QUALITY_SCREEN);
    }
});

// Listed under Tools: on the screen, Tools is the open group and this its marked entry, and the browser tab still
// says "Site Quality" (WordPress finds a screen's name in the menu, where this one no longer is under its own slug).
add_action('load-toplevel_page_' . ERICS_SITE_QUALITY_SCREEN, function () {
    if (erics_site_quality_menu_place() !== 'tools') {
        return;
    }
    $GLOBALS['title'] = 'Site Quality';
    add_filter('parent_file', function () {
        return 'tools.php';
    });
    add_filter('submenu_file', function () {
        return 'admin.php?page=' . ERICS_SITE_QUALITY_SCREEN;
    });
});

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_' . ERICS_SITE_QUALITY_SCREEN) {
        return;
    }
    $dir = dirname(__DIR__);
    $url = plugins_url('assets/', ERICS_SITE_QUALITY_FILE);
    wp_enqueue_style('erics-site-quality', $url . 'browser.css', array(), (string) filemtime($dir . '/assets/browser.css'));
    if (isset($_GET['view']) && in_array($_GET['view'], array('competing', 'updates'), true)) {
        $script = $_GET['view'] === 'updates' ? 'updates.js' : 'competing.js';
        $handle = 'erics-site-quality-' . $_GET['view'];
        // Render independently. Even the initial document must not fetch the full address book.
        wp_enqueue_script($handle, $url . $script, array(), (string) filemtime($dir . '/assets/' . $script), true);
        wp_add_inline_script($handle, 'window.__esqAdmin=' . wp_json_encode(array(
            'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('erics_site_quality'),
            'origin' => erics_site_quality_origin(), 'back' => erics_site_quality_screen_url(),
        ), JSON_HEX_TAG) . ';', 'before');
        return;
    }
    wp_enqueue_script('erics-site-quality-list', $url . 'list.js', array(), (string) filemtime($dir . '/assets/list.js'), true);
    wp_enqueue_script('erics-site-quality', $url . 'browser.js', array('erics-site-quality-list'), (string) filemtime($dir . '/assets/browser.js'), true);
    global $wpdb;
    // Up to 2,000 addresses travel with the screen itself, so it opens with its list already there.
    $few = !erics_site_quality_paged($wpdb);
    wp_add_inline_script('erics-site-quality', 'window.__esqAdmin=' . wp_json_encode(array(
        'updates' => add_query_arg('view', 'updates', erics_site_quality_screen_url()),
        'competing' => add_query_arg('view', 'competing', erics_site_quality_screen_url()),
        'ajax'    => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('erics_site_quality'),
        'site'    => trailingslashit(home_url()),
        'origin'  => erics_site_quality_origin(),
        // Where the two On-Page.ai lines of a row's menu lead (a local copy can name another address).
        'onpage'  => defined('ERICS_SITE_QUALITY_ONPAGE') ? ERICS_SITE_QUALITY_ONPAGE : 'https://on-page.ai',
        // Where a post is edited; the screen adds the post's number.
        'edit'    => current_user_can('edit_others_posts') ? admin_url('post.php?action=edit&post=') : '',
        // A summary for the chosen period exists and can be shown before it is brought up to date.
        'ready'   => (string) (erics_site_quality_build_state()['shown'] ?? '') === erics_site_quality_span()['key'],
        'period'  => erics_site_quality_period(),
        'periods' => erics_site_quality_periods(),
        // A range of the person's own choosing, first and last day, when one is chosen; and how far back one may begin.
        'range'   => erics_site_quality_span()['custom'] ? array(erics_site_quality_span()['from'], erics_site_quality_span()['to']) : null,
        'span'    => erics_site_quality_span()['key'],
        'reach'   => ERICS_SITE_QUALITY_RANGE_DAYS,
        // The one-time panel that says what is ready on the first day has not been closed yet.
        'hello'   => !get_option('erics_site_quality_welcomed'),
        // A new install whose owner has not yet closed the line about clearing the page cache.
        'cache'   => (bool) get_option('erics_site_quality_cache_note'),
        // The same, for the line that recommends connecting Search Console.
        'console' => erics_site_quality_console_note(erics_site_quality_google_status()),
        'menu'    => erics_site_quality_menu_place(),
        'storageWarning' => erics_site_quality_storage_warning(),
        'google'  => erics_site_quality_google_status() + array('note' => (string) get_transient('erics_site_quality_connect_note_' . get_current_user_id())),
        'paged'   => !$few,
        'data'    => $few ? erics_site_quality_data($wpdb) : null,
        // Where the pane asks for one address over time: the light entrance when the host allows it.
        'fast'    => erics_site_quality_mode() === 'direct'
            ? array('url' => (string) wp_parse_url(plugins_url('t.php', ERICS_SITE_QUALITY_FILE), PHP_URL_PATH), 'pass' => erics_site_quality_pass())
            : null,
    )) . ';', 'before');
    delete_transient('erics_site_quality_connect_note_' . get_current_user_id());
});

// Back from Google's sign-in: the connection service posts the locked keys to this screen. Store them,
// then load the screen afresh so a reload cannot post them again.
add_action('admin_init', function () {
    if (($_GET['page'] ?? '') !== ERICS_SITE_QUALITY_SCREEN || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['esq_state'])) {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }
    $problem = erics_site_quality_google_finish(wp_unslash($_POST));
    set_transient('erics_site_quality_connect_note_' . get_current_user_id(), $problem === '' ? 'connected' : $problem, 5 * MINUTE_IN_SECONDS);
    wp_safe_redirect(erics_site_quality_screen_url());
    exit;
});

// The browser needs the width: on this screen the dashboard's own menu is folded to its icons.
add_filter('admin_body_class', function ($classes) {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && $screen->id === 'toplevel_page_' . ERICS_SITE_QUALITY_SCREEN && strpos($classes, 'folded') === false) {
        $classes .= ' folded';
    }
    return $classes;
});

// Other plugins' notices have no place inside the browser.
add_action('in_admin_header', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && $screen->id === 'toplevel_page_' . ERICS_SITE_QUALITY_SCREEN) {
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
    }
}, 1000);

add_action('wp_ajax_erics_site_quality', function () {
    global $wpdb;
    if (!current_user_can('manage_options') || !check_ajax_referer('erics_site_quality', 'nonce', false)) {
        wp_send_json(array('error' => 'denied'), 403);
    }
    $in = wp_unslash($_REQUEST);
    $text = function ($key) use ($in) {
        return isset($in[$key]) && is_scalar($in[$key]) ? substr((string) $in[$key], 0, 600) : '';
    };
    switch ($text('do')) {
        case 'storage':
            wp_send_json(erics_site_quality_storage_info($wpdb));
            break;
        case 'edit_history':
            wp_send_json(erics_site_quality_edit_history($wpdb, (int) $text('pid')));
            break;
        case 'updates':
            wp_send_json(erics_site_quality_edit_list($wpdb, (int) $text('offset')));
            break;
        case 'readers':
            wp_send_json(erics_site_quality_reader_report($wpdb, (int) $text('pid'), $text('layout')));
            break;
        case 'compete_start':
        case 'compete_clear':
        case 'compete_list':
        case 'compete_detail':
        case 'compete_merge':
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                wp_send_json(array('error' => 'Use POST.'), 405);
            }
            wp_send_json(erics_site_quality_compete_request($text));
            break;
        case 'refresh':
            if ($text('from') !== '' && $text('to') !== '') {
                // A range of the person's own choosing. One that cannot be (it ends after today, begins before the
                // days that are kept, or is not two days at all) changes nothing.
                $range = erics_site_quality_span($text('from') . ':' . $text('to'));
                if ($range['custom']) {
                    update_option('erics_site_quality_range', $range['key'], false);
                }
            } elseif ($text('period') !== '') {
                $days = (int) $text('period');
                if (in_array($days, erics_site_quality_periods(), true)) {
                    update_option('erics_site_quality_period', $days, false);
                    delete_option('erics_site_quality_range');
                }
            }
            $state = erics_site_quality_refresh(6, $text('force') === '1', true);
            $span = erics_site_quality_span();
            wp_send_json(array(
                'paged'  => erics_site_quality_paged($wpdb),
                'done'   => ($state['phase'] ?? '') === 'done' && !erics_site_quality_is_stale($state),
                'share'  => round((float) $state['share'], 3),
                // A summary for these days is already there and can be shown while a newer one is made.
                'ready'  => (string) ($state['shown'] ?? '') === $span['key'],
                'period' => erics_site_quality_period(),
                'range'  => $span['custom'] ? array($span['from'], $span['to']) : null,
                'span'   => $span['key'],
                'num'    => (int) ($state['num'] ?? 0),
            ));
            break;
        case 'page':
            $query = isset($in['query']) && is_string($in['query']) && strlen($in['query']) <= 16384 ? json_decode($in['query'], true) : null;
            if (!is_array($query)) {
                wp_send_json(array('error' => 'invalid_query'), 400);
            }
            $page = erics_site_quality_page($wpdb, $query);
            wp_send_json($page, isset($page['error']) ? 500 : 200);
            break;
        case 'data':
            erics_site_quality_data_send($wpdb);
            exit;
        case 'titles':
            erics_site_quality_titles_send($wpdb);
            exit;
        case 'timeline':
            wp_send_json(erics_site_quality_timeline($wpdb, (int) $text('pid'), $text('path'), $text('period')));
            break;
        case 'live':
            wp_send_json(erics_site_quality_live($wpdb, (int) $text('since'), $text('period')));
            break;
        case 'welcomed':
            update_option('erics_site_quality_welcomed', 1, false);
            wp_send_json(array('ok' => true));
            break;
        case 'cache_told':
            delete_option('erics_site_quality_cache_note');
            wp_send_json(array('ok' => true));
            break;
        case 'console_told':
            delete_option('erics_site_quality_console_note');
            wp_send_json(array('ok' => true));
            break;
        case 'menu':
            // Settings, "Menu position". The screen loads again after it, so the menu is drawn where it now is.
            if ($text('place') === 'tools') {
                update_option('erics_site_quality_menu', 'tools', false);
            } else {
                delete_option('erics_site_quality_menu');
            }
            wp_send_json(array('ok' => true, 'place' => erics_site_quality_menu_place()));
            break;
        case 'recheck_index':
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !ctype_digit($text('pid'))) {
                wp_send_json(array('error' => 'page'), 400);
            }
            require_once __DIR__ . '/recheck.php';
            wp_send_json(erics_site_quality_recheck_index((int) $text('pid'), $text('path')));
            break;
        case 'google_work':
            $work = erics_site_quality_search_work(8);
            $status = erics_site_quality_google_status();
            wp_send_json($work + array_intersect_key($status, array_flip(array(
                'paused', 'daily', 'reported', 'limited', 'yearLimited', 'days', 'start', 'end', 'none',
            ))));
            break;
        case 'connect':
            wp_send_json(array('url' => erics_site_quality_google_start()));
            break;
        case 'disconnect':
            erics_site_quality_google_disconnect();
            wp_send_json(erics_site_quality_google_status());
            break;
        case 'exclude':
            // Right-click on rows, "Exclude" or "Include": the pages as [post, address], at most 5,000 a call.
            $items = isset($in['items']) && is_string($in['items']) ? json_decode($in['items'], true) : null;
            if (!is_array($items) || count($items) > 5000) {
                wp_send_json(array('error' => 'items'), 400);
            }
            wp_send_json(array('ok' => true, 'n' => erics_site_quality_exclude($wpdb, $items, $text('on') === '1')));
            break;
        case 'plan':
            // Right-click on rows, "Plan" and the lines of a page that has one: the pages as [post, address], at
            // most 5,000 a call.
            $items = isset($in['items']) && is_string($in['items']) ? json_decode($in['items'], true) : null;
            if (!is_array($items) || count($items) > 5000 || !in_array($text('what'), array('set', 'note', 'done', 'undone', 'clear'), true)) {
                wp_send_json(array('error' => 'items'), 400);
            }
            $saved = erics_site_quality_plan($wpdb, $items, $text('what'), $text('value'));
            if ($saved === false) {
                wp_send_json(array('error' => 'plan_write'), 500);
            }
            wp_send_json(array('ok' => $saved > 0, 'n' => $saved));
            break;
        case 'manage':
            // Right-click on rows, "Manage page": set to draft, publish again, noindex, redirect and its removal. The posts by
            // number, 50 a call. The answer carries the pages changed here as they now stand, and the pages that carry noindex from the SEO plugin itself.
            $ids = isset($in['ids']) && is_string($in['ids']) ? json_decode($in['ids'], true) : null;
            if (!is_array($ids) || count($ids) > 50 || !in_array($text('act'), array('draft', 'publish', 'noindex', 'index', 'redirect', 'unredirect'), true)) {
                wp_send_json(array('error' => 'ids'), 400);
            }
            wp_send_json(array('ok' => true) + erics_site_quality_manage($wpdb, $text('act'), $ids, (int) $text('to')) + array('changed' => erics_site_quality_changed($wpdb), 'noindex' => erics_site_quality_noindex_elsewhere($wpdb, erics_site_quality_noindex_kind())));
            break;
        case 'clear':
        case 'reset':
            // Asked for in Settings, after the person ticked "I understand" in the box that warns them.
            if ($text('sure') !== '1') {
                wp_send_json(array('error' => 'unsure'), 400);
            }
            if ($text('do') === 'reset') {
                erics_site_quality_reset($wpdb);
            } else {
                erics_site_quality_clear($wpdb);
            }
            wp_send_json(array('ok' => true));
            break;
    }
    wp_send_json(array('error' => 'unknown'), 400);
});
