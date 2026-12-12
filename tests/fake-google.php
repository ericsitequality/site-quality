<?php
// A stand-in for Google on this computer, for tests only. It plays the sign-in page, the key desk and
// the list of Search Console properties. What it answers is steered by small files in ESQ_FAKE_DIR.
$dir = getenv('ESQ_FAKE_DIR');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/auth') {
    $q = $_GET;
    file_put_contents("$dir/auth.json", json_encode($q));
    $back = $q['redirect_uri'] . '?state=' . rawurlencode($q['state']) . (is_file("$dir/deny") ? '&error=access_denied' : '&code=fake-code');
    header('Location: ' . $back, true, 302);
    exit;
}
if ($path === '/token') {
    if (($_POST['client_secret'] ?? '') !== 'test-secret' || ($_POST['client_id'] ?? '') !== 'test-client') {
        http_response_code(401);
        echo '{"error":"invalid_client"}';
        exit;
    }
    if (($_POST['grant_type'] ?? '') === 'authorization_code' && ($_POST['code'] ?? '') === 'fake-code') {
        echo '{"access_token":"at-1","refresh_token":"rt-1","expires_in":3600,"token_type":"Bearer"}';
        exit;
    }
    if (($_POST['grant_type'] ?? '') === 'refresh_token' && ($_POST['refresh_token'] ?? '') === 'rt-1' && !is_file("$dir/gone")) {
        echo '{"access_token":"at-2","expires_in":3600,"token_type":"Bearer"}';
        exit;
    }
    http_response_code(400);
    echo '{"error":"invalid_grant"}';
    exit;
}
if ($path === '/sites') {
    if (!preg_match('/^Bearer at-\d$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        http_response_code(401);
        echo '{"error":{"message":"no key"}}';
        exit;
    }
    echo is_file("$dir/sites.json") ? file_get_contents("$dir/sites.json") : '{"siteEntry":[{"siteUrl":"http://127.0.0.1:8793/","permissionLevel":"siteOwner"}]}';
    exit;
}
if ($path === '/revoke') {
    file_put_contents("$dir/revoked.log", ($_POST['token'] ?? '') . "\n", FILE_APPEND);
    echo '{}';
    exit;
}
if (strpos($path, '/searchAnalytics/query') !== false) {
    $ask = json_decode(file_get_contents('php://input'), true);
    // The two long asks of the last 12 months (3 months, and the 9 before them) can have answers of their own.
    $span = (strtotime($ask['endDate']) - strtotime($ask['startDate'])) / 86400 + 1;
    $file = 'search.json';
    if ($span > 80) {
        $long = $span > 200 ? 'search-earlier.json' : 'search-recent.json';
        file_put_contents("$dir/search-year.log", json_encode($ask) . "\n", FILE_APPEND);
        $file = is_file("$dir/$long") ? $long : $file;
    } else {
        file_put_contents("$dir/search-asked.json", json_encode($ask));
    }
    $all = is_file("$dir/$file") ? json_decode(file_get_contents("$dir/$file"), true) : array();
    $rows = array();
    foreach (array_slice($all, (int) ($ask['startRow'] ?? 0), (int) ($ask['rowLimit'] ?? 1000)) as $r) {
        $rows[] = array('keys' => array($r[0]), 'clicks' => $r[1], 'impressions' => $r[2], 'ctr' => 0, 'position' => $r[3] ?? 1);
    }
    echo json_encode(array('responseAggregationType' => 'byPage', 'rows' => $rows));
    exit;
}
if (strpos($path, '/urlInspection/index:inspect') !== false) {
    if (is_file("$dir/quota")) {
        http_response_code(429);
        echo '{"error":{"message":"Quota exceeded"}}';
        exit;
    }
    $ask = json_decode(file_get_contents('php://input'), true);
    file_put_contents("$dir/inspect.log", $ask['inspectionUrl'] . "\n", FILE_APPEND);
    $known = is_file("$dir/inspect.json") ? json_decode(file_get_contents("$dir/inspect.json"), true) : array();
    $r = $known[parse_url($ask['inspectionUrl'], PHP_URL_PATH)] ?? array('PASS', 'Submitted and indexed', '2026-11-20T08:00:00Z');
    echo json_encode(array('inspectionResult' => array('indexStatusResult' => array(
        'verdict' => $r[0], 'coverageState' => $r[1], 'lastCrawlTime' => $r[2] ?? null, 'googleCanonical' => $ask['inspectionUrl'],
    ))));
    exit;
}
http_response_code(404);
echo '{}';
