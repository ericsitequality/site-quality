<?php
/**
 * Site Quality: the summary the URL browser reads.
 *
 * One row per address: where it sits, how long it is, its figures for the chosen period, its verdict.
 * The build runs in small steps so a site with 100,000 pages never ties up a request: each call works
 * until its time is up, remembers where it stopped, and the next call carries on.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/stats.php';
require_once __DIR__ . '/baseline.php';
require_once __DIR__ . '/storage.php';

/**
 * The rules for a verdict, all in one place.
 *
 * min_visits   timed visits by people a page needs in the period before it gets a score and a level
 * low_score    a score under this is low quality ("Readers leave fast")
 * quick_share  so is a page with a score whose quick exits are this percent or more, whatever the score: a few
 *              long visits do not make up for most people leaving at once
 * good_score   a score of this or more is good; between the two a page is fair
 * thin_words   fewer words than this is thin. Only said of a post or a page, never of a product or another kind
 *              of page, nor of the front page, a page the site's settings name, or a helper page every site
 *              has such as contact or privacy (few words say nothing against those), and only while it has no
 *              score yet: once people
 *              have been timed on a page, what they did there is the verdict, whatever the page's length.
 * site_visits  timed visits the whole site needs in the chosen days before its score is shown
 * index_days   days after publishing before "Google keeps it out of its index" counts against a page
 * dead_days    a page must be older than this, with no click from Google in the last 12 months, to be called
 *              "No Google visits"; a younger page is not judged on it
 * good_place   an average place in Google of this or better (with impressions in the last 3 months) keeps a page
 *              from being said to have no Google visits for missing clicks alone: Google rates the page
 * lost_clicks  clicks a page needs in the 9 months before the last 3 for "none in the last 3" to mean it lost them
 *
 * A page is low quality only on a sign that it is: see erics_site_quality_signs(). No sign yet is "not judged".
 * Missing visits from Google are not such a sign: a page can be good and simply not be found.
 *
 * The length of a page sets no expectation: a short page and a long one that hold people equally long are
 * equally good.
 */
function erics_site_quality_rules()
{
    return array(
        'min_visits'  => 5,
        'low_score'   => 50,
        'quick_share' => 60,
        'good_score'  => 70,
        'thin_words'  => 300,
        'site_visits' => 30,
        'index_days'  => 7,
        'dead_days'   => 365,
        'good_place'  => 20,
        'lost_clicks' => 5,
    );
}

/**
 * What is noted about a page. A page can carry several signs; each has its own bit in esq_pages.signs.
 *
 * Signs that the page is low quality:
 *  1  Not indexed            Google looked at the page and keeps it out of its index, a week after publishing
 *  2  Readers leave fast     people who arrive leave within seconds: a score under low_score, or quick exits
 *                            of quick_share percent or more. A quick exit is a visit that left within 15 seconds
 *                            without following a link: a visit that follows a link is a good visit however short,
 *                            so a page people pass through on their way, such as a front page, is not held to this
 * 32  Thin                   few words, on a post or page nobody has been timed on yet
 *
 * Signs that Google sends nobody. They say how well the page is found, not how good it is, so they never make
 * a page low quality:
 *  4  No Google visits       in the index, over a year old, no click from Google in 12 months
 *  8  Never shown by Google  the same, and Google did not show it in its results once in those 12 months
 * 16  Lost its Google visits clicks in the 9 months before, none in the last 3
 *
 * The clicks are Search Console's, which counts its web results only and runs days behind. So a visit this site
 * timed itself as coming from Google overrules them: none of the three is noted on a page that had such a visit
 * in the same months (12 for signs 4 and 8, the last 3 for sign 16).
 *
 * Signs 4 and 16 are not noted on a page Google places at good_place or better: there the missing clicks are
 * about the title or one more push. A page people read well (a score of good_score or more) is good whatever
 * Google does with it: a sales page kept out of the index on purpose is one. It still carries signs 4, 8 and
 * 16, so a page that reads well and is not found can be told from the rest.
 *
 * The level (esq_pages.cls): 1 low quality (sign 1, 2 or 32), 2 good, 3 fair, 0 no score yet, and 4 for a page
 * with no score yet that Google sends nobody to (sign 4, 8 or 16 and no sign of low quality).
 */
function erics_site_quality_signs()
{
    return array(1 => 'Not indexed', 2 => 'Readers leave fast', 4 => 'No Google visits', 8 => 'Never shown by Google', 16 => 'Lost its Google visits', 32 => 'Thin');
}

/** Periods the browser offers, in days. */
function erics_site_quality_periods()
{
    return array(7, 28, 90);
}

function erics_site_quality_period()
{
    $days = (int) get_option('erics_site_quality_period', 28);
    return in_array($days, erics_site_quality_periods(), true) ? $days : 28;
}

/** First day of the period, counting today as its last day. */
function erics_site_quality_since($days)
{
    return gmdate('Y-m-d', time() - 86400 * (max(1, (int) $days) - 1));
}

/** How far back a range of the person's own choosing may begin: the site's days are kept for this long. */
const ERICS_SITE_QUALITY_RANGE_DAYS = 400;

/**
 * The days the figures are read from: the last 7, 28 or 90 days to today, or a range of the person's own choosing.
 *
 * $key  null for what is chosen now; else "28" (that many days to today) or "2026-11-03:2026-11-20" (first and
 *       last day of a range). Anything else, a range that ends after today, or one that begins before the days
 *       that are kept, is read as the last 28 days.
 *
 * Returns key (as above; it names the choice, so two summaries with the same key cover the same choice), from and
 * to (first and last day), days (how many) and custom (true for a range).
 */
function erics_site_quality_span($key = null)
{
    if ($key === null) {
        $key = (string) get_option('erics_site_quality_range', '');
        if (!erics_site_quality_span($key)['custom']) {
            $key = (string) erics_site_quality_period();
        }
    }
    $key = (string) $key;
    $today = gmdate('Y-m-d');
    if (preg_match('/^(\d{4})-(\d\d)-(\d\d):(\d{4})-(\d\d)-(\d\d)$/', $key, $m)
        && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && checkdate((int) $m[5], (int) $m[6], (int) $m[4])) {
        list($from, $to) = explode(':', $key);
        if ($from <= $to && $to <= $today && $from >= gmdate('Y-m-d', time() - 86400 * (ERICS_SITE_QUALITY_RANGE_DAYS - 1))) {
            $days = (int) round((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / 86400) + 1;
            return array('key' => $key, 'from' => $from, 'to' => $to, 'days' => $days, 'custom' => true);
        }
    }
    $days = in_array((int) $key, erics_site_quality_periods(), true) ? (int) $key : 28;
    return array('key' => (string) $days, 'from' => erics_site_quality_since($days), 'to' => $today, 'days' => $days, 'custom' => false);
}

/** Explicit noindex settings. $pages is a plugin table name or a fixed SQL alias. */
function erics_site_quality_noindex_sql($wpdb, $pages)
{
    $kind = erics_site_quality_noindex_kind();
    $switches = array(
        'yoast' => "m.meta_key = '_yoast_wpseo_meta-robots-noindex' AND m.meta_value = '1'",
        'rankmath' => "m.meta_key = 'rank_math_robots' AND m.meta_value LIKE '%\"noindex\"%'",
        'seopress' => "m.meta_key = '_seopress_robots_index' AND m.meta_value = 'yes'",
    );
    $switch = $switches[$kind] ?? '0';
    return "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = {$pages}.pid AND
        ((m.meta_key = '_esq_noindex' AND m.meta_value = 'own') OR ({$switch})))";
}

function erics_site_quality_pages_table($wpdb)
{
    return $wpdb->prefix . 'esq_pages';
}

/** Post types whose single pages visitors can open. */
function erics_site_quality_post_types()
{
    $types = get_post_types(array('public' => true), 'names');
    unset($types['attachment']);
    return array_values($types);
}

/**
 * A stored piece of text as its words would be read: markup, shortcode tags and entities out. The end of a
 * paragraph, a list item, a heading or a table cell also ends a word, so text stored on one line
 * ("...end.</p><p>Next...") does not lose a word at every such place.
 */
function erics_site_quality_plain($text)
{
    $text = preg_replace('/\[\/?[A-Za-z][^\[\]]*\]/', ' ', (string) $text);
    $text = preg_replace('/<\/?(?:p|div|br|li|ul|ol|h[1-6]|table|tr|td|th|section|article|blockquote|figure|figcaption|dt|dd|hr)\b/i', ' $0', $text);
    return trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8'));
}

/**
 * The pieces of text inside a stored field, added to $out: the value itself, or the text values inside it when
 * the field holds a list (serialized or JSON, the way page builders and field plugins keep theirs). Styling,
 * code and addresses are left out by the name they are kept under.
 */
function erics_site_quality_texts($value, array &$out, $depth = 0)
{
    if ($depth > 30 || count($out) >= 4000) {
        return;
    }
    if (is_array($value) || is_object($value)) {
        foreach ((array) $value as $key => $inner) {
            if (is_string($key) && preg_match('/css|style|script|class|font|url|link|href|src|selector|color/i', $key)) {
                continue;
            }
            erics_site_quality_texts($inner, $out, $depth + 1);
        }
        return;
    }
    if (!is_string($value) || strlen($value) < 12) {
        return;
    }
    $first = $value[0];
    if (($first === 'a' || $first === 'O') && is_serialized($value)) {
        $data = @unserialize(trim($value), array('allowed_classes' => false));
        if (is_array($data) || is_object($data)) {
            erics_site_quality_texts($data, $out, $depth + 1);
        }
        return;
    }
    if ($first === '{' || $first === '[') {
        $data = json_decode($value, true);
        if (is_array($data)) {
            erics_site_quality_texts($data, $out, $depth + 1);
            return;
        }
        if ($first === '{') {
            return;
        }
    }
    $out[] = $value;
}

/** The text of the saved patterns a page's blocks point to (`wp:block` with a ref): it is kept in a post of its own. */
function erics_site_quality_patterns($content)
{
    $texts = array();
    if (strpos((string) $content, '<!-- wp:block ') !== false
        && preg_match_all('/<!--\s+wp:block\s+\{[^}]*"ref":\s*(\d+)[^}]*\}\s+\/-->/', (string) $content, $found)) {
        foreach (array_slice(array_unique($found[1]), 0, 20) as $ref) {
            $pattern = get_post((int) $ref);
            if ($pattern && $pattern->post_type === 'wp_block' && $pattern->post_status === 'publish') {
                $texts[] = (string) $pattern->post_content;
            }
        }
    }
    return $texts;
}

/**
 * Words a reader sees in what is stored for a page: its main text, and the other text kept for it. $more is
 * that other text as stored: a product's short description, custom fields, a page builder's own field (see
 * erics_site_quality_stored_texts()). Saved patterns the main text points to are read here. Markup and shortcode
 * tags do not count. A piece only counts when it reads as text (four words or more, not code), and a piece that
 * says what is already counted is not counted twice: many plugins keep a copy of the same text.
 *
 * What a page shows from somewhere else (other products, the theme's own wording) is not in the count.
 *
 * Returns null when the count cannot be trusted: it is short, and the page is drawn by shortcodes, by blocks
 * that code fills in, or by a page builder ($builder) whose field gave too little text.
 */
function erics_site_quality_words($content, array $more = array(), $builder = false)
{
    $content = (string) $content;
    $plain = erics_site_quality_plain($content);
    $words = count(preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: array());
    $more = array_merge($more, erics_site_quality_patterns($content));
    if ($more) {
        $lower = function ($text) {
            return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        };
        $seen = ' ' . $lower((string) preg_replace('/\s+/u', ' ', $plain)) . ' ';
        $pieces = array();
        foreach ($more as $value) {
            erics_site_quality_texts($value, $pieces);
        }
        foreach ($pieces as $piece) {
            $text = (string) preg_replace('/\s+/u', ' ', erics_site_quality_plain($piece));
            $tokens = explode(' ', $text);
            // Reads as text: four or more of its parts are plain words (letters, with punctuation around them at
            // most), and it is not code. An address, a date, a size or a setting's name is none of that.
            if (count(preg_grep('/^[(\[“‘"\']*\p{L}[\p{L}\'’-]*[.,;:!?)\]”’"\'…]*$/u', $tokens)) < 4
                || preg_match('/[{}]|;\s*[a-z-]+\s*:/i', $text)) {
                continue;
            }
            $key = $lower($text);
            if (strpos($seen, $key) !== false) {
                continue;
            }
            $seen .= $key . ' ';
            $words += count($tokens);
        }
    }
    if ($words >= erics_site_quality_rules()['thin_words']) {
        return $words;
    }
    if ($builder) {
        return null;
    }
    if (preg_match('/\[(?!\/?(?:caption|gallery|embed|audio|video|playlist)\b)[A-Za-z][^\[\]]*\]/', $content)) {
        return null;
    }
    // A block written as one closed comment has no text of its own in the stored content: code draws it. A saved
    // pattern is the exception, its text was read above.
    if (preg_match('/<!--\s+wp:(?!block\s)[a-z][a-z0-9\/-]*\s+(?:\{(?:(?!-->).)*\}\s+)?\/-->/s', $content)) {
        return null;
    }
    return $words;
}

/**
 * The other text kept for these pages, read from their fields: every field a person named (no leading
 * underscore) that holds a few words or more, and the fields in which page builders keep a page outside its
 * main text. Fifty pages a query, and a value over a million characters is not read, so memory stays flat.
 * Fields of search-engine plugins describe the page to Google and are not on it.
 *
 * @return array page id => array('more' => stored values, 'builder' => whether a page builder keeps the page)
 */
function erics_site_quality_stored_texts($wpdb, array $ids)
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $builders = array(
        '_elementor_data', '_bricks_page_content_2', 'ct_builder_shortcodes', 'ct_builder_json', '_ct_builder_json',
        '_breakdance_data', '_fl_builder_data', 'brizy', 'panels_data', '_themify_builder_settings_json',
        'tve_updated_post', '_cornerstone_data', 'vcv-pageContent', '_zionbuilder_page_elements', '_seedprod_page',
    );
    $in = "'" . implode("','", array_map('esc_sql', $builders)) . "'";
    $out = array();
    foreach (array_chunk($ids, 50) as $part) {
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_key, IF(CHAR_LENGTH(meta_value) > 1000000, '', meta_value) AS v FROM {$wpdb->postmeta}"
            . ' WHERE post_id IN (' . implode(',', $part) . ')'
            . " AND ((meta_key IN ({$in}) AND meta_value NOT IN ('', '[]', '0'))"
            . " OR (meta_key NOT LIKE '\\\\_%' AND meta_key NOT LIKE 'rank\\\\_math\\\\_%' AND meta_value LIKE '% % % %'))",
            ARRAY_A
        );
        foreach ((array) $rows as $row) {
            $id = (int) $row['post_id'];
            if (!isset($out[$id])) {
                $out[$id] = array('more' => array(), 'builder' => false);
            }
            if (in_array($row['meta_key'], $builders, true)) {
                $out[$id]['builder'] = true;
            }
            if ((string) $row['v'] !== '') {
                $out[$id]['more'][] = (string) $row['v'];
            }
        }
    }
    return $out;
}

/**
 * Helper pages every site has and that are short by nature: contact, account, shop, legal and the like. Few
 * words say nothing against them, so they are never called thin. They are known by the last part of their
 * address, in English, Spanish, French, German and Portuguese. The list is rough on purpose: it names the usual
 * addresses, matched whole and never in part, and any other page can still be thin. A page about the site or
 * its people is not in it: a nearly empty one is worth noticing.
 */
function erics_site_quality_short_by_nature()
{
    return array(
        // contact and help
        'contact', 'contact-us', 'contactus', 'get-in-touch', 'support', 'help', 'quote', 'request-a-quote', 'book-a-call',
        'schedule', 'demo', 'contacto', 'contactanos', 'contactenos', 'contactar', 'soporte', 'ayuda', 'contactez-nous',
        'nous-contacter', 'aide', 'kontakt', 'kontaktformular', 'kontaktieren', 'hilfe', 'contato', 'contactos',
        'fale-conosco', 'contacte-nos', 'suporte', 'ajuda',
        // signing in and accounts
        'login', 'log-in', 'signin', 'sign-in', 'logout', 'log-out', 'register', 'registration', 'signup', 'sign-up',
        'account', 'my-account', 'profile', 'dashboard', 'members', 'lost-password', 'reset-password', 'forgot-password',
        'unsubscribe', 'iniciar-sesion', 'acceder', 'registro', 'registrarse', 'mi-cuenta', 'cuenta', 'perfil', 'connexion',
        'se-connecter', 'inscription', 'mon-compte', 'compte', 'profil', 'anmelden', 'einloggen', 'registrieren',
        'registrierung', 'mein-konto', 'konto', 'entrar', 'cadastro', 'cadastrar', 'registo', 'minha-conta', 'conta',
        // shop, prices and what follows an order
        'shop', 'store', 'cart', 'basket', 'checkout', 'orders', 'order-received', 'order-tracking', 'track-order',
        'wishlist', 'thank-you', 'thanks', 'confirmation', 'confirmed', 'success', 'welcome', 'download', 'downloads',
        'pricing', 'plans', 'tienda', 'carrito', 'cesta', 'finalizar-compra', 'pago', 'pedidos', 'gracias', 'confirmacion',
        'precios', 'planes', 'boutique', 'panier', 'commande', 'commander', 'paiement', 'merci', 'tarifs', 'prix',
        'warenkorb', 'kasse', 'bestellung', 'danke', 'bestaetigung', 'preise', 'loja', 'carrinho', 'obrigado', 'precos',
        'planos',
        // privacy, terms and legal notices
        'privacy', 'privacy-policy', 'privacy-notice', 'cookies', 'cookie-policy', 'cookies-policy', 'terms',
        'terms-of-service', 'terms-of-use', 'terms-and-conditions', 'terms-conditions', 'tos', 'legal', 'legal-notice',
        'disclaimer', 'imprint', 'accessibility', 'dmca', 'politica-de-privacidad', 'privacidad', 'aviso-de-privacidad',
        'politica-de-cookies', 'terminos-y-condiciones', 'terminos', 'terminos-de-uso', 'condiciones-de-uso',
        'condiciones-generales', 'aviso-legal', 'politique-de-confidentialite', 'confidentialite', 'politique-de-cookies',
        'conditions', 'conditions-generales', 'conditions-generales-de-vente', 'conditions-generales-d-utilisation',
        'conditions-d-utilisation', 'cgv', 'cgu', 'mentions-legales', 'datenschutz', 'datenschutzerklaerung',
        'datenschutzerklarung', 'cookie-richtlinie', 'agb', 'nutzungsbedingungen', 'allgemeine-geschaeftsbedingungen',
        'allgemeine-geschaftsbedingungen', 'impressum', 'haftungsausschluss', 'politica-de-privacidade', 'privacidade',
        'termos-e-condicoes', 'termos-de-uso', 'termos-de-servico', 'termos',
        // refunds, returns and delivery
        'refund-policy', 'refunds', 'returns', 'return-policy', 'returns-and-refunds', 'refund_returns', 'shipping',
        'shipping-policy', 'delivery', 'politica-de-devoluciones', 'devoluciones', 'envios', 'politica-de-envios',
        'politique-de-retour', 'politique-de-remboursement', 'retours', 'livraison', 'widerruf', 'widerrufsrecht',
        'widerrufsbelehrung', 'versand', 'versandkosten', 'rueckgabe', 'ruckgabe', 'politica-de-reembolso',
        'trocas-e-devolucoes', 'devolucoes', 'politica-de-envio', 'envio',
        // finding one's way
        'search', 'sitemap', 'site-map', 'subscribe', 'newsletter', 'buscar', 'busqueda', 'mapa-del-sitio', 'recherche',
        'plan-du-site', 'suche', 'pesquisa', 'busca', 'mapa-do-site',
    );
}

/**
 * The pages WordPress and WooCommerce themselves know as the front page, the page that lists the posts, the
 * privacy page and the shop's own pages: the site's settings name them, so this works in every language.
 */
function erics_site_quality_named_pages()
{
    $ids = array();
    foreach (array(
        'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy', 'woocommerce_shop_page_id',
        'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id',
        'woocommerce_terms_page_id', 'woocommerce_refund_returns_page_id',
    ) as $setting) {
        $id = (int) get_option($setting);
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    return array_values(array_unique($ids));
}

/** The site's address up to its domain, "https://example.com". Stored addresses start right after it, also when WordPress lives in a folder. */
function erics_site_quality_origin()
{
    $p = (array) wp_parse_url(home_url());
    return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (empty($p['port']) ? '' : ':' . $p['port']);
}

/** The folder an address sits in: "/2021/03/audit/" is in "/2021/03/", "/about/" and "/" are in "/". */
function erics_site_quality_dir($path)
{
    $trimmed = rtrim((string) $path, '/');
    $cut = strrpos($trimmed, '/');
    return $cut === false ? '/' : substr($trimmed, 0, $cut + 1);
}

/**
 * A mark that changes whenever a page is excluded or included again. The whole site's days are read without the
 * excluded pages, so they are read anew when the mark is not the one they were read under. Asked of the database
 * itself: a build that has been at work for a while must not go by what it remembers.
 */
function erics_site_quality_out_mark($wpdb)
{
    return (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'erics_site_quality_out'");
}

/**
 * Excludes pages from every count and score, or includes them again. A page is [post, address]: the post's
 * number when the address is one of the site's posts, else 0. Their visits are still measured, so a page that
 * is included again has lost nothing.
 *
 * @return int how many pages were named
 */
function erics_site_quality_exclude($wpdb, array $items, $on)
{
    $keys = array();
    foreach ($items as $item) {
        if (!is_array($item) || count($item) < 2) {
            continue;
        }
        $pid = (int) $item[0];
        $path = substr((string) $item[1], 0, 512);
        if ($pid <= 0 && ($path === '' || $path[0] !== '/')) {
            continue;
        }
        $keys[md5($pid > 0 ? 'p:' . $pid : 'u:' . $path)] = true;
    }
    $out = $wpdb->prefix . 'esq_out';
    $now = time();
    foreach (array_chunk(array_keys($keys), 500) as $part) {
        if ($on) {
            $wpdb->query("INSERT IGNORE INTO {$out} (uh, at) VALUES (UNHEX('" . implode("'), {$now}), (UNHEX('", $part) . "'), {$now})");
        } else {
            $wpdb->query("DELETE FROM {$out} WHERE uh IN (UNHEX('" . implode("'), UNHEX('", $part) . "'))");
        }
    }
    if ($keys) {
        update_option('erics_site_quality_list_revision', microtime(true), false);
        update_option('erics_site_quality_out', sprintf('%.4f', microtime(true)), false);
    }
    return count($keys);
}

function erics_site_quality_build_state()
{
    $state = get_option('erics_site_quality_build', array());
    return is_array($state) ? $state : array();
}

/** True when the summary has to be built again before it is shown. */
function erics_site_quality_is_stale(?array $state = null)
{
    $state = $state === null ? erics_site_quality_build_state() : $state;
    if (($state['phase'] ?? '') !== 'done') {
        return true;
    }
    if ((string) ($state['period'] ?? '') !== erics_site_quality_span()['key']) {
        return true;
    }
    // A page was excluded or included again since the whole site's days were read.
    global $wpdb;
    if ((string) ($state['site_out'] ?? '') !== erics_site_quality_out_mark($wpdb)) {
        return true;
    }
    return time() - (int) ($state['built'] ?? 0) > 15 * MINUTE_IN_SECONDS;
}

/**
 * Works on the summary for up to $seconds and returns where it stands.
 *
 * @return array phase ('posts', 'visits', 'site', 'finish', 'done'), share done (0..1), and the saved state.
 */
function erics_site_quality_refresh($seconds = 8, $force = false, $reuse_on_force = false)
{
    global $wpdb;
    // A transient alone cannot serialize two requests that both checked it before either
    // wrote its value. Protect the working totals and baseline with a connection lock.
    $lock = 'esq_build_' . md5(DB_NAME . '|' . $wpdb->prefix);
    $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock));
    if ((string) $locked === '0') {
        $state = erics_site_quality_build_state();
        return $state + array('share' => erics_site_quality_share($state));
    }
    try {
        return erics_site_quality_refresh_slice($seconds, $force, $reuse_on_force);
    } finally {
        if ($locked) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}

function erics_site_quality_refresh_slice($seconds, $force, $reuse_on_force)
{
    global $wpdb;
    $began = time();
    // Messages still waiting to be added to the tallies are added first, so the summary is of everything so far.
    erics_site_quality_spool_open();
    erics_site_quality_fold($wpdb, 3.0);
    $deadline = microtime(true) + max(1, (float) $seconds);
    $state = erics_site_quality_build_state();

    if (($state['phase'] ?? 'done') === 'done') {
        if (!$force && !erics_site_quality_is_stale($state)) {
            return $state + array('share' => 1.0);
        }
        $structure = (string) get_option('permalink_structure');
        $span = erics_site_quality_span();
        $state = array(
            'num'       => (int) ($state['num'] ?? 0) + 1,
            'phase'     => 'posts',
            'cursor'    => 0,
            // The days this summary is read from: which choice (see erics_site_quality_span()), its first and last day.
            'period'    => $span['key'],
            'since'     => $span['from'],
            'until'     => $span['to'],
            'structure' => $structure,
            // Addresses of unchanged posts are taken as they were, except once a day or when the address pattern changed.
            'full'      => $structure !== ($state['structure'] ?? null) || time() - (int) ($state['full_at'] ?? 0) > DAY_IN_SECONDS,
            'full_at'   => (int) ($state['full_at'] ?? 0),
            'built'     => (int) ($state['built'] ?? 0),
            'shown'     => (string) ($state['shown'] ?? ''),
            'shown_from' => (string) ($state['shown_from'] ?? ''),
            'shown_to'  => (string) ($state['shown_to'] ?? ''),
            // Google's phrases for the summary now on screen stay readable while the next one is made.
            'said'      => (array) ($state['said'] ?? array('')),
            // So does the timeline of the whole site, and the last day it was read up to.
            'site'      => $state['site'] ?? null,
            'site_to'   => (string) ($state['site_to'] ?? ''),
            // Which excluded pages the site's days were read without (see erics_site_quality_out_mark()).
            'site_out'  => (string) ($state['site_out'] ?? ''),
            'posts'     => 0,
            // A live verdict or a Search Console refresh can bypass the freshness timer
            // without invalidating settled visits. An explicit rebuild still rereads every day.
            'force_full' => $force && !$reuse_on_force,
            'baseline'  => $state['baseline'] ?? null,
            'late'      => $state['late'] ?? -1,
        );
    }

    // One build at a time. A second caller reports the state and leaves.
    if (get_transient('erics_site_quality_building')) {
        return $state + array('share' => erics_site_quality_share($state));
    }
    set_transient('erics_site_quality_building', 1, 120);

    // The call before this one never finished (the server stopped it). Days it had already added up are
    // in the working table without being noted here, so the adding up starts over rather than count a day twice.
    if (!empty($state['open']) && $state['phase'] === 'visits') {
        $state['cursor'] = '';
    }
    $state['open'] = 1;
    unset($state['halt']);
    update_option('erics_site_quality_build', $state, false);

    while (($state['phase'] ?? 'done') !== 'done' && empty($state['halt']) && microtime(true) < $deadline) {
        if ($state['phase'] === 'posts') {
            $state = erics_site_quality_step_posts($wpdb, $state);
        } elseif ($state['phase'] === 'visits') {
            $state = erics_site_quality_step_visits($wpdb, $state);
        } elseif ($state['phase'] === 'site') {
            $state = erics_site_quality_step_site($wpdb, $state);
        } else {
            $state = erics_site_quality_step_finish($wpdb, $state);
        }
        set_transient('erics_site_quality_building', 1, 120);
    }

    // The collected data was cleared while this call was at work: what it worked out is of visits that are gone.
    // Asked of the database itself, never of what this call remembers.
    if ((int) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'erics_site_quality_cleared'") >= $began) {
        delete_option('erics_site_quality_levels');
        delete_transient('erics_site_quality_building');
        $state = erics_site_quality_build_state();
        return $state + array('share' => 0.0);
    }
    unset($state['open']);
    update_option('erics_site_quality_build', $state, false);
    delete_transient('erics_site_quality_building');
    return $state + array('share' => erics_site_quality_share($state));
}

/**
 * Deletes every measured visit, so counting starts again from now. The list of the site's pages, the Search
 * Console connection and the person's choices stay.
 *
 * Messages still waiting in the folder are thrown away with the rest, under the same lock a fold takes, so none
 * of them is added back a moment later.
 */
function erics_site_quality_clear($wpdb)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    erics_site_quality_spool_open();
    $dir = erics_site_quality_spool_dir();
    $lock = $dir !== '' ? @fopen($dir . '/fold.lock', 'c') : false;
    if ($lock) {
        flock($lock, LOCK_EX);
        foreach (array_merge(glob($dir . '/work-*') ?: array(), array($dir . '/spool')) as $file) {
            @unlink($file);
        }
    }
    foreach (array($daily, $wpdb->prefix . 'esq_history', $wpdb->prefix . 'esq_base', $urls, $wpdb->prefix . 'esq_readers', $wpdb->prefix . 'esq_edits', $wpdb->prefix . 'esq_sums', $wpdb->prefix . 'esq_site', $wpdb->prefix . 'esq_live') as $table) {
        $wpdb->query("DELETE FROM {$table}");
    }
    delete_option('erics_site_quality_fold');
    delete_option('erics_site_quality_storage');
    delete_option('erics_site_quality_late');
    delete_option('erics_site_quality_pruned');
    wp_unschedule_hook('erics_site_quality_maintain');
    // The pages by level of past days were read from those visits.
    delete_option('erics_site_quality_levels');
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    // The summary on screen is of visits that are gone: nothing is shown until it has been made again. A build
    // that is at work right now sees the mark below and leaves its result aside.
    update_option('erics_site_quality_cleared', time(), false);
    $state = erics_site_quality_build_state();
    $state = array('num' => (int) ($state['num'] ?? 0) + 1, 'phase' => 'done', 'built' => 0, 'shown' => '', 'site' => null, 'site_to' => '',
        'structure' => $state['structure'] ?? null, 'full_at' => (int) ($state['full_at'] ?? 0), 'said' => (array) ($state['said'] ?? array('')));
    update_option('erics_site_quality_build', $state, false);
    delete_transient('erics_site_quality_building');
}

/**
 * Clears the collected data, ends the Search Console connection and forgets what it fetched, and puts the
 * person's choices back as on the day of install.
 */
function erics_site_quality_reset($wpdb)
{
    erics_site_quality_clear($wpdb);
    if (function_exists('erics_site_quality_google_disconnect')) {
        erics_site_quality_google_disconnect();
    }
    $wpdb->query("DELETE FROM {$wpdb->prefix}esq_search");
    $wpdb->query("DELETE FROM {$wpdb->prefix}esq_out");
    $wpdb->query("DELETE FROM {$wpdb->prefix}esq_plan");
    foreach (array('period', 'range', 'welcomed', 'search', 'out', 'menu') as $name) {
        delete_option('erics_site_quality_' . $name);
    }
}

function erics_site_quality_share(array $state)
{
    $phase = $state['phase'] ?? 'done';
    if ($phase === 'done') {
        return 1.0;
    }
    if ($phase === 'posts') {
        $total = max(1, (int) ($state['total'] ?? 1));
        return min(0.7, 0.7 * (int) ($state['posts'] ?? 0) / $total);
    }
    if ($phase === 'visits') {
        $until = strtotime((string) ($state['until'] ?? gmdate('Y-m-d')));
        $days = max(1, ($until - strtotime((string) ($state['since'] ?? gmdate('Y-m-d')))) / 86400 + 1);
        $left = empty($state['cursor']) ? $days : max(0, ($until - strtotime((string) $state['cursor'])) / 86400);
        return 0.7 + 0.2 * (1 - min(1, $left / $days));
    }
    return $phase === 'site' ? 0.9 : 0.95;
}

/** Step one: the site's own published pages, 500 at a time, with their address, length and date. */
function erics_site_quality_step_posts($wpdb, array $state)
{
    $pages = erics_site_quality_pages_table($wpdb);
    $types = erics_site_quality_post_types();
    if (!$types) {
        $state['phase'] = 'visits';
        $state['cursor'] = '';
        return $state;
    }
    $in = "'" . implode("','", array_map('esc_sql', $types)) . "'";

    if (!isset($state['total'])) {
        $state['total'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})");
    }

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID, post_date, post_modified_gmt, post_type FROM {$wpdb->posts}
         WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT 500",
        (int) $state['cursor']
    ), ARRAY_A);

    if (!$rows) {
        $state['phase'] = 'visits';
        $state['cursor'] = '';
        return $state;
    }

    // A published page whose address leads to another page (right-click, "Manage page") is reached by nobody:
    // it is not one of the pages the summary lists, and goes with the rows this build did not see.
    $last = (int) $rows[count($rows) - 1]['ID'];
    $away = function_exists('erics_site_quality_redirected') ? erics_site_quality_redirected() : array();
    if ($away) {
        $rows = array_values(array_filter($rows, function ($row) use ($away) {
            return !in_array((int) $row['ID'], $away, true);
        }));
    }
    if (!$rows) {
        $state['cursor'] = $last;
        return $state;
    }

    $ids = array_map('intval', array_column($rows, 'ID'));
    $known = array();
    $counted = array();
    foreach ((array) $wpdb->get_results(
        "SELECT pid, modified, words FROM {$pages} WHERE pid IN (" . implode(',', $ids) . ')',
        ARRAY_A
    ) as $row) {
        $known[(int) $row['pid']] = (string) $row['modified'];
        $counted[(int) $row['pid']] = $row['words'] === null ? null : (int) $row['words'];
    }

    $changed = array();
    foreach ($rows as $row) {
        $id = (int) $row['ID'];
        if (!empty($state['full']) || !isset($known[$id]) || $known[$id] !== (string) $row['post_modified_gmt']) {
            $changed[$id] = $row;
        }
    }

    if ($changed) {
        _prime_post_caches(array_keys($changed), true, false);
        // The length of each page is counted when the page is new or was changed since it was last counted; on the
        // daily pass over every address an unchanged page keeps its count, so its fields are not read again.
        $fresh = array();
        foreach ($changed as $id => $row) {
            if (!isset($known[$id]) || $known[$id] !== (string) $row['post_modified_gmt']) {
                $fresh[] = $id;
            }
        }
        $stored = erics_site_quality_stored_texts($wpdb, $fresh);
        $lengths = array();
        foreach ($changed as $id => $row) {
            if (!in_array($id, $fresh, true)) {
                $lengths[$id] = $counted[$id] ?? null;
                continue;
            }
            $post = get_post($id);
            if ($post) {
                $more = $stored[$id]['more'] ?? array();
                // A product's short description is on its page, beside the price.
                if ((string) $row['post_type'] === 'product' && (string) $post->post_excerpt !== '') {
                    array_unshift($more, (string) $post->post_excerpt);
                }
                $lengths[$id] = erics_site_quality_words($post->post_content, $more, !empty($stored[$id]['builder']));
            }
        }
        $values = array();
        foreach ($changed as $id => $row) {
            $post = get_post($id);
            if (!$post) {
                continue;
            }
            $path = (string) wp_parse_url((string) get_permalink($post), PHP_URL_PATH);
            if ($path === '' || $path[0] !== '/') {
                $path = '/';
            }
            $path = substr($path, 0, 512);
            $words = $lengths[$id] ?? null;
            $values[] = $wpdb->prepare(
                '(UNHEX(%s), %d, %s, %s, %s, %s, ' . ($words === null ? 'NULL' : (int) $words) . ', %s, %d)',
                md5('p:' . $id),
                $id,
                $path,
                erics_site_quality_dir($path),
                substr((string) $row['post_date'], 0, 10),
                (string) $row['post_modified_gmt'],
                substr((string) $row['post_type'], 0, 20),
                (int) $state['num']
            );
        }
        if ($values) {
            $wpdb->query(
                "INSERT INTO {$pages} (uh, pid, path, dir, pub, modified, words, kind, seen) VALUES " . implode(',', $values)
                . ' ON DUPLICATE KEY UPDATE pid = VALUES(pid), path = VALUES(path), dir = VALUES(dir), pub = VALUES(pub),'
                . ' modified = VALUES(modified), words = VALUES(words), kind = VALUES(kind), seen = VALUES(seen)'
            );
        }
        // Keep memory flat on large sites: the posts just read are not needed again.
        if (function_exists('wp_cache_flush_runtime')) {
            wp_cache_flush_runtime();
        }
    }

    $same = array_diff($ids, array_keys($changed));
    if ($same) {
        $wpdb->query($wpdb->prepare(
            "UPDATE {$pages} SET seen = %d WHERE pid IN (" . implode(',', array_map('intval', $same)) . ')',
            (int) $state['num']
        ));
    }

    $state['cursor'] = $last;
    $state['posts'] = (int) $state['posts'] + count($ids);
    return $state;
}

/**
 * Step two: the visits by people per address on the chosen days, added up one day at a time.
 *
 * A person is every visitor that is not a bot: the ones who touched the page (kind 1) and the ones who
 * looked and left without touching anything (kind 2). The second kind is the visit that matters most
 * for quality, the reader who arrives, glances and goes back, so it is never left out. Bots (kind 3:
 * automated browsers and programs that say what they are) are not counted.
 * Within a day read contiguous address ranges. Save the last completed address between calls.
 */
function erics_site_quality_step_visits($wpdb, array $state)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $sums = $wpdb->prefix . 'esq_sums';

    if ($state['cursor'] === '') {
        if ($wpdb->query("DELETE FROM {$sums}") === false) {
            $state['halt'] = 1;
            return $state;
        }
        unset($state['visit_after']);
        erics_site_quality_baseline_start($wpdb, $state);
    }
    if ($state['cursor'] > (string) ($state['until'] ?? gmdate('Y-m-d'))) {
        $state['phase'] = 'site';
        $state['cursor'] = '';
        return $state;
    }

    // h: visits that reported their time. a: visits that arrived and never reported (the leaving message
    // was lost, or the reader is still there). Both are people who came; only h has times.
    // dk: visits for which it is known how far the reader got. Normally that is every visit in h; it is fewer
    // only where a day's depth figures were cleared because they could not be trusted.
    $cols = array('h', 'a', 'g', 'd4', 'dk');
    $picks = array('SUM(n)', 'SUM(a)', 'SUM(IF(src = 1, n + a, 0))', 'SUM(d4)', 'SUM(d0 + d1 + d2 + d3 + d4)');
    for ($i = 0; $i <= 14; $i++) {
        $cols[] = "t{$i}";
        $picks[] = "SUM(t{$i})";
    }
    // What the bottom pane draws: how far readers got, and the timed visits by where they came from.
    for ($i = 0; $i <= 3; $i++) {
        $cols[] = "d{$i}";
        $picks[] = "SUM(d{$i})";
    }
    for ($i = 0; $i <= 5; $i++) {
        $cols[] = "s{$i}";
        $picks[] = "SUM(IF(src = {$i}, n, 0))";
    }
    // The same again for the visits that came from Google alone, so the screen can show those visitors by themselves.
    for ($i = 0; $i <= 14; $i++) {
        $cols[] = "gt{$i}";
        $picks[] = "SUM(IF(src = 1, t{$i}, 0))";
    }
    for ($i = 0; $i <= 4; $i++) {
        $cols[] = "gd{$i}";
        $picks[] = "SUM(IF(src = 1, d{$i}, 0))";
    }
    // The seconds of each time group, for all visits and for Google's: the middle visit is read from them.
    for ($i = 0; $i <= 14; $i++) {
        $cols[] = "u{$i}";
        $picks[] = "SUM(u{$i})";
        $cols[] = "gu{$i}";
        $picks[] = "SUM(IF(src = 1, u{$i}, 0))";
    }
    // For the score: what this day's visits count and how many they are, both by the day's weight (a day counts
    // for less the further it lies before the last of the chosen days); and the visits that followed a link.
    $weight = erics_site_quality_weight((string) $state['cursor'], (string) ($state['until'] ?? gmdate('Y-m-d')));
    $points = erics_site_quality_points_sql();
    foreach (array('' => '%s', 'g' => 'IF(src = 1, %s, 0)') as $who => $pick) {
        $cols[] = "{$who}q";
        $picks[] = 'SUM(' . sprintf($pick, "{$weight} * {$points}") . ')';
        $cols[] = "{$who}qn";
        $picks[] = 'SUM(' . sprintf($pick, "{$weight} * n") . ')';
        $cols[] = "{$who}k";
        $picks[] = 'SUM(' . sprintf($pick, 'k') . ')';
        // Of the visits under 15 seconds, the ones that followed a link.
        $cols[] = "{$who}kq";
        $picks[] = 'SUM(' . sprintf($pick, 'LEAST(t0, k0) + LEAST(t1, k1) + LEAST(t2, k2)') . ')';
    }
    if (isset($state['base_cut']) && $state['cursor'] === $state['base_cut']) {
        erics_site_quality_baseline_step($wpdb, $state, $cols);
        return $state;
    }
    $add = array();
    foreach ($cols as $col) {
        $add[] = "{$col} = {$col} + VALUES({$col})";
    }
    $day = (string) $state['cursor'];
    $slice = erics_site_quality_visit_slice($wpdb, $day, $state['visit_after'] ?? '');
    if ($slice === false) {
        $state['halt'] = 1;
        return $state;
    }
    list($source, $last) = $slice;
    $added = $wpdb->query(
        "INSERT INTO {$sums} (uh, " . implode(', ', $cols) . ')
         SELECT uh, ' . implode(', ', $picks) . " FROM {$source} daily_rows GROUP BY uh
         ON DUPLICATE KEY UPDATE " . implode(', ', $add)
    );
    if ($added === false) {
        // The database refused this day. Better to start the adding up again on the next call than to show figures with a day missing.
        $state['cursor'] = '';
        $state['halt'] = 1;
        return $state;
    }

    if ($last !== null) {
        $state['visit_after'] = $last;
        return $state;
    }
    unset($state['visit_after']);
    $state['cursor'] = gmdate('Y-m-d', strtotime($state['cursor'] . ' 00:00:00 UTC') + 86400);
    return $state;
}

/** The columns of the per-day site table and how each is read from a day's tallies. */
function erics_site_quality_site_columns()
{
    $cols = array();
    foreach (array('' => '%s', 'g' => 'IF(src = 1, %s, 0)') as $who => $pick) {
        $cols[$who . 'n'] = sprintf($pick, 'n');
        $cols[$who . 'a'] = sprintf($pick, 'a');
        for ($i = 0; $i <= 14; $i++) {
            $cols[$who . 't' . $i] = sprintf($pick, 't' . $i);
        }
        for ($i = 0; $i <= 4; $i++) {
            $cols[$who . 'd' . $i] = sprintf($pick, 'd' . $i);
        }
        for ($i = 0; $i <= 14; $i++) {
            $cols[$who . 'u' . $i] = sprintf($pick, 'u' . $i);
        }
        $cols[$who . 'k'] = sprintf($pick, 'k');
        for ($i = 0; $i < count(ERICS_SITE_QUALITY_CREDIT); $i++) {
            $cols[$who . 'k' . $i] = sprintf($pick, 'k' . $i);
        }
    }
    return $cols;
}

/**
 * Step three: the whole site's visits by people for each day, kept for the timeline.
 *
 * A day that is over does not change, so only the days since the last build are read again, plus the day
 * before them for visits that were still open. The first time, every measured day of the last 400 is read,
 * one sweep each. Reading a day again replaces its row, so a call that was cut short does no harm.
 * Pages the person excluded are left out; when that list has changed, every day is read again.
 */
function erics_site_quality_step_site($wpdb, array $state)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $site = $wpdb->prefix . 'esq_site';
    $out = $wpdb->prefix . 'esq_out';
    $today = gmdate('Y-m-d');

    if (($state['cursor'] ?? '') === '') {
        $mark = erics_site_quality_out_mark($wpdb);
        if ($mark !== (string) ($state['site_out'] ?? '')) {
            $state['site_to'] = '';
        }
        $state['site_out'] = $mark;
        $first = erics_site_quality_first_day($wpdb);
        if ($first === null) {
            $wpdb->query("DELETE FROM {$site}");
            $state['site_to'] = '';
            $state['phase'] = 'finish';
            return $state;
        }
        $from = max((string) $first, gmdate('Y-m-d', time() - 400 * 86400));
        $kept = $wpdb->get_var("SELECT MIN(day) FROM {$site}");
        $done = (string) ($state['site_to'] ?? '');
        // What is kept counts only when it starts where the measuring starts.
        if ($done !== '' && $done <= $today && $kept !== null && (string) $kept <= $from) {
            $from = max($from, gmdate('Y-m-d', strtotime($done . ' 00:00:00 UTC') - 86400));
        } else {
            $wpdb->query("DELETE FROM {$site}");
        }
        $state['cursor'] = $from;
    }
    if ($state['cursor'] > $today) {
        $state['site_to'] = $today;
        $state['cursor'] = '';
        $state['phase'] = 'finish';
        return $state;
    }

    $cols = erics_site_quality_site_columns();
    $picks = array();
    $set = array();
    foreach ($cols as $col => $pick) {
        $picks[] = "COALESCE(SUM({$pick}), 0)";
        $set[] = "{$col} = VALUES({$col})";
    }
    $day = (string) $state['cursor'];
    $source = erics_site_quality_daily_source($wpdb, $wpdb->prepare('day = %s AND bin IN (1,2)', $day), $day);
    $added = $wpdb->query(
        "INSERT INTO {$site} (day, " . implode(', ', array_keys($cols)) . ')
         SELECT ' . $wpdb->prepare('%s', $day) . ', ' . implode(', ', $picks) . " FROM {$source} d
         WHERE NOT EXISTS (SELECT 1 FROM {$out} o WHERE o.uh = d.uh)
         ON DUPLICATE KEY UPDATE " . implode(', ', $set)
    );
    if ($added === false) {
        $state['halt'] = 1;
        return $state;
    }
    $state['cursor'] = gmdate('Y-m-d', strtotime($state['cursor'] . ' 00:00:00 UTC') + 86400);
    return $state;
}

/**
 * The whole site over time, read from the per-day table: one timeline for all visits by people and one for the
 * visits from Google. Null while nothing has been measured.
 */
function erics_site_quality_site_series($wpdb, $period)
{
    $span = erics_site_quality_span((string) $period);
    list($daily) = erics_site_quality_tables($wpdb);
    $first = erics_site_quality_first_day($wpdb);
    if ($first === null) {
        return null;
    }
    $today = gmdate('Y-m-d');
    $days = array('' => array(), 'g' => array());
    foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}esq_site WHERE day >= %s", (string) $first), ARRAY_A) as $row) {
        foreach (array('', 'g') as $who) {
            $days[$who][(string) $row['day']] = erics_site_quality_tally_read($row, $who);
        }
    }
    $min = (int) erics_site_quality_rules()['min_visits'];
    $out = array(
        'all'    => erics_site_quality_series($days[''], (string) $first, $today, $span['from'], $span['to'], $min),
        'google' => erics_site_quality_series($days['g'], (string) $first, $today, $span['from'], $span['to'], $min),
    );
    // p: the pages by level at each step (good, fair, low quality, with a score of their own), for the site score.
    $kept = get_option('erics_site_quality_levels', array());
    $kept = is_array($kept) && isset($kept[$span['key']]) && is_array($kept[$span['key']]) ? $kept[$span['key']] : array();
    foreach (array('all' => 0, 'google' => 4) as $who => $at) {
        $out[$who]['p'] = erics_site_quality_levels_steps($kept, $out[$who]['start'], $out[$who]['step'], count($out[$who]['v']), $at);
    }
    // The programs kept out of the figures, on the same days as the visits of every single day (dv).
    $out['bots'] = erics_site_quality_bots_daily($wpdb, (string) $out['all']['start'], count($out['all']['dv']));
    return $out;
}

/**
 * How many programs were counted on each of $count days from $start on, first day first. Programs are one number
 * a day for the whole site (see ERICS_SITE_QUALITY_BOTS_KEY): the ones that ran the page's script and were kept
 * out of the figures. A program that never runs the script is not seen at all, so it is not in here.
 */
function erics_site_quality_bots_daily($wpdb, $start, $count)
{
    list($daily) = erics_site_quality_tables($wpdb);
    $list = array_fill(0, max(0, (int) $count), 0);
    $from = strtotime($start . ' 00:00:00 UTC');
    $where = $wpdb->prepare('uh = UNHEX(%s) AND bin = 3 AND day >= %s', ERICS_SITE_QUALITY_BOTS_KEY, (string) $start);
    $source = erics_site_quality_daily_source($wpdb, $where, $start, true);
    $rows = $wpdb->get_results("SELECT day,SUM(n) AS n FROM {$source} x GROUP BY day", ARRAY_A);
    foreach ((array) $rows as $row) {
        $nth = (int) round((strtotime($row['day'] . ' 00:00:00 UTC') - $from) / 86400);
        if (isset($list[$nth])) {
            $list[$nth] = (int) $row['n'];
        }
    }
    return $list;
}

/**
 * Keeps today's pages by level, so the site score can be drawn over time: how many pages are good, fair and
 * low quality and how many have a score of their own, read from all visits and then from Google's alone. Pages
 * the person excluded are left out, as on the screen. One entry per day (the last summary of the day stands)
 * for each choice of days; the last 400 days are kept. Days chosen by hand do not end today and are not kept.
 */
function erics_site_quality_levels_keep($wpdb, $period)
{
    $span = erics_site_quality_span((string) $period);
    if ($span['custom']) {
        return;
    }
    $pages = erics_site_quality_pages_table($wpdb);
    $row = $wpdb->get_row(
        "SELECT COALESCE(SUM(p.cls = 2), 0), COALESCE(SUM(p.cls = 3), 0), COALESCE(SUM(p.cls = 1), 0), COALESCE(SUM(p.score IS NOT NULL), 0),
                COALESCE(SUM(p.gcls = 2), 0), COALESCE(SUM(p.gcls = 3), 0), COALESCE(SUM(p.gcls = 1), 0), COALESCE(SUM(p.gscore IS NOT NULL), 0)
         FROM {$pages} p WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}esq_out o WHERE o.uh = p.uh)",
        ARRAY_N
    );
    if (!is_array($row) || count($row) !== 8) {
        return;
    }
    $kept = get_option('erics_site_quality_levels', array());
    $kept = is_array($kept) ? $kept : array();
    $days = isset($kept[$span['key']]) && is_array($kept[$span['key']]) ? $kept[$span['key']] : array();
    $days[gmdate('Y-m-d')] = array_map('intval', $row);
    $oldest = gmdate('Y-m-d', time() - 400 * DAY_IN_SECONDS);
    foreach (array_keys($days) as $day) {
        if ((string) $day < $oldest) {
            unset($days[$day]);
        }
    }
    $kept[$span['key']] = $days;
    update_option('erics_site_quality_levels', $kept, false);
}

/**
 * The kept pages by level, one entry per step of a timeline: the last day kept within the step, or null when
 * none of its days was kept. $at is where the four figures start in a day's entry (0 all visits, 4 Google's).
 */
function erics_site_quality_levels_steps(array $kept, $start, $step, $count, $at)
{
    $out = array_fill(0, (int) $count, null);
    $began = strtotime($start . ' 00:00:00 UTC');
    ksort($kept);
    foreach ($kept as $day => $row) {
        $i = intdiv((int) round((strtotime($day . ' 00:00:00 UTC') - $began) / 86400), (int) $step);
        if ((string) $day < (string) $start || $i >= $count || !is_array($row) || count($row) < $at + 4) {
            continue;
        }
        $out[$i] = array_map('intval', array_slice($row, $at, 4));
    }
    return $out;
}

/**
 * Once a day the pages by level are kept whether or not anyone opens the screen: without today's entry the
 * summary is made again, which keeps it. Returns whether it had to.
 */
function erics_site_quality_levels_daily()
{
    $span = erics_site_quality_span();
    if ($span['custom']) {
        return false;
    }
    $kept = get_option('erics_site_quality_levels', array());
    if (isset($kept[$span['key']][gmdate('Y-m-d')])) {
        return false;
    }
    erics_site_quality_refresh(20, true);
    return true;
}
add_action('erics_site_quality_hourly', 'erics_site_quality_levels_daily', 20);

/**
 * The middle visit's time in whole seconds, written for the database: the same reading as
 * erics_site_quality_median(), second for second, of the columns t0..t14 (visits per time group) and u0..u14
 * (their seconds added up) of the table named $t. With $pre the columns carry that in front, as the ones for
 * Google's visitors do. Null when there are no visits.
 */
function erics_site_quality_median_sql($t, $pre = '')
{
    $col = function ($name, $i) use ($t, $pre) {
        return "{$t}.{$pre}{$name}{$i}";
    };
    $parts = array();
    for ($i = 0; $i <= 14; $i++) {
        $parts[] = $col('t', $i);
    }
    $total = '(' . implode(' + ', $parts) . ')';
    // The time of the visit at one place in the order, shortest first, in 64ths of a second. Written so that no
    // step of the working out can go below zero: the columns are unsigned, and the database stops at a negative.
    $at = function ($place) use ($col) {
        $case = 'CASE';
        $before = '0';
        for ($i = 0; $i <= 14; $i++) {
            list($low, $high) = erics_site_quality_time_span($i);
            $k = $col('t', $i);
            $s = $col('u', $i);
            $room = "IF({$s} < {$k} * {$low} OR {$s} > {$k} * {$high}, 0, LEAST({$s} - {$k} * {$low}, {$k} * {$high} - {$s}))";
            // The same as seconds * (count + 1) + room * (2 * place - count - 1), with nothing taken away from less.
            $over = "(({$s} - {$room}) * ({$k} + 1) + 2 * {$room} * ({$place} - ({$before})))";
            $under = "({$k} * ({$k} + 1))";
            $case .= " WHEN {$k} > 0 AND {$before} + {$k} >= {$place} THEN GREATEST(" . (64 * $low) . ', LEAST(' . (64 * $high) . ", (128 * {$over} + {$under}) DIV (2 * {$under})))";
            $before = $before === '0' ? $k : "{$before} + {$k}";
        }
        return $case . ' END';
    };
    return "IF({$total} <= 0, NULL, (" . $at("(({$total} + 1) DIV 2)") . ' + ' . $at("({$total} DIV 2 + 1)") . ' + 64) DIV 128)';
}

/** Step four: write the figures, clear what the period no longer shows, then give every address its verdict. */
function erics_site_quality_step_finish($wpdb, array $state)
{
    list($daily, $urls) = erics_site_quality_tables($wpdb);
    $pages = erics_site_quality_pages_table($wpdb);
    $sums = $wpdb->prefix . 'esq_sums';
    $rules = erics_site_quality_rules();
    $num = (int) $state['num'];

    $median = erics_site_quality_median_sql('s');
    // Quick exits: the visits under 15 seconds that did not follow a link. Nothing is taken away from less: the
    // columns are unsigned.
    $quick = 'ROUND(100 * (s.t0 + s.t1 + s.t2 - LEAST(s.kq, s.t0 + s.t1 + s.t2)) / NULLIF(s.h, 0))';
    // Out of the visits whose depth is known, so a visit without one is left out instead of counted as "did not reach the end".
    $end = 'ROUND(100 * s.d4 / NULLIF(s.dk, 0))';
    // The bottom pane's bars, kept with the address so the screen never has to ask for them: visits under 5 s,
    // 5 to 15 s, 15 to 30 s, 30 to 60 s, 1 to 3 min, over 3 min; then the five depths; then the six sources.
    $det = "CONCAT_WS(',', s.t0, s.t1 + s.t2, s.t3 + s.t4, s.t5 + s.t6, s.t7 + s.t8 + s.t9, s.t10 + s.t11 + s.t12 + s.t13 + s.t14,"
        . ' s.d0, s.d1, s.d2, s.d3, s.d4, s.s0, s.s1, s.s2, s.s3, s.s4, s.s5)';

    // The same figures for the visits that came from Google alone (s1 is how many of them reported their time).
    $gmedian = erics_site_quality_median_sql('s', 'g');
    $gquick = 'ROUND(100 * (s.gt0 + s.gt1 + s.gt2 - LEAST(s.gkq, s.gt0 + s.gt1 + s.gt2)) / NULLIF(s.s1, 0))';
    $gend = 'ROUND(100 * s.gd4 / NULLIF(s.gd0 + s.gd1 + s.gd2 + s.gd3 + s.gd4, 0))';
    $gdet = "CONCAT_WS(',', s.gt0, s.gt1 + s.gt2, s.gt3 + s.gt4, s.gt5 + s.gt6, s.gt7 + s.gt8 + s.gt9, s.gt10 + s.gt11 + s.gt12 + s.gt13 + s.gt14,"
        . ' s.gd0, s.gd1, s.gd2, s.gd3, s.gd4)';
    // The score, and the timed visits that followed a link (percent): of all visits, then of Google's. A page has
    // a score once enough of its visits were timed; a visit that arrived and never said how long it lasted cannot
    // be scored and does not count towards that.
    $min = (int) $rules['min_visits'];
    $marks = "p.score = IF(s.h >= {$min}, LEAST(100, ROUND(s.q / NULLIF(s.qn, 0))), NULL), p.went = ROUND(100 * LEAST(s.k, s.h) / NULLIF(s.h, 0)),"
        . " p.gscore = IF(s.s1 >= {$min}, LEAST(100, ROUND(s.gq / NULLIF(s.gqn, 0))), NULL), p.gwent = ROUND(100 * LEAST(s.gk, s.s1) / NULLIF(s.s1, 0))";

    // Pages already listed: only the figures change.
    $wpdb->query($wpdb->prepare(
        "UPDATE {$pages} p JOIN {$sums} s ON s.uh = p.uh
         SET p.visits = s.h + s.a, p.google = s.g, p.med = {$median}, p.quick = {$quick}, p.fin = {$end}, p.det = {$det},
             p.gmed = {$gmedian}, p.gquick = {$gquick}, p.gfin = {$gend}, p.gdet = {$gdet}, {$marks}, p.fresh = %d
         WHERE s.h + s.a > 0",
        $num
    ));
    // Addresses with human visits that are not one of the site's published pages: lists, the blog index and the
    // like are added. A post that is no longer published is not.
    $trimmed = "TRIM(TRAILING '/' FROM u.path)";
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$pages} (uh, pid, path, dir, visits, google, med, quick, fin, det, gmed, gquick, gfin, gdet, fresh)
         SELECT s.uh, 0, u.path,
                IF({$trimmed} = '', '/', LEFT({$trimmed}, CHAR_LENGTH({$trimmed}) - CHAR_LENGTH(SUBSTRING_INDEX({$trimmed}, '/', -1)))),
                s.h + s.a, s.g, {$median}, {$quick}, {$end}, {$det}, {$gmedian}, {$gquick}, {$gend}, {$gdet}, %d
         FROM {$sums} s JOIN {$urls} u ON u.uh = s.uh LEFT JOIN {$pages} p ON p.uh = s.uh
         WHERE s.h + s.a > 0 AND u.pid = 0 AND p.uh IS NULL",
        $num
    ));
    // The addresses just added get their score the same way.
    $wpdb->query($wpdb->prepare("UPDATE {$pages} p JOIN {$sums} s ON s.uh = p.uh SET {$marks} WHERE p.pid = 0 AND p.fresh = %d AND p.score IS NULL", $num));
    $wpdb->query("DELETE FROM {$sums}");

    $wpdb->query($wpdb->prepare("DELETE FROM {$pages} WHERE pid > 0 AND seen <> %d", $num));
    $wpdb->query($wpdb->prepare("DELETE FROM {$pages} WHERE pid = 0 AND fresh <> %d", $num));

    // Two published entries can claim one address (a post and a page with the same name). Only one of them
    // opens there; the other cannot be reached, so it is not a page of the site and leaves the list.
    foreach ((array) $wpdb->get_col("SELECT path FROM {$pages} WHERE pid > 0 GROUP BY path HAVING COUNT(*) > 1 LIMIT 500") as $path) {
        $real = (int) url_to_postid(home_url($path));
        if ($real > 0) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$pages} WHERE path = %s AND pid > 0 AND pid <> %d", $path, $real));
        }
    }
    $wpdb->query($wpdb->prepare(
        "UPDATE {$pages} SET visits = 0, google = 0, med = NULL, quick = NULL, fin = NULL, det = NULL, gmed = NULL, gquick = NULL, gfin = NULL, gdet = NULL,
                score = NULL, went = NULL, gscore = NULL, gwent = NULL
         WHERE fresh <> %d AND (visits > 0 OR med IS NOT NULL)",
        $num
    ));

    // What Google reports, when the site is connected: shown, clicked, in the index or not.
    $google = function_exists('erics_site_quality_search_has') && erics_site_quality_search_has((string) $state['period']) ? 1 : 0;
    $search = $wpdb->prefix . 'esq_search';
    // Google describes a page's place in its index with one of a handful of phrases. The phrases in use are kept
    // as a list with the build, and each address notes its phrase's place in that list. Place 0 is "no phrase".
    $said = array('');
    if ($google) {
        foreach ((array) $wpdb->get_col("SELECT DISTINCT coverage FROM {$search} WHERE checked IS NOT NULL AND coverage <> '' LIMIT 250") as $phrase) {
            $said[] = (string) $phrase;
        }
    }
    // Whether a page is in Google's index does not depend on the chosen days: it is shown whenever the site is
    // connected, also for days Google has no clicks for yet.
    $linked = function_exists('erics_site_quality_google') && erics_site_quality_google() !== null ? 1 : 0;
    if ($linked && !$google) {
        foreach ((array) $wpdb->get_col("SELECT DISTINCT coverage FROM {$search} WHERE checked IS NOT NULL AND coverage <> '' LIMIT 250") as $phrase) {
            $said[] = (string) $phrase;
        }
    }
    // Google's last 12 months, asked once a day whatever days are chosen: the levels are read from them.
    $year = function_exists('erics_site_quality_search_year_has') && erics_site_quality_search_year_has() ? 1 : 0;
    if ($google || $linked || $wpdb->get_var("SELECT 1 FROM {$pages} WHERE clicks IS NOT NULL OR idx IS NOT NULL OR yclicks IS NOT NULL OR crawled IS NOT NULL LIMIT 1")) {
        $place = count($said) > 1 ? "NULLIF(FIELD(s.coverage, '" . implode("', '", array_map('esc_sql', array_slice($said, 1))) . "'), 0)" : 'NULL';
        // Google can omit pages in daily reports. Missing evidence must not become a measured zero.
        $search_state = get_option('erics_site_quality_search', array());
        $shown = !empty($search_state['daily']) ? ' AND s.impr > 0' : '';
        $annual = !empty($search_state['year_daily']) ? ' AND s.yi > 0' : '';
        $recent = !empty($search_state['year_daily']) ? ' AND s.ri > 0' : '';
        // Written out without placeholders: a phrase may hold a percent sign.
        $wpdb->query(
            "UPDATE {$pages} p LEFT JOIN {$search} s ON s.ph = UNHEX(MD5(p.path))
             SET p.clicks = IF({$google} = 1{$shown}, COALESCE(s.clicks, 0), NULL), p.impr = IF({$google} = 1{$shown}, COALESCE(s.impr, 0), NULL),
                 p.idx = IF({$linked} = 1 AND s.checked IS NOT NULL, s.idx, NULL),
                 p.cov = IF({$linked} = 1 AND s.checked IS NOT NULL, {$place}, NULL),
                 p.crawled = IF({$linked} = 1 AND s.checked IS NOT NULL, DATE(s.crawled), NULL),
                 p.rclicks = IF({$year} = 1{$recent}, COALESCE(s.rc, 0), NULL), p.yclicks = IF({$year} = 1{$annual}, COALESCE(s.yc, 0), NULL),
                 p.yimpr = IF({$year} = 1{$annual}, COALESCE(s.yi, 0), NULL), p.pos = IF({$year} = 1 AND s.ri > 0, s.pos, NULL)"
        );
    }
    $state['said'] = $said;

    // Whether the measuring has run for the whole period: kept with the build for the screen.
    $first = erics_site_quality_first_day($wpdb);
    $covered = $first !== null && $first <= $state['since'] ? 1 : 0;

    erics_site_quality_classify($wpdb, $linked, $year);

    // Today's pages by level, kept for the site score over time; then the whole site over time, for all visits
    // and for the ones from Google.
    erics_site_quality_levels_keep($wpdb, (string) $state['period']);
    $state['site'] = erics_site_quality_site_series($wpdb, (string) $state['period']);

    // The five-minute counts of arrivals are only needed for the last hour: a day of them is plenty.
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}esq_live WHERE slot < %d", intdiv(time(), 300) - 288));

    $state['phase'] = 'done';
    $state['built'] = time();
    $state['shown'] = (string) $state['period'];
    $state['shown_from'] = (string) $state['since'];
    $state['shown_to'] = (string) ($state['until'] ?? gmdate('Y-m-d'));
    $state['covered'] = $covered;
    if (!empty($state['full'])) {
        $state['full_at'] = time();
    }
    unset($state['cursor'], $state['total'], $state['full']);
    return $state;
}

// The same rules apply during the scheduled build and an individual URL inspection.
// $where, when present, is an internal prepared condition for one page.
function erics_site_quality_classify($wpdb, $linked, $year, $where = '')
{
    list($daily) = erics_site_quality_tables($wpdb);
    $rules = erics_site_quality_rules();
    $pages = erics_site_quality_pages_table($wpdb);
    // The signs (see erics_site_quality_signs()) are worked out twice: from all visits by people, and from the
    // visits that came from Google alone. $score names the column each reading uses. What Google says about a
    // page needs Search Console connected; without it only the reading score and the length can speak.
    $low = (int) $rules['low_score'];
    $good = (int) $rules['good_score'];
    $week = gmdate('Y-m-d', time() - (int) $rules['index_days'] * DAY_IN_SECONDS);
    $aged = gmdate('Y-m-d', time() - (int) $rules['dead_days'] * DAY_IN_SECONDS);
    $out = "({$linked} = 1 AND idx = 2)";
    // The index column still reports Google's answer. An explicit robots switch is not a rejection.
    $intentional = erics_site_quality_noindex_sql($wpdb, $pages);
    $placed = '(pos IS NOT NULL AND pos > 0 AND pos <= ' . ((int) $rules['good_place'] * 10) . ')';
    // A person this site timed as coming from Google, in the months the signs speak of. The three days on top are
    // the ones Search Console has not counted yet.
    $came = function ($days) use ($daily, $pages, $wpdb) {
        $since = gmdate('Y-m-d', time() - ($days + 3) * DAY_IN_SECONDS);
        $where = "g.uh = {$pages}.uh AND g.day >= '{$since}' AND g.src = 1 AND g.bin IN (1,2) AND g.n > 0";
        return "(EXISTS (SELECT 1 FROM {$daily} g WHERE $where)
            OR EXISTS (SELECT 1 FROM {$wpdb->prefix}esq_history g WHERE $where))";
    };
    $dead = "({$year} = 1 AND yclicks = 0 AND NOT {$out} AND (pub IS NULL OR pub < '{$aged}') AND NOT " . $came(365) . ')';
    $kept = 'NOT ' . $came(90);
    // Thin is not said of the site's front page, of a page the site's settings name (the page of posts, the privacy
    // page, the shop's pages), nor of a helper page every site has (see erics_site_quality_short_by_nature()).
    $front = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/') . '/';
    $named = erics_site_quality_named_pages();
    $usual = "(kind = 'page' AND (path = '" . esc_sql($front) . "'" . ($named ? ' OR pid IN (' . implode(',', $named) . ')' : '') . " OR LOWER(SUBSTRING_INDEX(TRIM(TRAILING '/' FROM path), '/', -1)) IN ('"
        . implode("','", array_map('esc_sql', erics_site_quality_short_by_nature())) . "')))";
    $signs = function ($score, $quick) use ($out, $intentional, $placed, $dead, $kept, $year, $low, $good, $week, $rules, $usual) {
        return "(IF({$out} AND NOT {$intentional} AND (pub IS NULL OR pub < '{$week}') AND NOT ({$score} IS NOT NULL AND {$score} >= {$good}), 1, 0)
            + IF({$score} IS NOT NULL AND ({$score} < {$low} OR COALESCE({$quick}, 0) >= " . (int) $rules['quick_share'] . "), 2, 0)
            + IF({$dead} AND NOT {$placed}, 4, 0)
            + IF({$dead} AND yimpr = 0, 8, 0)
            + IF({$year} = 1 AND rclicks = 0 AND yclicks >= " . (int) $rules['lost_clicks'] . " AND NOT {$out} AND NOT {$placed} AND {$kept}, 16, 0)
            + IF({$score} IS NULL AND kind IN ('post', 'page') AND NOT {$usual} AND words IS NOT NULL AND words < " . (int) $rules['thin_words'] . ", 32, 0))";
    };
    $changed = $wpdb->query("UPDATE {$pages} SET signs = " . $signs('score', 'quick') . ', gsigns = ' . $signs('gscore', 'gquick') . $where);
    // The level: 1 low (a sign of low quality: bits 1, 2, 32), 2 good, 3 fair; while the page has no score, 4 when
    // Google sends nobody to it (bits 4, 8, 16) and 0 otherwise. The reason shown first is the strongest sign:
    // Google's refusal (5), readers leaving (2), few words (4), then no Google visits whether it never had them or
    // lost them (1).
    $why = function ($bits) {
        return "CASE WHEN {$bits} & 1 THEN 5 WHEN {$bits} & 2 THEN 2 WHEN {$bits} & 32 THEN 4 WHEN {$bits} & 28 THEN 1 ELSE 0 END";
    };
    $cls = function ($bits, $score) use ($good) {
        return "IF({$bits} & 35, 1, IF({$score} IS NULL, IF({$bits} & 28, 4, 0), IF({$score} >= {$good}, 2, 3)))";
    };
    return $changed !== false && $wpdb->query(
        "UPDATE {$pages} SET why = " . $why('signs') . ', cls = ' . $cls('signs', 'score') . ',
                gwhy = ' . $why('gsigns') . ', gcls = ' . $cls('gsigns', 'gscore') . $where
    ) !== false;
}
