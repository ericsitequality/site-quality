<?php
/**
 * Site Quality: news of a newer version.
 *
 * The main file names the plugin's own site as the place its updates come from ("Update URI"), so WordPress asks
 * here instead of looking the plugin up on WordPress.org. The answer comes from one small file on that site,
 * release.json, which is read at most once a day and kept. WordPress does the rest itself: the notice on the
 * Plugins screen, "update now", and automatic updates where the site's owner switched them on.
 *
 * The request says the plugin's name and version (erics_site_quality_agent) and nothing else; so does the
 * download of the zip.
 *
 * release.json:
 *   version       the newest version, as in the main file's header
 *   package       where its zip is (https, or the same place release.json came from); the zip holds one folder
 *   requires      the oldest WordPress it runs on        (optional)
 *   requires_php  the oldest PHP it runs on              (optional)
 *   tested        the newest WordPress it was run on     (optional)
 *   notes         what changed, in plain text            (optional; shown under "View details")
 *   signature     the release's signature (see below)
 *
 * A release is installed only when it is signed. The signature is made with a key that is kept off every server;
 * this file holds the matching public keys (erics_site_quality_release_keys). What is signed is the version
 * number together with the zip's SHA-256, so neither the zip nor the version it is offered as can be changed by
 * someone who gets hold of the site the files are on. A release.json without a signature is not offered at all,
 * and a zip that does not match its signature is thrown away before WordPress unpacks it.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Where release.json is. ERICS_SITE_QUALITY_RELEASE in wp-config.php names another place. */
function erics_site_quality_release_url()
{
    return defined('ERICS_SITE_QUALITY_RELEASE') ? (string) ERICS_SITE_QUALITY_RELEASE : 'https://ericsitequality.com/release.json';
}

/**
 * The public keys a release may be signed with (Ed25519, base64); one of them is enough. More than one, so that
 * a lost key does not leave every installed copy without updates. ERICS_SITE_QUALITY_RELEASE_KEYS in
 * wp-config.php (keys with commas between) names others, for a copy that takes its releases from elsewhere.
 */
function erics_site_quality_release_keys()
{
    if (defined('ERICS_SITE_QUALITY_RELEASE_KEYS')) {
        return array_values(array_filter(array_map('trim', explode(',', (string) ERICS_SITE_QUALITY_RELEASE_KEYS))));
    }
    return array(
        '9c3uYagkabz8yBbsG9Z6FakziIhuuHew5JT13GrIq7Y=',
        // The spare.
        'wh9t+32f9F/qdhNSfi7FLWVROHlZ3ndx1oJoKoOTO+o=',
    );
}

/** What a release's signature is made over. */
function erics_site_quality_release_message($version, $sha256)
{
    return "site-quality\n" . $version . "\n" . strtolower((string) $sha256);
}

/** True when $signature (base64) is one of our keys' signature of this version and this zip. */
function erics_site_quality_release_signed($version, $sha256, $signature)
{
    $signature = base64_decode((string) $signature, true);
    if ($signature === false || strlen($signature) !== 64 || !preg_match('/^[0-9a-f]{64}$/i', (string) $sha256)
        || !function_exists('sodium_crypto_sign_verify_detached')) {
        return false;
    }
    foreach (erics_site_quality_release_keys() as $key) {
        $key = base64_decode((string) $key, true);
        if ($key === false || strlen($key) !== 32) {
            continue;
        }
        try {
            if (sodium_crypto_sign_verify_detached($signature, erics_site_quality_release_message($version, $sha256), $key)) {
                return true;
            }
        } catch (\Throwable $e) {
            continue;
        }
    }
    return false;
}

/**
 * Fetches the zip WordPress was about to download as this plugin's update, and hands it over only when it matches
 * the signature of the newest release this copy knows. Returns the downloaded file's path, or an error that
 * WordPress shows in place of installing anything.
 */
function erics_site_quality_update_fetch(array $release, $package)
{
    $refused = new WP_Error('erics_site_quality_unsigned', 'This update was not installed: its file is not the one Site Quality published.');
    if (!isset($release['version'], $release['signature'])) {
        return $refused;
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    // WordPress would send its own name with the site's address; this download names the plugin and its version.
    $agent = function ($said, $url = '') use ($package) {
        return $url === '' || $url === $package ? erics_site_quality_agent() : $said;
    };
    add_filter('http_headers_useragent', $agent, 99, 2);
    $file = download_url($package, 300);
    remove_filter('http_headers_useragent', $agent, 99);
    if (is_wp_error($file)) {
        return $file;
    }
    if (!erics_site_quality_release_signed($release['version'], (string) hash_file('sha256', $file), $release['signature'])) {
        @unlink($file);
        return $refused;
    }
    return $file;
}

/**
 * Reads what a release.json says and keeps only what is well formed. Null when it names no usable release.
 *
 * @param mixed  $said The decoded file.
 * @param string $from The address it came from.
 */
function erics_site_quality_release_read($said, $from)
{
    $number = '/^\d+(\.\d+){1,3}$/';
    if (!is_array($said) || !is_string($said['version'] ?? null) || !preg_match($number, $said['version'])) {
        return null;
    }
    $package = is_string($said['package'] ?? null) ? $said['package'] : '';
    $place = function ($url) {
        $parts = (array) wp_parse_url($url);
        return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    };
    if (strlen($package) > 500 || !preg_match('#^https?://[^\s<>"\']+\.zip$#i', $package)
        || (stripos($package, 'https://') !== 0 && $place($package) !== $place($from))) {
        return null;
    }
    // Unsigned, it could never be installed: then it is not offered either.
    if (!is_string($said['signature'] ?? null) || !preg_match('#^[A-Za-z0-9+/]{86}==$#', $said['signature'])) {
        return null;
    }
    $release = array('version' => $said['version'], 'package' => $package, 'signature' => $said['signature']);
    foreach (array('requires', 'requires_php', 'tested') as $field) {
        if (is_string($said[$field] ?? null) && preg_match($number, $said[$field])) {
            $release[$field] = $said[$field];
        }
    }
    if (is_string($said['notes'] ?? null) && $said['notes'] !== '') {
        $release['notes'] = substr($said['notes'], 0, 5000);
    }
    return $release;
}

/**
 * The newest release, or null when none is known. The file is asked for at most once a day, whatever the answer:
 * a day in which it could not be read keeps what was known before.
 */
function erics_site_quality_release()
{
    $kept = get_option('erics_site_quality_release', array());
    $kept = is_array($kept) ? $kept : array();
    if (time() - (int) ($kept['checked'] ?? 0) < DAY_IN_SECONDS) {
        return isset($kept['version']) ? $kept : null;
    }
    $from = erics_site_quality_release_url();
    $answer = wp_remote_get($from, array('timeout' => 10, 'user-agent' => erics_site_quality_agent()));
    $release = null;
    if (!is_wp_error($answer) && (int) wp_remote_retrieve_response_code($answer) === 200) {
        $release = erics_site_quality_release_read(json_decode((string) wp_remote_retrieve_body($answer), true), $from);
    }
    if ($release === null) {
        $release = $kept;
        unset($release['checked']);
    }
    $release['checked'] = time();
    update_option('erics_site_quality_release', $release, false);
    return isset($release['version']) ? $release : null;
}

/**
 * "Run on WordPress 7.1" covers every 7.1.x. WordPress compares whole version numbers, and would tell a site on
 * 7.1.5 that the plugin was not tried with its version; so such a site is given its own version number.
 */
function erics_site_quality_update_tested($tested)
{
    $here = (string) get_bloginfo('version');
    return ($tested !== '' && strpos($here, $tested . '.') === 0) ? $here : $tested;
}

/** What WordPress is told about the newest release, in the form it asks for. False when none is known. */
function erics_site_quality_update_offer($file)
{
    $release = erics_site_quality_release();
    if (!$release) {
        return false;
    }
    return array(
        'slug'         => dirname($file),
        'version'      => $release['version'],
        'url'          => 'https://ericsitequality.com/',
        'package'      => $release['package'],
        'requires'     => $release['requires'] ?? '',
        'requires_php' => $release['requires_php'] ?? '',
        'tested'       => erics_site_quality_update_tested($release['tested'] ?? ''),
    );
}

/** What "View details" shows: the plugin's own name and description, and the release's notes when it has any. */
function erics_site_quality_update_details($file)
{
    $release = erics_site_quality_release();
    if (!$release) {
        return false;
    }
    $about = get_file_data(ERICS_SITE_QUALITY_FILE, array('name' => 'Plugin Name', 'author' => 'Author', 'description' => 'Description'));
    $sections = array('description' => '<p>' . esc_html($about['description']) . '</p>');
    if (!empty($release['notes'])) {
        $sections['changelog'] = '<p>' . nl2br(esc_html($release['notes'])) . '</p>';
    }
    return (object) array(
        'name'          => $about['name'],
        'slug'          => dirname($file),
        'version'       => $release['version'],
        'author'        => esc_html($about['author']),
        'homepage'      => 'https://ericsitequality.com/',
        'requires'      => $release['requires'] ?? '',
        'requires_php'  => $release['requires_php'] ?? '',
        'tested'        => erics_site_quality_update_tested($release['tested'] ?? ''),
        'download_link' => $release['package'],
        'sections'      => $sections,
    );
}
