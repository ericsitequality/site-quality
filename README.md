<p align="center">
  <img src=".github/logo.svg" alt="Site Quality logo" width="56" height="56">
</p>

<h1 align="center">Site Quality by Eric Lancheres</h1>

<p align="center">
  <strong>Find low-quality pages on your WordPress site using real human engagement and Google Search Console.</strong><br>
  Zero cookies. Zero visitor IDs.
</p>

<p align="center">
  <a href="https://ericsitequality.com/demo/"><strong>Live Demo (500 pages)</strong></a>
  &nbsp;&middot;&nbsp;
  <a href="../../releases/latest"><strong>Download Latest Release</strong></a>
  &nbsp;&middot;&nbsp;
  <a href="https://ericsitequality.com/how-it-works/">How It Works</a>
  &nbsp;&middot;&nbsp;
  <a href="https://ericsitequality.com/">Website</a>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/WordPress-6.0%2B-3858E9?style=flat-square" alt="WordPress 6.0+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat-square" alt="PHP 7.4+">
  <img src="https://img.shields.io/badge/License-GPL--2.0--or--later-2ea44f?style=flat-square" alt="GPL-2.0-or-later">
  <a href="../../actions/workflows/test.yml"><img src="https://img.shields.io/github/actions/workflow/status/ericsitequality/site-quality/test.yml?label=tests&style=flat-square" alt="Tests"></a>
</p>

<p align="center">
  <a href="https://ericsitequality.com/demo/">
    <img src=".github/screenshot-dashboard.png" alt="Site Quality URL browser showing page quality scores, Google Search Console metrics, and human reading time" width="100%">
  </a>
  <br>
  <sub><em>The URL browser. <a href="https://ericsitequality.com/demo/">Try the interactive 500-page live demo.</a></em></sub>
</p>

---

## Why Site Quality?

Google Search Console alone shows clicks and impressions without telling you whether real readers actually stayed.

**Site Quality** pairs bot-filtered human engagement (active on-screen reading time, scroll depth, link-follows, and quick exits) with Google Search Console data inside a URL browser tested locally with 300,000 synthetic addresses.

## What It Shows

| Area | Details |
|---|---|
| **Page Quality Score (0 to 100)** | Scored from real human visits once a page reaches 5 timed visits: **Good** (70+), **Fair** (50 to 69), **Low** (under 50, or 60%+ quick exits). Recent visits weigh more; page length sets no penalty. |
| **Real Human Reading Metrics** | Estimated median active time (pauses after 30s idle), true quick exits (under 15s without clicking through), click-through rate, and scroll depth to the end of the article. |
| **Aggressive Bot Filtering** | Filters headless browsers, spoofed user agents, search/AI crawlers, and datacenter IPs without human interaction. Bots are tallied separately and kept out of every score. |
| **Traffic Sources** | Breaks down human visits across Google, other search engines, AI assistants (ChatGPT, Claude, Perplexity, Gemini, etc.), other sites, the site itself, and visits with no source. |
| **Google Search Console (Optional)** | One-click read-only connection adds per-page clicks, impressions, average position, and Google index status right next to your engagement numbers. |
| **Fast URL Browser & Actions** | Flat list or folder tree, multi-condition filters, site and per-page graphs over time, CSV/JSON/Markdown export, and safe page actions (Draft, Noindex, 301 Redirect) with built-in undo. Nothing is ever deleted. |

## Find pages with the highest impact

Choose **Highest impact** to put pages with high Google traffic and weak engagement first. The sort multiplies visits from Google by the gap between the selected score and 100. Pages without a score come last. Switch to Google visits to use the score from that audience alone.

## Browsing large sites

Up to 2,000 URLs, the dashboard keeps the list in your browser. Larger inventories open 100 URLs at a time. WordPress searches, filters and sorts the whole inventory. The page number follows the view in the address bar. The overview and site score cover the full site, excluding any URLs you excluded.

Bulk selection applies to the current page. Export can save those rows or all matches in CSV, JSON or Markdown. All-match exports read 2,000 rows at a time and stop if the summary changes. The finished file still needs space in your browser. Planned and Changed load their own work queues. Tree view asks before loading the entire inventory on a large site.

## Search Console on large sites

Starting at 20,000 listed URLs, Site Quality requests finalized page reports one day at a time. Each daily request reads up to 5,000 rows. Smaller sites also switch to this mode when a property returns a full 25,000-row report. The selected period comes first, followed by the 365-day history. The dashboard, WordPress cron and the Google CLI command resume the same import. A previous report stays available until its replacement is ready. Check the Search Console menu for the number of listed URLs with impressions, inspection coverage and any days that reached the row limit.

Google can omit URLs. A blank daily-report figure means the data was unavailable. A zero for clicks means Google reported impressions and no clicks. The [Search Analytics API](https://developers.google.com/webmaster-tools/v1/how-tos/all-your-data) exposes up to 50,000 rows per day per search type. Site Quality reserves 200 of the [2,000 daily URL inspections](https://developers.google.com/webmaster-tools/limits). When both queues have work, one in five checks goes to the oldest overdue pages. A 300,000-URL first pass takes at least 167 days even if every available check goes to a new URL.

The daily cache holds path hashes, clicks, impressions and weighted position totals. It reuses days across reports and trims dates older than 400 days as imports advance. At the daily limit the cache can approach 20 million rows. Allow database headroom and check **Settings → Storage**. Disconnecting clears the import cache. The separate Competing pages scan still runs only on request.

## Storage and maintenance

Open **Settings → Storage** to check the last completed cleanup, the oldest visit date and estimated database space by category. A dot on the gear flags overdue or failed maintenance. The numbers include indexes. MySQL may reuse freed space internally, so deleting old rows may leave the database file the same size.

- The collector writes to the regular daily table. The most recent 90 UTC dates stay there. Older rows move to compact history in verified transactions. Zero-valued histogram counters use the table’s NULL bitmap. Dates, sources, visitor categories and positive counts retain their original precision.
- With maintenance running, daily tallies keep today and 400 previous days. Reader activity keeps 28 dates and article edits keep 400. Plans and saved comparisons remain independent. The optional Competing pages scan replaces old query data after a successful rebuild.
- Cleanup adjusts batch size to observed query time and requests follow-up runs while work remains. The hourly task can restart missed work. The time budget stops new batches from starting. An individual SQL statement can run longer. A site with sporadic traffic should run WordPress cron regularly from its scheduler.
- A repeat summary for the same dates reuses the settled portion and adds the final two days again. A new date window, a scoring change, late arrivals or an explicit full rebuild can require a complete pass.

**Before upgrading a large installation**, back up the database and allow space for both tables, temporary work and the saved summary. Compaction requires compatible InnoDB tables and working database locks. Existing tables are left in place during the upgrade from 0.21.0. A database already close to its storage limit needs headroom before compaction.

**Before downgrading to 0.21.0 or older**, run `wp erics-site-quality storage --restore` repeatedly until it confirms **History restored**. This pauses compaction and returns the older daily counters to the original table. Older versions cannot read compact history. If staying on this version, use `wp erics-site-quality storage --resume` to re-enable compaction.

Run `wp erics-site-quality storage` for read-only diagnostics. Use `wp erics-site-quality storage --run --seconds=10` to process a pending maintenance slice.

## Article updates

Site Quality records substantial changes to the body of an already published, public WordPress post, page or other viewable post type. Its 90-day report uses the latest update per article, with vertical markers for other edits on the graph. Changes on the same UTC date share an event. Manual plans are independent.

Detection compares normalized text length and runs of four words. The threshold is 10% of the longer text, with a minimum of 20 and maximum of 180. Formatting changes, autosaves, revisions, password-protected posts, title-only changes and bodies over 2 MB are skipped. Edits made exclusively in custom fields may be missed. Edit dates, article identifiers, paths, word counts and comparisons are kept for up to 400 days under normal cleanup. Tracking starts after installation.

Results compare 28 full days on either side, excluding the edit day. A five-point change in the engagement score counts as improved or declined. Each window needs at least five measured visits and sufficient measurement history. Google clicks are compared separately when Search Console is connected. The plugin sends filters for the affected URLs directly to Google. Missing counts stay unknown. Other edits, seasonality and traffic changes can influence the comparison.

## Reader X-Ray

Right-click a published article and choose **View reader activity**. The administrator overlay shows the share of measured visits that reached each of the first 20 visible H2 or H3 sections. It estimates exposure from visible area, time in view and deliberate clicks. A visit can jump to a later section. The highlighted loss counts visits reaching one section without subsequently reaching the next, with a minimum of about 20 samples. Exposure cannot establish comprehension or why someone left.

The existing collector carries a heading-layout hash and two sets of flags. No heading text, visitor IDs, cookies or extra tracking requests are required. Daily totals are kept for 28 days, with one heading layout per article per UTC day. After changing headings, the new layout may start counting the following day. Pages need the updated tracking script and WordPress content markers. Clear old full-page caches when installing this version.

## Competing pages

Connect Search Console, open **Competing pages** and choose **Start scan**. The first results cover one finalized day, followed by seven and then 28. WordPress cron updates the report in the background. A working scheduler and a populated URL list are needed. Scans match published WordPress content with clean local paths. Archives, query-string URLs and the root path are skipped.

For each search phrase the report compares up to five URLs by impressions. Both pages need five impressions and the smaller count must reach 10% of the larger. A pair qualifies with two shared queries or one with at least 100 impressions on each page. Priority adds the lower impression count for each qualifying query. Overlap shows how much of each page’s reported search visibility those queries represent. Search Console omits some queries and the import caps each day at 50,000 rows.

Choose a pair to see up to 50 shared queries, clicks, impressions and weighted positions. Engagement comes from Google visits to the whole page during the dashboard period. Check that the pages serve the same intent before choosing **Plan merge**. Choose which page to keep. The plan records a destination and leaves both pages online.

The optional scan stores search phrases and daily page metrics in your WordPress database. Phrases can contain personal information. The last complete report stays visible during updates. Older data is removed after a successful rebuild. Use **Stop and clear** or disconnect Search Console to remove the imported query data. Plans remain available.

## Plan your changes

Open a URL’s menu to choose Update, Merge, Redirect, Remove or Keep. Add a note or plan several pages at once. The Planned tab keeps your list together, including pages you later redirect or move to draft. Mark work done to save the date and score. Planning alone never changes a live page.

Use **Open** and **Done** to review the work. The **Planned** tab compares 28 full days before and after each change, independent of the dashboard date range. The change day is excluded. A score requires five timed visits in that period and sufficient measurement history. The saved dashboard score stays in URL details. The hourly WordPress task calculates results and adds Google clicks when Search Console has both periods. Missing figures remain blank.

For a merge or redirect, use the destination recorded by Site Quality or select it when marking the plan done. Pages sent to the same destination on the same day share a comparison. The previous audience includes the original pages and the destination. The new audience is the destination alone. The 90-day summary counts each group once and uses only paired click totals. Changes can also reflect seasonality and other edits.

## Privacy & What Leaves Your Server

> [!NOTE]
> **Zero cookies. Zero visitor browser storage. Zero visitor IDs. Zero IP storage.**
> The page script sets no cookies and writes nothing to `localStorage` or `sessionStorage`. Visitor IP addresses are checked transiently in memory against public bot/datacenter ranges and immediately discarded. Your WordPress database holds page totals, recent activity, plans and notes. Dashboard layout preferences stay in the administrator’s browser.

The standard installation uses these services for updates, network lists and optional Search Console access.

| Destination | Frequency | What Is Sent | Purpose |
|---|---|---|---|
| `ericsitequality.com/lists/` | Once a week | `User-Agent: SiteQuality/<version>` only | Downloads public datacenter, crawler, and proxy IP range files (SHA-256 verified). |
| `ericsitequality.com/release.json` | At most once a day | `User-Agent: SiteQuality/<version>` only | Checks for a newer release. Every update `.zip` is verified against offline Ed25519 signing keys before WordPress unpacks it (`inc/update.php`). |
| `ericsitequality.com/download/` | During a plugin update | Plugin name and version | Downloads the release for signature verification. |
| `ericsitequality.com/connect/` | Only if you connect GSC | Standard OAuth handshake / token refresh | Stateless pass-through so you do not have to create a Google Cloud app. Stores nothing and logs nothing. Self-hostable via `ERICS_SITE_QUALITY_CONNECT`. |
| `googleapis.com` | Only if you connect GSC | Your site's read-only Search Console requests | Your site reads its own Search Console data directly from Google. |

## Quick Install

**Requirements:** WordPress 6.0+ and PHP 7.4+.

1. Download the latest signed `.zip` from [**Releases**](../../releases/latest) (or copy `plugin/erics-site-quality/` into `wp-content/plugins/`).
2. In WordPress, go to **Plugins -> Add New -> Upload Plugin**, upload the `.zip`, and click **Activate**.
3. If your site uses a page cache or CDN (WP Rocket, LiteSpeed, Cloudflare, etc.), clear your cache once so cached pages include the script. Site Quality never clears your cache automatically.
4. Open **Site Quality** in your WordPress admin menu. Connecting Google Search Console is optional.

Updates appear on the WordPress Plugins screen automatically. Every `.zip` is signed with an offline Ed25519 key and verified by [`inc/update.php`](plugin/erics-site-quality/inc/update.php) before installation.

<details>
<summary><strong>How the collector stays lightweight at scale</strong></summary>

- **Zero arrival pings:** The inline script (`assets/esq.js`) sends nothing on page load. It sends one small payload when the visitor leaves (plus up to three lightweight check-ins at 10s, 30s, and 60s on mobile devices where leave events are often dropped).
- **WordPress-free collector:** By default, requests post to `c.php`, which validates payloads, filters bots, and appends to a fast spool file without booting WordPress. Batched folding writes aggregated tallies into MySQL every few seconds.
- **Automatic REST fallback:** On hosts that block direct PHP execution in `wp-content/plugins/`, Site Quality automatically falls back to `/wp-json/esq/v1/c`.
- **Incremental summary builds:** The dashboard reads a pre-built summary table (`esq_pages`) updated in short time-boxed chunks so even a 100,000-page site stays fast. Daily rows older than 400 days are pruned automatically.

</details>

<details>
<summary><strong>WP-CLI commands</strong></summary>

```bash
wp erics-site-quality check
wp erics-site-quality days  [--days=14]
wp erics-site-quality pages [--days=28] [--limit=40]
```

</details>

## Repository Layout

```text
plugin/erics-site-quality/   WordPress plugin (no build step; runs directly as shipped)
connect/                     Stateless OAuth relay for optional Search Console sign-in
tools/                       Build scripts for public IP range lists and Ed25519 signed releases
tests/                       Automated Node.js and PHP test suites
```

### Running Tests

The browser script and URL-list engine tests require only Node.js:

```bash
node --test tests/esq.test.mjs tests/list.test.mjs
```

PHP collector and spool tests (require PHP and a local MySQL):

```bash
php tests/record.test.php
php tests/spool.test.php
```

## Removing the Plugin

Deleting **Site Quality by Eric Lancheres** from the WordPress Plugins screen cleanly removes all custom database tables, plugin options, scheduled tasks, downloaded IP range files, spool files, and plugin post metadata. Pages you set to Draft stay Draft, and any `noindex` toggled inside Yoast, Rank Math, or SEOPress stays with your SEO plugin.

## Security & License

- **Security:** Please report vulnerabilities privately using the instructions in [`SECURITY.md`](SECURITY.md).
- **License:** GPLv2 or later. See [`LICENSE`](LICENSE). The dashboard font (Funnel Sans) is licensed under the SIL Open Font License ([`OFL.txt`](plugin/erics-site-quality/assets/fonts/OFL.txt)).
