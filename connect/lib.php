<?php
/**
 * Site Quality: the connection service.
 *
 * A site's "Connect Search Console" button sends the person here, this sends them to Google's own
 * sign-in, and Google sends them back here with a one-time code. This service swaps the code for
 * Google's keys (only it holds the app's secret), checks that the Google account really has this
 * site in Search Console, and hands the keys to that site and to nobody else.
 *
 * Nothing is stored here: no accounts, no keys, no log of who connected. The keys are locked for
 * the one site that asked (with a lock only that site can open) and passed back through the browser.
 */

function esq_config()
{
    static $config = null;
    if ($config === null) {
        // The settings file sits one folder above the web folder, where no browser can reach it.
        $file = getenv('ESQ_CONNECT_CONFIG') ?: dirname(__DIR__, 2) . '/connect-config.php';
        $config = is_file($file) ? (array) require $file : array();
        $config += array(
            'client_id'     => '',
            'client_secret' => '',
            'state_key'     => '',
            'callback'      => '',
            'auth_url'      => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url'     => 'https://oauth2.googleapis.com/token',
            'sites_url'     => 'https://www.googleapis.com/webmasters/v3/sites',
            'revoke_url'    => 'https://oauth2.googleapis.com/revoke',
            // Only for tests on one computer: lets a site at http://127.0.0.1 connect.
            'local'         => false,
        );
    }
    return $config;
}

function esq_fail($status, $message)
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
}

function esq_ready()
{
    $c = esq_config();
    if ($c['client_id'] === '' || $c['client_secret'] === '' || strlen($c['state_key']) < 32 || $c['callback'] === '') {
        esq_fail(503, 'Not set up.');
    }
    return $c;
}

function esq_b64($bytes)
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function esq_unb64($text)
{
    $bytes = base64_decode(strtr((string) $text, '-_', '+/'), true);
    return $bytes === false ? '' : $bytes;
}

/**
 * The page a site may be sent back to: its own Site Quality screen and nothing else.
 * Returns the address rebuilt from its parts, or '' when it is not acceptable.
 */
function esq_return_address($url, $local)
{
    $p = parse_url((string) $url);
    if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
        return '';
    }
    $host = strtolower($p['host']);
    $own = $local && in_array($host, array('127.0.0.1', 'localhost'), true);
    if ($p['scheme'] !== 'https' && !($own && $p['scheme'] === 'http')) {
        return '';
    }
    if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
        return '';
    }
    $path = (string) ($p['path'] ?? '');
    if (!preg_match('#^(/[A-Za-z0-9._~-]+)*/wp-admin/admin\.php$#', $path) || ($p['query'] ?? '') !== 'page=erics-site-quality') {
        return '';
    }
    return $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : '') . $path . '?page=erics-site-quality';
}

function esq_pack(array $data, $key)
{
    $body = esq_b64(json_encode($data));
    return $body . '.' . esq_b64(hash_hmac('sha256', $body, $key, true));
}

function esq_unpack($packed, $key, $max_age)
{
    $parts = explode('.', (string) $packed);
    if (count($parts) !== 2 || !hash_equals(esq_b64(hash_hmac('sha256', $parts[0], $key, true)), $parts[1])) {
        return null;
    }
    $data = json_decode(esq_unb64($parts[0]), true);
    if (!is_array($data) || empty($data['t']) || abs(time() - (int) $data['t']) > $max_age) {
        return null;
    }
    return $data;
}

/** One request to Google. Returns array(status, decoded body). */
function esq_http($url, ?array $post = null, $bearer = '')
{
    $ch = curl_init($url);
    $headers = array('Accept: application/json');
    if ($bearer !== '') {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => false,
    ));
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = json_decode((string) $body, true);
    return array($status, is_array($data) ? $data : array());
}

/**
 * The Search Console property of this Google account that covers the site, or ''.
 * A whole-domain property is preferred, then the exact address. An account that only has
 * unverified access does not count.
 */
function esq_property(array $entries, $return)
{
    $p = parse_url($return);
    $host = strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    $bare = strtolower($p['host']);
    $folder = substr($p['path'], 0, -strlen('wp-admin/admin.php'));
    $best = '';
    $rank = 0;
    foreach ($entries as $entry) {
        $site = (string) ($entry['siteUrl'] ?? '');
        if ($site === '' || ($entry['permissionLevel'] ?? '') === 'siteUnverifiedUser') {
            continue;
        }
        $r = 0;
        if (strpos($site, 'sc-domain:') === 0) {
            $domain = strtolower(substr($site, 10));
            if ($domain !== '' && ($bare === $domain || substr($bare, -strlen($domain) - 1) === '.' . $domain)) {
                $r = 4;
            }
        } else {
            $s = parse_url($site);
            $shost = strtolower($s['host'] ?? '') . (isset($s['port']) ? ':' . $s['port'] : '');
            $spath = (string) ($s['path'] ?? '/');
            if ($shost === $host && strpos($folder, $spath) === 0) {
                $r = ($s['scheme'] ?? '') === $p['scheme'] ? 3 : 2;
            }
        }
        if ($r > $rank) {
            $rank = $r;
            $best = $site;
        }
    }
    return $best;
}

/** Sends the browser back to the site with a small form, so nothing sensitive sits in an address. */
function esq_send_back($return, array $fields)
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; form-action " . preg_replace('#^(https?://[^/]+).*$#', '$1', $return));
    echo '<!doctype html><meta charset="utf-8"><title>Site Quality by Eric Lancheres</title>';
    echo '<form id="f" method="post" action="' . htmlspecialchars($return, ENT_QUOTES) . '">';
    foreach ($fields as $name => $value) {
        echo '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES) . '" value="' . htmlspecialchars($value, ENT_QUOTES) . '">';
    }
    echo '<noscript><button type="submit">Continue</button></noscript></form><script>document.getElementById("f").submit()</script>';
    exit;
}
