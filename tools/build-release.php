<?php
/**
 * Makes a release of the plugin: its zip, and the release.json that installed copies read to learn of it.
 *
 *   php tools/build-release.php <folder to write into> <address that folder is served at> --key=<signing key file> [--tested=7.1] [--notes=notes.txt] [--plugin=path]
 *
 *   php tools/build-release.php ./release https://example.com/download/ --key=/path/to/release.key --tested=7.1 --notes=notes.txt
 *
 * writes ./release/site-quality-<version>.zip and ./release/release.json. Upload the zip first and release.json
 * last: a site that reads release.json must find the zip it names. The version, the oldest WordPress and the
 * oldest PHP are read from the plugin's main file.
 *
 * The release is signed with the key in the file named by --key (made by tools/release-key.php); installed
 * copies install nothing that is not signed. That file never goes on a server or into the repository.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$args = array_slice($argv, 1);
$named = array();
$plain = array();
foreach ($args as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
        $named[$m[1]] = $m[2];
    } else {
        $plain[] = $arg;
    }
}
if (count($plain) !== 2 || !isset($named['key']) || !class_exists('ZipArchive') || !function_exists('sodium_crypto_sign_detached')) {
    fwrite(STDERR, "usage: php tools/build-release.php <folder> <address of that folder> --key=<signing key file> [--tested=7.1] [--notes=file] [--plugin=path]\n"
        . (class_exists('ZipArchive') ? '' : "This PHP has no zip extension.\n")
        . (function_exists('sodium_crypto_sign_detached') ? '' : "This PHP has no sodium extension.\n"));
    exit(1);
}
$secret = base64_decode(trim((string) @file_get_contents($named['key'])), true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "The signing key file could not be read, or is not a key made by tools/release-key.php.\n");
    exit(1);
}
list($out, $base) = $plain;
$plugin = rtrim($named['plugin'] ?? dirname(__DIR__) . '/plugin/erics-site-quality', '/');
$main = (string) @file_get_contents($plugin . '/erics-site-quality.php');
$header = function ($name) use ($main) {
    return preg_match('/^[ \t\/*#@]*' . preg_quote($name, '/') . ':(.*)$/mi', $main, $m) ? trim($m[1]) : '';
};
$version = $header('Version');
if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || !preg_match("/define\('ERICS_SITE_QUALITY_VERSION', '" . preg_quote($version, '/') . "'\)/", $main)) {
    fwrite(STDERR, "The main file's two version lines do not agree, or were not found.\n");
    exit(1);
}
if (!preg_match('#^https?://\S+/$#', $base)) {
    fwrite(STDERR, "The address must start with http and end with a slash.\n");
    exit(1);
}
if (!is_dir($out) && !mkdir($out, 0755, true)) {
    fwrite(STDERR, "Cannot make {$out}.\n");
    exit(1);
}

$name = 'site-quality-' . $version . '.zip';
$zip = new ZipArchive();
if ($zip->open($out . '/' . $name, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot write {$out}/{$name}.\n");
    exit(1);
}
$files = 0;
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
$paths = array();
foreach ($walk as $file) {
    if ($file->isFile() && $file->getFilename()[0] !== '.') {
        $paths[] = $file->getPathname();
    }
}
sort($paths);
foreach ($paths as $path) {
    // One folder in the zip, named as the plugin's folder is on a site.
    $zip->addFile($path, 'erics-site-quality/' . ltrim(substr($path, strlen($plugin)), '/'));
    $files++;
}
$zip->close();

// Signed: the version together with the zip's SHA-256 (as inc/update.php reads it back).
$signed = "site-quality\n" . $version . "\n" . hash_file('sha256', $out . '/' . $name);
$release = array('version' => $version, 'package' => $base . $name, 'signature' => base64_encode(sodium_crypto_sign_detached($signed, $secret)));
if ($header('Requires at least') !== '') {
    $release['requires'] = $header('Requires at least');
}
if ($header('Requires PHP') !== '') {
    $release['requires_php'] = $header('Requires PHP');
}
if (isset($named['tested'])) {
    $release['tested'] = $named['tested'];
}
if (isset($named['notes'])) {
    $release['notes'] = trim((string) file_get_contents($named['notes']));
}
file_put_contents($out . '/release.json', json_encode($release, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "{$name}: {$files} files, " . filesize($out . '/' . $name) . " bytes, sha256 " . hash_file('sha256', $out . '/' . $name) . "\n";
echo "release.json: version {$version}, package {$release['package']}, signed with the key whose public half is "
    . base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) . "\n";
