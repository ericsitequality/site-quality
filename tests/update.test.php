<?php
/**
 * News of a newer version, checked inside the separate local WordPress copy (run through tests/update.test.sh,
 * which puts a made-up release where that copy can read it). Never run against a real site.
 */
if (strpos((string) get_option('home'), '127.0.0.1') === false || !defined('ESQ_UPDATE_TEST')) {
    WP_CLI::error('This is not the local test copy, or it was not started by tests/update.test.sh.');
}
require_once WP_PLUGIN_DIR . '/erics-site-quality/inc/update.php';
$failed = 0;
$checks = 0;
$check = function ($what, $got, $want) use (&$failed, &$checks) {
    $checks++;
    if ($got !== $want) {
        $failed++;
        echo "FAIL  {$what}\n      got  " . json_encode($got) . "\n      want " . json_encode($want) . "\n";
    }
};
$file = plugin_basename(ERICS_SITE_QUALITY_FILE);
$from = 'https://example.org/release.json';
$now = ERICS_SITE_QUALITY_VERSION;
$sig = str_repeat('A', 86) . '==';

// What a release.json may say.
$check('read: a whole description', erics_site_quality_release_read(array('version' => '1.2.3', 'package' => 'https://example.org/d/x.zip', 'signature' => $sig, 'requires' => '6.0', 'requires_php' => '7.4', 'tested' => '7.1', 'notes' => "One\nTwo", 'more' => 1), $from),
    array('version' => '1.2.3', 'package' => 'https://example.org/d/x.zip', 'signature' => $sig, 'requires' => '6.0', 'requires_php' => '7.4', 'tested' => '7.1', 'notes' => "One\nTwo"));
$check('read: the zip may be on another https site', erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://other.example/x.zip', 'signature' => $sig), $from), array('version' => '1.2', 'package' => 'https://other.example/x.zip', 'signature' => $sig));
$check('read: a plain http zip only from where the description came from', array(
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'http://other.example/x.zip', 'signature' => $sig), $from),
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'http://127.0.0.1:8797/a/x.zip', 'signature' => $sig), 'http://127.0.0.1:8797/a/release.json') !== null,
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'http://127.0.0.1:9999/a/x.zip', 'signature' => $sig), 'http://127.0.0.1:8797/a/release.json'),
), array(null, true, null));
$check('read: refused without a version, with an odd one, without a zip', array(
    erics_site_quality_release_read(array('package' => 'https://example.org/x.zip', 'signature' => $sig), $from),
    erics_site_quality_release_read(array('version' => '1.2 beta', 'package' => 'https://example.org/x.zip', 'signature' => $sig), $from),
    erics_site_quality_release_read(array('version' => '1.2', 'signature' => $sig), $from),
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://example.org/x.php', 'signature' => $sig), $from),
    erics_site_quality_release_read('nothing', $from),
), array(null, null, null, null, null));
$check('read: refused without a signature, or with something that is not one', array(
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://example.org/x.zip'), $from),
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://example.org/x.zip', 'signature' => 'yes'), $from),
    erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://example.org/x.zip', 'signature' => array($sig)), $from),
), array(null, null, null));
$check('read: odd extras are dropped, the release stays', erics_site_quality_release_read(array('version' => '1.2', 'package' => 'https://example.org/x.zip', 'signature' => $sig, 'tested' => 'yes', 'notes' => array('x')), $from), array('version' => '1.2', 'package' => 'https://example.org/x.zip', 'signature' => $sig));

// The signature: of this version and this zip, by a key this copy knows.
$made = json_decode((string) file_get_contents(WP_CONTENT_DIR . '/uploads/esq-release-test/release.json'), true);
$sha = hash_file('sha256', WP_CONTENT_DIR . '/uploads/esq-release-test/site-quality-99.0.0.zip');
$other = sodium_crypto_sign_keypair();
$check('signed: the release as it was built', erics_site_quality_release_signed('99.0.0', $sha, $made['signature']), true);
$check('signed: not as another version, not for another zip, not by another key, not without one', array(
    erics_site_quality_release_signed('99.0.1', $sha, $made['signature']),
    erics_site_quality_release_signed('99.0.0', hash('sha256', 'another zip'), $made['signature']),
    erics_site_quality_release_signed('99.0.0', $sha, base64_encode(sodium_crypto_sign_detached(erics_site_quality_release_message('99.0.0', $sha), sodium_crypto_sign_secretkey($other)))),
    erics_site_quality_release_signed('99.0.0', $sha, ''),
    erics_site_quality_release_signed('99.0.0', $sha, $sig),
), array(false, false, false, false, false));

// WordPress looks for updates three times: the file is read once, and the call names the plugin and nothing else.
delete_option('erics_site_quality_release');
delete_site_transient('update_plugins');
$GLOBALS['esq_test_calls'] = array();
wp_update_plugins();
delete_site_transient('update_plugins');
wp_update_plugins();
delete_site_transient('update_plugins');
wp_update_plugins();
$ours = array_values(array_filter($GLOBALS['esq_test_calls'], function ($c) { return strpos($c[0], 'release.json') !== false; }));
$check('asked once in three looks', count($ours), 1);
$check('the call says the plugin and its version only', $ours[0][1] ?? null, 'SiteQuality/' . $now);
$found = get_site_transient('update_plugins');
$offer = $found->response[$file] ?? null;
$check('WordPress has the update', array($offer->new_version ?? null, $offer->package ?? null, $offer->id ?? null, $offer->slug ?? null, $offer->tested ?? null, $offer->requires_php ?? null),
    array('99.0.0', ESQ_UPDATE_TEST . 'site-quality-99.0.0.zip', 'https://ericsitequality.com/', 'erics-site-quality', erics_site_quality_update_tested('7.1'), '7.4'));
$here = (string) get_bloginfo('version');
$branch = implode('.', array_slice(explode('.', $here), 0, 2));
$check('run on 7.1 covers 7.1.5: a site on that branch is given its own version', array(
    $branch === $here ? $here : erics_site_quality_update_tested($branch),
    erics_site_quality_update_tested('1.0'),
    erics_site_quality_update_tested(''),
    erics_site_quality_update_tested($here),
), array($here, '1.0', '', $here));
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
$details = plugins_api('plugin_information', array('slug' => 'erics-site-quality'));
$check('"View details" has the name, the version and the notes', array(is_wp_error($details) ? 'error' : $details->name, $details->version ?? null, strpos($details->sections['changelog'] ?? '', 'A made-up release') !== false, isset($details->sections['description'])),
    array('Site Quality by Eric Lancheres', '99.0.0', true, true));
$other = plugins_api('plugin_information', array('slug' => 'some-other-plugin'));
$check('another plugin\'s details are left alone', is_object($other) && ($other->name ?? '') === 'Site Quality by Eric Lancheres', false);

// The newest release is the one installed: nothing is offered, and WordPress still knows the plugin (so the
// switch for automatic updates is there).
update_option('erics_site_quality_release', array('version' => $now, 'package' => ESQ_UPDATE_TEST . 'x.zip', 'checked' => time()), false);
delete_site_transient('update_plugins');
wp_update_plugins();
$found = get_site_transient('update_plugins');
$check('up to date: no update offered, the plugin is known', array(isset($found->response[$file]), ($found->no_update[$file]->new_version ?? null)), array(false, $now));

// A day later the file cannot be read: what was known is kept, and it is not asked for again that day.
update_option('erics_site_quality_release', array('version' => '98.0.0', 'package' => ESQ_UPDATE_TEST . 'x.zip', 'checked' => time() - DAY_IN_SECONDS - 5), false);
$GLOBALS['esq_test_break'] = true;
$GLOBALS['esq_test_calls'] = array();
$first = erics_site_quality_release();
$second = erics_site_quality_release();
$GLOBALS['esq_test_break'] = false;
$check('unreadable: the last known release stays, one try', array($first['version'] ?? null, $second['version'] ?? null, count($GLOBALS['esq_test_calls']), time() - (int) $first['checked'] < 5), array('98.0.0', '98.0.0', 1, true));
delete_option('erics_site_quality_release');
$check('nothing known: nothing offered', array(erics_site_quality_update_offer($file) === false || is_array(erics_site_quality_update_offer($file))), array(true));

delete_option('erics_site_quality_release');
delete_site_transient('update_plugins');
echo ($failed ? 'FAILED' : 'ok') . ": {$checks} checks, {$failed} failed\n";
if ($failed) {
    exit(1);
}
