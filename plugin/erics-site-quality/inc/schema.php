<?php
/**
 * Site Quality: the tables.
 *
 * esq_daily holds tallies per page, day, source and kind of visitor: n visits that have reported their time,
 * a is not used and is 0 everywhere (before 0.14.0 it held visits that arrived and never reported a time).
 * Programs are not kept per page: they are one row a day under ERICS_SITE_QUALITY_BOTS_KEY with kind 3.
 * t0..t14 say how many of the timed visits fall in each time group and u0..u14 hold their seconds added up, so the
 * middle visit can be read to the second without keeping a row per visit. d0..d4 say how far the readers got. esq_urls says which page a key stands for.
 * esq_pages is the summary the URL browser reads: one row per address with its figures for the chosen
 * period and its verdict. kind is the kind of page WordPress says it is (post, page, product; empty for lists
 * and other addresses), exp the middle visit to this site's pages of that kind and similar length. Its column cov says which of Google's phrases about the index applies (a place in
 * the list kept with the build), and det holds what the bottom pane draws, as 17 numbers with commas between:
 * visits in six time groups, in five depths, and from six sources. It is rebuilt from the other two and from the site's own posts, never the other way.
 * The columns that start with g (gmed, gquick, gfin, gexp, gdet, gcls, gwhy) are the same figures and verdict read
 * from the visits that came from Google alone; gdet holds 11 numbers, the six time groups and the five depths.
 * esq_sums is working space while it is rebuilt and is empty the rest of the time.
 * esq_base holds the finished prefix of one date range for an incremental refresh.
 * esq_history holds older daily counters with zero-valued fields represented by NULL.
 * esq_site holds the whole site's visits by people per day, for the timeline. It is worked out from esq_daily.
 * esq_urls also notes, per page, when a person's visit was last counted (came_at, with where from in came_src) and
 * when anything about its visits last changed (seen_at); esq_live counts visits per five minutes. Both are for the screen's live
 * sign of visits. They say when and on which page, never who.
 * esq_out lists the pages the person excluded (right-click, "Exclude"): they are still measured, but count towards
 * nothing. A page is named by its key, so it stays excluded when its address changes.
 * esq_plan holds what the person plans to do with a page (right-click, "Plan"), their note on it, and what came
 * of it: the day it was marked done and the score the page had then. It changes nothing about the page itself.
 * There is no table of visits and no table of visitors.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/history.php';

/** CREATE TABLE statements, written the way WordPress's dbDelta wants them. */
function erics_site_quality_schema($prefix, $charset_collate)
{
    $groups = '';
    for ($i = 0; $i <= 14; $i++) {
        $groups .= "  t{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    for ($i = 0; $i <= 4; $i++) {
        $groups .= "  d{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    for ($i = 0; $i <= 14; $i++) {
        $groups .= "  u{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    // Timed visits that followed a link to another page or sent a form: all of them (k), and the ones under a
    // minute by their time group (k0..k6), so a short visit that led somewhere is not read as a quick exit.
    $groups .= "  k int unsigned NOT NULL DEFAULT 0,\n";
    for ($i = 0; $i <= 6; $i++) {
        $groups .= "  k{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }

    $daily = "CREATE TABLE {$prefix}esq_daily (\n"
        . "  day date NOT NULL,\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  src tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  bin tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  n int unsigned NOT NULL DEFAULT 0,\n"
        . "  secs int unsigned NOT NULL DEFAULT 0,\n"
        . "  a int unsigned NOT NULL DEFAULT 0,\n"
        . $groups
        . "  PRIMARY KEY  (day,uh,src,bin),\n"
        . "  KEY uh (uh,day)\n"
        . ") {$charset_collate};";

    $urls = "CREATE TABLE {$prefix}esq_urls (\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  pid bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  path varchar(512) NOT NULL DEFAULT '',\n"
        . "  first_day date NOT NULL,\n"
        . "  seen_at int unsigned NOT NULL DEFAULT 0,\n"
        . "  came_at int unsigned NOT NULL DEFAULT 0,\n"
        . "  came_src tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  PRIMARY KEY  (uh),\n"
        . "  KEY pid (pid),\n"
        . "  KEY seen_at (seen_at),\n"
        . "  KEY came_at (came_at)\n"
        . ") {$charset_collate};";

    // How many people arrived in each five minutes, for "N visits in the last hour". A day of it is kept.
    $live = "CREATE TABLE {$prefix}esq_live (\n"
        . "  slot int unsigned NOT NULL,\n"
        . "  n int unsigned NOT NULL DEFAULT 0,\n"
        . "  PRIMARY KEY  (slot)\n"
        . ") {$charset_collate};";

    $pages = "CREATE TABLE {$prefix}esq_pages (\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  pid bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  path varchar(512) NOT NULL DEFAULT '',\n"
        . "  dir varchar(512) NOT NULL DEFAULT '/',\n"
        . "  pub date DEFAULT NULL,\n"
        . "  modified datetime DEFAULT NULL,\n"
        . "  words int unsigned DEFAULT NULL,\n"
        . "  kind varchar(20) NOT NULL DEFAULT '',\n"
        . "  exp smallint unsigned DEFAULT NULL,\n"
        . "  visits int unsigned NOT NULL DEFAULT 0,\n"
        . "  google int unsigned NOT NULL DEFAULT 0,\n"
        . "  med smallint unsigned DEFAULT NULL,\n"
        . "  quick tinyint unsigned DEFAULT NULL,\n"
        . "  fin tinyint unsigned DEFAULT NULL,\n"
        . "  clicks int unsigned DEFAULT NULL,\n"
        . "  impr int unsigned DEFAULT NULL,\n"
        . "  idx tinyint unsigned DEFAULT NULL,\n"
        . "  cov tinyint unsigned DEFAULT NULL,\n"
        . "  det varchar(190) DEFAULT NULL,\n"
        . "  gmed smallint unsigned DEFAULT NULL,\n"
        . "  gquick tinyint unsigned DEFAULT NULL,\n"
        . "  gfin tinyint unsigned DEFAULT NULL,\n"
        . "  gexp smallint unsigned DEFAULT NULL,\n"
        . "  gdet varchar(130) DEFAULT NULL,\n"
        . "  gcls tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  gwhy tinyint unsigned NOT NULL DEFAULT 0,\n"
        // The score (0 to 100) and the visits that followed a link (percent): of all visits, then of Google's.
        . "  score tinyint unsigned DEFAULT NULL,\n"
        . "  went tinyint unsigned DEFAULT NULL,\n"
        . "  gscore tinyint unsigned DEFAULT NULL,\n"
        . "  gwent tinyint unsigned DEFAULT NULL,\n"
        . "  cls tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  why tinyint unsigned NOT NULL DEFAULT 0,\n"
        // Google over the last 12 months (see esq_search): clicks of the last 3 months, of the 12, impressions of
        // the 12, and the average place times ten. Null while they are not known.
        . "  rclicks int unsigned DEFAULT NULL,\n"
        . "  yclicks int unsigned DEFAULT NULL,\n"
        . "  yimpr int unsigned DEFAULT NULL,\n"
        . "  pos smallint unsigned DEFAULT NULL,\n"
        // The day Google last read the page, as its index check said. Null while not known.
        . "  crawled date DEFAULT NULL,\n"
        // Every sign that the page is low quality, one bit each (see erics_site_quality_signs()), from all visits
        // and from Google's.
        . "  signs tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  gsigns tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  seen int unsigned NOT NULL DEFAULT 0,\n"
        . "  fresh int unsigned NOT NULL DEFAULT 0,\n"
        . "  PRIMARY KEY  (uh),\n"
        . "  KEY cls (cls,visits),\n"
        . "  KEY why (why,visits),\n"
        . "  KEY path (path(150)),\n"
        . "  KEY dir (dir(191)),\n"
        . "  KEY pid (pid)\n"
        . ") {$charset_collate};";

    // Working space for a build: the period's human visits per address, added up one day at a time.
    $sums = erics_site_quality_sums_schema($prefix, $charset_collate);

    // The whole site's visits by people, one row per day, for the timeline: all of them, then (g...) the ones from Google.
    $site = "CREATE TABLE {$prefix}esq_site (\n"
        . "  day date NOT NULL,\n";
    foreach (array('', 'g') as $who) {
        $site .= "  {$who}n int unsigned NOT NULL DEFAULT 0,\n  {$who}a int unsigned NOT NULL DEFAULT 0,\n";
        for ($i = 0; $i <= 14; $i++) {
            $site .= "  {$who}t{$i} int unsigned NOT NULL DEFAULT 0,\n";
        }
        for ($i = 0; $i <= 4; $i++) {
            $site .= "  {$who}d{$i} int unsigned NOT NULL DEFAULT 0,\n";
        }
        for ($i = 0; $i <= 14; $i++) {
            $site .= "  {$who}u{$i} int unsigned NOT NULL DEFAULT 0,\n";
        }
        $site .= "  {$who}k int unsigned NOT NULL DEFAULT 0,\n";
        for ($i = 0; $i <= 6; $i++) {
            $site .= "  {$who}k{$i} int unsigned NOT NULL DEFAULT 0,\n";
        }
    }
    $site .= "  PRIMARY KEY  (day)\n) {$charset_collate};";

    // What Google says about each address: shown and clicked in the period, and whether it is in the index.
    $search = "CREATE TABLE {$prefix}esq_search (\n"
        . "  ph binary(16) NOT NULL,\n"
        . "  path varchar(512) NOT NULL DEFAULT '',\n"
        . "  clicks int unsigned NOT NULL DEFAULT 0,\n"
        . "  impr int unsigned NOT NULL DEFAULT 0,\n"
        . "  checked datetime DEFAULT NULL,\n"
        . "  retry_at int unsigned NOT NULL DEFAULT 0,\n"
        . "  idx tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  coverage varchar(190) NOT NULL DEFAULT '',\n"
        . "  crawled datetime DEFAULT NULL,\n"
        . "  canonical varchar(512) NOT NULL DEFAULT '',\n"
        // The last 12 months, asked once a day whatever days are chosen: clicks and impressions of the last 3
        // months (rc, ri), Google's average place in them times ten (pos, 0 when never shown), and clicks and
        // impressions of the whole 12 months (yc, yi).
        . "  rc int unsigned NOT NULL DEFAULT 0,\n"
        . "  ri int unsigned NOT NULL DEFAULT 0,\n"
        . "  pos smallint unsigned NOT NULL DEFAULT 0,\n"
        . "  yc int unsigned NOT NULL DEFAULT 0,\n"
        . "  yi int unsigned NOT NULL DEFAULT 0,\n"
        . "  PRIMARY KEY  (ph)\n"
        . ") {$charset_collate};";

    // The pages the person excluded from every count and score, and when.
    $out = "CREATE TABLE {$prefix}esq_out (\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  at int unsigned NOT NULL DEFAULT 0,\n"
        . "  PRIMARY KEY  (uh)\n"
        . ") {$charset_collate};";

    // What the person plans to do with a page: plan (see erics_site_quality_plans(); 6 is a note with no plan),
    // their note, when it was set, when it was marked done (0 while it is not), and the page's score on that day,
    // from all visits (was) and from Google's (gwas). pid and path say which page it was, for a page that is no
    // longer in the summary (removed, merged into another).
    $plan = "CREATE TABLE {$prefix}esq_plan (\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  pid bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  path varchar(512) NOT NULL DEFAULT '',\n"
        . "  plan tinyint unsigned NOT NULL DEFAULT 0,\n"
        . "  note varchar(190) NOT NULL DEFAULT '',\n"
        . "  at int unsigned NOT NULL DEFAULT 0,\n"
        . "  done int unsigned NOT NULL DEFAULT 0,\n"
        . "  was tinyint unsigned DEFAULT NULL,\n"
        . "  gwas tinyint unsigned DEFAULT NULL,\n"
        . "  captured int unsigned NOT NULL DEFAULT 0,\n"
        . "  target bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  snapshot text NULL,\n"
        . "  due int unsigned NOT NULL DEFAULT 0,\n"
        . "  outcome text NULL,\n"
        . "  KEY due (due,done),\n"
        . "  PRIMARY KEY  (uh)\n"
        . ") {$charset_collate};";

    return array_merge(array($daily, $urls, $pages, $sums, $search, $site, $live, $out, $plan),
        erics_site_quality_report_schema($prefix, $charset_collate),
        erics_site_quality_activity_schema($prefix, $charset_collate),
        erics_site_quality_coverage_schema($prefix, $charset_collate),
        erics_site_quality_storage_schema($prefix, $charset_collate));
}

// The cursor and each slice of the report commit together. Readers see the last published generation.
function erics_site_quality_report_schema($prefix, $charset_collate)
{
    $tables = array();
    $reports = array(
        'scan' => "  id tinyint unsigned NOT NULL,
  body text NOT NULL,
  PRIMARY KEY  (id)",
        'queries' => "  qh binary(16) NOT NULL,
  phrase text NOT NULL,
  latest date NOT NULL,
  PRIMARY KEY  (qh),
  KEY latest (latest)",
        'query_pages' => "  qh binary(16) NOT NULL,
  pid bigint unsigned NOT NULL,
  day date NOT NULL,
  urlkey binary(16) NOT NULL,
  imp int unsigned NOT NULL,
  clicks int unsigned NOT NULL,
  pos double NOT NULL,
  PRIMARY KEY  (qh,pid,day,urlkey),
  KEY day (day)",
        'query_totals' => "  gen int unsigned NOT NULL,
  pid bigint unsigned NOT NULL,
  imp bigint unsigned NOT NULL,
  PRIMARY KEY  (gen,pid)",
        'shortlist' => "  gen int unsigned NOT NULL,
  pid bigint unsigned NOT NULL,
  qh binary(16) NOT NULL,
  imp bigint unsigned NOT NULL,
  clicks bigint unsigned NOT NULL,
  pos double NOT NULL,
  PRIMARY KEY  (gen,pid,qh)",
        'competing' => "  gen int unsigned NOT NULL,
  a bigint unsigned NOT NULL,
  b bigint unsigned NOT NULL,
  shared int unsigned NOT NULL,
  ai bigint unsigned NOT NULL,
  bi bigint unsigned NOT NULL,
  priority bigint unsigned NOT NULL,
  PRIMARY KEY  (gen,a,b),
  KEY ranked (gen,priority,a,b)",
    );
    foreach ($reports as $name => $columns) {
        $tables[] = "CREATE TABLE {$prefix}esq_{$name} (\n{$columns}\n) ENGINE=InnoDB {$charset_collate};";
    }
    return $tables;
}

/** One event per post per UTC day. One counter row per article per active day, irrespective of traffic. */
function erics_site_quality_activity_schema($prefix, $charset_collate)
{
    $counts = '';
    for ($i = 0; $i < 20; $i++) {
        $counts .= "  r{$i} int unsigned NOT NULL DEFAULT 0,\n  n{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    return array(
        "CREATE TABLE {$prefix}esq_edits (
  pid bigint unsigned NOT NULL,
  day date NOT NULL,
  path varchar(512) NOT NULL,
  words_before int unsigned NOT NULL,
  words_after int unsigned NOT NULL,
  due int unsigned NOT NULL,
  prior tinyint unsigned DEFAULT NULL,
  later tinyint unsigned DEFAULT NULL,
  old_visits int unsigned DEFAULT NULL,
  new_visits int unsigned DEFAULT NULL,
  old_clicks bigint unsigned DEFAULT NULL,
  new_clicks bigint unsigned DEFAULT NULL,
  PRIMARY KEY  (pid,day),
  KEY day (day,pid),
  KEY due (due,day)
) ENGINE=InnoDB {$charset_collate};",
        "CREATE TABLE {$prefix}esq_readers (
  pid bigint unsigned NOT NULL,
  day date NOT NULL,
  layout char(8) NOT NULL,
  views int unsigned NOT NULL DEFAULT 0,
  samples int unsigned NOT NULL DEFAULT 0,
{$counts}  PRIMARY KEY  (pid,day),
  KEY day (day)
) ENGINE=InnoDB {$charset_collate};",
    );
}

function erics_site_quality_sums_schema($prefix, $charset_collate)
{
    $sums = "CREATE TABLE {$prefix}esq_sums (\n"
        . "  uh binary(16) NOT NULL,\n"
        . "  h int unsigned NOT NULL DEFAULT 0,\n"
        . "  g int unsigned NOT NULL DEFAULT 0,\n"
        . "  d4 int unsigned NOT NULL DEFAULT 0,\n"
        . "  dk int unsigned NOT NULL DEFAULT 0,\n"
        . "  a int unsigned NOT NULL DEFAULT 0,\n"
        // For the score: what the visits count, each day by its weight (q), and the visits by the same weights (qn);
        // then the timed visits that followed a link (k). With g in front: the visits from Google alone.
        . "  q bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  qn bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  gq bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  gqn bigint unsigned NOT NULL DEFAULT 0,\n"
        . "  k int unsigned NOT NULL DEFAULT 0,\n"
        . "  gk int unsigned NOT NULL DEFAULT 0,\n"
        // The visits under 15 seconds that followed a link (kq), and those of them that came from Google (gkq):
        // they are not quick exits.
        . "  kq int unsigned NOT NULL DEFAULT 0,\n"
        . "  gkq int unsigned NOT NULL DEFAULT 0,\n";
    for ($i = 0; $i <= 14; $i++) {
        $sums .= "  t{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    // For the bottom pane: how far readers got (d4 is above) and the timed visits by source.
    foreach (array('d0', 'd1', 'd2', 'd3', 's0', 's1', 's2', 's3', 's4', 's5') as $col) {
        $sums .= "  {$col} int unsigned NOT NULL DEFAULT 0,\n";
    }
    // The same for the visits that came from Google alone: their time groups and how far they got.
    for ($i = 0; $i <= 14; $i++) {
        $sums .= "  gt{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    for ($i = 0; $i <= 4; $i++) {
        $sums .= "  gd{$i} int unsigned NOT NULL DEFAULT 0,\n";
    }
    // The seconds of each time group added up, for all visits and for Google's: what the middle visit is read from.
    foreach (array('u', 'gu') as $col) {
        for ($i = 0; $i <= 14; $i++) {
            $sums .= "  {$col}{$i} int unsigned NOT NULL DEFAULT 0,\n";
        }
    }
    $sums .= "  PRIMARY KEY  (uh)\n) {$charset_collate};";

    return $sums;
}

function erics_site_quality_storage_schema($prefix, $charset_collate)
{
    $fields = '';
    foreach (erics_site_quality_sparse_fields() as $col) {
        $fields .= "  $col int unsigned DEFAULT NULL,\n";
    }
    $history = "CREATE TABLE {$prefix}esq_history (
  day date NOT NULL,
  uh binary(16) NOT NULL,
  src tinyint unsigned NOT NULL,
  bin tinyint unsigned NOT NULL,
  n int unsigned NOT NULL,
{$fields}  PRIMARY KEY  (day,uh,src,bin),
  KEY uh (uh,day)
) ENGINE=InnoDB {$charset_collate};";
    $base = str_replace("{$prefix}esq_sums (", "{$prefix}esq_base (",
        erics_site_quality_sums_schema($prefix, "ENGINE=InnoDB {$charset_collate}"));
    return array($history, $base);
}

/** Day cache and movable report windows for large Search Console properties. */
function erics_site_quality_coverage_schema($prefix, $charset_collate)
{
    $tail = "ENGINE=InnoDB {$charset_collate};";
    $fields = "  ph binary(16) NOT NULL,\n"
        . "  clicks bigint NOT NULL,\n"
        . "  impr bigint NOT NULL,\n"
        . "  mass double NOT NULL,\n";
    return array(
        "CREATE TABLE {$prefix}esq_gsc_state (\n"
        . "  id tinyint unsigned NOT NULL,\n"
        . "  body longtext NOT NULL,\n"
        . "  PRIMARY KEY  (id)\n) {$tail}",
        "CREATE TABLE {$prefix}esq_gsc_inbox (\n"
        . "  url_id binary(16) NOT NULL,\n"
        . "  path varchar(512) NOT NULL,\n"
        . $fields
        . "  PRIMARY KEY  (url_id)\n) {$tail}",
        "CREATE TABLE {$prefix}esq_gsc_daily (\n"
        . "  day date NOT NULL,\n"
        . $fields
        . "  PRIMARY KEY  (day,ph)\n) {$tail}",
        "CREATE TABLE {$prefix}esq_gsc_roll (\n"
        . "  bucket tinyint unsigned NOT NULL,\n"
        . $fields
        . "  PRIMARY KEY  (bucket,ph)\n) {$tail}",
    );
}
