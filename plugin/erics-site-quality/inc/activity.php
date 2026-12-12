<?php
/** Record edits on publication, never store an article or an editor's identity. */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_edit_words($html)
{
    $text = html_entity_decode(wp_strip_all_tags(preg_replace('/<[^>]+>/', ' $0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    return preg_split('/[^\pL\pN]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: array();
}

// Compare runs of four words, so an inserted paragraph doesn't make everything below look new.
// Count repeated runs separately. A reordered paragraph alone should barely change the result.
function erics_site_quality_edit_size($before, $after)
{
    if ($before === $after || max(strlen($before), strlen($after)) > 2000000) {
        return null;
    }
    $a = erics_site_quality_edit_words($before);
    $b = erics_site_quality_edit_words($after);
    $sizes = array(count($a), count($b));
    $threshold = max(20, min(180, (int) ceil(max($sizes) / 10)));
    if (abs($sizes[0] - $sizes[1]) >= $threshold) {
        return $sizes;
    }
    if (max($sizes) < $threshold || $a === $b) {
        return null;
    }
    $runs = array();
    for ($i = 3; $i < count($a); $i++) {
        $key = crc32(implode(' ', array_slice($a, $i - 3, 4)));
        $runs[$key] = ($runs[$key] ?? 0) + 1;
    }
    $matched = 0;
    for ($i = 3; $i < count($b); $i++) {
        $key = crc32(implode(' ', array_slice($b, $i - 3, 4)));
        if (!empty($runs[$key])) {
            $runs[$key]--;
            $matched++;
        }
    }
    return max($sizes) - 3 - $matched >= $threshold ? $sizes : null;
}

add_action('post_updated', function ($id, $new, $old) {
    global $wpdb;
    if ($old->post_status !== 'publish' || $new->post_status !== 'publish'
        || $new->post_content === $old->post_content || $new->post_password !== '' || $new->post_type === 'attachment'
        || !is_post_type_viewable($new->post_type) || wp_is_post_revision($id) || wp_is_post_autosave($id)
        || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
        || get_option('erics_site_quality_version') !== ERICS_SITE_QUALITY_VERSION) {
        return;
    }
    $size = erics_site_quality_edit_size($old->post_content, $new->post_content);
    if (!$size) {
        return;
    }
    $day = gmdate('Y-m-d');
    $due = strtotime($day . ' UTC') + 29 * DAY_IN_SECONDS;
    $path = substr(erics_site_quality_post_path($id), 0, 512);
    $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}esq_edits (pid,day,path,words_before,words_after,due)
        VALUES (%d,%s,%s,%d,%d,%d) ON DUPLICATE KEY UPDATE words_after=VALUES(words_after),path=VALUES(path)",
        $id, $day, $path, $size[0], $size[1], $due));
}, 10, 3);

function erics_site_quality_reader_view()
{
    return isset($_GET['esq_readers']) && $_GET['esq_readers'] === '1' && is_singular() && current_user_can('manage_options');
}

add_action('template_redirect', function () {
    if (!erics_site_quality_reader_view()) {
        return;
    }
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
    add_action('wp_enqueue_scripts', function () {
        $base = plugins_url('assets/', ERICS_SITE_QUALITY_FILE);
        $version = ERICS_SITE_QUALITY_VERSION;
        wp_enqueue_script('esq-sections', $base . 'sections.js', array(), $version, true);
        wp_enqueue_script('esq-reader', $base . 'reader.js', array('esq-sections'), $version, true);
        wp_add_inline_script('esq-reader', 'window.__esqReader=' . wp_json_encode(array(
            'pid' => (int) get_queried_object_id(), 'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('erics_site_quality'),
        ), JSON_HEX_TAG) . ';', 'before');
    });
});

