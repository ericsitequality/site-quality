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

**Site Quality** pairs bot-filtered human engagement (active on-screen reading time, scroll depth, link-follows, and quick exits) with Google Search Console data inside one fast URL browser, tested with 100,000 pages.

## What It Shows

| Area | Details |
|---|---|
| **Page Quality Score (0 to 100)** | Scored from real human visits once a page reaches 5 timed visits: **Good** (70+), **Fair** (50 to 69), **Low** (under 50, or 60%+ quick exits). Recent visits weigh more; page length sets no penalty. |
| **Real Human Reading Metrics** | Active on-screen median time (pauses after 30s idle), true quick exits (under 15s without clicking through), click-through rate, and scroll depth to the end of the article. |
| **Aggressive Bot Filtering** | Filters headless browsers, spoofed user agents, search/AI crawlers, and datacenter IPs without human interaction. Bots are tallied separately and kept out of every score. |
| **Traffic Sources** | Breaks down human visits across Google, other search engines, AI assistants (ChatGPT, Claude, Perplexity, Gemini, etc.), other sites, the site itself, and visits with no source. |
| **Google Search Console (Optional)** | One-click read-only connection adds per-page clicks, impressions, average position, and Google index status right next to your engagement numbers. |
| **Fast URL Browser & Actions** | Flat list or folder tree, multi-condition filters, site and per-page graphs over time, CSV/JSON/Markdown export, and safe page actions (Draft, Noindex, 301 Redirect) with built-in undo. Nothing is ever deleted. |

## Privacy & What Leaves Your Server

> [!NOTE]
> **Zero cookies. Zero browser storage. Zero visitor IDs. Zero IP storage.**
> The page script sets no cookies and writes nothing to `localStorage` or `sessionStorage`. Visitor IP addresses are checked transiently in memory against public bot/datacenter ranges and immediately discarded. Only aggregated daily counts per page are stored in your WordPress database.

Every single network request the plugin can make is listed below:

| Destination | Frequency | What Is Sent | Purpose |
|---|---|---|---|
| `ericsitequality.com/lists/` | Once a week | `User-Agent: SiteQuality/<version>` only | Downloads public datacenter, crawler, and proxy IP range files (SHA-256 verified). |
| `ericsitequality.com/release.json` | At most once a day | `User-Agent: SiteQuality/<version>` only | Checks for a newer release. Every update `.zip` is verified against offline Ed25519 signing keys before WordPress unpacks it (`inc/update.php`). |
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
