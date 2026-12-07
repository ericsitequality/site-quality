<?php
/**
 * Site Quality: the lists of data-center networks.
 *
 * A visitor who never touches the page and connects from a cloud or hosting company is a program in a
 * normal-looking browser, not a reader. To know that, the collector needs the address ranges of those
 * companies. This file packs such ranges into the two small files the collector reads (dc4.bin, dc6.bin)
 * and, once a week, fetches a fresh copy that is built from the companies' own published ranges.
 * Nothing about any visitor is sent anywhere: the site only downloads a public list.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** First and last address of a range written as "198.51.100.0/24" or "2001:db8::/32", in packed form. */
function erics_site_quality_cidr_range($cidr)
{
    $parts = explode('/', trim((string) $cidr), 2);
    $start = @inet_pton($parts[0]);
    if ($start === false) {
        return null;
    }
    $width = strlen($start);
    $bits = isset($parts[1]) && $parts[1] !== '' ? (int) $parts[1] : 8 * $width;
    if ($bits < 0 || $bits > 8 * $width) {
        return null;
    }
    $end = $start;
    for ($i = 0; $i < $width; $i++) {
        $keep = max(0, min(8, $bits - 8 * $i));
        $mask = (0xff << (8 - $keep)) & 0xff;
        $start[$i] = chr(ord($start[$i]) & $mask);
        $end[$i] = chr((ord($end[$i]) & $mask) | (~$mask & 0xff));
    }
    return array($start, $end);
}

/**
 * Packs a list of ranges into the collector's format: for each address family, ranges sorted by first
 * address, overlapping ones joined, each written as first address then last address.
 *
 * @return array '4' and '6': the packed bytes; 'n4' and 'n6': how many ranges each holds.
 */
function erics_site_quality_pack_ranges(array $cidrs)
{
    $by = array(4 => array(), 16 => array());
    foreach ($cidrs as $cidr) {
        $range = erics_site_quality_cidr_range($cidr);
        if ($range !== null) {
            $by[strlen($range[0])][] = $range;
        }
    }
    $out = array();
    foreach ($by as $width => $ranges) {
        usort($ranges, function ($a, $b) {
            return strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]);
        });
        $joined = array();
        foreach ($ranges as $range) {
            $last = count($joined) - 1;
            if ($last >= 0 && strcmp($range[0], $joined[$last][1]) <= 0) {
                if (strcmp($range[1], $joined[$last][1]) > 0) {
                    $joined[$last][1] = $range[1];
                }
            } else {
                $joined[] = $range;
            }
        }
        $packed = '';
        foreach ($joined as $range) {
            $packed .= $range[0] . $range[1];
        }
        $key = $width === 4 ? '4' : '6';
        $out[$key] = $packed;
        $out['n' . $key] = count($joined);
    }
    return $out;
}

/** Where fresh lists come from. */
function erics_site_quality_lists_base()
{
    return trailingslashit(defined('ERICS_SITE_QUALITY_LISTS') ? ERICS_SITE_QUALITY_LISTS : 'https://ericsitequality.com/lists/');
}

/**
 * Fetches a fresh copy of the lists when the last check is over a week old. A download is only put in
 * place when it is whole: the right size and the fingerprint its description names.
 *
 * @return string 'fresh', 'current', or a short reason it was left alone.
 */
function erics_site_quality_networks_refresh($force = false)
{
    $state = get_option('erics_site_quality_networks', array());
    $state = is_array($state) ? $state : array();
    if (!$force && time() - (int) ($state['checked'] ?? 0) < WEEK_IN_SECONDS) {
        return 'current';
    }
    $state['checked'] = time();
    update_option('erics_site_quality_networks', $state, false);

    $base = erics_site_quality_lists_base();
    $answer = wp_remote_get($base . 'lists.json', array('timeout' => 20, 'user-agent' => erics_site_quality_agent()));
    $about = is_wp_error($answer) ? null : json_decode((string) wp_remote_retrieve_body($answer), true);
    if (!is_array($about) || empty($about['dc4']['sha256']) || empty($about['dc6']['sha256'])) {
        return 'no description';
    }
    if (($about['built'] ?? '') === ($state['built'] ?? null)) {
        return 'current';
    }
    $files = array();
    // dc: data centers. cr: the crawlers of search engines and AI companies. px: content networks that pass
    // visitors on. The last two came later: a description that does not name them yet leaves the shipped ones in use.
    foreach (array('dc4' => 8, 'dc6' => 32, 'cr4' => 8, 'cr6' => 32, 'px4' => 8, 'px6' => 32) as $name => $record) {
        if (empty($about[$name]['sha256'])) {
            continue;
        }
        $got = wp_remote_get($base . $name . '.bin', array('timeout' => 60, 'user-agent' => erics_site_quality_agent()));
        $bytes = is_wp_error($got) ? '' : (string) wp_remote_retrieve_body($got);
        if ($bytes === '' || strlen($bytes) % $record !== 0 || !hash_equals((string) $about[$name]['sha256'], hash('sha256', $bytes))) {
            return 'download not whole';
        }
        $files[$name] = $bytes;
    }
    $dir = WP_CONTENT_DIR . '/uploads/erics-site-quality';
    if (!wp_mkdir_p($dir)) {
        return 'cannot write';
    }
    foreach ($files as $name => $bytes) {
        $temp = $dir . '/' . $name . '.new';
        if (file_put_contents($temp, $bytes) !== strlen($bytes) || !rename($temp, $dir . '/' . $name . '.bin')) {
            return 'cannot write';
        }
    }
    $state['built'] = (string) ($about['built'] ?? '');
    update_option('erics_site_quality_networks', $state, false);
    return 'fresh';
}
