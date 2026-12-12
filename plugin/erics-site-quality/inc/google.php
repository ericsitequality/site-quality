<?php
/**
 * Site Quality: the link to Google Search Console.
 *
 * Connecting is one button. The person signs in on Google's own pages; the connection service
 * (ERICS_SITE_QUALITY_CONNECT) hands this site the keys, locked so that only this site can open them.
 * The keys are kept in this site's database, scrambled with a secret from wp-config.php, and are
 * read-only: they can look at Search Console and change nothing there.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Address of the connection service, with a trailing slash. Empty means the button is not offered. */
function erics_site_quality_connect_base()
{
    $base = defined('ERICS_SITE_QUALITY_CONNECT') ? (string) ERICS_SITE_QUALITY_CONNECT : 'https://ericsitequality.com/connect/';
    return $base === '' ? '' : trailingslashit($base);
}

function erics_site_quality_screen_url()
{
    return admin_url('admin.php?page=erics-site-quality');
}

function erics_site_quality_b64($bytes)
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function erics_site_quality_unb64($text)
{
    $bytes = base64_decode(strtr((string) $text, '-_', '+/'), true);
    return $bytes === false ? '' : $bytes;
}

/** The secret the stored keys are scrambled with. It lives in wp-config.php, not in the database. */
function erics_site_quality_storage_key()
{
    return hash('sha256', 'erics-site-quality|google|' . wp_salt('auth'), true);
}

/** The stored connection (refresh, access, expires, property, since, renewed), or null when not connected. */
function erics_site_quality_google()
{
    $stored = get_option('erics_site_quality_google');
    if (!is_string($stored) || $stored === '') {
        return null;
    }
    $raw = erics_site_quality_unb64($stored);
    if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }
    $plain = sodium_crypto_secretbox_open(
        substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        erics_site_quality_storage_key()
    );
    $data = $plain === false ? null : json_decode($plain, true);
    return is_array($data) && !empty($data['refresh']) && !empty($data['property']) ? $data : null;
}

function erics_site_quality_google_save(array $data)
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $box = sodium_crypto_secretbox(wp_json_encode($data), $nonce, erics_site_quality_storage_key());
    update_option('erics_site_quality_google', erics_site_quality_b64($nonce . $box), false);
}

/** Where the Connect button sends the person. Remembers, for 15 minutes, the lock only this site can open. */
function erics_site_quality_google_start()
{
    $base = erics_site_quality_connect_base();
    if ($base === '') {
        return '';
    }
    $pair = sodium_crypto_box_keypair();
    $state = wp_generate_password(32, false);
    set_transient('erics_site_quality_connect_' . get_current_user_id(), array(
        'state' => $state,
        'pair'  => erics_site_quality_b64($pair),
    ), 15 * MINUTE_IN_SECONDS);
    return $base . 'start.php?' . http_build_query(array(
        'return' => erics_site_quality_screen_url(),
        'key'    => erics_site_quality_b64(sodium_crypto_box_publickey($pair)),
        'state'  => $state,
    ));
}

/**
 * The person is back from Google. Opens what the connection service sent and stores it.
 * Returns '' on success or a short code saying what went wrong.
 */
function erics_site_quality_google_finish(array $post)
{
    $slot = 'erics_site_quality_connect_' . get_current_user_id();
    $waiting = get_transient($slot);
    delete_transient($slot);
    if (!is_array($waiting) || !hash_equals((string) $waiting['state'], (string) ($post['esq_state'] ?? ''))) {
        return 'expired';
    }
    if (!empty($post['esq_error'])) {
        return in_array($post['esq_error'], array('declined', 'no_property', 'google'), true) ? (string) $post['esq_error'] : 'google';
    }
    $plain = sodium_crypto_box_seal_open(
        erics_site_quality_unb64($post['esq_google'] ?? ''),
        erics_site_quality_unb64($waiting['pair'])
    );
    $data = $plain === false ? null : json_decode($plain, true);
    if (!is_array($data) || empty($data['refresh']) || empty($data['property'])) {
        return 'google';
    }
    erics_site_quality_compete_clear();
    erics_site_quality_coverage_clear();
    erics_site_quality_google_save(array(
        'refresh'  => (string) $data['refresh'],
        'access'   => (string) ($data['access'] ?? ''),
        'expires'  => time() + max(0, (int) ($data['expires'] ?? 0)),
        'property' => (string) $data['property'],
        'since'    => time(),
    ));
    return '';
}

/**
 * Who is asking Google right now. 0: a person, from the screen or the command line. 1: the hourly task.
 * 2: the session that follows the hourly task's renewal. Give a value to set it; the answer is what holds now.
 */
function erics_site_quality_google_background($set = null)
{
    static $who = 0;
    if ($set !== null) {
        $who = (int) $set;
    }
    return $who;
}

/** True while the stored key works for at least $spare more seconds. */
function erics_site_quality_google_live($g, $spare = 60)
{
    return is_array($g) && !empty($g['access']) && (int) ($g['expires'] ?? 0) > time() + (int) $spare;
}

/**
 * True when work in the background may ask the connection service for a new key: its last one was asked for 23
 * hours ago or longer. So a connected site asks about once a day, however many hours its work is spread over.
 * The one exception is the first pass: while pages still wait for their first index check, a key may be asked
 * for every hour, so that pass takes days and not weeks on a site whose scheduler runs seldom.
 */
function erics_site_quality_google_renew_due($g)
{
    if (!is_array($g)) {
        return false;
    }
    $since = time() - (int) ($g['renewed'] ?? 0);
    if ($since >= 23 * HOUR_IN_SECONDS) {
        return true;
    }
    return $since >= 55 * MINUTE_IN_SECONDS && function_exists('erics_site_quality_search_first_pass') && erics_site_quality_search_first_pass();
}

/**
 * A working key for Google, renewed through the connection service when the last one has run out.
 * A person's work renews whenever it needs to. The hourly task renews once in 23 hours, and the session after it
 * never does: both get the error esq_google_wait when the key has run out and no new one is due.
 */
function erics_site_quality_google_token()
{
    $g = erics_site_quality_google();
    if (!$g) {
        return new WP_Error('esq_not_connected', 'not connected');
    }
    if (erics_site_quality_google_live($g)) {
        return $g['access'];
    }
    $who = erics_site_quality_google_background();
    if ($who === 2 || ($who === 1 && !erics_site_quality_google_renew_due($g))) {
        return new WP_Error('esq_google_wait', 'the next key is not due yet');
    }
    $answer = wp_remote_post(erics_site_quality_connect_base() . 'refresh.php', array(
        'timeout'    => 20,
        'user-agent' => erics_site_quality_agent(),
        'body'       => array('refresh' => $g['refresh']),
    ));
    if (is_wp_error($answer)) {
        return $answer;
    }
    $data = json_decode((string) wp_remote_retrieve_body($answer), true);
    if (wp_remote_retrieve_response_code($answer) === 200 && !empty($data['access'])) {
        $g['access'] = (string) $data['access'];
        $g['expires'] = time() + max(0, (int) ($data['expires'] ?? 0));
        if ($who === 1) {
            // Noted only when the key did come, so a renewal that failed is tried again by the next hourly task.
            $g['renewed'] = time();
        }
        erics_site_quality_google_save($g);
        return $g['access'];
    }
    if (($data['error'] ?? '') === 'gone') {
        // The access was removed at Google. Nothing here works any more, so the site forgets it.
        delete_option('erics_site_quality_google');
        erics_site_quality_compete_clear();
        erics_site_quality_coverage_clear();
        return new WP_Error('esq_not_connected', 'access removed at Google');
    }
    return new WP_Error('esq_google', 'could not renew the key');
}

/** One read from Google's Search Console service. Returns the decoded answer or a WP_Error. */
function erics_site_quality_google_call($url, ?array $body = null)
{
    $token = erics_site_quality_google_token();
    if (is_wp_error($token)) {
        return $token;
    }
    $args = array(
        'timeout'    => 30,
        'user-agent' => erics_site_quality_agent(),
        'headers'    => array('Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'),
    );
    if ($body !== null) {
        $args['method'] = 'POST';
        $args['body'] = wp_json_encode($body);
    }
    $answer = wp_remote_request($url, $args);
    if (is_wp_error($answer)) {
        return $answer;
    }
    $data = json_decode((string) wp_remote_retrieve_body($answer), true);
    $status = (int) wp_remote_retrieve_response_code($answer);
    if ($status !== 200) {
        return new WP_Error('esq_google_' . $status, (string) ($data['error']['message'] ?? 'Google answered ' . $status));
    }
    // A damaged 200 response must never be mistaken for a successful empty report.
    if (!is_array($data) || isset($data['error']) || substr(ltrim((string) wp_remote_retrieve_body($answer)), 0, 1) !== '{') {
        return new WP_Error('esq_google_response', 'Google returned an unreadable report.');
    }
    return $data;
}

/** Ends the link: tells Google to cancel the keys, then forgets them here. */
function erics_site_quality_google_disconnect()
{
    $g = erics_site_quality_google();
    if ($g) {
        $revoke = defined('ERICS_SITE_QUALITY_REVOKE') ? ERICS_SITE_QUALITY_REVOKE : 'https://oauth2.googleapis.com/revoke';
        wp_remote_post($revoke, array('timeout' => 15, 'user-agent' => erics_site_quality_agent(), 'body' => array('token' => $g['refresh'])));
    }
    delete_option('erics_site_quality_google');
    wp_unschedule_hook('erics_site_quality_google_more');
    erics_site_quality_compete_clear();
    erics_site_quality_coverage_clear();
}

/** What the screen needs to draw the button. */
function erics_site_quality_google_status()
{
    $g = erics_site_quality_google();
    // Which days Google's clicks and impressions cover: the screen shows this above those columns.
    $state = $g ? get_option('erics_site_quality_search', array()) : array();
    // Only what was fetched for the days chosen now counts: after another choice the screen says nothing until
    // Google's figures for it are in.
    $mine = is_array($state) && !empty($state['fetched']) && function_exists('erics_site_quality_span')
        && (string) ($state['period'] ?? '') === erics_site_quality_span()['key'];
    $fetched = $mine && !empty($state['end']);
    return array(
        'paused'    => $g && (bool) get_transient('erics_site_quality_analytics_pause'),
        'daily'     => $fetched && !empty($state['daily']),
        'reported'  => $fetched ? (int) ($state['pages'] ?? 0) : 0,
        'limited'   => $fetched ? (int) ($state['limited'] ?? 0) : 0,
        'yearLimited' => (int) ($state['year_limited'] ?? 0),
        'offered'   => erics_site_quality_connect_base() !== '',
        'connected' => (bool) $g,
        'property'  => $g ? (string) $g['property'] : '',
        // For the last 7, 28 or 90 days: how many. For a chosen range the first and last day say it.
        'days'      => $fetched && ctype_digit((string) ($state['period'] ?? '')) ? (int) $state['period'] : 0,
        'start'     => $fetched ? (string) ($state['start'] ?? '') : '',
        'end'       => $fetched ? (string) ($state['end'] ?? '') : '',
        // Asked, and Google has not finished counting any of the chosen days yet (a range of the last three days).
        'none'      => $g && $mine && empty($state['end']),
    );
}
