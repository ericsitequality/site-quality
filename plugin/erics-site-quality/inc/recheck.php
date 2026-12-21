<?php
/** One manual URL inspection, available only from the site's dashboard. */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_store_inspection($wpdb, $path, $status)
{
    $table = erics_site_quality_search_table($wpdb);
    $crawl = empty($status['lastCrawlTime']) ? null : gmdate('Y-m-d H:i:s', (int) strtotime($status['lastCrawlTime']));
    $ok = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$table} (ph, path, checked, idx, coverage, crawled, canonical)
         VALUES (UNHEX(MD5(%s)), %s, %s, %d, %s, " . ($crawl === null ? 'NULL' : "'" . esc_sql($crawl) . "'") . ", %s)
         ON DUPLICATE KEY UPDATE retry_at = 0, checked = VALUES(checked), idx = VALUES(idx), coverage = VALUES(coverage),
            crawled = VALUES(crawled), canonical = VALUES(canonical)",
        $path,
        $path,
        gmdate('Y-m-d H:i:s'),
        // 1 in Google's index, 2 not in it, 0 Google gave no answer.
        ($status['verdict'] ?? '') === 'PASS' ? 1 : (($status['verdict'] ?? '') === '' ? 0 : 2),
        substr((string) ($status['coverageState'] ?? ''), 0, 190),
        substr((string) ($status['googleCanonical'] ?? ''), 0, 512)
    ));
    return $ok !== false;
}

/**
 * Update the one displayed URL without forcing a full summary rebuild. Reuse the normal
 * scoring rules so both visitor views, filters and reasons agree with the next build.
 * The caller holds the Google worker lock. Never hold the summary lock during HTTP.
 */
function erics_site_quality_publish_inspection($wpdb, $page, $row)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $lock = 'esq_build_' . md5(DB_NAME . '|' . $wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)', $lock))) {
        return false;
    }
    try {
        wp_cache_delete('erics_site_quality_build', 'options');
        $state = erics_site_quality_build_state();
        $said = $state['said'] ?? array('');
        $coverage = (string) $row['coverage'];
        $cov = array_search($coverage, $said, true);
        if ($coverage !== '' && $cov === false && count($said) <= 250) {
            $cov = count($said);
            $said[] = $coverage;
            $state['said'] = $said;
            if (!update_option('erics_site_quality_build', $state, false)) {
                return false;
            }
        }
        $where = $wpdb->prepare(' WHERE uh=UNHEX(%s) AND BINARY path=%s', $page->hash, $page->path);
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $crawl = empty($row['crawled']) ? 'NULL' : $wpdb->prepare('%s', substr($row['crawled'], 0, 10));
        $idx = (int) $row['idx'];
        $phrase = $cov ? (int) $cov : 'NULL';
        $ok = $wpdb->query("UPDATE $pages SET idx=$idx, cov=$phrase, crawled=$crawl" . $where);
        if ($ok === false || !erics_site_quality_classify($wpdb, 1, (int) erics_site_quality_search_year_has(), $where)
            || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        update_option('erics_site_quality_list_revision', microtime(true), false);
        return true;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        return false;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

// Only an exact inventory row can be checked. Do not accept an arbitrary inspection URL.
function erics_site_quality_recheck_index($pid, $path)
{
    global $wpdb;
    if (!is_string($path) || $path === '' || strlen($path) > 512 || $path[0] !== '/'
        || substr($path, 0, 2) === '//' || preg_match('/[?#\x00-\x1F\x7F]/', $path)) {
        return array('error' => 'page');
    }
    $lock = 'esq_google_' . md5(DB_NAME . '|' . $wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)', $lock))) {
        return array('error' => 'busy');
    }
    try {
        $g = erics_site_quality_google();
        if (!$g) {
            return array('error' => 'disconnected');
        }
        $page = $wpdb->get_row($wpdb->prepare("SELECT HEX(uh) AS hash, path FROM {$wpdb->prefix}esq_pages
            WHERE path=%s AND pid=%d AND BINARY path=%s LIMIT 1", $path, $pid, $path));
        if (!$page || $page->path !== $path) {
            return array('error' => 'page');
        }
        $table = erics_site_quality_search_table($wpdb);
        $sql = $wpdb->prepare("SELECT idx,checked,coverage,crawled,retry_at FROM $table WHERE ph=UNHEX(MD5(%s))", $page->path);
        $row = $wpdb->get_row($sql, ARRAY_A);
        if ($wpdb->last_error) {
            return array('error' => 'storage');
        }
        $recent = !empty($row['checked']) && strtotime($row['checked'] . ' UTC') > time() - MINUTE_IN_SECONDS;
        if (!$recent) {
            if (!erics_site_quality_inspect_budget()) {
                return array('error' => 'quota');
            }
            if (get_transient('erics_site_quality_inspect_pause') || (int) ($row['retry_at'] ?? 0) > time()) {
                return array('error' => 'paused');
            }
            $api = erics_site_quality_google_api('inspect') . '/v1/urlInspection/index:inspect';
            $status = erics_site_quality_inspect_path($api, $g['property'], erics_site_quality_origin(), $page->path, microtime(true) + 20);
            if (is_wp_error($status)) {
                $code = $status->get_error_code();
                if ($code === 'esq_google_429') {
                    erics_site_quality_inspect_budget(5000);
                }
                if ($code === 'esq_not_connected') {
                    return array('error' => 'disconnected');
                }
                return array('error' => erics_site_quality_inspect_budget() ? 'unavailable' : 'quota');
            }
            // Disconnect/reconnect can occur in another tab while Google is answering.
            wp_cache_delete('erics_site_quality_google', 'options');
            $current = erics_site_quality_google();
            if (!$current || $current['property'] !== $g['property'] || ($current['since'] ?? null) !== ($g['since'] ?? null)) {
                return array('error' => 'disconnected');
            }
            if (!erics_site_quality_store_inspection($wpdb, $page->path, $status)) {
                return array('error' => 'storage');
            }
            $row = $wpdb->get_row($sql, ARRAY_A);
        }
        if (empty($row['checked'])) {
            return array('error' => 'storage');
        }
        $published = erics_site_quality_publish_inspection($wpdb, $page, $row);
        return array('idx' => (int) $row['idx'], 'checked' => strtotime($row['checked'] . ' UTC'),
            'coverage' => $row['coverage'], 'recent' => $recent, 'published' => $published);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
