<?php
// Step one: a site's Connect button lands here. Check where it wants to be sent back to, then go to Google's sign-in.
require __DIR__ . '/lib.php';
$c = esq_ready();

$return = esq_return_address($_GET['return'] ?? '', $c['local']);
$key = (string) ($_GET['key'] ?? '');
$state = (string) ($_GET['state'] ?? '');
if ($return === '' || strlen(esq_unb64($key)) !== 32 || !preg_match('/^[A-Za-z0-9]{16,64}$/', $state)) {
    esq_fail(400, 'This link is not complete. Go back to your site and press Connect again.');
}

header('Cache-Control: no-store');
header('Location: ' . $c['auth_url'] . '?' . http_build_query(array(
    'client_id'     => $c['client_id'],
    'redirect_uri'  => $c['callback'],
    'response_type' => 'code',
    'scope'         => 'https://www.googleapis.com/auth/webmasters.readonly',
    'access_type'   => 'offline',
    'prompt'        => 'consent',
    'state'         => esq_pack(array('r' => $return, 'k' => $key, 's' => $state, 't' => time()), $c['state_key']),
)), true, 302);
