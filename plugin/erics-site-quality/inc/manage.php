<?php
/**
 * Site Quality: changing a page from the list (right-click, "Manage page").
 *
 * Three things, each on its own and each undone from the same menu, and nothing is ever deleted:
 *   - set a page to draft, and publish it again;
 *   - add noindex to a page, and remove it (also one that the SEO plugin's own switch already carried);
 *   - redirect a page to another page, and remove the redirect. The page itself is left as it is in WordPress:
 *     a redirect never changes its status. The redirect belongs to that page and ends only when it is
 *     removed here. There is no list of redirects of any other kind.
 *
 * What is kept, all of it on the page itself:
 *   _esq_path     the address the page had when it was set to draft here
 *   _esq_to       the post its address leads to, when it redirects (published or not)
 *   _esq_noindex  how noindex was added here: through the SEO plugin's own switch ("yoast", "rankmath",
 *                 "seopress"), or by this plugin's own tag ("own") when the site has none of them
 * and one option, erics_site_quality_moved: address => page, for the pages that redirect, so that a visit to
 * an address the site does not have costs no query when nothing redirects.
 *
 * This file is loaded on every request, for the redirect and the tag, so it does no work until one is needed.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** An address as the redirects are looked up by: no trailing slash, lower case, decoded. */
function erics_site_quality_address_key($path)
{
    $path = strtolower(rawurldecode((string) $path));
    $path = rtrim($path, '/');
    return $path === '' ? '/' : $path;
}

/** The address of a post within the site, with its query when the site has plain addresses ("/?p=12"). */
function erics_site_quality_post_path($id)
{
    $parts = (array) wp_parse_url((string) get_permalink($id));
    return ($parts['path'] ?? '/') . (empty($parts['query']) ? '' : '?' . $parts['query']);
}

/** Which switch says "noindex" on this site: the SEO plugin's own where there is one, else this plugin's tag. */
function erics_site_quality_noindex_kind()
{
    if (defined('WPSEO_VERSION')) {
        return 'yoast';
    }
    if (defined('RANK_MATH_VERSION')) {
        return 'rankmath';
    }
    if (defined('SEOPRESS_VERSION')) {
        return 'seopress';
    }
    return 'own';
}

/** Whether a page carries noindex by the switch of that kind. */
function erics_site_quality_noindex_is($id, $kind)
{
    switch ($kind) {
        case 'yoast':
            return (string) get_post_meta($id, '_yoast_wpseo_meta-robots-noindex', true) === '1';
        case 'rankmath':
            return in_array('noindex', (array) get_post_meta($id, 'rank_math_robots', true), true);
        case 'seopress':
            return (string) get_post_meta($id, '_seopress_robots_index', true) === 'yes';
    }
    return (string) get_post_meta($id, '_esq_noindex', true) === 'own';
}

/**
 * Adds noindex to a page or removes it. With an SEO plugin its own switch is set, so that plugin and this one
 * never say two things; removing puts the page back on the site's default. The page's cached copy is dropped.
 */
function erics_site_quality_noindex_set($id, $on, $kind)
{
    switch ($kind) {
        case 'yoast':
            if ($on) {
                update_post_meta($id, '_yoast_wpseo_meta-robots-noindex', '1');
            } else {
                delete_post_meta($id, '_yoast_wpseo_meta-robots-noindex');
            }
            break;
        case 'rankmath':
            $robots = array_values(array_diff(array_filter((array) get_post_meta($id, 'rank_math_robots', true)), array('noindex', 'index')));
            if ($on) {
                $robots[] = 'noindex';
                update_post_meta($id, 'rank_math_robots', $robots);
            } elseif ($robots) {
                $robots[] = 'index';
                update_post_meta($id, 'rank_math_robots', $robots);
            } else {
                delete_post_meta($id, 'rank_math_robots');
            }
            break;
        case 'seopress':
            if ($on) {
                update_post_meta($id, '_seopress_robots_index', 'yes');
            } else {
                delete_post_meta($id, '_seopress_robots_index');
            }
            break;
    }
    if ($on) {
        update_post_meta($id, '_esq_noindex', $kind);
    } else {
        delete_post_meta($id, '_esq_noindex');
    }
    clean_post_cache($id);
}

/**
 * The published pages that carry noindex through the SEO plugin's own switch and were not given it here, by
 * post: "Remove noindex" is offered for them too. None on a site without one of those plugins: there the only
 * tag this plugin knows of is its own.
 */
function erics_site_quality_noindex_elsewhere($wpdb, $kind, $ids = null)
{
    $scope = $ids === null ? '' : ' AND m.post_id IN (' . implode(',', array_map('intval', $ids ?: array(0))) . ')';
    $switches = array(
        'yoast'    => array('_yoast_wpseo_meta-robots-noindex', "m.meta_value = '1'"),
        'rankmath' => array('rank_math_robots', "m.meta_value LIKE '%%\"noindex\"%%'"),
        'seopress' => array('_seopress_robots_index', "m.meta_value = 'yes'"),
    );
    if (!isset($switches[$kind])) {
        return array();
    }
    list($key, $says) = $switches[$kind];
    return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
         WHERE m.meta_key = %s AND {$says} AND p.post_status = 'publish' {$scope}
           AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} n WHERE n.post_id = m.post_id AND n.meta_key = '_esq_noindex')
         ORDER BY m.post_id ASC LIMIT 30000",
        $key
    )));
}

/** The pages that redirect: address (see erics_site_quality_address_key) => page. */
function erics_site_quality_moved()
{
    $moved = get_option('erics_site_quality_moved');
    return is_array($moved) ? $moved : array();
}

/** Notes that a page redirects ($to over 0) or no longer does, in the page's own note and in the list of addresses. */
function erics_site_quality_moved_set($id, $to)
{
    $moved = erics_site_quality_moved();
    foreach (array_keys($moved, $id) as $key) {
        unset($moved[$key]);
    }
    // The address that leads on: the one the page had when it was set to draft here, else the one it has now.
    $path = (string) get_post_meta($id, '_esq_path', true);
    if ($path === '' && get_post_status($id) === 'publish') {
        $path = erics_site_quality_post_path($id);
    }
    if ($to > 0 && $path !== '' && strpos($path, '?') === false) {
        update_post_meta($id, '_esq_to', (int) $to);
        $moved[erics_site_quality_address_key($path)] = (int) $id;
    } else {
        delete_post_meta($id, '_esq_to');
    }
    update_option('erics_site_quality_moved', $moved, true);
}

/**
 * Where a page's address leads: the address of the page it points to that people reach, which is a published
 * page with no redirect of its own. A page it points to that is offline or redirects in turn is followed, five
 * steps at most. When the way ends at nothing online, it leads to the last published page on the way (whose own
 * redirect leads nowhere, so it shows). '' when it leads nowhere that is online, or round in a circle.
 */
function erics_site_quality_redirect_url($id)
{
    $seen = array();
    $last = '';
    for ($step = 0; $step < 5; $step++) {
        $seen[$id] = true;
        $to = (int) get_post_meta($id, '_esq_to', true);
        if ($to > 0 && !empty($seen[$to])) {
            return '';
        }
        $target = $to > 0 ? get_post($to) : null;
        if (!$target) {
            return $last;
        }
        if ($target->post_status === 'publish' && is_post_type_viewable($target->post_type)) {
            $last = (string) get_permalink($target);
            if ((int) get_post_meta($to, '_esq_to', true) <= 0) {
                return $last;
            }
        }
        $id = $to;
    }
    return $last;
}

/**
 * The pages whose address leads to another page right now. A redirect whose end is not online leads nowhere,
 * so its page is not one of them: it shows as any other page until the page it points to is back.
 */
function erics_site_quality_redirected()
{
    $ids = array();
    foreach (array_unique(array_map('intval', erics_site_quality_moved())) as $id) {
        if (erics_site_quality_redirect_url($id) !== '') {
            $ids[] = $id;
        }
    }
    return $ids;
}

/** Whether the page is the site's front page or the page that lists its posts: those stay online. */
function erics_site_quality_is_fixed_page($id)
{
    return get_option('show_on_front') === 'page' && in_array((int) $id, array((int) get_option('page_on_front'), (int) get_option('page_for_posts')), true);
}

// Protect the baseline before WordPress or another plugin can remove the source row.
function erics_site_quality_before_action($wpdb, $id)
{
    require_once __DIR__ . '/plan.php';
    $key = "UNHEX('" . md5('p:' . (int) $id) . "')";
    return erics_site_quality_plan_ready($wpdb) && erics_site_quality_capture_plan($wpdb, "({$key})", time());
}

/**
 * Does one thing to one page. True when the page is now as asked.
 *
 * $act  draft, publish, noindex, index, redirect ($to is the page its address will lead to), or unredirect
 */
function erics_site_quality_manage_one($wpdb, $act, $id, $to)
{
    $post = get_post($id);
    if (!$post || !current_user_can('edit_post', $id)) {
        return false;
    }
    $ours = (string) get_post_meta($id, '_esq_path', true) !== '';
    switch ($act) {
        case 'noindex':
            if ($post->post_status !== 'publish') {
                return false;
            }
            erics_site_quality_noindex_set($id, true, erics_site_quality_noindex_kind());
            return true;
        case 'index':
            // The noindex given here, or the one the SEO plugin's own switch already carried.
            $kind = (string) get_post_meta($id, '_esq_noindex', true);
            if ($kind === '') {
                $kind = erics_site_quality_noindex_kind();
                if ($kind === 'own' || !erics_site_quality_noindex_is($id, $kind)) {
                    return false;
                }
            }
            erics_site_quality_noindex_set($id, false, $kind);
            return true;
        case 'publish':
            // Only a page that was set to draft here. Our note of it goes when it is published (see below); a
            // redirect it has stays.
            if (!$ours || !current_user_can('publish_post', $id)) {
                return false;
            }
            if ($post->post_status === 'trash' && !wp_untrash_post($id)) {
                return false;
            }
            return !is_wp_error(wp_update_post(array('ID' => $id, 'post_status' => 'publish'), true));
        case 'draft':
            if (!current_user_can('publish_post', $id) || erics_site_quality_is_fixed_page($id)) {
                return false;
            }
            if ($post->post_status === 'publish') {
                $path = erics_site_quality_post_path($id);
                if (!erics_site_quality_before_action($wpdb, $id) || is_wp_error(wp_update_post(array('ID' => $id, 'post_status' => 'draft'), true))) {
                    return false;
                }
                update_post_meta($id, '_esq_path', wp_slash($path));
                // The page is no longer one of the site's published pages: it leaves the summary now, as it
                // would at the next build.
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}esq_pages WHERE pid = %d", $id));
            } elseif (!$ours) {
                return false;
            }
            return true;
        case 'redirect':
            // The page stays as it is in WordPress: published stays published, and only its address leads on.
            if (!current_user_can('publish_post', $id) || erics_site_quality_is_fixed_page($id)) {
                return false;
            }
            if ($post->post_status === 'publish') {
                if (strpos(erics_site_quality_post_path($id), '?') !== false) {
                    return false;  // plain addresses ("/?p=12") have no address of their own to lead on from
                }
            } elseif (!$ours) {
                return false;
            }
            if (!erics_site_quality_before_action($wpdb, $id)) {
                return false;
            }
            erics_site_quality_moved_set($id, $to);
            if ((int) get_post_meta($id, '_esq_to', true) !== (int) $to) {
                return false;
            }
            if ($post->post_status === 'publish') {
                // Nobody reaches the page any more: it leaves the summary now, as it would at the next build,
                // and a cached copy of it is dropped so that the address leads on at once.
                clean_post_cache($id);
            }
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}esq_plan SET target = %d WHERE uh = UNHEX(MD5(%s)) AND done = 0", $to, 'p:' . $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}esq_pages WHERE pid = %d", $id));
            return true;
        case 'unredirect':
            // The redirect goes and nothing else changes: a draft stays a draft, a published page is reached again.
            if ((int) get_post_meta($id, '_esq_to', true) <= 0 || !current_user_can('publish_post', $id)) {
                return false;
            }
            erics_site_quality_moved_set($id, 0);
            if ($post->post_status === 'publish') {
                erics_site_quality_restore_plan_source($id);
            } else {
                $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}esq_plan SET target = 0 WHERE uh = UNHEX(MD5(%s)) AND done = 0", 'p:' . $id));
            }
            clean_post_cache($id);
            return true;
    }
    return false;
}

/**
 * Does one thing to several pages, 50 a call at most.
 *
 * @return array done and refused: how many pages are now as asked, and how many are not
 */
function erics_site_quality_manage($wpdb, $act, array $ids, $to = 0)
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
        return $id > 0;
    }))), 0, 50);
    $to = (int) $to;
    if ($act === 'redirect') {
        $target = $to > 0 ? get_post($to) : null;
        // The page it leads to is one people reach: published, and with no redirect of its own (so no circle
        // can be made).
        if (!$target || $target->post_status !== 'publish' || !is_post_type_viewable($target->post_type) || in_array($to, $ids, true)
            || (int) get_post_meta($to, '_esq_to', true) > 0) {
            return array('done' => 0, 'refused' => count($ids));
        }
    }
    $done = 0;
    foreach ($ids as $id) {
        if (erics_site_quality_manage_one($wpdb, $act, $id, $to)) {
            $done++;
        }
    }
    return array('done' => $done, 'refused' => count($ids) - $done);
}

/**
 * The pages changed here, for the "Changed" tab: [post, address, 1 not published, 2 noindex or 3 published
 * with a redirect, the state in WordPress's own word ('' for 3), the address it redirects to or '']. A page that
 * was since published or indexed again in WordPress itself has that note dropped; a redirect stays until it is
 * removed here.
 */
function erics_site_quality_changed($wpdb, $ids = null)
{
    $scope = $ids === null ? '' : ' AND post_id IN (' . implode(',', array_map('intval', $ids ?: array(0))) . ')';
    $rows = $wpdb->get_results(
        "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_esq_path', '_esq_to', '_esq_noindex') {$scope} ORDER BY post_id ASC LIMIT 30000",
        ARRAY_A
    );
    $by = array();
    foreach ((array) $rows as $row) {
        $by[(int) $row['post_id']][$row['meta_key']] = (string) $row['meta_value'];
    }
    if (!$by) {
        return array();
    }
    _prime_post_caches(array_keys($by), false, true);
    $out = array();
    foreach ($by as $id => $notes) {
        $post = get_post($id);
        if (!$post) {
            continue;
        }
        $published = $post->post_status === 'publish';
        if (isset($notes['_esq_path']) && $published) {
            // Published by a way that told nobody: the note is out of date. A redirect goes by the address the
            // page has now.
            delete_post_meta($id, '_esq_path');
            unset($notes['_esq_path']);
            if (isset($notes['_esq_to'])) {
                erics_site_quality_moved_set($id, (int) $notes['_esq_to']);
            }
        }
        if (!isset($notes['_esq_path']) && !$published && isset($notes['_esq_to'])) {
            // Redirected while published, then taken offline in WordPress itself: the address it leads on from
            // is the one the redirect was noted under, and the page can be published again from here.
            $key = array_search($id, erics_site_quality_moved());
            if ($key !== false) {
                update_post_meta($id, '_esq_path', wp_slash((string) $key));
                $notes['_esq_path'] = (string) $key;
            }
        }
        $to = isset($notes['_esq_to']) ? erics_site_quality_redirect_url($id) : '';
        $to = $to === '' ? '' : (string) wp_parse_url($to, PHP_URL_PATH);
        if (isset($notes['_esq_path'])) {
            $status = get_post_status_object($post->post_status);
            $out[] = array($id, $notes['_esq_path'], 1, $status ? (string) $status->label : 'Draft', $to);
        } elseif ($published && $to !== '') {
            $out[] = array($id, erics_site_quality_post_path($id), 3, '', $to);
        } elseif (isset($notes['_esq_noindex']) && $published) {
            if (erics_site_quality_noindex_is($id, $notes['_esq_noindex'])) {
                $out[] = array($id, erics_site_quality_post_path($id), 2, 'Noindex', '');
            } else {
                delete_post_meta($id, '_esq_noindex');
            }
        }
    }
    return $out;
}

// A restored source is live again. Only open plans can take a new baseline.
function erics_site_quality_restore_plan_source($id)
{
    global $wpdb;
    if (erics_site_quality_plan_ready($wpdb)) {
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}esq_plan SET target = 0, captured = 0, snapshot = NULL, was = NULL, gwas = NULL WHERE uh = UNHEX(MD5(%s)) AND done = 0", 'p:' . $id));
    }
}

// A page set to draft here that is published again, from this plugin or in WordPress: our note of the draft
// goes. A redirect it has stays, and goes by the address the page has now.
add_action('transition_post_status', function ($new, $old, $post) {
    if ($new !== 'publish' || $old === 'publish' || !$post || (string) get_post_meta($post->ID, '_esq_path', true) === '') {
        return;
    }
    $to = (int) get_post_meta($post->ID, '_esq_to', true);
    delete_post_meta($post->ID, '_esq_path');
    if (!$to) {
        erics_site_quality_restore_plan_source($post->ID);
    }
    erics_site_quality_moved_set($post->ID, $to);
}, 10, 3);

// A page deleted for good takes its redirect with it.
add_action('deleted_post', function ($id) {
    if (in_array((int) $id, erics_site_quality_moved(), true)) {
        $moved = erics_site_quality_moved();
        foreach (array_keys($moved, (int) $id) as $key) {
            unset($moved[$key]);
        }
        update_option('erics_site_quality_moved', $moved, true);
    }
});

// The redirect itself: the address of a page with a redirect leads to the page it points to, whether the page
// is published (WordPress would show it) or not (WordPress has no page at the address). Before WordPress
// guesses at a similar address of its own.
add_action('template_redirect', function () {
    $id = 0;
    if (is_404()) {
        $moved = get_option('erics_site_quality_moved');
        if (!is_array($moved) || !$moved) {
            return;
        }
        $path = wp_parse_url(isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '', PHP_URL_PATH);
        $key = erics_site_quality_address_key((string) $path);
        if (!isset($moved[$key])) {
            return;
        }
        $id = (int) $moved[$key];
    } elseif (is_singular() && !isset($_GET['preview'])) {
        // A published page with a redirect, for everyone. And a page that is not published, for someone signed
        // in who may edit it: WordPress shows them the draft at its old address (and calls that a preview). They
        // are redirected like every visitor, so the redirect is seen working; the preview WordPress links to,
        // which carries "preview" in its address, still opens.
        $post = get_queried_object();
        if (!($post instanceof WP_Post) || (int) get_post_meta($post->ID, '_esq_to', true) <= 0) {
            return;
        }
        $id = (int) $post->ID;
    } else {
        return;
    }
    $url = erics_site_quality_redirect_url($id);
    if ($url !== '' && wp_safe_redirect($url, 301, 'Site Quality')) {
        exit;
    }
}, 1);

// A page whose address leads elsewhere is left out of the sitemap, or Google is handed addresses that redirect:
// Yoast's sitemap and WordPress's own.
add_filter('wpseo_exclude_from_sitemap_by_post_ids', function ($ids) {
    return array_merge((array) $ids, erics_site_quality_redirected());
});
add_filter('wp_sitemaps_posts_query_args', function ($args) {
    $ids = erics_site_quality_redirected();
    if ($ids) {
        $args['post__not_in'] = array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : array(), $ids);
    }
    return $args;
});

// A site without an SEO plugin: the noindex tag is this plugin's own, through WordPress's robots tag, or
// printed here when something took that tag away.
add_action('wp_head', function () {
    if (!is_singular() || (string) get_post_meta(get_queried_object_id(), '_esq_noindex', true) !== 'own') {
        return;
    }
    if (has_action('wp_head', 'wp_robots')) {
        add_filter('wp_robots', 'wp_robots_no_robots', 99);
    } else {
        echo '<meta name="robots" content="noindex, follow">' . "\n";
    }
}, 0);
