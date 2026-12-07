<?php
/**
 * Makes a key for signing releases.
 *
 *   php tools/release-key.php <file to write the signing key into>
 *
 * The file gets the secret half: keep it off every server and out of the repository, and keep a copy somewhere
 * safe. Whoever has it can publish updates that every installed copy accepts; without it no update can be
 * published under that key. What is printed is the public half, which goes into the list in
 * erics_site_quality_release_keys() (plugin/erics-site-quality/inc/update.php). An existing file is never
 * replaced.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$file = $argv[1] ?? '';
if ($file === '' || !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "usage: php tools/release-key.php <file>\n" . (function_exists('sodium_crypto_sign_keypair') ? '' : "This PHP has no sodium extension.\n"));
    exit(1);
}
$pair = sodium_crypto_sign_keypair();
// 'x': fails when the file is already there.
$handle = @fopen($file, 'x');
if (!$handle) {
    fwrite(STDERR, "Cannot make {$file} (is it there already?).\n");
    exit(1);
}
chmod($file, 0600);
fwrite($handle, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
fclose($handle);
echo "The signing key is in {$file}.\nPublic half, for erics_site_quality_release_keys():\n    '" . base64_encode(sodium_crypto_sign_publickey($pair)) . "',\n";
