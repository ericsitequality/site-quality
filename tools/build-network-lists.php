<?php
/**
 * Builds the lists of data-center networks that the plugin downloads once a week.
 * Runs on the server that publishes the lists, never on a visitor's request:
 *
 *   php tools/build-network-lists.php /path/to/the/site/lists
 *
 * Sources are the companies' own published ranges where they publish them (Amazon, Google Cloud, Oracle,
 * DigitalOcean, Linode, Vultr), and for other hosting companies the address blocks their networks announce,
 * from the public-domain collection ipverse (github.com/ipverse). Companies that carry people's traffic
 * are deliberately NOT here: Cloudflare, Akamai and Fastly (Apple's Private Relay and Cloudflare WARP leave
 * through them), phone carriers and home internet providers.
 * The new files replace the old ones only when the big sources answered and the result looks whole.
 */

define('ABSPATH', __DIR__ . '/');
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
require dirname(__DIR__) . '/plugin/erics-site-quality/inc/networks.php';

/** Hosting companies without a published list, by network number. */
function esq_hosting_networks()
{
    return array(
        8075 => 'Microsoft Azure', 16276 => 'OVH', 24940 => 'Hetzner', 213230 => 'Hetzner Cloud', 51167 => 'Contabo',
        12876 => 'Scaleway', 60781 => 'Leaseweb', 28753 => 'Leaseweb', 45102 => 'Alibaba Cloud', 37963 => 'Alibaba Cloud',
        132203 => 'Tencent Cloud', 45090 => 'Tencent Cloud', 36351 => 'IBM Cloud', 136907 => 'Huawei Cloud',
        8560 => 'IONOS', 47583 => 'Hostinger', 36007 => 'Kamatera', 202053 => 'UpCloud', 197540 => 'netcup',
        36352 => 'ColoCrossing', 8100 => 'QuadraNet', 40676 => 'Psychz', 26496 => 'GoDaddy hosting', 40509 => 'Fly.io',
        49505 => 'Selectel', 200350 => 'Yandex Cloud', 31034 => 'Aruba', 14618 => 'Amazon', 16509 => 'Amazon',
    );
}

function esq_get($url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'network-list-builder'));
    $body = curl_exec($ch);
    $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
    return $ok ? (string) $body : '';
}

/** Ranges out of a "prefix,country,region,city,postal" file (lines starting with # are notes). */
function esq_from_geofeed($text)
{
    $out = array();
    foreach (preg_split('/\R/', (string) $text) as $line) {
        $first = trim(explode(',', $line)[0]);
        if ($first !== '' && $first[0] !== '#' && strpos($first, '/') !== false) {
            $out[] = $first;
        }
    }
    return $out;
}

function esq_collect()
{
    $got = array();
    $aws = json_decode(esq_get('https://ip-ranges.amazonaws.com/ip-ranges.json'), true);
    foreach ((array) ($aws['prefixes'] ?? array()) as $p) {
        if (($p['service'] ?? '') === 'EC2') { $got['Amazon EC2'][] = $p['ip_prefix']; }
    }
    foreach ((array) ($aws['ipv6_prefixes'] ?? array()) as $p) {
        if (($p['service'] ?? '') === 'EC2') { $got['Amazon EC2'][] = $p['ipv6_prefix']; }
    }
    $gcp = json_decode(esq_get('https://www.gstatic.com/ipranges/cloud.json'), true);
    foreach ((array) ($gcp['prefixes'] ?? array()) as $p) {
        $got['Google Cloud'][] = $p['ipv4Prefix'] ?? ($p['ipv6Prefix'] ?? '');
    }
    $oci = json_decode(esq_get('https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json'), true);
    foreach ((array) ($oci['regions'] ?? array()) as $region) {
        foreach (array('cidrs', 'ipv6_cidrs') as $list) {
            foreach ((array) ($region[$list] ?? array()) as $c) {
                if (in_array('OCI', (array) ($c['tags'] ?? array()), true)) { $got['Oracle Cloud'][] = $c['cidr']; }
            }
        }
    }
    $got['DigitalOcean'] = esq_from_geofeed(esq_get('https://digitalocean.com/geo/google.csv'));
    $got['Linode'] = esq_from_geofeed(esq_get('https://geoip.linode.com/'));
    $vultr = json_decode(esq_get('https://geofeed.constant.com/?json'), true);
    foreach ((array) ($vultr['subnets'] ?? array()) as $p) {
        $got['Vultr'][] = $p['ip_prefix'] ?? '';
    }
    foreach (esq_hosting_networks() as $number => $name) {
        foreach (array('as-ip-blocks', 'asn-ip') as $repo) {
            $json = json_decode(esq_get("https://raw.githubusercontent.com/ipverse/{$repo}/master/as/{$number}/aggregated.json"), true);
            if (is_array($json)) {
                $v4 = $json['prefixes']['ipv4'] ?? ($json['subnets']['ipv4'] ?? array());
                $v6 = $json['prefixes']['ipv6'] ?? ($json['subnets']['ipv6'] ?? array());
                foreach (array_merge((array) $v4, (array) $v6) as $p) { $got[$name][] = $p; }
                break;
            }
        }
    }
    return array_filter($got);
}

/** Ranges out of a file shaped {"prefixes":[{"ipv4Prefix":"..."},{"ipv6Prefix":"..."}]}. */
function esq_from_prefixes($json)
{
    $out = array();
    $data = json_decode((string) $json, true);
    foreach ((array) ($data['prefixes'] ?? array()) as $p) {
        $range = $p['ipv4Prefix'] ?? ($p['ipv6Prefix'] ?? '');
        if ($range !== '') { $out[] = $range; }
    }
    return $out;
}

/**
 * The crawlers and fetchers of search engines and AI companies, from the ranges each publishes for its own.
 * A visit from one of these is a program whatever its browser says it is.
 */
function esq_collect_crawlers()
{
    $sources = array(
        'Google common crawlers'         => 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json',
        'Google special crawlers'        => 'https://developers.google.com/static/crawling/ipranges/special-crawlers.json',
        'Google user-triggered fetchers' => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers.json',
        'Google fetchers (Google)'       => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers-google.json',
        'Google agents'                  => 'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json',
        'Bing'                           => 'https://www.bing.com/toolbox/bingbot.json',
        'Apple'                          => 'https://search.developer.apple.com/applebot.json',
        'OpenAI GPTBot'                  => 'https://openai.com/gptbot.json',
        'OpenAI search'                  => 'https://openai.com/searchbot.json',
        'OpenAI ChatGPT-User'            => 'https://openai.com/chatgpt-user.json',
        'OpenAI ads'                     => 'https://openai.com/adsbot.json',
        'Perplexity'                     => 'https://www.perplexity.ai/perplexitybot.json',
        'Perplexity-User'                => 'https://www.perplexity.ai/perplexity-user.json',
    );
    $got = array();
    foreach ($sources as $name => $url) {
        $got[$name] = esq_from_prefixes(esq_get($url));
    }
    return array_filter($got);
}

/** Content networks that pass visitors on and name the visitor in a header: Cloudflare's own published ranges. */
function esq_collect_relays()
{
    $got = array();
    foreach (array('https://www.cloudflare.com/ips-v4/', 'https://www.cloudflare.com/ips-v6/') as $url) {
        foreach (preg_split('/\s+/', esq_get($url)) as $range) {
            if (strpos($range, '/') !== false) { $got['Cloudflare'][] = $range; }
        }
    }
    return $got;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $dir = rtrim($argv[1] ?? '', '/');
    if ($dir === '' || !is_dir($dir)) {
        fwrite(STDERR, "Give the folder to write to.\n");
        exit(2);
    }
    $got = esq_collect();
    $all = array();
    $counts = array();
    foreach ($got as $name => $list) {
        $counts[$name] = count($list);
        $all = array_merge($all, $list);
    }
    $packed = erics_site_quality_pack_ranges($all);
    foreach ($counts as $name => $n) { echo str_pad($name, 20), $n, "\n"; }
    echo "ranges after joining: IPv4 {$packed['n4']}, IPv6 {$packed['n6']}\n";
    if (empty($counts['Amazon EC2']) || empty($counts['Google Cloud']) || $packed['n4'] < 2000 || count($counts) < 12) {
        fwrite(STDERR, "Too little came back; the published lists are left as they were.\n");
        exit(1);
    }
    // The crawlers' own ranges and the content networks. Each kind is only published when its big sources answered.
    $files = array('dc4' => $packed['4'], 'dc6' => $packed['6']);
    $crawlers = esq_collect_crawlers();
    $cr = erics_site_quality_pack_ranges(array_merge(array(), ...array_values($crawlers)));
    foreach ($crawlers as $name => $list) { echo str_pad($name, 32), count($list), "\n"; $counts[$name] = count($list); }
    echo "crawler ranges after joining: IPv4 {$cr['n4']}, IPv6 {$cr['n6']}\n";
    if (!empty($crawlers['Google common crawlers']) && !empty($crawlers['Google fetchers (Google)']) && count($crawlers) >= 9 && $cr['n4'] >= 50) {
        $files['cr4'] = $cr['4'];
        $files['cr6'] = $cr['6'];
    } else {
        fwrite(STDERR, "Too few crawler ranges came back; that list is left as it was.\n");
    }
    $relays = esq_collect_relays();
    $px = erics_site_quality_pack_ranges(array_merge(array(), ...array_values($relays)));
    echo "content network ranges: IPv4 {$px['n4']}, IPv6 {$px['n6']}\n";
    if ($px['n4'] >= 10 && $px['n6'] >= 5) {
        $files['px4'] = $px['4'];
        $files['px6'] = $px['6'];
    } else {
        fwrite(STDERR, "Too few content network ranges came back; that list is left as it was.\n");
    }
    $about = array('built' => gmdate('Y-m-d\TH:i:s\Z'));
    // A list that was left as it was keeps the description it had.
    $had = json_decode((string) @file_get_contents("{$dir}/lists.json"), true);
    foreach (array('cr4', 'cr6', 'px4', 'px6') as $name) {
        if (!isset($files[$name]) && isset($had[$name])) { $about[$name] = $had[$name]; }
    }
    foreach ($files as $name => $bytes) {
        file_put_contents("{$dir}/{$name}.new", $bytes);
        rename("{$dir}/{$name}.new", "{$dir}/{$name}.bin");
        $about[$name] = array('ranges' => intdiv(strlen($bytes), $name[2] === '4' ? 8 : 32), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes));
    }
    $about['sources'] = $counts;
    file_put_contents("{$dir}/lists.json", json_encode($about));
    echo "written to {$dir}\n";
}
