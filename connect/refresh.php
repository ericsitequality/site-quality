<?php
// Google's working key lasts about an hour. A connected site asks here for the next one, because
// renewing needs the app's secret, which only this service holds. Nothing is kept.
require __DIR__ . '/lib.php';
$c = esq_ready();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$refresh = (string) ($_POST['refresh'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $refresh === '' || strlen($refresh) > 2048) {
    http_response_code(400);
    echo '{"error":"bad_request"}';
    exit;
}
list($status, $token) = esq_http($c['token_url'], array(
    'grant_type'    => 'refresh_token',
    'refresh_token' => $refresh,
    'client_id'     => $c['client_id'],
    'client_secret' => $c['client_secret'],
));
if ($status === 200 && !empty($token['access_token'])) {
    echo json_encode(array('access' => $token['access_token'], 'expires' => (int) ($token['expires_in'] ?? 0)));
    exit;
}
// "invalid_grant" means the person removed the access at Google: the site should show itself as not connected.
http_response_code($status === 400 || $status === 401 ? 401 : 502);
echo json_encode(array('error' => ($token['error'] ?? '') === 'invalid_grant' ? 'gone' : 'google'));
