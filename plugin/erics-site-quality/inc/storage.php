<?php
/** Short, resumable jobs. No maintenance queries run on the public collection path. */
if (!defined('ABSPATH')) {
    exit;
}

function erics_site_quality_storage_query($wpdb, $sql)
{
    $n = $wpdb->query($sql);
    if ($n === false) {
        throw new RuntimeException('Storage statement failed');
    }
    return (int) $n;
}

function erics_site_quality_storage_lock($wpdb)
{
    return 'esq_storage_' . md5(DB_NAME . '|' . $wpdb->prefix);
}

// This check precedes every run that can relocate data. Never discard unrecognized fields
// or use a non-transactional engine. Hosts can still collect, report and expire visits.
function erics_site_quality_storage_compatible($wpdb)
{
    $p = $wpdb->prefix . 'esq_';
    $engines = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s) AND ENGINE='InnoDB'", $p . 'daily', $p . 'history'));
    if ((int) $engines !== 2) {
        return false;
    }
    $expected = array_merge(array('day','uh','src','bin','n'), erics_site_quality_sparse_fields());
    foreach (array('daily','history') as $table) {
        $fields = $wpdb->get_col("SHOW COLUMNS FROM {$p}{$table}");
        if (count($fields) !== count($expected) || array_diff($expected, $fields)) {
            return false;
        }
    }
    return true;
}

/** The oldest keys themselves are the cursor. Source and destination are disjoint.
 * An existing key stops the batch. Delete only rows matching every stored counter.
 * No arbitrary serialization, DDL, REPLACE, or lossy packing of large unsigned values. */
function erics_site_quality_storage_move($wpdb, $limit, $reverse = false)
{
    $p = $wpdb->prefix . 'esq_';
    $src = $p . ($reverse ? 'history' : 'daily');
    $dst = $p . ($reverse ? 'daily' : 'history');
    $keys = array('day','uh','src','bin','n');
    $fields = $select = $keys;
    $match = array();
    foreach ($keys as $key) {
        $match[] = "z.$key=$src.$key";
    }
    foreach (erics_site_quality_sparse_fields() as $col) {
        $fields[] = $col;
        $select[] = $reverse ? "COALESCE($col,0)" : "NULLIF($col,0)";
        $match[] = "COALESCE(z.$col,0)=COALESCE($src.$col,0)";
    }
    $where = $reverse ? '1=1' : $wpdb->prepare('day < %s', erics_site_quality_history_cut());
    // wpdb can reconnect and retry a failed statement. Never retry half a move under
    // autocommit on a different connection.
    $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    if (!$connection) {
        throw new RuntimeException('No database connection');
    }
    $where .= " AND CONNECTION_ID()=$connection";
    $order = ' ORDER BY day,uh,src,bin LIMIT ' . max(1, min(10000, (int) $limit));
    erics_site_quality_storage_query($wpdb, 'START TRANSACTION');
    try {
        $added = erics_site_quality_storage_query($wpdb, "INSERT INTO $dst (" . implode(',', $fields) .
            ') SELECT ' . implode(',', $select) . " FROM $src WHERE $where$order FOR UPDATE");
        if ($added) {
            $gone = erics_site_quality_storage_query($wpdb, "DELETE FROM $src WHERE $where AND EXISTS
                (SELECT 1 FROM $dst z WHERE " . implode(' AND ', $match) . ")$order");
            if ($gone !== $added) {
                throw new RuntimeException('Storage verification failed');
            }
        }
        if ((int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $connection) {
            throw new RuntimeException('Storage transaction interrupted');
        }
        erics_site_quality_storage_query($wpdb, 'COMMIT');
        return $added;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        throw $error;
    }
}

function erics_site_quality_storage_ages()
{
    $days = ERICS_SITE_QUALITY_RANGE_DAYS;
    return array('daily'=>$days, 'history'=>$days, 'site'=>$days, 'readers'=>27, 'edits'=>399);
}

function erics_site_quality_storage_expire($wpdb, $table, $limit)
{
    $ages = erics_site_quality_storage_ages();
    $cut = gmdate('Y-m-d', time() - $ages[$table] * DAY_IN_SECONDS);
    return erics_site_quality_storage_query($wpdb, $wpdb->prepare(
        "DELETE FROM {$wpdb->prefix}esq_{$table} WHERE day < %s ORDER BY day LIMIT %d", $cut, $limit));
}

/** Page through non-post addresses once, rather than scanning the URL table after each delete. */
function erics_site_quality_storage_orphans($wpdb, &$state, $limit)
{
    $p = $wpdb->prefix . 'esq_';
    $cut = gmdate('Y-m-d', time() - ERICS_SITE_QUALITY_RANGE_DAYS * DAY_IN_SECONDS);
    $limit = min(1000, $limit);
    $keys = $wpdb->get_col($wpdb->prepare("SELECT HEX(uh) FROM {$p}urls WHERE pid=0 AND uh>UNHEX(%s)
        AND first_day<%s ORDER BY uh LIMIT %d", $state['after'] ?? '', $cut, $limit));
    if ($wpdb->last_error) {
        throw new RuntimeException('Address check failed');
    }
    if ($keys) {
        $in = "UNHEX('" . implode("'),UNHEX('", $keys) . "')";
        erics_site_quality_storage_query($wpdb, "DELETE FROM {$p}urls WHERE pid=0 AND uh IN ($in)
            AND NOT EXISTS (SELECT 1 FROM {$p}daily d WHERE d.uh={$p}urls.uh)
            AND NOT EXISTS (SELECT 1 FROM {$p}history h WHERE h.uh={$p}urls.uh)");
        $state['after'] = end($keys);
    }
    return count($keys) === $limit;
}

// Keep the original bounded one-shot pruning interface for callers that supply their own budget.
function erics_site_quality_prune($wpdb, $most = 20000)
{
    $today = gmdate('Y-m-d');
    if (get_option('erics_site_quality_pruned') === $today) {
        return null;
    }
    $most = max(1, (int) $most);
    $gone = erics_site_quality_storage_expire($wpdb, 'daily', $most);
    if ($gone < $most) {
        $gone += erics_site_quality_storage_expire($wpdb, 'history', $most - $gone);
    }
    if ($gone < $most) {
        $state = array();
        if (!erics_site_quality_storage_orphans($wpdb, $state, 1000)) {
            update_option('erics_site_quality_pruned', $today, false);
        }
    }
    return $gone;
}

function erics_site_quality_activity_prune($wpdb)
{
    foreach (array('readers','edits') as $table) {
        erics_site_quality_storage_expire($wpdb, $table, 10000);
    }
}

function erics_site_quality_storage_batch($size, $seconds)
{
    // Aim for 150 ms per statement group, halving or doubling at most once per batch.
    $ratio = max(0.5, min(2.0, 0.15 / max(0.001, $seconds)));
    return max(100, min(10000, (int) round($size * $ratio)));
}

function erics_site_quality_storage_schedule($delay)
{
    $hook = 'erics_site_quality_maintain';
    return wp_next_scheduled($hook) || wp_schedule_single_event(time() + $delay, $hook);
}

/** Run one slice. Hourly cron recovers lost events, while a backlog gets its own follow-up.
 * Process expiry before compression to avoid copying data that is already outside retention. */
function erics_site_quality_storage_run($wpdb, $seconds = 3.0)
{
    $lock = erics_site_quality_storage_lock($wpdb);
    $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock));
    if (!$locked) {
        if ($locked === null) {
            $state = (array) get_option('erics_site_quality_storage', array());
            $state['error'] = 'The database could not start maintenance. Check support for named locks.';
            update_option('erics_site_quality_storage', $state, false);
        }
        return;
    }
    $attempt = false;
    try {
        $today = gmdate('Y-m-d');
        $state = (array) get_option('erics_site_quality_storage', array());
        if (($state['finished'] ?? '') === $today || ($state['retry'] ?? 0) > time()) {
            return;
        }
        $attempt = true;
        if (($state['day'] ?? '') !== $today) {
            $start = empty($state['finished']) && !empty($state['started']) ? $state['started'] : time();
            $state = array('day' => $today, 'started' => $start, 'removed' => 0, 'moved' => 0,
                'phase' => 'daily', 'batch' => $state['batch'] ?? 1000, 'last_ok' => $state['last_ok'] ?? 0);
        }
        $end = microtime(true) + $seconds;
        $phases = array('daily','history','readers','edits','site','urls','compact');
        unset($state['error'], $state['retry']);
        $compatible = null;
        do {
            $step = $state['phase'];
            $before = microtime(true);
            $limit = (int) $state['batch'];
            $more = false;
            if ($step === 'urls') {
                $more = erics_site_quality_storage_orphans($wpdb, $state, $limit);
            } elseif ($step === 'compact') {
                $compatible = $compatible ?? erics_site_quality_storage_compatible($wpdb);
                if (!$compatible) {
                    $state['blocked'] = true;
                } elseif (!get_option('erics_site_quality_restore')) {
                    $n = erics_site_quality_storage_move($wpdb, $limit);
                    $state['moved'] += $n;
                    $more = $n === $limit;
                }
            } else {
                $n = erics_site_quality_storage_expire($wpdb, $step, $limit);
                $state['removed'] += $n;
                $more = $n === $limit;
            }
            $elapsed = microtime(true) - $before;
            if ($more || $elapsed > 0.3) {
                $state['batch'] = erics_site_quality_storage_batch($limit, $elapsed);
            }
            if (!$more) {
                $state['phase'] = $phases[array_search($step, $phases, true) + 1] ?? 'done';
            }
        } while ($state['phase'] !== 'done' && microtime(true) < $end);

        if ($state['phase'] === 'done') {
            $state['finished'] = $today;
            $state['last_ok'] = time();
            update_option('erics_site_quality_pruned', $today, false);
        } elseif (!erics_site_quality_storage_schedule(60)) {
            $state['error'] = 'Could not schedule the next batch.';
        }
    } catch (Throwable $error) {
        $state['error'] = 'A database operation failed. The next run will retry.';
        $state['retry'] = time() + 900;
        erics_site_quality_storage_schedule(900);
    } finally {
        if ($attempt && isset($state['phase'])) {
            $state['last'] = time();
            update_option('erics_site_quality_storage', $state, false);
        }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function erics_site_quality_maintenance()
{
    global $wpdb;
    if (get_option('erics_site_quality_version') === ERICS_SITE_QUALITY_VERSION) {
        erics_site_quality_storage_run($wpdb);
    }
}
add_action('erics_site_quality_hourly', 'erics_site_quality_maintenance', 30);
add_action('erics_site_quality_maintain', 'erics_site_quality_maintenance');

/** The gear can flag a missed job without walking the database on every dashboard view. */
function erics_site_quality_storage_warning()
{
    $s = (array) get_option('erics_site_quality_storage', array());
    $hourly = wp_next_scheduled('erics_site_quality_hourly');
    $next = wp_next_scheduled('erics_site_quality_maintain');
    $last = (int) (!empty($s['last_ok']) ? $s['last_ok'] : ($s['started'] ?? 0));
    $ageLimit = empty($s['last_ok']) ? DAY_IN_SECONDS : 2 * DAY_IN_SECONDS;
    return !empty($s['error']) || !empty($s['blocked']) || !$hourly
        || $hourly < time() - 2 * HOUR_IN_SECONDS || ($next && $next < time() - 2 * HOUR_IN_SECONDS)
        || ($last && $last < time() - $ageLimit);
}

/** Storage health is read on demand, never from a normal page request.
 * InnoDB table sizes and row counts are estimates. Indexed oldest-day checks are exact. */
function erics_site_quality_storage_info($wpdb)
{
    $p = $wpdb->prefix . 'esq_';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT TABLE_NAME AS name, DATA_LENGTH+INDEX_LENGTH AS bytes
        FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s",
        $wpdb->esc_like($p) . '%'), ARRAY_A);
    if (!$rows || $wpdb->last_error) {
        return array('error' => 'Database size estimates are unavailable.');
    }
    $sizes = array('visits' => 0, 'history' => 0, 'search' => 0, 'activity' => 0, 'other' => 0);
    $groups = array('daily'=>'visits', 'history'=>'history', 'readers'=>'activity', 'edits'=>'activity',
        'queries'=>'search', 'query_pages'=>'search', 'shortlist'=>'search', 'query_totals'=>'search',
        'competing'=>'search', 'search'=>'search', 'scan'=>'search', 'gsc_state'=>'search',
        'gsc_inbox'=>'search', 'gsc_daily'=>'search', 'gsc_roll'=>'search');
    foreach ($rows as $row) {
        $table = substr($row['name'], strlen($p));
        $sizes[$groups[$table] ?? 'other'] += (int) $row['bytes'];
    }
    $state = (array) get_option('erics_site_quality_storage', array());
    $now = time();
    $last = (int) ($state['last_ok'] ?? 0);
    $hourly = wp_next_scheduled('erics_site_quality_hourly');
    $next = wp_next_scheduled('erics_site_quality_maintain');
    $paused = (bool) get_option('erics_site_quality_restore');
    $behind = 0;
    $oldest = null;
    $compacting = false;
    foreach (erics_site_quality_storage_ages() as $name => $age) {
        $first = $wpdb->get_var("SELECT MIN(day) FROM {$p}{$name}");
        if ($wpdb->last_error) {
            return array('error' => 'A storage table is unavailable. Check the plugin upgrade.');
        }
        if ($first) {
            $ageDays = (int) floor(($now - strtotime($first . ' UTC')) / DAY_IN_SECONDS);
            $behind = max($behind, $ageDays - $age);
            if ($name === 'daily' || $name === 'history') {
                $oldest = $oldest === null ? $first : min($first, $oldest);
            }
            if ($name === 'daily' && $first < erics_site_quality_history_cut()) {
                $compacting = true;
            }
        }
    }
    $status = 'healthy';
    $note = '';
    if (!empty($state['error'])) {
        $status = 'attention';
        $note = $state['error'];
    } elseif (!$hourly || $hourly < $now - 2 * HOUR_IN_SECONDS || ($next && $next < $now - 2 * HOUR_IN_SECONDS)) {
        $status = 'attention';
        $note = 'Scheduled maintenance is overdue. Check WordPress cron.';
    } elseif (!empty($state['blocked'])) {
        $status = 'attention';
        $note = 'Compaction needs compatible InnoDB tables. Visit collection continues.';
    } elseif (($last && $last < $now - 2 * DAY_IN_SECONDS) || (!$last && !empty($state['started']) && $state['started'] < $now - DAY_IN_SECONDS)) {
        $status = 'attention';
        $note = 'Maintenance has not completed on schedule. Check the database and cron.';
    } elseif ($paused) {
        $status = 'paused';
        $note = 'Compaction is paused for restoration. Expired rows are still removed.';
    } elseif (!$last && !$next && empty($state['started'])) {
        $status = 'pending';
    } elseif ($behind || $next || $compacting) {
        $status = 'working';
    }
    $build = erics_site_quality_build_state();
    return array('status' => $status, 'note' => $note, 'bytes' => array_sum($sizes), 'groups' => $sizes,
        'oldest' => $oldest, 'overdueDays' => $behind, 'phase' => $state['phase'] ?? 'pending',
        'completed' => $last, 'next' => $next ?: $hourly, 'moved' => (int) ($state['moved'] ?? 0),
        'removed' => (int) ($state['removed'] ?? 0), 'reused' => (int) ($build['reused_days'] ?? 0));
}

/** Drain the compact table before a downgrade. Stay paused across calls, including on failure. */
function erics_site_quality_storage_restore($wpdb, $seconds)
{
    $lock = erics_site_quality_storage_lock($wpdb);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) {
        throw new RuntimeException('Storage maintenance is busy. Retry shortly.');
    }
    try {
        update_option('erics_site_quality_restore', 1, false);
        if (!get_option('erics_site_quality_restore') || !erics_site_quality_storage_compatible($wpdb)) {
            throw new RuntimeException('Check storage settings and table compatibility.');
        }
        $end = microtime(true) + $seconds;
        do {
            $n = erics_site_quality_storage_move($wpdb, 1000, true);
        } while ($n === 1000 && microtime(true) < $end);
        $first = $wpdb->get_var("SELECT MIN(day) FROM {$wpdb->prefix}esq_history");
        return !$wpdb->last_error && $first === null;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
