<?php
// Step two: Google sends the person back here. Swap the one-time code for keys, make sure this
// Google account has the site in Search Console, lock the keys for that site and send them over.
require __DIR__ . '/lib.php';
$c = esq_ready();

$packed = esq_unpack($_GET['state'] ?? '', $c['state_key'], 900);
if ($packed === null || esq_return_address($packed['r'] ?? '', $c['local']) !== ($packed['r'] ?? null)) {
    esq_fail(400, 'This sign-in took too long or did not start on your site. Go back to your site and press Connect again.');
}
$return = $packed['r'];
$back = array('esq_state' => (string) $packed['s']);

if (isset($_GET['error']) || empty($_GET['code'])) {
    esq_send_back($return, $back + array('esq_error' => 'declined'));
}

list($status, $token) = esq_http($c['token_url'], array(
    'grant_type'    => 'authorization_code',
    'code'          => (string) $_GET['code'],
    'client_id'     => $c['client_id'],
    'client_secret' => $c['client_secret'],
    'redirect_uri'  => $c['callback'],
));
if ($status !== 200 || empty($token['access_token']) || empty($token['refresh_token'])) {
    esq_send_back($return, $back + array('esq_error' => 'google'));
}

list($status, $sites) = esq_http($c['sites_url'], null, $token['access_token']);
$property = $status === 200 ? esq_property((array) ($sites['siteEntry'] ?? array()), $return) : '';
if ($property === '') {
    // The account has no say over this site in Search Console: the keys go nowhere and are cancelled.
    esq_http($c['revoke_url'], array('token' => $token['refresh_token']));
    esq_send_back($return, $back + array('esq_error' => $status === 200 ? 'no_property' : 'google'));
}

$sealed = sodium_crypto_box_seal(json_encode(array(
    'v'        => 1,
    'refresh'  => $token['refresh_token'],
    'access'   => $token['access_token'],
    'expires'  => (int) ($token['expires_in'] ?? 0),
    'property' => $property,
)), esq_unb64($packed['k']));
esq_send_back($return, $back + array('esq_google' => esq_b64($sealed)));
