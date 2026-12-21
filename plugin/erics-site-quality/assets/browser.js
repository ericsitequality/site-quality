// Site Quality: the URL browser.
// One screen. A list (or a folder tree) of every address on the site, a pane for the selected one,
// an overview and the whole site over time. Large lists are searched and sorted in WordPress.
// Only the visible rows of the current page need DOM elements.
(function startBrowser() {
  'use strict';

  var cfg = window.__esqAdmin;
  var root = document.getElementById('esq');
  if (!cfg || !root) return;
  if (cfg.demo && location.hash === '#competing') {
    window.addEventListener('hashchange', startBrowser, {once: true});
    return;
  }
  if (cfg.demo) window.addEventListener('hashchange', function () {
    if (location.hash === '#competing') location.reload();
  });

  var REASON = window.esqList.REASON;
  var REASON_COLOR = { 1: '#f46868', 2: '#e7ac68', 3: '#f4d168', 4: '#a9b6cc', 5: '#9f8fe0' };
  // The reasons a page is low quality, in the order they are shown and checked. "Not indexed" is Google's own
  // word on a page, so it comes first. It is read from Search Console, so it exists only with it connected.
  // "No Google visits" (1) is not among them: it says how well a page is found, not how good it is.
  function reasons() { return linked() ? [5, 2, 4] : [2, 4]; }
  function tabs() {
    return [['all', 'All'], ['low', 'Low quality']].concat(reasons().map(function (k) { return ['r' + k, REASON[k]]; }), linked() ? [['dor', L.QUALITY[4]]] : [], [['nev', 'Not enough visits'], ['fair', 'Fair'], ['good', 'Good']], tally('plan') ? [['plan', 'Planned']] : [], tally('out') ? [['out', 'Excluded']] : [], tally('mg') ? [['mg', 'Changed']] : []);
  }
  // How many of a folder's addresses carry a reason (see list.js for where each sits).
  function inFolder(st, k) { return k === 5 ? st[8] : st[k + 1]; }
  // Columns: label, width in pixels, right-aligned. The three from Google appear once Search Console is connected.
  var COL = {
    address: ['Address', 176], quality: ['Quality', 52, 1], reason: ['Status', 150], score: ['Score', 46],
    indexed: ['Indexed', 58], impressions: ['Impressions', 78, 1], clicks: ['Clicks', 52, 1],
    visits: ['Human visits', 92, 1], google: ['From Google', 90, 1], time: ['Time on page', 86, 1],
    quick: ['Quick exits', 78, 1], went: ['Clicked through', 106, 1], end: ['Reached end', 86, 1], words: ['Words', 56, 1], published: ['Published', 63, 1],
    prior: ['Before', 55], after: ['After', 52], delta: ['Change', 62], clickDelta: ['Clicks Δ', 65],
    plan: ['Plan', 70], before: ['Before', 50], done: ['Done', 82]
  };
  // What each heading of the list and each line of the big graph stands for: shown under it while the pointer rests there.
  var TIPS = {
    address: 'The page\u2019s address on this site',
    quality: 'Good or Fair is read from the score. Low is a low score, quick exits of 60% or more, a page Google keeps out of its index, or a thin page. Flat grey bars: no score yet and no visits from Google.',
    score: '0 to 100. Every visit by a person counts by how long the person used the page (under 5 seconds 0, a minute or more 100), or 100 when it ended with a click on a link to another page. Recent visits count more.',
    reason: 'Why the page is low quality, whether Google sends nobody to it, or how many of the visits a score needs have arrived',
    indexed: 'Google has the page in its index (Search Console)',
    impressions: 'Times the page was shown in Google search (Search Console)',
    clicks: 'Clicks from Google search (Search Console)',
    visits: 'Visits by people, bots left out',
    google: 'Visits by people who came from Google. Google\u2019s own bot is not counted.',
    time: 'Estimated middle visit. Half stayed longer, half less.',
    prior: 'Score in the 28 full days before the work',
    after: 'Score in the next 28 full days. Both periods exclude the day of the change.',
    delta: 'Score change in points. Each period needs five timed visits.',
    clickDelta: 'Change in Search Console clicks across the same two periods',
    before: 'Score saved before the change',
    plan: 'What you plan to do with this page',
    done: 'Day the plan was marked done',
    quick: 'Visits that left in under 15 seconds without clicking through',
    went: 'Visits that ended with a click on a link to another page',
    end: 'Visits where the end of the article came on screen',
    words: 'Words in the page\u2019s own text',
    published: 'Year the page was published',
    hv: 'Visits by people a day, bots left out',
    gv: 'Visits a day by people who came from Google. Google\u2019s own bot is not counted.',
    bv: 'Bots a day that ran the page\u2019s script and were kept out of the figures',
    ss: 'The site\u2019s score a day, 0 to 100'
  };
  function tipOf(words) { return words ? ' data-tip="' + words.replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '" aria-description="' + words.replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '"' : ''; }
  function linked() { return !!(cfg.google && cfg.google.connected); }
  function cols() {
    // A page's plan has its column beside Status once any page has one. Under "Planned" it sits with the score
    // the page had when the plan was marked done, and the day that was.
    var own = S.tab === 'plan' ? ['plan', 'done', 'prior', 'after', 'delta'].concat(linked() ? ['clickDelta'] : [], ['reason']) : tally('plan') ? ['reason', 'plan'] : ['reason'];
    return ['address', 'quality', 'score'].concat(own, linked() ? ['indexed', 'impressions', 'clicks'] : [], ['visits', 'google', 'time', 'quick', 'went', 'end', 'words', 'published']);
  }
  // Whose figures a column holds: Google's own, what this site measured, or facts about the page itself.
  // A band above the headings names each group; the first two are tinted all the way down the list.
  var GROUPS = [
    ['g', 'Google Search Console', ['indexed', 'impressions', 'clicks'], 'search'],
    ['m', 'Measured on this site', ['visits', 'google', 'time', 'quick', 'went', 'end'], 'clock'],
    ['p', 'The page', ['words', 'published'], '']
  ];
  var MARK = {};               // the extra classes of a column's cells: its group, and whether it is the group's first or last column
  GROUPS.slice(0, 2).forEach(function (g) {
    // The extra space only helps where the text sits against the edge: left-aligned at a start, right-aligned at an end.
    g[2].forEach(function (k, i) { MARK[k] = ' in-' + g[0] + (i || COL[k][2] ? '' : ' gs') + (i === g[2].length - 1 && COL[k][2] ? ' ge' : ''); });
  });
  function mark(k) { return MARK[k] || ''; }
  var MONTH = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function shortDay(s) { var p = String(s).split('-'); return MONTH[Number(p[1]) - 1] + ' ' + Number(p[2]); }
  function dayNumber(s) { var p = String(s).split('-'); return Date.UTC(Number(p[0]), Number(p[1]) - 1, Number(p[2])) / 86400000; }
  function dayAfter(s, n) { return new Date((dayNumber(s) + n) * 86400000).toISOString().slice(0, 10); }
  // The grid's column widths, and the width below which the list scrolls sideways instead of squeezing the address.
  function sizeGrid() {
    var tree = S.view === 'tree', number = tree ? 0 : ((about.page ? about.page.total : totalRows) >= 10000 ? 54 : 36);
    var parts = number ? [(number + 6) + 'px'] : [], min = 6 + (tree ? 4 : 0) + (number ? number + 6 : 0);
    cols().forEach(function (k) {
      // Every cell carries 3 pixels of space on each side; a group's first and last cells carry 5 more on the outside.
      // On the "Not indexed" tab the status is Google's own phrase, which is longer than the other statuses.
      var own = k === 'address' ? (tree ? 216 : 176) : k === 'reason' && S.tab === 'r5' ? 240 : k === 'reason' && S.tab === 'mg' ? 330 : COL[k][1];
      // Larger text (zoom) makes the columns wider in step, so headings keep their room.
      var w = Math.round(own * (13 + textPlus) / 13) + 6 + (/ gs/.test(mark(k)) ? 5 : 0) + (/ ge/.test(mark(k)) ? 5 : 0), set = UI.cols[colKey(k)];
      // The status of a page still gathering visits ends in five small blocks, which keep their size at every zoom.
      // Only the tabs that can list such a page give the column that room.
      if (k === 'reason' && own === COL.reason[1] && (S.tab === 'all' || S.tab === 'nev' || S.tab === 'out' || S.tab === 'plan')) w += 78;
      // A column the person sized keeps that width; otherwise the address takes whatever room is left.
      if (set) w = set;
      parts.push(k === 'address' && !set ? 'minmax(' + w + 'px, 1fr)' : w + 'px');
      min += w;
    });
    root.style.setProperty('--esq-cols', parts.join(' '));
    root.style.setProperty('--esq-min', min + 'px');
  }
  var textPlus = 1;   // how much larger the text is than the first design, in pixels (see useZoom)
  function colKey(k) { return k === 'address' && S.view === 'tree' ? 'path' : k; }
  var TIME = [['Under 5 s', '#f46868'], ['5 to 15 s', '#e7ac68'], ['15 to 30 s', '#f4d168'], ['30 to 60 s', '#6eb385'], ['1 to 3 min', '#6fa8d6'], ['Over 3 min', '#387abb']];
  var DEPTH = ['Top of the page', 'A quarter', 'Half', 'Three quarters', 'The end'];
  var SOURCE = [[1, 'Google'], [2, 'Other search engines'], [5, 'AI assistants'], [3, 'Other sites'], [4, 'This site'], [0, 'No source']];
  var ROW = 26, HEAD = 56;     // HEAD: the band and the headings above the rows
  var L = window.esqList, F = L.F;

  // The bottom pane's tabs, and the charts of a timeline: which value of a step each draws, and its name.
  var DTABS = ['URL details', 'Over time', 'Time on page', 'How far readers get', 'Visits by source'];
  var CHARTS = [['v', 0, ''], ['t', 1, 'Time on page'], ['q', 2, 'Quick exits'], ['e', 3, 'Reached end']];

  // google: the measured figures and the verdicts are those of the visits that came from Google alone.
  // range: first and last day of a range the person chose themselves; null while the figures are those of the last "period" days.
  // time: the big graph of the site's quality over time is shown where the list and the bottom pane are.
  var S = { stage: '', tab: 'all', view: 'list', q: '', sort: 'visits', order: 'desc', period: cfg.period, range: cfg.range || null, sel: null, selIndex: -1, dtab: 0, google: false, time: false, conds: [] };
  var timedNow = {};           // timed visits of pages the live sign brought news of, by address: [all, from Google]
  // Rows picked for copying or for a file, by address, and how many. anchor: the row a run of rows is picked from.
  var picked = {}, pickedN = 0, anchor = -1;
  // The live sign of visits. hot: rows a person has just arrived on, by address, until when. live: what the server
  // last said (its clock to ask with next, people in the last hour, the latest arrival). byPid, byPath: rows by post and by address.
  var hot = {}, live = { since: 0, hour: 0, latest: null, skew: 0, changed: false }, byPid = {}, byPath = {};
  var P = L.fields(false);     // where the verdict and the reading figures sit in a row, for the visits being shown
  var followed = false;        // the sort moved from "Human visits" to "From Google" with the switch, and moves back with it
  var lines = {}, asking = {}, fastOff = false;   // timelines of single addresses, by address; the ones being fetched
  // How the person has arranged the panels: sizes they dragged to, what they folded away. Kept in this browser.
  // cols: widths of columns the person dragged, in pixels, by column (the tree's path column apart from the list's address).
  // colsV: which layout of the list those widths were dragged in. Widths from an older layout are let go once: its
  // column edges could not be seen, and the Status column's own width has changed since.
  var UI = { pane: 0, side: 0, noPane: false, noSide: false, shut: {}, cols: {}, colsV: 2, lines: {} };
  try {
    var kept = JSON.parse(window.localStorage.getItem('esq-panels') || 'null');
    if (kept && typeof kept === 'object') {
      UI.pane = Number(kept.pane) || 0; UI.side = Number(kept.side) || 0;
      UI.noPane = !!kept.noPane; UI.noSide = !!kept.noSide;
      UI.shut = kept.shut && typeof kept.shut === 'object' ? kept.shut : {};
      UI.cols = kept.colsV === UI.colsV && kept.cols && typeof kept.cols === 'object' ? kept.cols : {};
      UI.lines = kept.lines && typeof kept.lines === 'object' ? kept.lines : {};
    }
  } catch (e) { /* a browser that keeps nothing: the panels start as designed */ }
  var DATA = null;             // every address that counts, one short row each; null until the summary is in hand
  // Pages the person excluded (right-click, "Exclude") count towards nothing: they are kept apart in OUT and shown
  // only under "Excluded". ALL holds both. mine: what the person excluded or included in this window, by address,
  // which stands until the server has it.
  var ALL = [], OUT = [], mine = {};
  // Pages changed from this screen (right-click, "Manage page"): set to draft, redirected, noindex. changed is the
  // server's list of them: [post, address, 1 not published, 2 noindex or 3 published with a redirect, the state
  // in words, the address it redirects to]. CHANGED: their rows, shown under "Changed". MG: the same by post. A
  // page that is not published, or whose address leads to another page, is not one of the pages people reach: its
  // row leaves ALL and waits in held, by post, in case it comes back while this summary is in hand. managing:
  // changes still on their way to the server.
  var changed = [], CHANGED = [], MG = {}, held = {}, managing = 0;
  // Pages that carry noindex through the SEO plugin's own switch and were not given it here, by post: the menu
  // offers "Remove noindex" for them too.
  var NOIDX = {};
  // What the person plans to do with pages (right-click, "Plan"). PLANS: every plan by page, {pid, path, v}, where
  // v is [plan, note, the day it was marked done, the score then, Google's score then] as list.js writes it into
  // a row. PLANNED: the rows of those pages, shown under "Planned". A planned page that is no longer in the
  // summary (removed, merged into another) has its address and nothing else: its row is kept in apart. minePlan:
  // what the person changed in this window, by page (null for a plan cleared), which stands until the server has it.
  var PLANS = {}, PLANNED = [], apart = {}, minePlan = {};
  function pkey(r) { return r[F.PID] > 0 ? 'p' + r[F.PID] : 'u' + r[F.PATH]; }
  // The row in the summary that a plan belongs to, if it is there.
  function rowOf(key) { var r = key.charAt(0) === 'p' ? byPid[key.slice(1)] : byPath[key.slice(1)]; return r && pkey(r) === key ? r : null; }
  // Writes a page's plan, or that it has none, into a row of it.
  function stamp(r) { var p = PLANS[pkey(r)]; return L.plan(r, p ? p.v : null); }
  function noidxFrom(ids) { NOIDX = {}; (ids || []).forEach(function (id) { NOIDX[id] = true; }); }
  var about = {}, said = [];   // facts about the summary as a whole; what Google says about a page's place in its index
  var counts = null, folders = [];
  var pageNumber = 1, pageKey = '', pageRows = null, pendingKey = '', pageProblem = false;
  function paged() { return !!cfg.paged && S.view === 'list'; }
  function tally(tab) {
    return counts ? counts[tab] : 0;
  }
  function pageQuery() {
    var filters = [];
    S.conds.forEach(function (c) {
      if (L.said(c)) filters.push([c.f, c.op].concat(L.typed(c.f, c.t)));
    });
    return { tab: S.tab, q: S.q, sort: S.sort, order: S.order, google: S.google, filters: filters };
  }
  function queryKey() {
    // Planned and Changed fetch just their work queue. Comparisons still run locally.
    return JSON.stringify(/^(plan|mg)$/.test(S.tab) ? [S.tab, S.google] : pageQuery());
  }
  function pager() {
    var p = about.page;
    if (pageProblem) return '<button type="button" data-page="retry">Retry loading URLs</button>';
    if (!p || !paged()) return '';
    var last = Math.max(1, Math.ceil(p.total / p.size));
    function turn(to, text, label) {
      return '<button type="button" data-page="' + to + '" aria-label="' + label + '"' +
        (to < 1 || to > last ? ' disabled' : '') + '>' + text + '</button>';
    }
    return '<span class="esq-pages"><span>' + (p.total ? num(p.offset + 1) + '–' + num(p.offset + VIEW.length) + ' of ' : '') + num(p.total) + '</span>' +
      (last > 1 ? turn(p.page - 1, '‹', 'Previous page') + '<input type="number" min="1" max="' + last + '" value="' + p.page +
      '" aria-label="Go to page"> / ' + num(last) + turn(p.page + 1, '›', 'Next page') : '') + '</span>';
  }
  var VIEW = [];               // the rows of the current tab, search and sort, in the order shown
  var nodes = {};              // the folders of the current view, for the tree
  var open = {};               // folders opened in the tree, by prefix
  var selRow = null;           // the row of the selected address
  var segs = [], totalRows = 0;
  var el = {};

  // ---------- small helpers

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function num(n) { return n == null ? '' : Number(n).toLocaleString('en-US'); }
  function clock(s) { if (s == null) return ''; s = Math.round(s); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function pct(n) { return n == null ? '' : n + '%'; }
  function share(part, whole) { return whole > 0 ? (Math.round(1000 * part / whole) / 10) + '%' : ''; }
  function icon(d, size, stroke, width) {
    return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="' + (stroke || 'currentColor') + '" stroke-width="' + (width || 2) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + d + '</svg>';
  }
  var I = {
    down: '<path d="M6 9l6 6 6-6"></path>',
    up: '<path d="M6 15l6-6 6 6"></path>',
    side: '<rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M15 4v16"></path>',
    right: '<path d="M9 6l6 6-6 6"></path>',
    globe: '<circle cx="12" cy="12" r="9"></circle><path d="M3 12h18"></path><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18z"></path>',
    filter: '<path d="M3 5h18l-7 8v6l-4 2v-8z"></path>',
    lines: '<path d="M4 6h16M7 12h10M10 18h4"></path>',
    check: '<path d="M5 12.5l4.5 4.5L19 7.5"></path>',
    list: '<path d="M8 6h13M8 12h13M8 18h13"></path><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"></path>',
    tree: '<rect x="9" y="3" width="6" height="5" rx="1"></rect><rect x="3" y="16" width="6" height="5" rx="1"></rect><rect x="15" y="16" width="6" height="5" rx="1"></rect><path d="M12 8v4M6 16v-4h12v4"></path>',
    save: '<path d="M12 3v12"></path><path d="M7 10l5 5 5-5"></path><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"></path>',
    search: '<circle cx="11" cy="11" r="7"></circle><path d="M20 20l-3.5-3.5"></path>',
    clock: '<circle cx="12" cy="13" r="8"></circle><path d="M12 9v4l2.5 2"></path><path d="M9 2h6"></path>',
    folder: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>',
    file: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path>',
    sortDown: '<path d="M12 4v16"></path><path d="M5 13l7 7 7-7"></path>',
    sortUp: '<path d="M12 20V4"></path><path d="M5 11l7-7 7 7"></path>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"></rect><path d="M5 15V5a2 2 0 0 1 2-2h10"></path>',
    left: '<path d="M15 6l-6 6 6 6"></path>',
    arrow: '<path d="M5 12h14"></path><path d="M13 6l6 6-6 6"></path>',
    close: '<path d="M6 6l12 12M18 6L6 18"></path>',
    gear: '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"></path><circle cx="12" cy="12" r="3"></circle>'
  };

  function api(what, params) {
    var body = new URLSearchParams();
    body.set('action', 'erics_site_quality');
    body.set('nonce', cfg.nonce);
    body.set('do', what);
    Object.keys(params || {}).forEach(function (k) { if (params[k] != null) body.set(k, params[k]); });
    return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
  }

  // ---------- the frame, drawn once

  function frame() {
    root.innerHTML =
      '<header class="esq-head">' +
        '<div class="esq-brand"><svg width="34" height="34" viewBox="0 0 60 60" aria-hidden="true"><rect x="8" y="36" width="10" height="16" rx="2" fill="#4F7CFF" opacity="0.55"></rect><rect x="23" y="24" width="10" height="28" rx="2" fill="#4F7CFF" opacity="0.8"></rect><rect x="38" y="10" width="10" height="42" rx="2" fill="#F5A524"></rect></svg><span>Site Quality<small>by Eric Lancheres</small></span></div>' +
        '<div class="esq-site">' + icon(I.globe, 15, '#757e93') + '<span>' + esc(cfg.site) + '</span></div>' +
        '<button type="button" class="esq-pick" data-menu="period" aria-haspopup="listbox"><span></span>' + icon(I.down, 15, '#757e93') + '</button>' +
        '<div class="esq-seg" role="group" aria-label="Visits the measured figures count">' +
          '<button type="button" data-visits="all">All visits</button><button type="button" data-visits="google">Google visits</button>' +
        '</div>' +
        // Zoom: five notches; the thumb snaps to them. The top bar itself never changes size, so the slider stays put.
        '<div class="esq-zoom"><span id="esq-zoom-l">Zoom</span><div class="esq-zs" role="slider" tabindex="0" aria-labelledby="esq-zoom-l" aria-valuemin="-2" aria-valuemax="2" aria-valuenow="0">' +
          '<i class="tr"></i><b style="left:0%"></b><b style="left:25%"></b><b class="mid" style="left:50%"></b><b style="left:75%"></b><b style="left:100%"></b><em></em></div></div>' +
        '<div class="esq-google"></div>' +
        '<div class="esq-collect off"><i aria-hidden="true"></i>Collecting<span class="esq-lately" role="status"></span></div>' +
        '<button type="button" class="esq-gear' + (cfg.storageWarning ? ' esq-storage-warn' : '') + '" data-settings="1" aria-haspopup="dialog" aria-label="Settings" title="' + (cfg.storageWarning ? 'Settings · Check storage' : 'Settings') + '">' + icon(I.gear, 19, 'currentColor', 1.8) + '</button>' +
        '<div class="esq-progress"></div>' +
      '</header>' +
      // A new install only, each until closed. First: pages a cache saved before the install carry no measuring
      // script. Second: connecting Search Console is recommended; it is gone once connected, or on "Not now".
      (cfg.cache || consoleNote() ? '<div class="esq-notes">' +
        (cfg.cache ? '<div class="esq-cache" role="status"><p><b>Using a caching plugin or Cloudflare?</b> ' +
          'Clear your cache once so Site Quality can start tracking every page right away.</p>' +
          '<button type="button" data-cache="close">Got it</button></div>' : '') +
        (consoleNote() ? '<div class="esq-cache" role="status"><p><b>Recommended: connect Search Console.</b> ' +
          'Adds impressions, clicks and whether Google has each page indexed. View only.</p>' +
          '<button type="button" class="quiet" data-console="later">Not now</button>' +
          '<button type="button" data-console="connect">Connect Search Console</button></div>' : '') +
      '</div>' : '') +
      '<div class="esq-tabrow">' +
        '<div class="esq-viewnav"><div class="esq-tabs" role="tablist" aria-label="View"></div>' +
          '<details class="esq-nav esq-more" hidden><summary>More' + icon(I.down, 14) + '</summary><div></div></details>' +
          '<details class="esq-nav esq-reports"><summary>Reports' + icon(I.down, 14) + '</summary><div>' +
            (cfg.updates ? '<a href="' + esc(cfg.updates) + '">Article updates</a>' : '') +
            '<a href="' + esc(cfg.competing || '#competing') + '">Competing pages</a>' +
          '</div></details>' +
          '<button type="button" class="esq-tab esq-graphs" data-go="time" aria-pressed="false">Graphs</button>' +
        '</div>' +
        '<button type="button" class="esq-sidebtn" data-toggle="side">' + icon(I.side, 16) + '</button></div>' +
      '<div class="esq-main"><div class="esq-cols">' +
        '<div class="esq-left">' +
          '<section class="esq-card esq-urls" aria-label="URLs">' +
            '<div class="esq-bar">' +
              '<button type="button" class="esq-tool" data-menu="reason" aria-haspopup="listbox">' + icon(I.filter, 14, '#757e93') + '<span></span>' + icon(I.down, 14, '#757e93') + '</button>' +
              '<div class="esq-seg esq-stages" role="group" aria-label="Plan status"><button data-stage="" type="button">All</button><button data-stage="open" type="button">Open</button><button data-stage="done" type="button">Done</button></div>' +
              '<button type="button" class="esq-tool esq-impact" data-impact="1" title="Rank by visits from Google times the gap to 100">Highest impact</button>' +
              '<button type="button" class="esq-tool esq-filter" data-filter="1" aria-haspopup="dialog">' + icon(I.lines, 14, 'currentColor', 2.2) + 'Filter<b></b></button>' +
              '<div class="esq-views" role="group" aria-label="View as">' +
                '<button type="button" data-view="list" aria-label="List">' + icon(I.list, 15) + '</button>' +
                '<button type="button" data-view="tree" aria-label="Tree">' + icon(I.tree, 15) + '</button>' +
              '</div>' +
              '<button type="button" class="esq-export" data-menu="export" aria-haspopup="listbox">' + icon(I.save, 14, '#4f78e0') + 'Export</button>' +
              '<div class="esq-picked"></div>' +
              '<label class="esq-search">' + icon(I.search, 14, '#757e93') + '<input type="search" aria-label="Search URLs" placeholder="Search URLs"></label>' +
            '</div>' +
            '<div class="esq-conds"></div>' +
            '<div class="esq-grid" tabindex="0"><div class="esq-band"></div><div class="esq-gh"></div><div class="esq-space"><div class="esq-rows"></div></div></div>' +
            '<div class="esq-foot"></div>' +
          '</section>' +
          '<div class="esq-split row" data-split="pane" role="separator" aria-orientation="horizontal" aria-label="Height of the bottom panel" tabindex="0"></div>' +
          '<section class="esq-card esq-detail" aria-label="Selected URL"><div class="esq-dtabs" role="tablist" aria-label="URL details"></div><div class="esq-dbody"></div></section>' +
          '<section class="esq-card esq-big" aria-label="User Experience over time"></section>' +
        '</div>' +
        '<div class="esq-split col" data-split="side" role="separator" aria-orientation="vertical" aria-label="Width of the right-hand panels" tabindex="0"></div>' +
        '<div class="esq-right">' +
          '<section class="esq-card esq-score" aria-label="Site score and User Experience"></section>' +
          '<section class="esq-card esq-over"></section>' +
          '<section class="esq-card esq-trend"></section>' +
          '<section class="esq-card esq-why"></section>' +
        '</div>' +
      '</div></div>';

    root.classList.toggle('esq-has-cache', !!root.querySelector('.esq-notes'));
    ['head', 'viewnav', 'tabs', 'more', 'reports', 'grid', 'band', 'gh', 'space', 'rows', 'foot', 'dtabs', 'dbody', 'over', 'trend', 'why', 'progress', 'collect', 'google', 'left', 'right', 'cols', 'detail', 'sidebtn', 'picked', 'lately', 'score', 'big', 'conds', 'filter', 'graphs'].forEach(function (k) {
      el[k] = root.querySelector('.esq-' + k);
    });
    el.trend.style.display = 'none';   // shown once there is something measured to draw
    el.search = root.querySelector('.esq-search input');
    el.period = root.querySelector('[data-menu="period"] span');
    el.reason = root.querySelector('[data-menu="reason"] span');
  }

  // ---------- drawing the parts that change

  // The tab that is open. While the big graph is shown, none is.
  function onTab(tab) { return !S.time && S.tab === tab; }
  // Keep label and count together. Measure the actual font, counts and available WordPress
  // content width. The reason filters are also available from the toolbar, so move those first.
  function fitTabs() {
    var buttons = Array.from(el.tabs.children);
    if (!buttons.length) return;
    el.more.hidden = false;
    buttons.forEach(function (b) { b.hidden = false; });
    // Reports and Graphs always stay on the row, even when URL filters move into More.
    var room = el.viewnav.getBoundingClientRect().width - el.reports.getBoundingClientRect().width
      - el.graphs.getBoundingClientRect().width - 1;
    var width = el.tabs.getBoundingClientRect().width;
    var moreWidth = el.more.getBoundingClientRect().width;
    var priority = ['r4', 'r2', 'r5', 'dor', 'nev', 'fair', 'good', 'out', 'plan', 'low', 'all', 'mg'];
    var choices = buttons.map(function (b) {
      return { button: b, size: b.getBoundingClientRect().width,
        rank: b.classList.contains('on') ? priority.length : priority.indexOf(b.dataset.tab) };
    });
    if (width > room) {
      choices.sort(function (a, b) { return a.rank - b.rank; });
      for (var i = 0; i < choices.length && width + moreWidth > room; i++) {
        choices[i].button.hidden = true;
        width -= choices[i].size;
      }
    }
    var overflow = buttons.filter(function (b) { return b.hidden; });
    el.more.hidden = !overflow.length;
    if (!overflow.length) el.more.open = false;
    el.more.classList.toggle('on', overflow.some(function (b) { return b.classList.contains('on'); }));
    var list = el.more.querySelector('div');
    var html = overflow.map(function (b) {
      return '<button type="button" data-tab="' + b.dataset.tab + '"' + (b.classList.contains('on') ? ' class="on"' : '') + '>' + b.innerHTML + '</button>';
    }).join('');
    if (list.innerHTML !== html) list.innerHTML = html;
    placeNav(el.more);
    placeNav(el.reports);
  }

  // Match the toolbar menus' left edge, flipping at the dashboard boundary.
  function placeNav(nav) {
    if (!nav.open) return;
    var popup = nav.querySelector('div'), box = nav.getBoundingClientRect();
    var bounds = root.getBoundingClientRect(), width = popup.offsetWidth;
    var left = box.left + width <= bounds.right - 6 ? box.left : box.right - width;
    popup.style.left = (Math.max(bounds.left + 6, left) - box.left) + 'px';
  }

  function wireNav() {
    var menus = [el.more, el.reports];
    document.addEventListener('click', function (e) {
      menus.forEach(function (nav) {
        if (!nav.open || nav.querySelector('summary').contains(e.target)) return;
        if (nav.contains(e.target)) nav.querySelector('summary').focus();
        nav.open = false;
      });
    }, true);
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      menus.forEach(function (nav) {
        if (!nav.open) return;
        nav.open = false;
        nav.querySelector('summary').focus();
      });
    });
    menus.forEach(function (nav) {
      nav.addEventListener('toggle', function () { placeNav(nav); });
      nav.addEventListener('focusout', function (e) {
        if (e.relatedTarget && !nav.contains(e.relatedTarget)) nav.open = false;
      });
    });
    if (window.ResizeObserver) new ResizeObserver(fitTabs).observe(el.viewnav);
    else window.addEventListener('resize', fitTabs);
    if (document.fonts) document.fonts.ready.then(fitTabs);
  }

  function drawTabs() {
    el.tabs.innerHTML = tabs().map(function (t) {
      return '<button type="button" role="tab" class="esq-tab' + (onTab(t[0]) ? ' on' : '') + '" aria-selected="' + onTab(t[0]) + '" data-tab="' + t[0] + '">' + t[1] + ' <span>' + (counts ? num(counts[t[0]]) : '') + '</span></button>';
    }).join('');
    el.graphs.classList.toggle('on', !!S.time);
    el.graphs.setAttribute('aria-pressed', !!S.time);
    fitTabs();
    el.reason.textContent = /^r[1245]$/.test(S.tab) ? REASON[S.tab.charAt(1)] : 'All reasons';
    var planned = S.tab === 'plan';
    root.querySelector('.esq-stages').style.display = planned ? '' : 'none';
    root.querySelector('[data-menu="reason"]').style.display = planned ? 'none' : '';
    root.querySelector('.esq-impact').style.display = planned || S.tab === 'mg' ? 'none' : '';
    root.querySelector('.esq-impact').setAttribute('aria-pressed', S.sort === 'impact');
    el.period.textContent = periodLabel();
    Array.prototype.forEach.call(root.querySelectorAll('.esq-views button'), function (b) {
      b.classList.toggle('on', b.getAttribute('data-view') === S.view);
      b.setAttribute('aria-pressed', b.getAttribute('data-view') === S.view);
    });
    Array.prototype.forEach.call(root.querySelectorAll('[data-visits],[data-stage]'), function (b) {
      var on = b.hasAttribute('data-stage') ? S.stage === b.getAttribute('data-stage') : (b.getAttribute('data-visits') === 'google') === S.google;
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on);
    });
    root.classList.toggle('esq-tree', S.view === 'tree');
    root.classList.toggle('esq-wide-n', S.view === 'list' && (about.page ? about.page.total : totalRows) >= 10000);
    sizeGrid();
  }

  // ---------- the days the figures are read from

  function utcToday() { return about.today || new Date().toISOString().slice(0, 10); }
  // First and last of the chosen days: a range of the person's own, or the last 7, 28 or 90 days to today.
  function chosenDays() { return S.range ? S.range : [dayAfter(utcToday(), 1 - S.period), utcToday()]; }
  // The same choice as the server names it.
  function spanKey() { return S.range ? S.range[0] + ':' + S.range[1] : String(S.period); }
  // "Nov 3"; a day in another year than this one says its year.
  function dayText(d) { return shortDay(d) + (String(d).slice(0, 4) === utcToday().slice(0, 4) ? '' : ' ' + String(d).slice(0, 4)); }
  function rangeText(from, to) { return dayText(from) + ' to ' + dayText(to); }
  function periodLabel() { return S.range ? rangeText(S.range[0], S.range[1]) : 'Last ' + S.period + ' days'; }

  // The days the measured figures cover. A site measured for less than the chosen period says for how long.
  function measuredDays() { return about.first && about.today ? dayNumber(about.today) - dayNumber(about.first) + 1 : 0; }
  function soFar(days) { return days + (days === 1 ? ' day' : ' days') + ' so far, since ' + shortDay(about.first); }
  function googleNote(g) {
    if (g.daily && g.end && counts && counts.all && counts.reported != null) {
      return Math.floor(1000 * counts.reported / counts.all) / 10 + '%';
    }
    return !g.end && g.none && S.range ? 'No figures for these days yet' : '';
  }
  function coverageNote() {
    var g = cfg.google;
    if (!g || !g.daily || !counts || counts.reported == null) return '';
    return 'Impressions reported for ' + num(counts.reported) + ' of ' + num(counts.all) + ' URLs<br>' +
      num(counts.inspected) + ' URLs inspected<br>Blank figures mean no data returned.' +
      (g.limited ? '<br>Daily limit reached on ' + num(g.limited) + (g.limited === 1 ? ' day' : ' days') : '') +
      (g.yearLimited ? '<br>Annual report · ' + num(g.yearLimited) + ' days at limit' : '');
  }

  // While Google's figures are on their way (right after Connect, or after other days were chosen) the screen says
  // so in three places: the Search Console sign turns blue and pulses, a thin line runs under Google's band, and
  // the line under the list says in words what is being fetched. null when Google's work is at rest.
  var fetching = null;   // {step: 'figures'} or {step: 'index', checked: 156, pages: 500}
  function fetchingText() {
    if (!fetching) return linked() && cfg.google.paused ? 'Search Console paused · will retry automatically' : '';
    if (fetching.step === 'daily') return 'Search Console · ' + num(fetching.checked) + ' of ' + num(fetching.pages) + ' days';
    if (fetching.step === 'index') return 'Checking pages in Google\u2019s index: ' + num(fetching.checked || 0) + ' of ' + num(fetching.pages || 0);
    return 'Fetching clicks and impressions from Google';
  }
  function setFetching(f) {
    var was = fetchingText();
    fetching = f && linked() ? f : null;
    if (fetchingText() === was) return;
    var sign = el.google.querySelector('.esq-linked'), band = el.band.querySelector('.in-g');
    if (sign) sign.classList.toggle('busy', !!fetching);
    if (band) band.classList.toggle('busy', !!fetching);
    drawFoot();
  }
  // The line under the list: what Google is being asked, at the left, while it is; how many rows are listed.
  function drawFoot() {
    var words = fetchingText();
    if (!words && S.tab === 'plan' && S.stage !== 'open') {
      var totals = L.outcomes(PLANNED, resultOf, about.today || utcToday(), S.google);
      var change = totals.after - totals.before;
      words = '90 days · ' + num(totals.improved) + ' improved · ' + num(totals.declined) + ' declined · ' + num(totals.unchanged) + ' unchanged · ' + num(totals.waiting) + ' pending';
      if (linked() && totals.pairs) words += ' · ' + (totals.before ? signed(Math.round(100 * change / totals.before)) + '%' : signed(change)) + ' Google clicks';
    }
    el.foot.innerHTML = (words ? '<span class="esq-fetching" role="status">' + words + '</span>' : '') +
      (pageProblem || paged() && about.page ? pager() : DATA ? 'Filter total: <b>' + num(VIEW.length) + '</b> of ' + num(S.tab === 'out' ? OUT.length : S.tab === 'mg' ? CHANGED.length : S.tab === 'plan' ? PLANNED.length : counts.all) : '');
  }

  function drawHead() {
    var list = cols(), g = cfg.google || {};
    el.band.innerHTML = '<span style="grid-column:span ' + (S.view === 'tree' ? 1 : 2) + '"></span>' +
      (S.tab === 'plan' ? '<span style="grid-column:span 4"></span><div class="esq-window" style="grid-column:span ' + (linked() ? 4 : 3) + '"><b>28 days before &amp; after</b></div><span></span>' :
        '<span style="grid-column:span ' + (list.indexOf(linked() ? 'indexed' : 'visits') - 1) + '"></span>') +
      GROUPS.map(function (grp) {
        var n = grp[2].filter(function (k) { return list.indexOf(k) >= 0; }).length;
        if (!n) return '';
        var when = grp[0] === 'g' ? googleNote(g) : '';
        return '<div class="in-' + grp[0] + (grp[0] === 'g' && fetching ? ' busy' : '') + '" style="grid-column:span ' + n + '"><b>' + (grp[3] ? icon(I[grp[3]], 12, 'currentColor', 2.6) : '') + grp[1] + '</b>' + (when ? '<span title="' + esc(coverageNote().replace(/<br>/g, ' · ')) + '">' + when + '</span>' : '') +
          (grp[0] === 'm' ? (S.google ? '<i class="esq-gpill">Google visits only</i>' : '<em class="esq-latest"></em>') : '') + '</div>';
      }).join('');
    el.gh.innerHTML = (S.view === 'tree' ? '' : '<span class="r">#</span>') + list.map(function (k) {
      var label = k === 'address' && S.view === 'tree' ? 'Path' : COL[k][0];
      var on = S.sort === k;
      return '<button type="button" class="' + (COL[k][2] ? 'r' : '') + (on ? ' on' : '') + mark(k) + '" data-sort="' + k + '"' + tipOf(TIPS[k]) + '>' + label + (on ? icon(S.order === 'asc' ? I.sortUp : I.sortDown, 8, '#4f78e0', 3.4) : '') +
        // A strip on the column's right edge: under the pointer it shows a line and the pointer turns into a resize arrow, and dragging it sizes the column.
        '<i class="esq-cr" data-cr="' + k + '" aria-hidden="true"></i></button>';
    }).join('');
    fitLatest();
  }

  // One cell of a page's row. What sits where in r is named in list.js.
  function resultOf(r) { return r[F.PDONE] && about.results ? about.results[pkey(r)] : null; }
  function signed(n) { return n == null ? '—' : (n > 0 ? '+' : '') + num(n); }
  function cell(k, r) {
    var m = mark(k);
    switch (k) {
      case 'quality': return '<span class="q">' + qualityBars(r[P.CLS]) + '</span>';
      case 'reason':
        // Left blank where a page with no visits yet has nothing to show progress on.
        // A page with more than one sign names every one of them, the strongest first, in words; a clipped
        // cell can be widened to read it.
        // Under "Changed" the status is what was done to the page, in words.
        var words = statusText(r);
        if (words || (S.tab === 'mg' && MG[r[F.PID]])) return '<span class="w" title="' + esc(words) + '">' + esc(words) + '</span>';
        return !r[P.WHY] && r[P.CLS] === 0 ? progress(r) : '<span class="w none"></span>';
      case 'indexed': return '<span class="' + (r[F.IDX] === 2 ? 'zero' : 'dim') + m + '">' + (r[F.IDX] === 1 ? 'Yes' : r[F.IDX] === 2 ? 'No' : '') + '</span>';
      case 'impressions': return '<span class="r' + m + '">' + num(r[F.IMPR]) + '</span>';
      case 'clicks': return '<span class="r' + m + '">' + num(r[F.CLICKS]) + '</span>';
      // The visits the figures beside them are read from stand out; with Google's visitors on, that is "From Google".
      case 'google': return '<span class="r' + (S.google ? ' h' : '') + m + '">' + num(r[F.GOOGLE]) + '</span>';
      case 'visits': return '<span class="r ' + (S.google ? 'soft' : 'h') + m + '">' + (hot[r[F.PATH]] ? '<i class="esq-dot" aria-hidden="true"></i>' : '') + num(r[F.VISITS]) + '</span>';
      case 'time': return figure(r, m, clock(r[P.MED]));
      case 'quick': return figure(r, m, pct(r[P.QUICK]));
      case 'score': return '<span class="sc">' + scoreHtml(r[P.SCORE], r) + '</span>';
      case 'went': return figure(r, m, pct(r[P.WENT]));
      case 'end': return figure(r, m, pct(r[P.END]));
      case 'words': return '<span class="r dim">' + num(r[F.WORDS]) + '</span>';
      // The plan in a word; the note shows while the pointer rests on it.
      case 'plan': return r[F.PLAN] ? '<span class="w" title="' + esc(r[F.NOTE] || '') + '">' + L.PLANS[r[F.PLAN]] + '</span>' : '<span></span>';
      case 'prior': case 'after': case 'delta': case 'clickDelta':
        var result = resultOf(r), val = L.comparison(result, S.google)[k];
        if (!r[F.PDONE]) return '<span></span>';
        if (val == null) return '<span class="dim" title="' + (!result || !result.after ? 'Waiting for the full comparison period' : k === 'clickDelta' ? 'No paired Search Console figures' : 'Insufficient measurement history or visits') + '">—</span>';
        if (k === 'prior' || k === 'after') return '<span class="sc">' + scoreHtml(val, null) + '</span>';
        return '<span class="esq-delta ' + (val > 0 ? 'up' : val < 0 ? 'down' : '') + '">' + signed(val) + '</span>';
      case 'before': return '<span class="sc">' + scoreHtml(r[P.WAS], null) + '</span>';
      case 'done': return '<span class="dim">' + doneText(r[F.PDONE]) + '</span>';
      case 'published': return '<span class="r dim">' + year(r) + '</span>';
    }
    return '<span></span>';
  }
  // Quality as the logo's three rising bars: one red bar out of three when it is low, two orange ones when it is
  // fair, all three in green when it is good. (A row names its level 1 low, 2 good, 3 fair: see list.js.)
  var QBAR = [[6, 34, 20], [24, 20, 34], [42, 6, 48]], QCOLOR = { 1: '#ee3f5f', 2: '#ffa522', 3: '#34c387' };
  // The same three levels for a score: its colour as a number on white, and its name.
  var INK = { 1: '#d42a4b', 2: '#b96b00', 3: '#1f9d67' }, LEVEL = { 1: 'Low', 2: 'Fair', 3: 'Good' };
  function levelOf(score) { return score == null ? 0 : score < (about.low || 50) ? 1 : score < (about.good || 70) ? 2 : 3; }
  // A page's score in the colour of its band. A page that is low quality for how people read it (its quick exits)
  // shows its score in the low colour whatever the band, so the number and the bars beside it say the same.
  function scoreHtml(score, r) {
    return score == null ? '' : '<b class="esq-sn l' + (r && (r[P.SIGNS] & 2) ? 1 : levelOf(score)) + '">' + score + '</b>';
  }
  function qualityBars(cls) {
    var level = cls === 1 ? 1 : cls === 3 ? 2 : cls === 2 ? 3 : 0, word = L.QUALITY[cls];
    // No score yet and no visits from Google: the three bars at rest, in grey. It is not a fourth level.
    if (cls === 4) {
      return '<svg class="esq-qbars" width="22" height="22" viewBox="0 0 60 60" role="img" aria-label="' + word + '"><title>' + word + '</title>' +
        QBAR.map(function (b) { return '<rect x="' + b[0] + '" y="40" width="12" height="14" rx="3" fill="#aaaac0"></rect>'; }).join('') + '</svg>';
    }
    if (!level) return '';
    return '<svg class="esq-qbars" width="22" height="22" viewBox="0 0 60 60" role="img" aria-label="' + word + '"><title>' + word + '</title>' +
      // The bars not reached stay in place in pale grey, so one red bar reads as one out of three.
      QBAR.map(function (b, i) { return '<rect x="' + b[0] + '" y="' + b[1] + '" width="12" height="' + b[2] + '" rx="3" fill="' + (i < level ? QCOLOR[level] : '#e4e7ef') + '"></rect>'; }).join('') + '</svg>';
  }
  function year(r) { return r[F.PUB] == null ? '' : Math.floor(r[F.PUB] / 10000); }
  // The day a plan was marked done, 20261112 as "Nov 12"; with its year when that is not this year.
  function doneText(d) { if (d == null) return ''; var s = L.day(d); return shortDay(s) + (s.slice(0, 4) === utcToday().slice(0, 4) ? '' : ' ' + s.slice(0, 4)); }
  // Why a page is low quality. A page Google keeps out of its index says so in Google's own words.
  // The strongest sign that a page is low quality, in Google's own words where they are Google's; then all of them.
  function whyText(r) { return r[P.WHY] === 5 ? (said[r[F.COV]] || REASON[5]) : L.signs(r, S.google)[0] || ''; }
  function whyAll(r) { return L.signs(r, S.google).join(', '); }
  // The words the Status cell shows for a row, '' when it shows none. The column is sorted by these too.
  function statusText(r) {
    if (S.tab === 'mg' && MG[r[F.PID]]) return mgText(MG[r[F.PID]]);
    if (!r[P.WHY]) return '';
    return L.signs(r, S.google).length > 1 ? whyAll(r) : whyText(r);
  }
  // What the Status column is sorted by: the words of the cell. A page still gathering its visits shows its
  // progress there, and is sorted by that, so those rows sit together and in the order of their counts.
  function statusSort(r) {
    var words = statusText(r);
    if (words || r[P.WHY] || r[P.CLS] !== 0) return words;
    var n = timedOf(r);
    if (!(S.google ? r[F.GOOGLE] : r[F.VISITS]) || !n) return '';
    seeing = seeing || outlook();
    return progressText(r, seeing).join(' ');
  }
  // What was done to a page from this screen: "Draft", "Draft, redirects to /guides/setup/", "Redirects to
  // /guides/setup/" (the page itself is still published), "Noindex".
  function mgText(m) { return m.to ? (m.word ? m.word + ', redirects to ' : 'Redirects to ') + m.to : m.word; }

  // ---------- pages that do not have their visits yet: how far along they are, and when they will be there

  // What the forecast goes by (see list.js). clickDays: the days Search Console's clicks cover, when they are those
  // of the chosen days. Nothing is forecast for days that are over (a range that ends before today).
  function outlook() {
    var g = cfg.google || {}, t = utcToday(), c = chosenDays(), open = c[1] >= t;
    var clickDays = linked() && g.end ? (g.days || (g.start ? dayNumber(g.end) - dayNumber(g.start) + 1 : 0)) : 0;
    var from = about.first && about.first > c[0] ? about.first : c[0];
    return { g: S.google, min: about.min || 5, period: dayNumber(c[1]) - dayNumber(c[0]) + 1, clickDays: open ? clickDays : 0,
      measured: open && about.first ? Math.max(0, dayNumber(t) - dayNumber(from) + 1) : 0 };
  }
  // What a page with too few visits to be judged says: "Gathering visitor data 4/5" and nothing about how long it
  // may take.
  // Counted are the visits that said how long they lasted: those are the ones a score is read from.
  function timedOf(r) { var now = timedNow[r[F.PATH]]; return now ? now[S.google ? 1 : 0] : L.timed(r, S.google); }
  function progressText(r, o) {
    return ['Gathering visitor data', num(Math.min(timedOf(r), o.min)) + '/' + o.min];
  }
  // The cell of such a page: those words, then one small block for each visit needed, filled as the visits arrive.
  var seeing = null;
  function progress(r) {
    seeing = seeing || outlook();
    var t = progressText(r, seeing), n = timedOf(r);
    // Nothing to show progress on yet: no visit, or none that said how long it lasted. A page
    // without data shows nothing here, never 0/5.
    if (!(S.google ? r[F.GOOGLE] : r[F.VISITS]) || !n) return '<span class="w none"></span>';
    var blocks = '';
    // More than ten would not read as a count: then the words and the number say it alone.
    if (seeing.min <= 10) {
      for (var i = 0; i < seeing.min; i++) blocks += '<u' + (i < n ? ' class="on"' : '') + '></u>';
      blocks = '<em aria-hidden="true">' + blocks + '</em>';
    }
    return '<span class="w prog" title="' + t.join(' ') + '"><b>' + t[0] + '</b><i>' + t[1] + '</i>' + blocks + '</span>';
  }
  // A reading figure of a page with fewer timed visits than a score needs: shown in grey, and it says so under
  // the pointer, so the figure is not taken for a judged one.
  function figure(r, m, text) {
    var n = text !== '' && r[P.SCORE] == null ? timedOf(r) : 0;
    seeing = seeing || outlook();
    if (!n || n >= seeing.min) return '<span class="r' + m + '">' + text + '</span>';
    return '<span class="r few' + m + '" data-tip="From ' + num(n) + (n === 1 ? ' visit' : ' visits') + '. A score needs ' + seeing.min + '.">' + text + '</span>';
  }
  function pageCells(r) {
    return cols().slice(1).map(function (k) { return cell(k, r); }).join('');
  }

  function lastPart(path) {
    var t = path.replace(/\/$/, '');
    var cut = t.lastIndexOf('/');
    return cut < 0 ? path : path.slice(cut + 1) || '/';
  }

  function rowHtml(i) {
    var s = segAt(i);
    if (!s) return '';
    if (s.kind === 'w') {
      // The summary is on its way: grey bars where the rows will be.
      return '<div class="esq-row">' + (S.view === 'list' ? '<span class="n"></span>' : '') + '<span><i class="esq-wait"></i></span>' +
        cols().slice(1).map(function (k) { return '<span class="' + mark(k).slice(1) + '"></span>'; }).join('') + '</div>';
    }
    if (s.kind === 'f') {
      var f = s.node, st = f.stat, low = reasons().reduce(function (sum, k) { return sum + inFolder(st, k); }, 0);
      var mix = low > 0 ? reasons().map(function (k) { return '<i style="flex:' + inFolder(st, k) + ' 1 0;background:' + REASON_COLOR[k] + '"></i>'; }).join('') : '';
      return '<div class="esq-row folder' + (open[f.prefix] ? ' open' : '') + '" data-folder="' + esc(f.prefix) + '">' +
        '<span class="t" style="padding-left:' + (f.level * 18 + 3) + 'px"><span class="caret">' + icon(I.right, 10, '#757e93', 3) + '</span>' + icon(I.folder, 15, '#8b96ac', 1.8) + '<b>' + esc(f.prefix) + '</b></span>' +
        cols().slice(1).map(function (k) {
          if (k === 'quality') return '<span class="c">' + num(st[1]) + '</span>';
          if (k === 'reason') return '<span class="esq-mix" role="img" aria-label="' + reasons().map(function (j) { return REASON[j] + ' ' + num(inFolder(st, j)); }).join(', ') + '">' + mix + '</span>';
          if (k === 'google') return '<span class="r ' + (S.google ? 'h' : 'g') + mark(k) + '">' + num(st[6]) + '</span>';
          if (k === 'visits') return '<span class="r ' + (S.google ? 'soft' : 'h') + mark(k) + '">' + num(st[7]) + '</span>';
          return '<span class="' + mark(k).slice(1) + '"></span>';
        }).join('') + '</div>';
    }
    var r = s.rows[i - s.start], path = r[F.PATH];
    var selected = S.sel === path;
    var actions = '<button class="esq-rowmenu" type="button" aria-label="Actions for ' + esc(path) + '" aria-haspopup="listbox" data-actions="1">•••</button>';
    if (S.view === 'tree') {
      return '<div class="esq-row' + (selected ? ' sel' : '') + (picked[path] ? ' pick' : '') + (hot[path] ? ' hot' : '') + '" data-i="' + i + '">' +
        '<span class="t" style="padding-left:' + (s.level * 18 + 3) + 'px"><span class="gap"></span>' + icon(I.file, 14, '#8b96ac', 1.8) + '<b title="' + esc(path) + '">' + esc(lastPart(path)) + '</b>' + actions + '</span>' + pageCells(r) + '</div>';
    }
    return '<div class="esq-row' + (selected ? ' sel' : '') + (picked[path] ? ' pick' : '') + (hot[path] ? ' hot' : '') + '" data-i="' + i + '">' +
      '<span class="n">' + num(i + 1 + (about.page ? about.page.offset : 0)) + '</span><span class="a" title="' + esc(path) + '">' + esc(path) + actions + '</span>' + pageCells(r) + '</div>';
  }

  // ---------- which rows exist: one run of pages for the list, folders and runs of pages for the tree

  function layout() {
    segs = [];
    var at = 0;
    function pages(rows, level) {
      if (rows.length) { segs.push({ kind: 'p', rows: rows, count: rows.length, level: level, start: at }); at += rows.length; }
    }
    function walk(prefix, level) {
      var f = nodes[prefix];
      if (!f) return;
      f.folders.forEach(function (child) {
        segs.push({ kind: 'f', node: nodes[child], count: 1, start: at });
        at += 1;
        if (open[child]) walk(child, level + 1);
      });
      pages(f.rows, level);
    }
    if (!DATA) { segs.push({ kind: 'w', count: 18, start: 0 }); at = 18; }
    else if (S.view === 'list') pages(VIEW, 0);
    else walk('/', 0);
    totalRows = at;
    el.space.style.height = (totalRows * ROW) + 'px';
    root.classList.toggle('esq-wide-n', S.view === 'list' && (about.page ? about.page.total : totalRows) >= 10000);
    sizeGrid();
  }

  function segAt(i) {
    var lo = 0, hi = segs.length - 1;
    while (lo <= hi) {
      var mid = (lo + hi) >> 1, s = segs[mid];
      if (i < s.start) hi = mid - 1; else if (i >= s.start + s.count) lo = mid + 1; else return s;
    }
    return null;
  }

  function draw() {
    var top = el.grid.scrollTop, height = el.grid.clientHeight || 600;
    var first = Math.max(0, Math.floor(top / ROW) - 8);
    var last = Math.min(totalRows - 1, Math.ceil((top + height) / ROW) + 8);
    var html = '';
    seeing = null;
    for (var i = first; i <= last; i++) html += rowHtml(i);
    el.rows.style.transform = 'translateY(' + (first * ROW) + 'px)';
    el.rows.innerHTML = html;
  }

  // ---------- the view lives in the address bar, so a view can be bookmarked or sent to someone

  function readAddress() {
    var h = new URLSearchParams(window.location.hash.slice(1));
    var tab = h.get('tab'), view = h.get('view'), sort = h.get('sort'), order = h.get('order');
    if (/^(all|low|dor|nev|fair|good|out|mg|plan|r[1245])$/.test(tab || '')) S.tab = tab;
    // An address kept from before: "No Google visits" was a reason for low quality then.
    if (S.tab === 'r1') S.tab = 'dor';
    S.time = h.get('time') === '1';
    root.classList.toggle('esq-time', S.time);
    if (view === 'list' || (view === 'tree' && !cfg.paged)) S.view = view;
    pageNumber = Math.max(1, parseInt(h.get('page'), 10) || 1);
    if (COL[sort] || sort === 'impact') S.sort = sort;
    if (/^(open|done)$/.test(h.get('stage'))) S.stage = h.get('stage');
    if (order === 'asc' || order === 'desc') S.order = order;
    if (h.get('q')) { S.q = h.get('q').slice(0, 200); el.search.value = S.q; }
    S.conds = L.condsFrom((h.get('f') || '').slice(0, 600));
    if (/^[0-4]$/.test(h.get('pane') || '')) S.dtab = Number(h.get('pane'));
    S.google = h.get('g') === '1';
    P = L.fields(S.google);
    (h.get('open') || '').split(',').forEach(function (prefix) { if (prefix.charAt(0) === '/') open[prefix] = true; });
  }
  function writeAddress() {
    var h = new URLSearchParams();
    h.set('tab', S.tab); h.set('view', S.view); h.set('sort', S.sort); h.set('order', S.order);
    if (S.tab === 'plan' && S.stage) h.set('stage', S.stage);
    if (paged() && pageNumber > 1) h.set('page', pageNumber);
    if (S.q) h.set('q', S.q);
    if (L.condsText(S.conds)) h.set('f', L.condsText(S.conds));
    if (S.google) h.set('g', '1');
    if (S.time) h.set('time', '1');
    var opened = Object.keys(open);
    if (S.view === 'tree' && opened.length) h.set('open', opened.join(','));
    window.history.replaceState(null, '', '#' + h.toString().replace(/%2F/g, '/').replace(/%2C/g, ','));
  }

  // ---------- showing a view

  // Works out the current view from the rows in hand and draws it. Nothing here waits for the server.
  function show(keepScroll) {
    // "Excluded" lists the pages that count towards nothing; it is there only while there are any.
    if (DATA && S.tab === 'out' && !tally('out')) S.tab = 'all';
    if (S.tab === 'dor' && !linked()) S.tab = 'all';
    if (DATA && S.tab === 'mg' && !tally('mg')) S.tab = 'all';
    if (DATA && S.tab === 'plan' && !tally('plan')) S.tab = 'all';
    if ((S.tab !== 'plan' && /^(prior|after|delta|clickDelta)$/.test(S.sort)) || (S.sort === 'impact' && (S.tab === 'plan' || S.tab === 'mg'))) {
      S.sort = 'visits'; S.order = 'desc';
    }
    if (DATA && paged()) {
      var key = queryKey();
      if (pendingKey && pendingKey !== key) { fetches++; pendingKey = ''; root.classList.remove('esq-loading-page'); }
      if (key !== pageKey) {
        if (pendingKey !== key) { pageNumber = 1; fetchData(false); }
        return;
      }
    }
    wantTitles();
    VIEW = paged() && pageRows ? pageRows : DATA ? L.view(S.tab === 'out' ? OUT : S.tab === 'mg' ? CHANGED : S.tab === 'plan' ? L.planView(PLANNED, S.stage) : DATA, S.tab, S.q, S.sort, S.order, S.google, L.matcher(S.conds, S.google, TITLES), statusSort, resultOf) : [];
    drawConds();
    nodes = DATA && S.view === 'tree' ? L.tree(VIEW, S.google) : {};
    drawTabs();
    drawHead();
    if (!keepScroll) el.grid.scrollTop = 0;
    layout();
    drawFoot();
    // The selected address stays selected while it is in the view. A list with nothing selected picks its first row.
    var at = -1;
    if (S.sel != null) {
      for (var i = 0; i < VIEW.length; i++) { if (VIEW[i][F.PATH] === S.sel) { at = i; break; } }
    }
    if (at < 0 && S.view === 'list' && VIEW.length) at = 0;
    selRow = at < 0 ? null : VIEW[at];
    S.sel = selRow ? selRow[F.PATH] : null;
    S.selIndex = S.view === 'list' ? at : -1;
    anchor = S.selIndex;
    drawBar();
    drawDetail();
    draw();
    if (DATA) writeAddress();
  }

  function toggleFolder(prefix) {
    if (open[prefix]) delete open[prefix]; else open[prefix] = true;
    writeAddress();
    layout(); draw();
  }

  // Takes a summary from the server: every address, plus what is known about the summary as a whole.
  function use(a, keepScroll) {
    about = a.about || {};
    pageRows = about.page ? a.rows.slice() : null;
    if (paged()) {
      pageNumber = about.page ? about.page.page : 1;
      TITLES = {};
      (about.titles || []).forEach(function (pair) { TITLES[pair[0]] = String(pair[1]).toLowerCase(); });
    }
    said = about.said || [];
    ALL = L.prepare(a.rows || []);
    if (pickedN) {
      // Rows that were picked stay picked through a fresh summary, as long as their address is still in it.
      var kept = {}, n = 0;
      for (var i = 0; i < ALL.length; i++) { if (picked[ALL[i][F.PATH]]) { kept[ALL[i][F.PATH]] = true; n++; } }
      picked = kept; pickedN = n;
    }
    lines = {};
    timedNow = {};
    // The pages changed from this screen, as the server has them, unless a change is still on its way there.
    held = {};
    if (!managing) { changed = about.changed || []; noidxFrom(about.noindex); }
    byPid = {}; byPath = {};
    for (var k = 0; k < ALL.length; k++) {
      var one = ALL[k];
      // A summary made a moment before the person's last "Exclude" reached the server does not undo it.
      if (mine.hasOwnProperty(one[F.PATH])) one[F.OUT] = mine[one[F.PATH]];
      byPath[one[F.PATH]] = one; if (one[F.PID] > 0) byPid[one[F.PID]] = one;
    }
    // The plans as the server has them: with the rows of their pages, and apart for pages that are not in the
    // summary. A plan changed here a moment before this summary was made stands over what it says.
    PLANS = {}; apart = {};
    for (k = 0; k < ALL.length; k++) if (ALL[k][F.PLAN]) PLANS[pkey(ALL[k])] = { pid: ALL[k][F.PID] > 0 ? ALL[k][F.PID] : 0, path: ALL[k][F.PATH], v: [ALL[k][F.PLAN], ALL[k][F.NOTE], ALL[k][F.PDONE], ALL[k][F.WAS], ALL[k][F.GWAS]] };
    (about.plans || []).forEach(function (p) { var key = p[0] > 0 ? 'p' + p[0] : 'u' + p[1]; if (!PLANS[key]) PLANS[key] = { pid: p[0], path: p[1], v: p.slice(2) }; });
    Object.keys(minePlan).forEach(function (key) {
      if (minePlan[key]) PLANS[key] = minePlan[key]; else delete PLANS[key];
      var row = rowOf(key);
      if (row) stamp(row);
    });
    sift();
    // The live sign carries on from the moment this summary was made.
    if (about.built) live.since = Math.max(live.since, about.built);
    if (about.latest && (!live.latest || about.latest.at > live.latest.at)) live.latest = about.latest;
    live.changed = false;
    el.collect.classList.toggle('off', !about.collecting);
    root.classList.remove('esq-busy');
    applyPanels();
    drawOverview();
    drawTrend();
    show(keepScroll);
    if (S.time) drawBig();
    hello();
  }

  // Sets the excluded pages apart from the ones that count, and counts again.
  function sift() {
    // A page that is not published, or that redirects, leaves the rows in hand, and comes back if it is published
    // again or its redirect is removed (see held).
    var gone = {}, i;
    for (i = 0; i < changed.length; i++) if (changed[i][2] === 1 || changed[i][2] === 3) gone[changed[i][0]] = true;
    if (changed.length || Object.keys(held).length) {
      ALL = ALL.filter(function (r) { if (r[F.PID] > 0 && gone[r[F.PID]]) { held[r[F.PID]] = r; return false; } return true; });
      Object.keys(held).forEach(function (pid) { if (!gone[pid]) { ALL.push(held[pid]); delete held[pid]; } });
    }
    DATA = []; OUT = [];
    for (i = 0; i < ALL.length; i++) (ALL[i][F.OUT] ? OUT : DATA).push(ALL[i]);
    counts = L.counts(DATA, S.google);
    counts.out = OUT.length;
    folders = L.topFolders(DATA, 0, S.google);
    // "Changed": a noindex page keeps its own row; a page that is not published or that redirects has its address
    // and nothing else.
    CHANGED = []; MG = {};
    changed.forEach(function (c) {
      MG[c[0]] = { kind: c[2], word: c[3], to: c[4] || '' };
      CHANGED.push(c[2] === 2 && byPid[c[0]] ? byPid[c[0]] : blankRow(c[0], c[1]));
    });
    counts.mg = CHANGED.length;
    // "Planned": every page with a plan or a note, whichever tab it would otherwise be under.
    CHANGED.forEach(stamp);
    PLANNED = Object.keys(PLANS).map(function (key) {
      var p = PLANS[key];
      return L.plan(rowOf(key) || apart[key] || (apart[key] = blankRow(p.pid, p.path)), p.v);
    });
    counts.plan = PLANNED.length;
    if (about.counts) counts = about.counts;
  }

  // ---------- "Plan": what the person means to do with a page, their note on it, and the plan marked done.
  // It is a mark kept beside the page and changes nothing about the page itself.

  // The lines of the menu for these pages. Each acts on the pages it fits, and says how many when several are picked.
  function planItems(rows) {
    var n = rows.length, kinds = [1, 2, 3, 4, 5].map(function (k) { return ['pl-set-' + k, L.PLANS[k]]; });
    var planned = rows.filter(function (r) { return r[F.PLAN]; }).length, done = rows.filter(function (r) { return r[F.PDONE]; }).length;
    function pages(k) { return num(k) + (k === 1 ? ' page' : ' pages'); }
    if (n === 1) {
      var note = ['pl-note', rows[0][F.NOTE] ? 'Change note' : 'Add a note'];
      if (!planned) return [['pl', 'Plan', '', kinds.concat([note])]];
      // A plan that is marked done stays as it was on that day: the way back comes first.
      if (done) return [['pl-undone', 'Mark as not done'], note, ['pl-clear', 'Clear plan']];
      return [['pl-done', 'Mark as done'], ['pl', rows[0][F.PLAN] === 6 ? 'Plan' : 'Change plan', '', kinds], note, ['pl-clear', 'Clear plan']];
    }
    var items = [];
    if (n - done) items.push(['pl', 'Plan ' + pages(n - done), '', kinds]);
    if (planned - done) items.push(['pl-done', 'Mark ' + pages(planned - done) + ' as done']);
    if (done) items.push(['pl-undone', 'Mark ' + pages(done) + ' as not done']);
    if (planned) items.push(['pl-clear', 'Clear plan from ' + pages(planned)]);
    return items;
  }
  // A line of the menu was chosen: the pages it fits, and what it does to them.
  function planAsk(what, rows, at) {
    if (what === 'note') { noteBox(rows[0], at); return; }
    if (what.slice(0, 4) === 'set-') setPlan('set', rows.filter(function (r) { return !r[F.PDONE]; }), Number(what.slice(4)), at);
    else if (what === 'done') {
      var todo = rows.filter(function (r) { return r[F.PLAN] && !r[F.PDONE]; });
      var need = todo.filter(function (r) {
        var saved = about.results && about.results[pkey(r)];
        return (r[F.PLAN] === 2 || r[F.PLAN] === 3) && !goesOn(r) && !(saved && saved.targetId);
      });
      if (need.length) pickTarget(todo, at, function (id) { setPlan('done', todo, id, at); });
      else setPlan('done', todo, null, at);
    }
    else if (what === 'undone') setPlan('undone', rows.filter(function (r) { return r[F.PDONE]; }), null, at);
    else if (what === 'clear') setPlan('clear', rows.filter(function (r) { return r[F.PLAN]; }), null, at);
  }
  // The note of one page: a line of the person's own words. Saved empty, the note is gone.
  function noteBox(r, at) {
    var has = r[F.NOTE] || '', title = has ? 'Change note' : 'Add a note';
    var veil = overlay('esq-sure esq-note', '<h2>' + title + '</h2><p class="at">' + esc(r[F.PATH]) + '</p>' +
      '<label class="esq-find"><input type="text" aria-label="Note" maxlength="190" autocomplete="off"></label>' +
      '<footer><button type="button" data-shut="1">Cancel</button><button type="button" class="go">Save</button></footer>', title);
    var box = veil.querySelector('input');
    box.value = has;
    function save() {
      var text = box.value.replace(/\s+/g, ' ').trim();
      veil.shut();
      if (text !== has) setPlan('note', [r], text, at);
    }
    veil.querySelector('.go').addEventListener('click', save);
    box.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); save(); } });
    box.focus(); box.select();
  }
  // Does it. The screen follows at once; the server is told behind it, 2,000 pages a call, one change after the
  // other in the order they were made. what: 'set' (value is the plan), 'note' (value is the note), 'done',
  // 'undone', 'clear'.
  var planLine = Promise.resolve(), planSends = 0, reloadPlans = false;
  function setPlan(what, rows, value, at) {
    if (!rows.length) return;
    var today = Number(utcToday().replace(/-/g, '')), keys = rows.map(pkey), before = keys.map(function (key) { return PLANS[key] || null; });
    function put(key, r, now) {
      if (now) PLANS[key] = now; else delete PLANS[key];
      stamp(r);
      var twin = rowOf(key);
      if (twin && twin !== r) stamp(twin);
    }
    rows.forEach(function (r, i) {
      var v = before[i] ? before[i].v.slice() : [6, null, null, null, null];
      if (what === 'set') v[0] = value;
      else if (what === 'note') v[1] = value || null;
      else if (what === 'done') { v[2] = today; v[3] = r[F.SCORE]; v[4] = r[F.GSCORE]; }
      else if (what === 'undone') { v[2] = null; v[3] = null; v[4] = null; }
      // A page left with neither a plan nor a note has none.
      var now = what === 'clear' || (v[0] === 6 && !v[1]) ? null : { pid: r[F.PID] > 0 ? r[F.PID] : 0, path: r[F.PATH], v: v };
      minePlan[keys[i]] = now;
      put(keys[i], r, now);
    });
    // Under "Planned", the row that takes the place of the open one when it leaves becomes the open row.
    if (S.tab === 'plan' && selRow && !PLANS[pkey(selRow)]) {
      var from = Math.max(0, VIEW.indexOf(selRow)), next = null, i;
      for (i = from; i < VIEW.length && !next; i++) if (PLANS[pkey(VIEW[i])]) next = VIEW[i];
      for (i = from - 1; i >= 0 && !next; i--) if (PLANS[pkey(VIEW[i])]) next = VIEW[i];
      S.sel = next ? next[F.PATH] : null;
    }
    function redraw() { unpick(); sift(); show(true); }
    redraw();
    var items = rows.map(function (r) { return [r[F.PID] > 0 ? r[F.PID] : 0, r[F.PATH]]; }), sent = 0;
    function send() {
      var part = items.slice(sent, sent + 2000);
      sent += part.length;
      return api('plan', { what: what, items: JSON.stringify(part), value: value }).then(function (a) {
        if (!a || !a.ok || a.n !== part.length) throw new Error('refused');
        return sent < items.length ? send() : null;
      });
    }
    planSends++;
    if (what === 'done' || what === 'undone' || (what === 'set' || what === 'clear') && keys.some(function (key) {
      return about.results && about.results[key] && about.results[key].targetId;
    })) reloadPlans = true;
    planLine = planLine.then(send).then(function () {
      planSends--;
      if (!planSends) {
        minePlan = {};
        // A completed plan can carry a baseline from a page that has left the summary.
        // Ordinary planning need not reload the entire URL list.
        if (paged() || reloadPlans) { reloadPlans = false; fetchData(); }
      }
    }, function () {
      // The server did not take it: the screen goes back to what the server has.
      planSends--;
      rows.forEach(function (r, i) { delete minePlan[keys[i]]; put(keys[i], r, before[i]); });
      if (!planSends) minePlan = {};
      flash('Not changed', at.x, at.y);
      redraw();
      fetchData();
    });
  }
  function blankRow(pid, path) {
    var r = [];
    for (var k = 0; k <= F.DIR; k++) r[k] = null;
    r[F.PATH] = path; r[F.PID] = pid; r[F.CLS] = 0; r[F.GCLS] = 0; r[F.WHY] = 0; r[F.GWHY] = 0; r[F.OUT] = 0;
    r[F.RANK] = 1e9 + pid; r[F.DIR] = L.dir(path);
    return r;
  }

  // ---------- "Manage page": set to draft, noindex, redirect to another page, and the way back from each.
  // Each stands on its own: a redirect leaves the page as it is in WordPress, and only "Remove redirect" ends it.

  function isOff(r) { var m = MG[r[F.PID]]; return !!m && m.kind === 1; }
  // Leads to another page: a draft that redirects, or a published page that does.
  function goesOn(r) { var m = MG[r[F.PID]]; return !!m && !!m.to; }
  // Published, and its address leads to another page.
  function isMoved(r) { var m = MG[r[F.PID]]; return !!m && m.kind === 3; }
  function isNoindex(r) { var m = MG[r[F.PID]]; return m ? m.kind === 2 : !!NOIDX[r[F.PID]]; }
  // The lines of the menu for these pages. Each line acts on the pages it fits, and says how many when several are picked.
  function manageItems(rows) {
    // live: published pages that people reach (a published page that redirects is neither set to draft nor
    // given noindex from here: its redirect is removed first).
    var n = rows.length, off = rows.filter(isOff).length, moved = rows.filter(isMoved).length, live = n - off - moved,
      noidx = rows.filter(isNoindex).length, on = rows.filter(goesOn).length;
    function pages(k) { return num(k) + (k === 1 ? ' page' : ' pages'); }
    if (!n) return [];
    if (n === 1) {
      var undo = on ? [['mg-unredirect', 'Remove redirect']] : [];
      return off ? [['mg-publish', 'Publish again']].concat(undo, [['mg-redirect', 'Redirect to another page']]) :
        moved ? undo.concat([['mg-redirect', 'Redirect to another page']]) :
        [['mg-draft', 'Set to draft'], noidx ? ['mg-index', 'Remove noindex'] : ['mg-noindex', 'Add noindex'], ['mg-redirect', 'Redirect to another page']];
    }
    var items = [];
    if (off) items.push(['mg-publish', 'Publish ' + pages(off) + ' again']);
    if (live) items.push(['mg-draft', 'Set ' + pages(live) + ' to draft']);
    if (live - noidx) items.push(['mg-noindex', 'Add noindex to ' + pages(live - noidx)]);
    if (noidx) items.push(['mg-index', 'Remove noindex from ' + pages(noidx)]);
    if (on) items.push(['mg-unredirect', 'Remove redirect from ' + pages(on)]);
    items.push(['mg-redirect', 'Redirect ' + pages(n) + ' to another page']);
    return items;
  }
  // Google's clicks for these pages, in the words URL details uses, where Search Console gave any.
  function clicksBox(rows) {
    var recent = null, year = null;
    if (!linked()) return '';
    rows.forEach(function (r) { if (r[F.RC] != null) recent = (recent || 0) + r[F.RC]; if (r[F.YC] != null) year = (year || 0) + r[F.YC]; });
    if (recent == null && year == null) return '';
    return '<div class="has">' + (recent != null ? '<p><span>Clicks, last 3 months</span><b>' + num(recent) + '</b></p>' : '') +
      (year != null ? '<p><span>Clicks, last 12 months</span><b>' + num(year) + '</b></p>' : '') + '</div>';
  }
  // A line of the menu was chosen. Taking a page offline or out of Google asks first; the way back does not.
  function manageAsk(act, rows, at) {
    var set = act === 'publish' ? rows.filter(isOff) : act === 'draft' ? rows.filter(function (r) { return !isOff(r) && !isMoved(r); }) :
      act === 'noindex' ? rows.filter(function (r) { return !MG[r[F.PID]] && !NOIDX[r[F.PID]]; }) : act === 'index' ? rows.filter(isNoindex) :
      act === 'unredirect' ? rows.filter(goesOn) : rows;
    if (!set.length) return;
    if (act === 'publish' || act === 'index' || act === 'unredirect') { manage(act, set, 0, at); return; }
    if (act === 'redirect') { pickTarget(set, at); return; }
    var n = set.length, one = n === 1, draft = act === 'draft';
    var title = draft ? (one ? 'Set this page to draft?' : 'Set ' + num(n) + ' pages to draft?') : (one ? 'Add noindex to this page?' : 'Add noindex to ' + num(n) + ' pages?');
    var veil = overlay('esq-sure', '<h2>' + title + '</h2>' + (one ? '<p class="at">' + esc(set[0][F.PATH]) + '</p>' : '') + clicksBox(set) +
      '<p class="what">' + (draft ?
        (one ? 'This address will answer “page not found”. You can publish the page again from the same menu.' : 'These addresses will answer “page not found”. You can publish the pages again from the same menu.') :
        (one ? 'The page stays online. Google is asked to leave it out of its results. You can remove noindex from the same menu.' : 'The pages stay online. Google is asked to leave them out of its results. You can remove noindex from the same menu.')) + '</p>' +
      '<footer><button type="button" data-shut="1">Cancel</button><button type="button" class="go">' + (draft ? 'Set to draft' : 'Add noindex') + '</button></footer>', title);
    veil.querySelector('.go').addEventListener('click', function () { veil.shut(); manage(act, set, 0, at); });
    veil.querySelector('[data-shut]').focus();
  }
  // "Redirect to another page": the page it leads to is picked from the published pages in hand, most visited
  // first, by a search of their addresses (and their titles once those are here). Nothing is asked of the server.
  function pickTarget(set, at, complete) {
    var n = set.length, one = n === 1, from = {}, chosen = 0;
    set.forEach(function (r) { from[r[F.PID]] = true; });
    var pool = ALL.filter(function (r) { return r[F.PID] > 0 && !from[r[F.PID]]; }).sort(function (a, b) { return (b[F.VISITS] || 0) - (a[F.VISITS] || 0) || a[F.RANK] - b[F.RANK]; });
    var title = complete ? 'Compare with destination' : one ? 'Redirect to another page' : 'Redirect ' + num(n) + ' pages to another page';
    var veil = overlay('esq-sure esq-goto', '<h2>' + title + '</h2>' + (one ? '<p class="at">' + esc(set[0][F.PATH]) + '</p>' : '') +
      '<label class="esq-find">' + icon(I.search, 15, '#757e93') + '<input type="search" aria-label="Search URLs" placeholder="Search URLs" spellcheck="false" autocomplete="off"></label>' +
      '<div class="list" role="listbox" aria-label="Pages"></div>' +
      '<p class="what">' + (complete ? 'Choose the destination for this comparison. This does not redirect any page.' : one ? 'Its address leads to the page you pick.' : 'Their addresses lead to the page you pick.') + '</p>' +
      '<footer><button type="button" data-shut="1">Cancel</button><button type="button" class="go" disabled>' + (complete ? 'Mark as done' : 'Redirect') + '</button></footer>', title);
    var box = veil.querySelector('input'), list = veil.querySelector('.list'), go = veil.querySelector('.go');
    var targetSearch = 0;
    function fill(received) {
      if (paged() && !received) {
        var ticket = ++targetSearch;
        list.innerHTML = '';
        setTimeout(function () {
          if (ticket !== targetSearch || !veil.isConnected) return;
          api('page', {query: JSON.stringify({ tab: 'target', omit: Object.keys(from), q: box.value.trim() })}).then(function (a) {
            if (ticket !== targetSearch || !veil.isConnected) return;
            pool = (a.matches || []).map(function (pair) {
              var r = []; r[F.PID] = Number(pair[0]); r[F.PATH] = pair[1]; return r;
            }).filter(function (r) { return !from[r[F.PID]]; });
            fill(true);
          });
        }, 180);
        return;
      }
      var q = box.value.trim().toLowerCase(), html = '', shown = 0;
      for (var i = 0; i < pool.length && shown < 6; i++) {
        var r = pool[i];
        if (!received && q && r[F.PATH].toLowerCase().indexOf(q) < 0 && !(TITLES && String(TITLES[r[F.PID]] || '').indexOf(q) >= 0)) continue;
        html += '<button type="button" role="option" class="' + (chosen === r[F.PID] ? 'on' : '') + '" aria-selected="' + (chosen === r[F.PID]) + '" data-to="' + r[F.PID] + '" title="' + esc(r[F.PATH]) + '">' + esc(r[F.PATH]) + '</button>';
        shown++;
      }
      list.innerHTML = html;
    }
    box.addEventListener('input', function () { chosen = 0; go.disabled = true; fill(); });
    box.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var first = list.querySelector('button');
      if (first) first.click();
    });
    list.addEventListener('click', function (e) {
      var t = e.target.closest('button');
      if (!t) return;
      chosen = Number(t.getAttribute('data-to')); go.disabled = false; fill(paged());
    });
    go.addEventListener('click', function () { if (chosen) { veil.shut(); if (complete) complete(chosen); else manage('redirect', set, chosen, at); } });
    loadTitles(function () { if (veil.isConnected) fill(); });
    fill();
    box.focus();
  }
  // Does it. The screen follows at once; the server is told behind it, 50 pages a call, and has the last word:
  // its answer is the list of changed pages as they now stand, so a page it would not change goes back.
  function manage(act, rows, to, at) {
    var ids = rows.map(function (r) { return r[F.PID]; }), before = changed, beforeNoidx = NOIDX, target = to ? byPid[to] : null, mineNow = {}, was = {}, i;
    ids.forEach(function (id) { mineNow[id] = true; });
    if (act === 'index') noidxFrom(Object.keys(NOIDX).filter(function (id) { return !mineNow[id]; }));
    // The row that takes the place of the first one leaving the view becomes the open row.
    if (S.tab === 'mg' ? (act === 'index' || (act === 'publish' || act === 'unredirect') && !rows.some(act === 'publish' ? goesOn : isOff)) : (act === 'draft' || act === 'redirect')) {
      var leaving = {}, next = null, from = Math.max(0, VIEW.indexOf(rows[0]));
      rows.forEach(function (r) { leaving[r[F.PATH]] = true; });
      for (i = from; i < VIEW.length && !next; i++) if (!leaving[VIEW[i][F.PATH]]) next = VIEW[i];
      for (i = from - 1; i >= 0 && !next; i--) if (!leaving[VIEW[i][F.PATH]]) next = VIEW[i];
      S.sel = next ? next[F.PATH] : null;
    }
    changed.forEach(function (c) { if (mineNow[c[0]]) was[c[0]] = c; });
    changed = changed.filter(function (c) { return !mineNow[c[0]]; });
    // What each page is now: a redirect leaves a draft a draft and a published page published, publishing a page
    // or setting it to draft leaves its redirect, and removing a redirect leaves the rest.
    rows.forEach(function (r) {
      var id = r[F.PID], w = was[id] || null, off = !!w && w[2] === 1, path = w ? w[1] : r[F.PATH], to = w ? w[4] || '' : '';
      if (act === 'noindex') changed.push([id, path, 2, 'Noindex', '']);
      else if (act === 'draft') changed.push([id, path, 1, 'Draft', to]);
      else if (act === 'redirect') changed.push([id, path, off ? 1 : 3, off ? w[3] : '', target ? target[F.PATH] : to]);
      else if (act === 'unredirect' && off) changed.push([id, path, 1, w[3], '']);
      else if (act === 'publish' && to) changed.push([id, path, 3, '', to]);
    });
    function redraw() { unpick(); sift(); drawOverview(); show(true); if (S.time) drawBig(); }
    redraw();
    var sent = 0, refused = 0, last = null, lastNoidx = null;
    managing++;
    (function send() {
      var part = ids.slice(sent, sent + 50);
      sent += part.length;
      return api('manage', { act: act, ids: JSON.stringify(part), to: to || null }).then(function (a) {
        if (!a || !a.ok) throw new Error('refused');
        refused += a.refused || 0; last = a.changed; lastNoidx = a.noindex;
        return sent < ids.length ? send() : null;
      });
    })().then(function () {
      managing--;
      if (!managing && last) { changed = last; if (lastNoidx) noidxFrom(lastNoidx); }
      if (refused) flash(ids.length === 1 ? 'Not changed' : num(refused) + ' not changed', at.x, at.y);
      redraw();
      // A page published again, or one that no longer redirects, is back in the summary at its next build: one is
      // asked for now.
      if (paged() || act === 'publish' || act === 'unredirect' || act === 'index' || act === 'noindex') build(null, true);
    }, function () {
      // The server did not take it: the screen goes back to what the server has.
      managing--;
      changed = before; NOIDX = beforeNoidx;
      flash('Not changed', at.x, at.y);
      redraw();
      fetchData();
    });
  }

  // Excludes pages from every count and score, or includes them again. The screen follows at once; the server is
  // told behind it, 2,000 pages a call, and then reads the whole site's days again without them (or with them).
  var outSends = 0, outTimer = 0;
  function setOut(rows, on) {
    if (!rows.length) return;
    // The row that takes the place of the first one leaving becomes the open row.
    var leaving = {}, next = null, from = Math.max(0, VIEW.indexOf(rows[0]));
    rows.forEach(function (r) { leaving[r[F.PATH]] = true; });
    for (var i = from; i < VIEW.length && !next; i++) if (!leaving[VIEW[i][F.PATH]]) next = VIEW[i];
    for (i = from - 1; i >= 0 && !next; i--) if (!leaving[VIEW[i][F.PATH]]) next = VIEW[i];
    function mark(value) { rows.forEach(function (r) { r[F.OUT] = value; mine[r[F.PATH]] = value; }); }
    function redraw() { unpick(); sift(); drawOverview(); show(true); if (S.time) drawBig(); }
    mark(on ? 1 : 0);
    S.sel = next ? next[F.PATH] : null;
    redraw();
    var items = rows.map(function (r) { return [r[F.PID] > 0 ? r[F.PID] : 0, r[F.PATH]]; }), at = 0;
    outSends++;
    (function send() {
      var part = items.slice(at, at + 2000);
      at += part.length;
      return api('exclude', { items: JSON.stringify(part), on: on ? 1 : 0 }).then(function (a) {
        if (!a || !a.ok) throw new Error('refused');
        return at < items.length ? send() : null;
      });
    })().then(function () {
      outSends--;
      if (paged() && !outSends) fetchData();
      // The site's own figures (User Experience, the graph over time) follow once the server has read its days again.
      clearTimeout(outTimer);
      outTimer = setTimeout(function () { if (!outSends) build(null, false); }, 1200);
    }, function () {
      // The server did not take it: the screen goes back to what the server has.
      outSends--;
      mark(on ? 0 : 1);
      rows.forEach(function (r) { delete mine[r[F.PATH]]; });
      redraw();
    });
  }

  var fetches = 0;
  function fetchData(keep) {
    var mine = ++fetches, remote = paged(), requested = remote ? queryKey() : '';
    var params = pageQuery();
    params.page = pageNumber;
    pendingKey = requested;
    pageProblem = false;
    if (remote) root.classList.add('esq-loading-page');
    return api(remote ? 'page' : 'data', remote ? {query: JSON.stringify(params)} : {}).then(function (a) {
      if (mine !== fetches) return;
      if (remote && queryKey() !== requested) { pageNumber = 1; return fetchData(false); }
      if (!a || !a.rows || !a.about) throw new Error('URL list unavailable');
      pendingKey = '';
      pageKey = requested;
      root.classList.remove('esq-loading-page');
      use(a, keep !== false);
    }).catch(function () {
      if (mine !== fetches) return;
      pendingKey = '';
      pageProblem = true;
      root.classList.remove('esq-loading-page', 'esq-busy');
      drawFoot();
    });
  }

  // ---------- the right-hand side

  // A card's heading. Pressing it folds the card away or brings it back.
  function cardHead(key, title) {
    return '<h2><button type="button" class="esq-chead" data-card="' + key + '" aria-expanded="' + !isShut(key) + '">' + title + icon(I.down, 14, '#757e93', 2.4) + '</button></h2>';
  }

  function drawOverview() {
    drawScore();
    if (!counts) return;
    function row(tab, label, n, of) {
      return '<button type="button" class="esq-orow' + (onTab(tab) ? ' on' : '') + '" data-tab="' + tab + '"' + (onTab(tab) ? ' aria-current="true"' : '') + '><span>' + label + '</span><span>' + num(n) + '</span><span>' + share(n, of) + '</span></button>';
    }
    // The summary and nothing else: one row per level, then good beside low quality.
    el.over.innerHTML = cardHead('over', 'Overview') + '<div class="esq-cbody"><div class="esq-orow cols"><span></span><span>URLs</span><span>% of total</span></div>' +
      row('all', 'All URLs', counts.all, counts.all) + row('low', 'Low quality', counts.low, counts.all) + row('fair', 'Fair', counts.fair, counts.all) + row('good', 'Good', counts.good, counts.all) + (linked() ? row('dor', L.QUALITY[4], counts.dor, counts.all) : '') + row('nev', 'Not enough visits', counts.nev, counts.all) + (tally('out') ? row('out', 'Excluded', tally('out'), 0) : '') + ratio() + '</div>';

    // One thin bar per reason; the longest reason fills the width. On the "Not indexed" tab the bars are Google's
    // own words for those pages instead.
    var bars = reasons().map(function (k) { return [REASON[k], counts['r' + k], REASON_COLOR[k]]; }), title = 'Quality Alerts';
    if (S.tab === 'r5' && DATA) {
      var by = {}, shades = ['#7c6ad6', '#9f8fe0', '#bdb2ea', '#d6cff2'];
      if (about.counts) Object.keys(counts.coverage).forEach(function (k) {
        var w = said[k] || REASON[5]; by[w] = (by[w] || 0) + counts.coverage[k];
      });
      else DATA.forEach(function (r) { if (r[P.WHY] === 5) { var w = whyText(r); by[w] = (by[w] || 0) + 1; } });
      bars = Object.keys(by).sort(function (a, b) { return by[b] - by[a] || (a < b ? -1 : 1); }).slice(0, 6).map(function (w, i) { return [esc(w), by[w], shades[Math.min(i, 3)]]; });
      title = 'Not indexed, in Google’s words';
    }
    var most = Math.max.apply(null, bars.map(function (b) { return b[1]; }).concat([1]));
    el.why.innerHTML = cardHead('why', title) + '<div class="esq-cbody">' + bars.map(function (b) {
      return '<div class="esq-rb"><header><span title="' + b[0] + '">' + b[0] + '</span><b>' + num(b[1]) + '</b></header><div><i style="width:' + (100 * b[1] / most) + '%;background:' + b[2] + '"></i></div></div>';
    }).join('') + '</div>';
  }

  // Good pages beside low quality ones, as a ratio brought down to "1 : n" or "n : 1", and as two lengths of one bar.
  function ratio() {
    var good = counts.good, low = counts.low, least = Math.min(good, low);
    if (!good && !low) return '';
    function part(n) { return least > 0 ? (Math.round(10 * n / least) / 10).toLocaleString('en-US') : num(n); }
    return '<div class="esq-ratio"><header><span>Good to low quality</span><b>' + part(good) + ' : ' + part(low) + '</b></header>' +
      '<div role="img" aria-label="' + num(good) + ' good, ' + num(low) + ' low quality">' + (good ? '<i style="flex:' + good + ' 1 0;background:' + QCOLOR[3] + '"></i>' : '') + (low ? '<i style="flex:' + low + ' 1 0;background:' + QCOLOR[1] + '"></i>' : '') + '</div></div>';
  }

  // A card is folded when the person folded it. "Whole site over time" starts folded: the big graph, one press
  // away on the score's card, shows the same and more.
  function isShut(key) {
    if (UI.shut.hasOwnProperty(key)) return !!UI.shut[key];
    return key === 'trend';
  }

  // ---------- the site's score: one circle for the whole site

  // The whole site's figures for the visits being shown; null while nothing has been measured.
  function siteNow() { var both = about.site; return both ? (S.google ? both.google : both.all) : null; }
  // Its score, once enough visits were timed in the chosen days to stand behind one.
  function siteScore(s, which) {
    var f = s ? s[which || 'now'] : null;
    return f && f[6] >= (about.site_min || 30) ? f[4] : null;
  }
  // One ring, starting at twelve o'clock and running clockwise. Without a score yet it shows how far the gathering is.
  function ring(score, part, label) {
    var R = 48, round = 2 * Math.PI * R, lv = levelOf(score);
    return '<svg width="72" height="72" viewBox="0 0 120 120" role="img" aria-label="' + (score != null ? label + ' ' + score + ' out of 100' : label + ': gathering visitor data') + '">' +
      '<circle cx="60" cy="60" r="' + R + '" fill="none" stroke="#eef0f5" stroke-width="16"></circle>' +
      (part > 0 ? '<circle cx="60" cy="60" r="' + R + '" fill="none" stroke="' + (score != null ? QCOLOR[lv] : '#c3cad8') + '" stroke-width="16" stroke-linecap="round" stroke-dasharray="' + (round * Math.max(part, .001)).toFixed(1) + ' ' + round.toFixed(1) + '" transform="rotate(-90 60 60)"></circle>' : '') +
      (score != null ? '<text x="60" y="61" text-anchor="middle" dominant-baseline="central">' + score + '</text>' : '') + '</svg>';
  }
  function gathering(n, need) { return '<b class="gather">Gathering visitor data</b><span>' + num(n) + '/' + need + '</span>'; }
  // The pages behind the site score as one thin bar: good, fair, low quality, each as wide as its share.
  function pagesBar(c) {
    var parts = [['Good', c.good, 3], ['Fair', c.fair, 2], ['Low quality', c.low, 1]].filter(function (p) { return p[1] > 0; });
    return '<div class="esq-pbar" role="img" aria-label="' + parts.map(function (p) { return p[0] + ' ' + num(p[1]); }).join(', ') + '">' +
      parts.map(function (p) { return '<i style="flex:' + p[1] + ';background:' + QCOLOR[p[2]] + '" title="' + p[0] + ' ' + num(p[1]) + '"></i>'; }).join('') + '</div>';
  }
  // The way to the big graph: User Experience over time as one small line in the colour of its level, as wide as
  // the words above it. The line gets at least 20 points of height to move in, so a point up or down stays small.
  // With fewer than two steps that have a score there is no line to draw yet, and the words lead there instead.
  function scoreSpark(s, ux, w) {
    var vals = s.s, n = vals.length, lo = Infinity, hi = -Infinity, last = -1, scored = 0, h = 26, col = QCOLOR[levelOf(ux)] || '#c3cad8';
    for (var i = 0; i < n; i++) if (vals[i] != null) { scored++; last = i; if (vals[i] < lo) lo = vals[i]; if (vals[i] > hi) hi = vals[i]; }
    if (scored < 2) return '<button type="button" class="esq-link" data-go="time">Over time' + icon(I.arrow, 14, 'currentColor', 2.4) + '</button>';
    var mid = (lo + hi) / 2, half = Math.max(10, (hi - lo) / 2 * 1.2);
    lo = mid - half; hi = mid + half;
    function x(k) { return 1.5 + (w - 7) * k / (n - 1); }
    function y(v) { return h - 4 - (v - lo) / (hi - lo) * (h - 9); }
    return '<button type="button" class="esq-link spark" data-go="time" aria-label="User Experience over time">' +
      '<svg width="' + w + '" height="' + h + '" aria-hidden="true">' +
      strokes(runs(vals, x, y), h, 'stroke="' + col + '" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"', 'fill="' + col + '" opacity=".14"') +
      '<circle cx="' + x(last).toFixed(1) + '" cy="' + y(vals[last]).toFixed(1) + '" r="3.5" fill="' + col + '" stroke="#fff" stroke-width="1.5"></circle></svg></button>';
  }
  // Two scores, one on top of the other: a ring, its name, its level, and one small picture in place of words. The
  // site score reads the pages (how many are good, fair and low quality); User Experience reads the visits.
  function drawScore() {
    if (!DATA || !counts) { el.score.innerHTML = ''; return; }
    var site = L.siteScore(counts), pages = L.SITE_PAGES;
    var s = siteNow(), n = s ? s.now[6] || 0 : 0, need = about.site_min || 30, ux = siteScore(s);
    var w = Math.max(80, el.score.clientWidth - 32 - 72 - 16);
    el.score.innerHTML = '<div class="esq-two">' +
      '<div class="esq-sc">' + ring(site, site != null ? site / 100 : Math.min(1, counts.scored / pages), 'Site score') + '<div><h2>Site score</h2>' +
        (site != null ? '<b class="lv l' + levelOf(site) + '">' + LEVEL[levelOf(site)] + '</b>' + pagesBar(counts) + '<span class="esq-coverage"' + tipOf(num(counts.scored) + ' measured, ' + num(counts.low + counts.good + counts.fair - counts.scored) + ' assessed by length or indexing') + '>' + num(counts.good + counts.fair + counts.low) + ' of ' + num(counts.all) + ' pages</span>' : gathering(counts.scored, pages)) + '</div></div>' +
      '<div class="esq-sc">' + ring(ux, ux != null ? ux / 100 : Math.min(1, n / need), 'User Experience') + '<div><h2>User Experience</h2>' +
        (ux != null ? '<b class="lv l' + levelOf(ux) + '">' + LEVEL[levelOf(ux)] + '</b>' : gathering(n, need)) +
        (s ? scoreSpark(s, ux, w) : '') + '</div></div>' +
      '</div><button type="button" class="esq-link how" data-how="1" aria-haspopup="dialog">How is this worked out?</button>';
  }

  // ---------- timelines: the whole site in the right-hand column, one address in the bottom pane

  function say(kind, v) { return v == null ? '' : kind === 'v' ? num(v) : kind === 't' ? clock(v) : kind === 's' ? String(v) : v + '%'; }

  // The days a step of a timeline covers, as words.
  function stepDays(s, i) {
    var from = dayAfter(s.start, i * s.step);
    return s.step === 1 ? shortDay(from) : shortDay(from) + ' to ' + shortDay(dayAfter(from, s.step - 1));
  }

  // Where the chosen days sit in a timeline, as two shares of its width. Null when they are all there is to see.
  function shadeOf(s) {
    var c = chosenDays(), n = s.v.length;
    var a = Math.max(0, (dayNumber(c[0]) - dayNumber(s.start)) / s.step), b = Math.min(n, (dayNumber(c[1]) + 1 - dayNumber(s.start)) / s.step);
    return b <= a || (a <= 0 && b >= n) ? null : [a / n, b / n];
  }

  // What a timeline covers, as one line.
  function timeNote(s) {
    var by = s.step === 1 ? 'day' : 'week', days = measuredDays();
    var text = S.google ? 'Google visits only, by ' + by : 'By ' + by;
    if (!S.range && days && days < S.period) return text + '. ' + soFar(days);
    return text + ' since ' + shortDay(about.first && about.first > s.start ? about.first : s.start);
  }

  // One chart: bars for visits, a line for the others. A step without a figure leaves a gap in the line.
  function plot(s, kind, w, h, name) {
    var vals = s[kind], n = vals.length, step = w / n, i, lo = Infinity, hi = -Infinity, any = false;
    for (i = 0; i < n; i++) { if (vals[i] != null) { any = true; if (vals[i] < lo) lo = vals[i]; if (vals[i] > hi) hi = vals[i]; } }
    if (kind !== 'v' && !any) return '<div class="esq-empty" style="height:' + h + 'px">Not enough visits</div>';
    if (kind === 'v') { lo = 0; hi = Math.max(1, hi) * 1.12; }
    else { var room = (hi - lo) * 0.3 || Math.max(1, hi * 0.1); lo -= room; hi += room; }
    function x(k) { return step * (k + 0.5); }
    function y(v) { return h - 4 - (v - lo) / (hi - lo) * (h - 10); }
    var shade = shadeOf(s), marks = '', hits = '';
    if (kind === 'v') {
      var d = '', bw = Math.max(1, step * 0.64);
      for (i = 0; i < n; i++) if (vals[i] > 0) d += 'M' + (x(i) - bw / 2).toFixed(1) + ' ' + h + 'V' + y(vals[i]).toFixed(1) + 'h' + bw.toFixed(1) + 'V' + h + 'z';
      marks = '<path class="br" d="' + d + '"></path>';
    } else {
      var line = '', last = -1;
      for (i = 0; i < n; i++) {
        if (vals[i] == null) continue;
        var alone = (i === 0 || vals[i - 1] == null) && (i === n - 1 || vals[i + 1] == null);
        if (alone) marks += '<circle class="dot" cx="' + x(i).toFixed(1) + '" cy="' + y(vals[i]).toFixed(1) + '" r="2.5"></circle>';
        else line += (i > 0 && vals[i - 1] != null ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(vals[i]).toFixed(1);
        last = i;
      }
      marks = '<path class="ln" d="' + line + '"></path>' + marks +
        (last >= 0 ? '<circle class="dot" cx="' + x(last).toFixed(1) + '" cy="' + y(vals[last]).toFixed(1) + '" r="3.2"></circle>' : '');
    }
    var edits = {};
    (s.edits || []).forEach(function (day) {
      var delta = dayNumber(day) - dayNumber(s.start), at = Math.floor(delta / s.step);
      if (at < 0 || at >= n) return;
      edits[at] = (edits[at] || '') + ' · Updated ' + shortDay(day);
      marks += '<path stroke="#8159d4" stroke-width="1.5" stroke-dasharray="3 2" d="M' +
        (step * (delta + 0.5) / s.step).toFixed(1) + ' 0V' + h + '"></path>';
    });
    // Resting on a step names its days and its figure.
    for (i = 0; i < n; i++) {
      hits += '<rect class="hit" x="' + (step * i).toFixed(1) + '" y="0" width="' + step.toFixed(1) + '" height="' + h + '"><title>' + stepDays(s, i) + ': ' +
        (vals[i] == null ? 'Not enough visits' : say(kind, vals[i]) + (kind === 'v' ? '' : ', ' + num(s.v[i]) + ' visits')) + (edits[i] || '') + '</title></rect>';
    }
    return '<svg class="esq-plot" width="' + w + '" height="' + h + '" role="img" aria-label="' + esc(name + ' by ' + (s.step === 1 ? 'day' : 'week')) + '">' +
      (shade ? '<rect class="shade" x="' + (w * shade[0]).toFixed(1) + '" y="0" width="' + (w * (shade[1] - shade[0])).toFixed(1) + '" height="' + h + '"></rect>' : '') + marks + hits + '</svg>';
  }

  // A chart's heading: its name, the figure for the chosen period and, where the period before it was measured
  // in full, what the figure was then. Green is better, red is worse; for quick exits fewer is better.
  function chartHead(s, c) {
    var name = chartName(c);
    if (!s) return '<header><span>' + name + '</span></header>';
    var now = s.now[c[1]], was = s.was ? s.was[c[1]] : null;
    return '<header><span>' + name + '</span><b>' + say(c[0], now) + '</b>' + wasChip(c[0], now, was) + '</header>';
  }
  // "was 28%" with an arrow, beside a figure of the chosen days: what it was in the days just before them.
  function wasChip(kind, now, was) {
    if (now == null || was == null) return '';
    var a = say(kind, now), b = say(kind, was), up = now > was;
    return a === b ? (now ? '<i class="esq-was same">same</i>' : '')
      : '<i class="esq-was ' + ((kind === 'q' ? !up : up) ? 'good' : 'bad') + '"><svg width="8" height="8" viewBox="0 0 8 8" aria-hidden="true"><path d="' + (up ? 'M4 1l3.5 6h-7z' : 'M4 7l3.5-6h-7z') + '"></path></svg>was ' + b + '</i>';
  }
  function chartName(c) { return c[2] || (S.google ? 'Google visits' : 'Human visits'); }
  function axis(s) { return '<div class="esq-ax"><span>' + shortDay(s.start) + '</span><span>' + shortDay(dayAfter(s.start, s.v.length * s.step - 1)) + '</span></div>'; }

  function drawTrend() {
    var both = about.site, s = both ? (S.google ? both.google : both.all) : null;
    el.trend.style.display = s ? '' : 'none';
    if (!s) return;
    var w = el.trend.clientWidth - 32, body = '';
    if (!isShut('trend') && w > 60) {
      body = '<small>' + timeNote(s) + '</small>' + CHARTS.slice(1).map(function (c) {
        return '<div class="esq-tr">' + chartHead(s, c) + plot(s, c[0], w, 30, chartName(c)) + '</div>';
      }).join('') + axis(s);
    }
    el.trend.innerHTML = cardHead('trend', 'Whole site over time') + '<div class="esq-cbody">' + body + '</div>';
  }

  // Fetches one address over time: through the light entrance when the host allows it, else through the dashboard.
  function askLine(r) {
    var path = r[F.PATH];
    if (asking[path]) return;
    asking[path] = true;
    var params = { pid: r[F.PID], path: path, period: spanKey() }, period = spanKey(), mine = fetches;
    function take(a) {
      delete asking[path];
      // An answer for a period or a summary that has since been replaced is dropped.
      if (period !== spanKey() || mine !== fetches) return;
      lines[path] = a && a.all ? a : false;
      if (S.sel === path && S.dtab === 1) drawDetail();
    }
    function slow() { return api('timeline', params).then(take, function () { delete asking[path]; }); }
    if (!cfg.fast || fastOff) { slow(); return; }
    var body = new URLSearchParams();
    body.set('k', cfg.fast.pass);
    Object.keys(params).forEach(function (k) { body.set(k, params[k]); });
    fetch(cfg.fast.url, { method: 'POST', credentials: 'omit', body: body })
      .then(function (a) { if (a.status !== 200) throw new Error('light entrance'); return a.json(); })
      .then(take, function () { fastOff = true; slow(); });
  }

  function drawTime(r) {
    var both = lines[r[F.PATH]];
    if (both === undefined) askLine(r);
    var s = both ? (S.google ? both.google : both.all) : null;
    // The charts take the room the pane has, so a taller or wider pane gives taller or wider charts.
    var w = Math.max(120, Math.floor((el.dbody.clientWidth - 32 - 36) / 4)), h = Math.max(36, el.dbody.clientHeight - 92);
    el.dbody.innerHTML = '<div class="esq-tline"><b title="' + esc(r[F.PATH]) + '">' + esc(r[F.PATH]) + '</b>' +
      (s ? '<span>' + timeNote(s) + '</span>' + (shadeOf(s) ? '<div class="esq-key"><i aria-hidden="true"></i>' + periodLabel() + '</div>' : '') : '') + '</div>' +
      '<div class="esq-charts' + (s ? '' : ' wait') + '">' + CHARTS.map(function (c) {
        return '<div class="esq-ch" style="width:' + w + 'px">' + chartHead(s, c) +
          (s ? plot(s, c[0], w, h, chartName(c)) + axis(s) : '<div class="esq-empty" style="height:' + h + 'px"></div><div class="esq-ax"><span>&nbsp;</span></div>') + '</div>';
      }).join('') + '</div>';
  }

  // ---------- the pane for the selected address

  function select(r, index) {
    selRow = r; S.sel = r[F.PATH]; S.selIndex = index;
    if (index >= 0) anchor = index;
    drawDetail();
    draw();
  }

  function bars(title, rows, total, cls, who) {
    var most = Math.max.apply(null, rows.map(function (r) { return r[1]; }).concat([1]));
    return '<div class="esq-bars' + (cls || '') + '"><header>' + title + '<span>' + (who || 'Human visits') + ' <b>' + num(total) + '</b></span></header>' +
      rows.map(function (r) { return '<div><span>' + r[0] + '</span><i style="width:' + (100 * r[1] / most) + '%;background:' + r[2] + '"></i><b>' + num(r[1]) + '</b></div>'; }).join('') + '</div>';
  }

  function resultDetails(r, kv) {
    var result = resultOf(r), side = S.google ? 'google' : 'all';
    if (!r[F.PDONE]) {
      var openPlan = about.results && about.results[pkey(r)];
      var dest = openPlan && byPid[openPlan.targetId];
      return r[F.PLAN] === 2 && dest ? kv('Destination', esc(dest[F.PATH])) : '';
    }
    var text = kv('Done', dayText(r[F.PDONE]));
    if (r[P.WAS] != null) text += kv('Saved score', scoreHtml(r[P.WAS], null));
    if (result && result.snapshot && result.snapshot.from && result.snapshot.to) {
      var snap = result.snapshot;
      text += kv('Saved period', shortDay(snap.from) + ' – ' + shortDay(snap.to) + ' · ' + num(S.google ? snap.google : snap.visits) + ' visits');
    }
    if (!result) return text;
    if (linked() && result.snapshot && result.snapshot.clicks != null) {
      var saved = result.snapshot;
      text += kv('Saved clicks', num(saved.clicks) + (saved.googleFrom && saved.googleTo ? ' · ' + shortDay(saved.googleFrom) + ' – ' + shortDay(saved.googleTo) : ''));
    }
    if (result.day !== L.day(r[F.PDONE])) text += kv('Change date', longDay(result.day));
    var target = result.target || (result.targetId && byPid[result.targetId] && byPid[result.targetId][F.PATH]);
    if (target) text += kv('Destination', esc(target));
    if (result.missingTarget) return text + kv('Destination', 'Unknown');
    if (result.sources) text += kv('Combined pages', num(result.sources + 1));
    ['before', 'after'].forEach(function (key) {
      var part = result[key], label = key === 'before' ? 'Before' : 'After';
      if (!part) {
        if (key === 'after' && dayAfter(result.day, 29) > utcToday()) text += kv('Results due', longDay(dayAfter(result.day, 29)));
        return;
      }
      var dates = shortDay(part.dates[0]) + ' – ' + shortDay(part.dates[1]);
      text += kv(label + ' · ' + dates, (part[side].score == null ? '—' : scoreHtml(part[side].score, null)) + ' · ' + num(part[side].visits) + ' visits');
      if (linked()) text += kv(label + ' clicks', part.clicks == null ? '—' : num(part.clicks));
    });
    return text;
  }
  var checking = '', checkNote = null, checkTimer = 0;
  function canInspect(r) {
    return r && linked() && !cfg.demo && !isOff(r) && !isMoved(r) && r[F.PATH];
  }
  function checkDate(r) {
    var at = about.checked && about.checked[r[F.PATH]];
    if (!at) return r[F.IDX] ? '—' : 'Never';
    var d = new Date(at * 1000), now = new Date();
    var text = now.toDateString() === d.toDateString() ? d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
      : d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    return '<time title="' + esc(d.toLocaleString()) + '" datetime="' + d.toISOString() + '">' + esc(text) + '</time>';
  }
  function inspectionNotice(message, pending) {
    clearTimeout(checkTimer);
    if (!checkNote) {
      checkNote = document.createElement('div');
      checkNote.className = 'esq-check-result';
      checkNote.setAttribute('role', 'status');
      root.appendChild(checkNote);
    }
    checkNote.textContent = message;
    if (!pending) checkTimer = setTimeout(function () { checkNote.remove(); checkNote = null; }, 5500);
  }
  function recheckIndex(r) {
    if (!canInspect(r)) return;
    if (checking) { inspectionNotice('Checking ' + checking, true); return; }
    var path = r[F.PATH], tries = 0;
    var messages = {
      busy: 'Search Console is syncing. Try again shortly.',
      page: 'This URL has changed. Refresh the list.',
      paused: 'Checks are paused. Try again later.',
      quota: 'Daily inspection limit reached. Try again tomorrow.',
      disconnected: 'Reconnect Search Console to check this URL.',
      storage: 'Could not save this inspection. Try again.',
      denied: 'Reload this screen to check the URL.'
    };
    checking = path;
    drawDetail();
    inspectionNotice('Checking ' + path, true);
    function request() {
      return api('recheck_index', { pid: r[F.PID] || 0, path: path }).then(function (a) {
        if (a && a.error === 'busy' && ++tries < 3) {
          return new Promise(function (resolve) { setTimeout(resolve, 1500); }).then(request);
        }
        if (!a || (a.idx !== 1 && a.idx !== 2)) {
          inspectionNotice((a && messages[a.error]) || 'Could not verify index status. Try again later.');
          return;
        }
        var status = a.idx === 1 ? (r[F.IDX] === 2 ? 'Now indexed' : 'Indexed') : 'Not indexed';
        if (a.recent) status += ' (checked less than a minute ago)';
        // A recovered page can disappear from the current filter. Keep its result visible.
        inspectionNotice(status + ' · ' + path);
        if (!a.published) return build(null, true);
        return fetchData();
      });
    }
    request().catch(function () {
      inspectionNotice('Could not verify index status. Try again later.');
    }).then(function () {
      checking = '';
      drawDetail();
    });
  }

  function drawDetail() {
    el.dtabs.innerHTML = DTABS.map(function (n, i) {
      return '<button type="button" role="tab" class="' + (S.dtab === i ? 'on' : '') + '" aria-selected="' + (S.dtab === i) + '" data-dtab="' + i + '">' + n + '</button>';
    }).join('') + (selRow && !UI.noPane ? '<button type="button" class="esq-pcopy" data-copy="pane">' + icon(I.copy, 13, 'currentColor', 2.2) + '<span>Copy</span></button><i class="esq-vr" aria-hidden="true"></i>' : '') +
      '<button type="button" class="esq-fold" data-toggle="pane" aria-expanded="' + !UI.noPane + '" aria-label="' + (UI.noPane ? 'Show this panel' : 'Hide this panel') + '" title="' + (UI.noPane ? 'Show this panel' : 'Hide this panel') + '">' + icon(UI.noPane ? I.up : I.down, 15, 'currentColor', 2.4) + '</button>';
    var r = selRow;
    el.dbody.className = 'esq-dbody' + (S.dtab === 1 ? ' time' : S.dtab ? ' one' : '');
    if (!r || UI.noPane) { el.dbody.innerHTML = ''; return; }
    if (S.dtab === 1) { drawTime(r); return; }
    // With Google's visitors on, the times and depths are theirs. Where visits came from is always all of them.
    var d = L.detail(r, S.google), visits = r[F.VISITS], shown = S.google ? r[F.GOOGLE] : visits, who = S.google ? 'Google visits' : '';
    var time = bars('Time on page', TIME.map(function (t, i) { return [t[0], d.time[i], t[1]]; }), shown, '', who);
    if (S.dtab === 2) { el.dbody.innerHTML = time; return; }
    if (S.dtab === 3) {
      el.dbody.innerHTML = bars('How far readers get', DEPTH.map(function (n, i) { return [n, d.depth[i], '#6fa8d6']; }), shown, ' long', who);
      return;
    }
    if (S.dtab === 4) {
      el.dbody.innerHTML = bars('Visits by source', SOURCE.map(function (s) { return [s[1], d.source[s[0]], s[0] === 1 ? '#6eb385' : '#a9b6cc']; }), visits, ' long');
      return;
    }
    function kv(k, v) { return '<div><span title="' + k + '">' + k + '</span><span>' + v + '</span></div>'; }
    var address = cfg.origin + r[F.PATH], days = periodLabel().replace(/^L/, 'l');
    // Three groups under the names the list's bands carry: the page itself, what Search Console says of it (the
    // chosen days, then the last 3 and 12 months the levels are read from), and what was measured on this site.
    // The time bars sit beside them where the pane is wide enough for four columns.
    var wide = el.dbody.clientWidth >= (linked() ? 1082 + 31 * textPlus : 760);
    el.dbody.className = 'esq-dbody ' + (linked() ? (wide ? 'g4' : 'g3') : (wide ? 'g3 nog' : 'g2'));
    var compare = S.tab === 'plan' && r[F.PDONE];
    if (compare) el.dbody.className = 'esq-dbody esq-comparison' + (linked() && wide ? ' four' : '');
    el.dbody.innerHTML =
      (compare ? '<div class="esq-kv esq-result"><div><span>Plan results</span><span></span></div>' + resultDetails(r, kv) + '</div>' : '') +
      '<div class="esq-kv"><div><span>The page</span><span></span></div>' +
        kv('Address', '<a href="' + esc(address) + '" target="_blank" rel="noopener">' + esc(address) + '</a>') +
        kv('Quality', qualityBars(r[P.CLS]) + (L.QUALITY[r[P.CLS]] || '')) +
        kv('Reason', r[P.WHY] ? esc(whyAll(r)) : r[P.CLS] === 0 && timedOf(r) ? progressText(r, outlook()).join(' ') : '') +
        (linked() ? kv('Index status', esc(said[r[F.COV]] || (r[F.IDX] === 1 ? 'Yes' : r[F.IDX] === 2 ? 'No' : ''))) : '') +
        kv('Words', num(r[F.WORDS])) + kv('Published', year(r)) + kv('Last changed', dayText(r[F.MOD])) +
        // The page's plan, for a page that has one: what is planned, the note, and once it is done the day and the score then.
        (r[F.PLAN] ? (r[F.PLAN] < 6 ? kv('Plan', L.PLANS[r[F.PLAN]]) : '') +
          (r[F.NOTE] ? '<div><span title="Note">Note</span><span title="' + esc(r[F.NOTE]) + '">' + esc(r[F.NOTE]) + '</span></div>' : '') +
          (compare ? '' : resultDetails(r, kv)) : '') + '</div>' +
      (linked() && (!compare || wide) ? '<div class="esq-kv nums goog"><div><span>Google Search Console</span>' +
        (canInspect(r) ? '<button type="button" class="esq-link" data-recheck aria-label="Recheck index status" title="Check this URL in Google Search Console"' +
          (checking ? ' disabled' : '') + '>' + (checking === r[F.PATH] ? 'Checking…' : 'Recheck index') + '</button>' : '') + '</div>' +
        kv('Index checked', checkDate(r)) +
        kv('Impressions, ' + esc(days), num(r[F.IMPR])) + kv('Clicks, ' + esc(days), num(r[F.CLICKS])) +
        kv('Clicks, last 3 months', num(r[F.RC])) + kv('Clicks, last 12 months', num(r[F.YC])) + kv('Impressions, last 12 months', num(r[F.YI])) +
        kv('Average place in Google', r[F.POS] == null ? '' : (r[F.POS] / 10).toLocaleString('en-US')) + kv('Last crawled by Google', dayText(r[F.READ])) + '</div>' : '') +
      '<div class="esq-kv nums meas"><div><span>Measured on this site</span><span></span></div>' +
        kv('Score', scoreHtml(r[P.SCORE], r)) +
        kv('Human visits', num(visits)) + kv('From Google', num(r[F.GOOGLE])) + kv('Median time on page', clock(r[P.MED])) +
        kv('Quick exits', pct(r[P.QUICK])) + kv('Clicked through', pct(r[P.WENT])) + kv('Reached end', pct(r[P.END])) + '</div>' + (wide && !compare ? time : '');
  }
  // 20190303 as "Mar 3, 2019"; nothing when the day is not known.
  function dayText(d) { return d == null ? '' : longDay(L.day(d)); }

  // ---------- the link to Google Search Console

  var GOOGLE_NOTE = {
    no_property: 'This Google account has no Search Console property for this site.',
    declined: 'Search Console was not connected.',
    expired: 'That took too long. Press Connect again.',
    google: 'Google did not answer. Press Connect again.'
  };
  // The one-time line that recommends connecting: on a new install, while the button is offered and unused.
  function consoleNote() {
    var g = cfg.google || {};
    return !!(cfg.console && g.offered && !g.connected);
  }
  // Takes one of the first-run lines away; the box they sit in goes with the last of them.
  function dropNote(button) {
    var line = button.parentNode, box = line.parentNode;
    line.remove();
    if (box && box.classList.contains('esq-notes') && !box.children.length) { box.remove(); root.classList.remove('esq-has-cache'); }
  }
  function drawGoogle() {
    var g = cfg.google || {};
    if (!g.offered) { el.google.innerHTML = ''; return; }
    if (g.connected) {
      el.google.innerHTML = '<button type="button" class="esq-linked' + (fetching ? ' busy' : '') + '" data-menu="google" aria-haspopup="menu" title="' + esc(g.property) + '"><i aria-hidden="true"></i>Search Console</button>';
      return;
    }
    el.google.innerHTML = (GOOGLE_NOTE[g.note] ? '<span class="esq-note" role="status" title="' + GOOGLE_NOTE[g.note] + '">' + GOOGLE_NOTE[g.note] + '</span>' : '') +
      '<button type="button" class="esq-connect" data-connect="1">Connect Search Console</button>';
  }

  // ---------- pop-up lists

  var menu = null, sub = null;
  function closeSub() {
    if (!sub) return;
    sub.from.classList.remove('open'); sub.remove(); sub = null;
  }
  function closeMenu() { closeSub(); if (menu) { menu.remove(); menu = null; } }
  // items: [value, label, a hint shown at the right]; null draws a line between two groups of choices. A fourth
  // value, a list of [value, label], makes the line open that list beside it instead of being a choice itself.
  // note: one line above the choices that says what they act on.
  // button: the button the list hangs under, or {x, y}, a place in the window where the list opens (a right-click).
  function openMenu(button, items, current, pick, note) {
    closeMenu();
    menu = document.createElement('div');
    menu.className = 'esq-menu';
    menu.setAttribute('role', 'listbox');
    menu.innerHTML = (note ? '<p>' + note + '</p>' : '') + items.map(function (it) {
      if (!it) return '<hr>';
      if (it[3]) return '<button type="button" role="option" aria-haspopup="true" data-more="' + items.indexOf(it) + '">' + it[1] + '<kbd>' + icon(I.right, 11, '#757e93', 2.4) + '</kbd></button>';
      return '<button type="button" role="option" class="' + (it[0] === current ? 'on' : '') + '" data-value="' + it[0] + '">' + it[1] + (it[2] ? '<kbd>' + it[2] + '</kbd>' : '') + '</button>';
    }).join('');
    // The list a line opens: beside the menu, level with the line, on the other side where the window ends.
    function openSub(t) {
      if (sub && sub.from === t) return;
      closeSub();
      sub = document.createElement('div');
      sub.className = 'esq-menu';
      sub.setAttribute('role', 'listbox');
      sub.from = t;
      sub.innerHTML = items[Number(t.getAttribute('data-more'))][3].map(function (it) {
        return '<button type="button" role="option" data-value="' + it[0] + '">' + it[1] + '</button>';
      }).join('');
      root.appendChild(sub);
      var box = root.getBoundingClientRect(), m = menu.getBoundingClientRect(), a = t.getBoundingClientRect();
      var left = m.right + 4 + sub.offsetWidth > window.innerWidth - 4 ? m.left - 4 - sub.offsetWidth : m.right + 4;
      sub.style.left = (left - box.left) + 'px';
      sub.style.top = (Math.max(4, Math.min(a.top - 4, window.innerHeight - sub.offsetHeight - 4)) - box.top) + 'px';
      t.classList.add('open');
      sub.addEventListener('click', function (e) {
        e.stopPropagation();
        var s = e.target.closest('button');
        if (s) { closeMenu(); pick(s.getAttribute('data-value')); }
      });
    }
    menu.addEventListener('mouseover', function (e) {
      var t = e.target.closest('button');
      if (t && t.hasAttribute('data-more')) openSub(t); else if (t) closeSub();
    });
    var b = root.getBoundingClientRect();
    if (button.getBoundingClientRect) {
      var a = button.getBoundingClientRect();
      menu.style.left = (a.left - b.left) + 'px';
      menu.style.top = (a.bottom - b.top + 4) + 'px';
    } else {
      // At the pointer, moved up or left when it would run off the window.
      root.appendChild(menu);
      var w = menu.offsetWidth, h = menu.offsetHeight;
      menu.style.left = (Math.max(4, Math.min(button.x, window.innerWidth - w - 8)) - b.left) + 'px';
      menu.style.top = (Math.max(4, button.y + h + 8 > window.innerHeight ? button.y - h : button.y) - b.top) + 'px';
    }
    menu.addEventListener('click', function (e) {
      var t = e.target.closest('button');
      if (t && t.hasAttribute('data-more')) { openSub(t); sub.querySelector('button').focus(); return; }
      if (t) { closeMenu(); pick(t.getAttribute('data-value')); }
    });
    root.appendChild(menu);
  }

  // ---------- the filter: conditions on the figures ("Words is under 300"), all of which a row must meet
  //
  // Worked out in the browser from the rows in hand, like the search. The tabs' counts, the Overview and the scores
  // stay those of the whole site; the conditions narrow the list, and with it what is copied and exported.

  // The figures a condition can be about: Search Console's only while it is connected.
  function figures() { return L.FIGURES.filter(function (k) { return (linked() || !L.FIGURE[k][4]) && (tally('plan') || !L.FIGURE[k][5]); }); }
  // A new line of the filter, nothing typed yet: the figure with the first of its comparisons.
  function blank(k) { return { f: k, op: L.comparisons(k)[0][0], t: '' }; }
  // The titles of the site's posts in small letters, by the post's number. They are not part of the summary: one
  // request brings them all the first time a condition is about the title, and again after a newer summary. Until
  // they are here such a condition narrows nothing; the list is drawn again the moment they arrive.
  var TITLES = null, titlesOf = -1, titlesAsked = false, titlesFailed = 0;
  function wantTitles() {
    if (!S.conds.some(function (c) { return c.f === 'title' && L.said(c) !== ''; })) return;
    loadTitles(function () { S.sel = null; show(); });
  }
  // The one request for the titles, unless they are here or on their way.
  function loadTitles(then) {
    if (paged() || titlesAsked || !DATA || (TITLES && titlesOf === (about.num || 0))) return;
    var of = about.num || 0;
    titlesAsked = true;
    api('titles').then(function (a) {
      titlesAsked = false;
      if (!a || !a.titles) return;
      var map = {};
      for (var i = 0; i < a.titles.length; i++) map[a.titles[i][0]] = String(a.titles[i][1]).toLowerCase();
      TITLES = map; titlesOf = of;
      if (then) then();
    }, function () { titlesAsked = ++titlesFailed >= 3; });
  }
  // What to type, shown in the empty box of a figure that is not a plain number.
  var TYPE_HINT = { d: '2015', t: '0:30', p: '50%' };
  // The badges above the list, one per condition that can be read, and how many there are on the button.
  function drawConds() {
    var html = '', n = 0;
    S.conds.forEach(function (c, i) {
      var text = L.said(c);
      if (!text) return;
      n++;
      html += '<span class="esq-cond">' + esc(text) + '<button type="button" data-cond="' + i + '" aria-label="Remove: ' + esc(text) + '">' + icon(I.close, 11, 'currentColor', 2.6) + '</button></span>';
    });
    el.conds.innerHTML = html + (n ? '<button type="button" class="esq-clear" data-cond="all">Clear all</button>' : '');
    el.conds.classList.toggle('on', n > 0);
    el.filter.classList.toggle('on', n > 0);
    el.filter.querySelector('b').textContent = n ? n : '';
  }
  function openFilter(button) {
    closeMenu();
    // Conditions left half written the last time are gone; an empty filter starts with one line to fill in.
    S.conds = S.conds.filter(function (c) { return L.said(c) !== '' && figures().indexOf(c.f) >= 0; });
    if (!S.conds.length) S.conds.push(blank(figures()[0]));
    menu = document.createElement('div');
    menu.className = 'esq-menu esq-fpanel';
    menu.setAttribute('role', 'dialog');
    menu.setAttribute('aria-label', 'Filter');
    var panel = menu, typing = 0;
    function lines() {
      panel.innerHTML = '<div class="esq-flines">' + S.conds.map(function (c, i) {
        var kind = L.FIGURE[c.f][1];
        return '<select data-ff="' + i + '" aria-label="Figure">' + figures().map(function (k) { return '<option value="' + k + '"' + (k === c.f ? ' selected' : '') + '>' + esc(L.FIGURE[k][0]) + '</option>'; }).join('') + '</select>' +
          '<select data-fo="' + i + '" aria-label="Comparison">' + L.comparisons(c.f).map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === c.op ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>' +
          '<input type="text" data-fv="' + i + '" aria-label="Value" autocomplete="off" spellcheck="false" maxlength="100" value="' + esc(c.t) + '" placeholder="' + (TYPE_HINT[kind] || '') + '">' +
          '<button type="button" class="esq-x" data-fx="' + i + '" aria-label="Remove this condition">' + icon(I.close, 13, '#757e93', 2.4) + '</button>';
      }).join('') + '</div><div class="esq-ffoot"><button type="button" class="esq-fadd" data-fadd="1">Add a condition</button><button type="button" class="esq-clear" data-fclear="1">Clear all</button></div>';
    }
    // Under the button, or under the badges once there are some, so the panel never covers what it has set.
    function place() {
      var a = (el.conds.classList.contains('on') ? el.conds : button).getBoundingClientRect(), b = root.getBoundingClientRect();
      panel.style.left = (button.getBoundingClientRect().left - b.left) + 'px';
      panel.style.top = (a.bottom - b.top + 4) + 'px';
    }
    function apply() { S.sel = null; unpick(); show(); place(); }
    lines();
    panel.addEventListener('change', function (e) {
      var t = e.target, c;
      if (t.hasAttribute('data-ff')) {
        c = S.conds[Number(t.getAttribute('data-ff'))];
        c.f = t.value;
        // A day is before or after; a number is under, over or exactly; an address or a title contains or does not.
        if (!L.comparisons(c.f).some(function (o) { return o[0] === c.op; })) c.op = L.comparisons(c.f)[0][0];
        lines(); apply();
      } else if (t.hasAttribute('data-fo')) {
        S.conds[Number(t.getAttribute('data-fo'))].op = t.value;
        apply();
      }
    });
    panel.addEventListener('input', function (e) {
      var t = e.target;
      if (!t.hasAttribute('data-fv')) return;
      S.conds[Number(t.getAttribute('data-fv'))].t = t.value;
      clearTimeout(typing);
      typing = setTimeout(apply, 120);
    });
    // Enter in a value box: the condition is set, the panel has done its work.
    panel.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' || !e.target.hasAttribute('data-fv')) return;
      e.preventDefault();
      clearTimeout(typing);
      apply();
      closeMenu();
    });
    panel.addEventListener('click', function (e) {
      var t = e.target.closest('[data-fx],[data-fadd],[data-fclear]');
      if (!t) return;
      // The lines are drawn again below, which takes the clicked button off the screen: the click stops here, or
      // the screen would read it as a click outside the panel and close it.
      e.stopPropagation();
      if (t.hasAttribute('data-fx')) {
        S.conds.splice(Number(t.getAttribute('data-fx')), 1);
        if (!S.conds.length) S.conds.push(blank(figures()[0]));
      } else if (t.hasAttribute('data-fclear')) {
        S.conds = [blank(figures()[0])];
      } else {
        // The next line starts on a figure that has no condition yet.
        var used = {}, next = figures()[0];
        S.conds.forEach(function (c) { used[c.f] = true; });
        figures().some(function (k) { if (!used[k]) { next = k; return true; } return false; });
        if (S.conds.length < 12) S.conds.push(blank(next));
      }
      lines(); apply();
      if (t.hasAttribute('data-fadd')) { var boxes = panel.querySelectorAll('[data-fv]'); if (boxes.length) boxes[boxes.length - 1].focus(); }
    });
    root.appendChild(menu);
    place();
    var first = menu.querySelector('[data-fv]');
    if (first) first.focus();
  }

  // ---------- choosing the days: the last 7, 28 or 90, or a range picked on a calendar

  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  function longDay(d) { var p = String(d).split('-'); return MONTH[Number(p[1]) - 1] + ' ' + Number(p[2]) + ', ' + p[0]; }
  function monthAfter(m, by) {
    var y = Number(m.slice(0, 4)), k = Number(m.slice(5, 7)) - 1 + by;
    y += Math.floor(k / 12); k = ((k % 12) + 12) % 12;
    return y + '-' + ('0' + (k + 1)).slice(-2);
  }
  // The figures for other days are on their way: the labels change at once, the list is dimmed until they are in.
  function chooseDays(choice) {
    if (choice.period) { S.period = Number(choice.period); S.range = null; } else S.range = [choice.from, choice.to];
    S.sel = null;
    lines = {};
    unpick();
    // Google's figures on screen are those of the days chosen before: their band says nothing until the new ones are in.
    if (cfg.google) { cfg.google.days = 0; cfg.google.start = ''; cfg.google.end = ''; cfg.google.none = false; }
    root.classList.add('esq-busy');
    drawTabs(); drawHead(); drawBar(); drawTrend();
    build(choice).then(googleWork);
  }
  function openRange(button) {
    closeMenu();
    var today = utcToday(), back = dayAfter(today, 1 - cfg.reach);
    // The earliest day a range may begin: the first measured day, as far back as the site's days are kept.
    var floor = about.first ? (about.first > back ? about.first : back) : null;
    var now = chosenDays();
    var d = { from: floor && now[0] < floor ? floor : now[0], to: now[1], on: 'from' };
    d.month = d.to.slice(0, 7);
    menu = document.createElement('div');
    menu.className = 'esq-menu esq-range';
    function paint() {
      var html = cfg.periods.map(function (n) {
        return '<button type="button" class="' + (!S.range && n === S.period ? 'on' : '') + '" data-days="' + n + '">Last ' + n + ' days</button>';
      }).join('');
      if (floor) {
        var y = Number(d.month.slice(0, 4)), m = Number(d.month.slice(5, 7)) - 1;
        var blank = new Date(Date.UTC(y, m, 1)).getUTCDay(), count = new Date(Date.UTC(y, m + 1, 0)).getUTCDate(), days = '';
        for (var i = 0; i < blank; i++) days += '<span></span>';
        for (var k = 1; k <= count; k++) {
          var day = d.month + '-' + ('0' + k).slice(-2), off = day < floor || day > today;
          var cls = (day === d.from || day === d.to ? 'edge' : day > d.from && day < d.to ? 'in' : '') + (day === d.from ? ' first' : '') + (day === d.to ? ' last' : '') + (day === today ? ' today' : '');
          days += '<button type="button" class="' + cls + '" data-day="' + day + '"' + (off ? ' disabled' : '') + ' aria-label="' + longDay(day) + '"' + (day === d.from || day === d.to ? ' aria-pressed="true"' : '') + '>' + k + '</button>';
        }
        function field(key, name) {
          return '<label><span>' + name + '</span><button type="button" class="' + (d.on === key ? 'on' : '') + '" data-field="' + key + '">' + longDay(d[key]) + '</button></label>';
        }
        html += '<div class="esq-custom"><b>Custom range</b><div class="esq-fields">' + field('from', 'From') + field('to', 'To') + '</div>' +
          '<div class="esq-month"><button type="button" data-move="-1" aria-label="Month before"' + (monthAfter(d.month, -1) < floor.slice(0, 7) ? ' disabled' : '') + '>' + icon(I.left, 16, 'currentColor', 2.4) + '</button>' +
            '<b>' + MONTHS[m] + ' ' + y + '</b>' +
            '<button type="button" data-move="1" aria-label="Month after"' + (d.month >= today.slice(0, 7) ? ' disabled' : '') + '>' + icon(I.right, 16, 'currentColor', 2.4) + '</button></div>' +
          '<div class="esq-week">' + ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'].map(function (n) { return '<span>' + n + '</span>'; }).join('') + '</div>' +
          '<div class="esq-days">' + days + '</div>' +
          '<div class="esq-apply"><span>Measured since ' + dayText(about.first) + '</span><button type="button" data-apply="1">Apply</button></div></div>';
      }
      menu.innerHTML = html;
    }
    paint();
    var a = button.getBoundingClientRect(), b = root.getBoundingClientRect();
    menu.style.left = (a.left - b.left) + 'px';
    menu.style.top = (a.bottom - b.top + 4) + 'px';
    menu.addEventListener('click', function (e) {
      // Kept from the screen's own click handling: the calendar is drawn afresh at every press.
      e.stopPropagation();
      var t = e.target.closest('button');
      if (!t || t.disabled) return;
      if (t.hasAttribute('data-days')) { closeMenu(); chooseDays({ period: t.getAttribute('data-days') }); return; }
      if (t.hasAttribute('data-apply')) { closeMenu(); chooseDays({ from: d.from, to: d.to }); return; }
      if (t.hasAttribute('data-field')) d.on = t.getAttribute('data-field');
      else if (t.hasAttribute('data-move')) d.month = monthAfter(d.month, Number(t.getAttribute('data-move')));
      else if (t.hasAttribute('data-day')) {
        // A pressed day fills the box that is lit, then the other box is lit. The first day never comes after the last.
        var day = t.getAttribute('data-day');
        d[d.on] = day;
        if (d.on === 'from') { if (day > d.to) d.to = day; d.on = 'to'; } else { if (day < d.from) d.from = day; d.on = 'from'; }
      }
      paint();
    });
    root.appendChild(menu);
  }

  // ---------- picking rows, copying them, saving them as a file

  function unpick() { picked = {}; pickedN = 0; }
  // Beside the Export button, only while rows are picked: Copy, how many, and the two ways to change that.
  function drawBar() {
    el.picked.innerHTML = !pickedN ? '' :
      '<button type="button" class="esq-copy" data-menu="copy" aria-haspopup="listbox">' + icon(I.copy, 14, '#4f78e0', 2.2) + '<span>Copy</span>' + icon(I.down, 14, '#4f78e0') + '</button>' +
      '<b>' + num(pickedN) + ' selected</b>' +
      (pickedN < VIEW.length ? '<button type="button" class="esq-link" data-pick="all">' + (about.page ? 'Select page · ' : 'Select all ') + num(VIEW.length) + '</button>' : '') +
      '<button type="button" class="esq-link" data-pick="none">Clear</button>';
  }
  // Every page row between two places in the list or the tree. add: on top of what is picked already.
  function pickRun(from, to, add) {
    if (!add) unpick();
    for (var i = Math.min(from, to); i <= Math.max(from, to); i++) {
      var seg = segAt(i);
      if (!seg || seg.kind !== 'p') continue;
      var path = seg.rows[i - seg.start][F.PATH];
      if (!picked[path]) { picked[path] = true; pickedN++; }
    }
    drawBar(); draw();
  }
  // One row more, or one less. The first row picked this way brings the open row along, as in a spreadsheet.
  function pickOne(r, at) {
    if (!pickedN && selRow && selRow !== r) { picked[selRow[F.PATH]] = true; pickedN++; }
    if (picked[r[F.PATH]]) { delete picked[r[F.PATH]]; pickedN--; } else { picked[r[F.PATH]] = true; pickedN++; }
    anchor = at;
    drawBar(); draw();
  }
  function pickedRows() { return VIEW.filter(function (r) { return picked[r[F.PATH]]; }); }
  // What the rows are about, for the copies and the files: the days are those of the summary on screen.
  function outAbout() {
    var c = chosenDays(), from = about.from || c[0], to = about.to || c[1];
    if (about.first && about.first > from && about.first <= to) from = about.first;
    var state = null;
    if (S.tab === 'mg') { state = {}; Object.keys(MG).forEach(function (id) { state[id] = mgText(MG[id]); }); }
    return { g: S.google, linked: linked(), origin: cfg.origin, site: cfg.site, from: from, to: to, state: state, plans: tally('plan') > 0, result: S.tab === 'plan' ? resultOf : null };
  }
  function asText(kind, rows) {
    var o = outAbout();
    return kind === 'md' ? L.toMarkdown(rows, o) : kind === 'json' ? L.toJSON(rows, o) : kind === 'addr' ? L.toAddresses(rows, o) : kind === 'csv' ? L.toCSV(rows, o) : L.toTable(rows, o);
  }
  // A word that shows for a moment at a place in the window.
  function flash(word, x, y) {
    var note = document.createElement('div'), b = root.getBoundingClientRect();
    note.className = 'esq-flash';
    note.setAttribute('role', 'status');
    note.textContent = word;
    note.style.left = (x - b.left) + 'px';
    note.style.top = (y - b.top) + 'px';
    root.appendChild(note);
    setTimeout(function () { note.classList.add('go'); }, 900);
    setTimeout(function () { note.remove(); }, 1400);
  }
  // Puts text on the clipboard and says so: on the button that was pressed, or at a place in the window ({x, y}).
  function toClipboard(text, button) {
    function old() {
      var box = document.createElement('textarea'), ok = false;
      box.value = text; box.setAttribute('readonly', ''); box.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
      document.body.appendChild(box); box.select();
      try { ok = document.execCommand('copy'); } catch (e) { /* not allowed */ }
      box.remove();
      return ok;
    }
    var done = window.navigator.clipboard && window.isSecureContext ? window.navigator.clipboard.writeText(text).then(function () { return true; }, old) : Promise.resolve(old());
    return done.then(function (ok) {
      if (ok && button && !button.querySelector) { flash('Copied', button.x, button.y); return ok; }
      var label = button && button.isConnected ? button.querySelector('span') : null;
      if (!ok || !label) return ok;
      var was = label.textContent;
      label.textContent = 'Copied';
      setTimeout(function () { if (label.textContent === 'Copied') label.textContent = was; }, 1400);
      return ok;
    });
  }
  // Copies the picked rows, or the open row when none is picked. False when there is nothing to copy.
  // at: where to say so when there is no Copy button on screen; without it, beside the open row.
  function copyRows(kind, at) {
    var rows = pickedN ? pickedRows() : selRow ? [selRow] : [];
    if (!rows.length) return false;
    var where = at || root.querySelector('.esq-copy');
    if (!where) {
      var row = el.rows.querySelector('.esq-row.sel'), box = row ? row.getBoundingClientRect() : null, grid = el.grid.getBoundingClientRect();
      if (box && box.top >= grid.top && box.bottom <= grid.bottom) where = { x: box.left + 60, y: box.top + 2 };
    }
    toClipboard(asText(kind, rows), where);
    return true;
  }
  // The list that opens with a right-click on a row: what can be done with that page, or with the picked rows.
  function openContext(e) {
    var t = e.target.closest('.esq-row[data-i]');
    if (!t) return;
    var at = Number(t.getAttribute('data-i')), seg = segAt(at);
    if (!seg || seg.kind !== 'p') return;
    e.preventDefault();
    var r = seg.rows[at - seg.start], here = { x: e.clientX, y: e.clientY };
    // A right-click on a row that is not among the picked ones is about that row alone, and opens it.
    if (!picked[r[F.PATH]] || pickedN < 2) {
      if (pickedN) unpick();
      anchor = at;
      drawBar();
      select(r, S.view === 'list' ? at : -1);
    }
    var n = pickedN > 1 ? pickedN : 1, many = n > 1, url = cfg.origin + r[F.PATH];
    var items = many ? [] : [['open', 'Open URL']];
    if (!many && canInspect(r)) items.push(['recheck', checking === r[F.PATH] ? 'Checking index…' : 'Recheck index status']);
    if (!many && r[F.PID] > 0 && !isOff(r) && !isMoved(r) && (!cfg.demo || cfg.readerDemo)) {
      items.push(['readers', 'View reader activity']);
    }
    if (!many && r[F.PID] > 0 && cfg.edit && !cfg.demo) items.push(['edit', 'Edit in WordPress']);
    // What can be done to the page itself, for a person who may edit pages. Not the front
    // page, and not an address with no page of WordPress behind it.
    var own = (cfg.edit || cfg.demo) ? (many ? pickedRows() : [r]).filter(function (x) { return x[F.PID] > 0 && x[F.PATH] !== '/'; }) : [];
    var manageLines = manageItems(own), offline = (many ? pickedRows() : [r]).some(function (x) { return isOff(x) || isMoved(x); });
    if (manageLines.length) items.push(['mg', many ? 'Manage ' + num(own.length) + ' pages' : 'Manage page', '', manageLines]);
    if (items.length) items.push(null);
    // The page's plan: a mark of the person's own, for any page and whoever may open this screen.
    planItems(many ? pickedRows() : [r]).forEach(function (it) { items.push(it); });
    items.push(null);
    items.push(['addr', many ? 'Copy ' + num(n) + ' URLs' : 'Copy URL'], ['table', many ? 'Copy ' + num(n) + ' rows' : 'Copy row'], ['md', 'Copy as Markdown'], ['json', 'Copy as JSON'], null);
    // Last, apart from the rest: take the page out of every count and score, or put it back.
    var back = S.tab === 'out', word = back ? 'Include' : 'Exclude';
    if (many) items.push(['f-csv', 'Export as CSV'], ['f-json', 'Export as JSON'], ['f-md', 'Export as Markdown'], null, ['none', 'Clear selection']);
    else items.push(['all', (about.page ? 'Select page · ' : 'Select all ') + num(VIEW.length) + ' rows']);
    // A page that is not published, or that redirects, counts towards nothing already: there is nothing to
    // exclude, scan or write for.
    if (!offline) items.push(null, ['out', many ? word + ' ' + num(n) + ' URLs' : word]);
    // Under everything else, the one place On-Page.ai is named. Nothing leaves before the click.
    if (!many && !back && !offline && cfg.onpage) {
      items.push(null, ['op-scan', 'Scan with On-Page.ai'], ['op-wr', 'New page with Well Researched']);
      // The page's title goes with the Well Researched line, and stands in for the words of an address that has
      // none. Asked for now, so that it is likely here by the click, which never waits for it.
      if (r[F.PID] > 0) loadTitles();
    }
    openMenu(here, items, '', function (v) {
      if (v === 'open') window.open(url, '_blank', 'noopener');
      else if (v === 'recheck') recheckIndex(r);
      else if (v === 'readers') {
        var readerUrl = new URL(url);
        readerUrl.searchParams.set('esq_readers', '1');
        window.open(cfg.readerDemo || readerUrl.href, '_blank', 'noopener');
      }
      else if (v === 'edit') window.open(cfg.edit + r[F.PID], '_blank', 'noopener');
      else if (v === 'all') { picked = {}; VIEW.forEach(function (x) { picked[x[F.PATH]] = true; }); pickedN = VIEW.length; drawBar(); draw(); }
      else if (v === 'none') { unpick(); drawBar(); draw(); }
      else if (v === 'out') setOut(many ? pickedRows() : [r], !back);
      else if (v.slice(0, 2) === 'f-') saveRows(v.slice(2));
      else if (v.slice(0, 3) === 'op-') window.open(onPageLink(v.slice(3), r), '_blank', 'noopener,noreferrer');
      else if (v.slice(0, 3) === 'mg-') manageAsk(v.slice(3), own, here);
      else if (v.slice(0, 3) === 'pl-') planAsk(v.slice(3), many ? pickedRows() : [r], here);
      else copyRows(v, here);
    });
  }
  // Where a line of the row's menu leads on On-Page.ai. What follows the "#" is not sent with the request: the page
  // there reads it. For a scan: the page's address, the words in it (its title when it has none), the site's name.
  // For Well Researched: the site's name and the page's title (the words of its address when the title is not here
  // yet), which On-Page.ai uses to fill in the form's Industry box.
  function onPageLink(tool, r) {
    var site = '', title = String(TITLES && TITLES[r[F.PID]] || ''), words = L.words(r[F.PATH]);
    try { site = new URL(cfg.site).hostname.replace(/^www\./, ''); } catch (e) {}
    return cfg.onpage + '/start?ref=site-quality#sq-' + tool +
      (tool === 'scan' ? '&u=' + encodeURIComponent(cfg.origin + r[F.PATH]) + '&k=' + encodeURIComponent(words || title.slice(0, 100)) :
        '&t=' + encodeURIComponent((title || words).slice(0, 150))) +
      '&s=' + encodeURIComponent(site);
  }
  // Keep a file as encoded chunks. Discard each set of rows before fetching the next.
  // Never save a partial file or silently mix two different summaries.
  var exporting = false;
  function saveMatches(kind) {
    if (exporting || !about.page) return;
    var expected = about, total = expected.page.total, query = pageQuery(), options = outAbout();
    var button = root.querySelector('.esq-export'), label = button.innerHTML, parts = [], count = 0;
    exporting = true;
    query.export = true; query.page = 1;
    function stop() { exporting = false; button.innerHTML = label; button.disabled = false; }
    function take() {
      button.disabled = true;
      button.textContent = Math.floor(100 * count / total) + '%';
      return api('page', {query: JSON.stringify(query)}).then(function (a) {
        var info = a.about;
        if (!info || !info.page || info.page.total !== total || info.page.offset !== count ||
          info.built !== expected.built || info.num !== expected.num || info.revision !== expected.revision ||
          !a.rows || !a.rows.length || a.rows.length > total - count) throw new Error('Summary changed');
        var rows = a.rows.slice();
        L.prepare(a.rows);
        var text;
        if (kind === 'json') {
          var doc = JSON.parse(L.toJSON(rows, options)), data = doc.pages;
          doc.pages = [];
          text = (count ? ',' : JSON.stringify(doc).slice(0, -2)) + JSON.stringify(data).slice(1, -1);
          if (count + rows.length === total) text += ']}';
        } else {
          text = kind === 'csv' ? L.toCSV(rows, options) : L.toMarkdown(rows, options);
          if (count) text = text.split('\n').slice(kind === 'csv' ? 1 : 4).join('\n');
        }
        parts.push(new Blob([text]));
        count += rows.length;
        query.page++;
        if (count < total) return take();
        downloadRows(kind, parts, options.g);
      });
    }
    take().then(stop, function () {
      stop();
      flash('Export interrupted. Refresh and try again.', window.innerWidth / 2, 180);
    });
  }
  function saveRows(kind) {
    if (kind.slice(0, 4) === 'all-') { saveMatches(kind.slice(4)); return; }
    var rows = pickedN ? pickedRows() : VIEW;
    downloadRows(kind, [asText(kind, rows)], S.google);
  }
  function downloadRows(kind, parts, google) {
    var type = { csv: 'text/csv', json: 'application/json', md: 'text/markdown' }[kind];
    var link = document.createElement('a'), url = URL.createObjectURL(new Blob(parts, { type: type + ';charset=utf-8' }));
    link.href = url;
    link.download = 'site-quality-' + (google ? 'google-visits-' : '') + utcToday() + '.' + kind;
    document.body.appendChild(link); link.click(); link.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
  }
  // What the bottom panel's open tab shows for a page, as lines with a tab between name and figure.
  function paneText(r) {
    var out = [cfg.origin + r[F.PATH]], d = L.detail(r, S.google), visits = r[F.VISITS], shown = S.google ? r[F.GOOGLE] : visits;
    function line() { out.push(Array.prototype.slice.call(arguments).join('\t')); }
    function group(title, who, total, rows) { out.push(''); line(title, who + ' ' + total); rows.forEach(function (x) { line(x[0], x[1]); }); }
    var who = S.google ? 'Google visits' : 'Human visits';
    var time = TIME.map(function (t, i) { return [t[0], d.time[i]]; });
    if (S.dtab === 1) {
      var both = lines[r[F.PATH]], s = both ? (S.google ? both.google : both.all) : null;
      if (!s) return out[0];
      line(timeNote(s));
      line('Days', who, 'Time on page', 'Quick exits', 'Reached end');
      line(periodLabel(), s.now[0], clock(s.now[1]), pct(s.now[2]), pct(s.now[3]));
      for (var i = 0; i < s.v.length; i++) line(stepDays(s, i), s.v[i], clock(s.t[i]), pct(s.q[i]), pct(s.e[i]));
    } else if (S.dtab === 2) group('Time on page', who, shown, time);
    else if (S.dtab === 3) group('How far readers get', who, shown, DEPTH.map(function (n, i) { return [n, d.depth[i]]; }));
    else if (S.dtab === 4) group('Visits by source', 'Human visits', visits, SOURCE.map(function (x) { return [x[1], d.source[x[0]]]; }));
    else {
      line('Quality', L.QUALITY[r[P.CLS]] || '');
      line('Score', r[P.SCORE] == null ? '' : r[P.SCORE]);
      line('Reason', r[P.WHY] ? whyAll(r) : r[P.CLS] === 0 && timedOf(r) ? progressText(r, outlook()).join(' ') : '');
      if (linked()) line('Index status', said[r[F.COV]] || (r[F.IDX] === 1 ? 'Yes' : r[F.IDX] === 2 ? 'No' : ''));
      line('Words', r[F.WORDS] == null ? '' : r[F.WORDS]); line('Published', year(r)); line('Last changed', L.day(r[F.MOD]));
      if (r[F.PLAN] && r[F.PLAN] < 6) line('Plan', L.PLANS[r[F.PLAN]]);
      if (r[F.NOTE]) line('Note', r[F.NOTE]);
      if (r[F.PDONE]) { line('Done', L.day(r[F.PDONE])); line('Score before', r[P.WAS] == null ? '' : r[P.WAS]); }
      if (linked()) {
        var days = periodLabel().replace(/^L/, 'l');
        function known(v) { return v == null ? '' : v; }
        line('Impressions, ' + days, known(r[F.IMPR])); line('Clicks, ' + days, known(r[F.CLICKS]));
        line('Clicks, last 3 months', known(r[F.RC])); line('Clicks, last 12 months', known(r[F.YC])); line('Impressions, last 12 months', known(r[F.YI]));
        line('Average place in Google', r[F.POS] == null ? '' : r[F.POS] / 10); line('Last read by Google', L.day(r[F.READ]));
      }
      line('Human visits', visits); line('From Google', r[F.GOOGLE]); line('Median time on page', clock(r[P.MED]));
      line('Quick exits', pct(r[P.QUICK])); line('Clicked through', pct(r[P.WENT])); line('Reached end', pct(r[P.END]));
      group('Time on page', who, shown, time);
    }
    return out.join('\n');
  }

  // ---------- the live sign of visits

  var SRC_WORDS = { 1: 'from Google', 2: 'from another search engine', 3: 'from another site', 4: 'from this site', 5: 'from an AI assistant' };
  // "12 seconds ago", read on the server's clock. Nothing once it is a day old.
  function agoText(at) {
    var s = Math.max(0, Math.round(Date.now() / 1000 - live.skew - at));
    if (s < 60) return s + (s === 1 ? ' second ago' : ' seconds ago');
    var m = Math.floor(s / 60);
    if (m < 60) return m + (m === 1 ? ' minute ago' : ' minutes ago');
    var h = Math.floor(m / 60);
    return h < 24 ? h + (h === 1 ? ' hour ago' : ' hours ago') : '';
  }
  // The last arrival on the site, for the right-hand end of the green band: when, where from, which page.
  // short: without where the visit came from, for a band that has little room.
  function latestHtml(short) {
    var l = live.latest, ago = l ? agoText(l.at) : '';
    if (!ago) return '';
    var row = l.pid > 0 ? byPid[l.pid] : byPath[l.path], path = row ? row[F.PATH] : l.path;
    return '<span>Latest visit ' + ago + (!short && SRC_WORDS[l.src] ? ', ' + SRC_WORDS[l.src] : '') + '</span>' + (path ? '<b title="' + esc(path) + '">' + esc(path) + '</b>' : '');
  }
  function drawLatest() { fitLatest(); }
  // The latest visit is shown only where the green band has the room on screen: in full, else without where the
  // visit came from, else not at all. On a narrow window the band's right-hand end is out of view, and half a
  // sentence would be worse than none.
  function fitLatest() {
    var x = root.querySelector('.esq-latest');
    if (!x) return;
    var cell = x.parentNode, end = el.grid.scrollLeft + el.grid.clientWidth, taken = 0;
    // What the band already says at its left, on the same line: its name.
    Array.prototype.forEach.call(cell.children, function (c) { if (c !== x) taken += c.offsetWidth + 8; });
    var room = cell.offsetLeft + cell.offsetWidth <= end + 1 ? cell.offsetWidth - taken - 28 : 0;
    // The words must fit as they are; the address after them takes what room is left and ends in dots, or is left out.
    function fits() {
      var line = x.querySelector('span'), path = x.querySelector('b');
      if (!line || line.offsetWidth > room) return false;
      if (path) {
        var left = room - line.offsetWidth - 6;
        if (left >= 80) path.style.maxWidth = left + 'px'; else x.removeChild(path);
      }
      return true;
    }
    x.style.visibility = 'hidden';
    x.innerHTML = latestHtml(false);
    if (!fits()) x.innerHTML = latestHtml(true);
    if (fits()) x.style.visibility = '';
  }
  // Beside "Collecting": how many people arrived in the last hour.
  function drawLately() {
    el.lately.textContent = live.hour > 0 ? num(live.hour) + (live.hour === 1 ? ' visit' : ' visits') + ' in the last hour' : '';
    el.collect.classList.toggle('alive', live.hour > 0);
  }
  function coolDown() {
    var now = Date.now(), any = false;
    Object.keys(hot).forEach(function (k) { if (hot[k] <= now) { delete hot[k]; any = true; } });
    if (any) draw();
  }
  // Takes what changed since the last answer: the figures of those pages are put into their rows, and a row a
  // person has just arrived on is lit for a few seconds.
  function takeLive(a, sent) {
    if (!a || !a.now) return;
    live.skew = Date.now() / 1000 - a.now;
    live.since = a.now;
    live.hour = a.hour || 0;
    if (a.latest) live.latest = a.latest;
    var changedVerdict = false, any = false, arrived = false, until = Date.now() + 9000;
    (a.pages || []).forEach(function (p) {
      var r = p[0] > 0 ? byPid[p[0]] : byPath[p[1]];
      if (!r) return;   // an address the summary does not hold yet: the next summary brings it
      if (p[5] > (r[F.GOOGLE] || 0) && ((r[F.SIGNS] | r[F.GSIGNS]) & 28)) {
        // A fresh Google visit supersedes an absence flag before the next summary is built.
        [L.fields(false), L.fields(true)].forEach(function (f) {
          r[f.SIGNS] &= ~28;
          if (r[f.WHY] === 1) r[f.WHY] = 0;
          if (r[f.CLS] === 4) r[f.CLS] = 0;
        });
        changedVerdict = true;
      }
      if (p.length > 13 && ((r[F.SCORE] == null && p[12] >= about.min) || (r[F.GSCORE] == null && p[13] >= about.min))) changedVerdict = true;
      r[F.VISITS] = p[4]; r[F.GOOGLE] = p[5]; r[F.MED] = p[6]; r[F.QUICK] = p[7]; r[F.END] = p[8];
      r[F.GMED] = p[9]; r[F.GQUICK] = p[10]; r[F.GEND] = p[11];
      if (p.length > 13) timedNow[r[F.PATH]] = [p[12], p[13]];
      any = true;
      if (p[2] > sent && p[2] > a.now - 30) { hot[r[F.PATH]] = until; arrived = true; }
    });
    drawLately();
    drawLatest();
    if (!any) return;
    live.changed = true;
    if (changedVerdict) {
      sift();
      show(true);
      if (!live.rebuilding) {
        live.rebuilding = true;
        build(null, true).then(function () { live.rebuilding = false; });
      }
    }
    draw();
    if (selRow && S.dtab !== 1) drawDetail();
    if (arrived) {
      el.collect.classList.remove('ping');
      void el.collect.offsetWidth;   // lets the ring start again when visits follow each other closely
      el.collect.classList.add('ping');
      setTimeout(coolDown, 9100);
    }
  }
  var askingLive = false;
  function askLive() {
    // Not while the tab is hidden, and not while the figures of other days are on their way.
    if (askingLive || document.hidden || !DATA || root.classList.contains('esq-busy')) return;
    askingLive = true;
    var sent = live.since, params = { live: 1, since: sent, period: spanKey() };
    function done(a) { askingLive = false; takeLive(a, sent); }
    function slow() { return api('live', params).then(done, function () { askingLive = false; }); }
    if (!cfg.fast || fastOff) { slow(); return; }
    var body = new URLSearchParams();
    body.set('k', cfg.fast.pass);
    Object.keys(params).forEach(function (k) { body.set(k, params[k]); });
    fetch(cfg.fast.url, { method: 'POST', credentials: 'omit', body: body })
      .then(function (a) { if (a.status !== 200) throw new Error('light entrance'); return a.json(); })
      .then(done, function () { fastOff = true; slow(); });
  }
  // Asks every 12 seconds through the light entrance (it answers in a few thousandths of a second and loads no
  // plugins), every 30 where only the dashboard's own way is open.
  function liveLoop() {
    askLive();
    setTimeout(liveLoop, cfg.fast && !fastOff ? 12000 : 30000);
  }
  function wireLive() {
    setTimeout(liveLoop, 1500);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) askLive(); });
    // "12 seconds ago" counts on by itself while it is that fresh; older words change less often.
    var ticks = 0;
    setInterval(function () {
      ticks++;
      var l = live.latest;
      if (l && (Date.now() / 1000 - live.skew - l.at < 61 || ticks % 15 === 0)) drawLatest();
    }, 1000);
    // Visits were seen arriving: now and then the whole summary is made afresh, so the verdicts follow.
    setInterval(function () { if (live.changed && !document.hidden) build(); }, 300000);
  }

  // ---------- the panel that says, once, what is ready on the first day and what is still to come

  var greeted = false;
  function hello() {
    var g = cfg.google || {};
    if (paged() || greeted || !cfg.hello || !DATA || !DATA.length || S.range || !linked() || !g.end || !g.days || working) return;
    greeted = true;
    var c = L.counts(DATA, false), o = outlook(), thinAt = about.thin || 300, noClicks = 0, thin = 0, indexed = 0;
    o.g = false;
    DATA.forEach(function (r) { if (r[F.CLICKS] === 0) noClicks++; if (r[F.WORDS] != null && r[F.WORDS] < thinAt) thin++; if (r[F.IDX] === 1) indexed++; });
    function pages(n, one, many) { return '<li><b>' + num(n) + '</b> ' + (n === 1 ? one : many) + '</li>'; }
    // What is in order comes first, then what to look at.
    var ready = (indexed ? pages(indexed, 'page indexed by Google', 'pages indexed by Google') : '') +
      (c.r5 ? pages(c.r5, 'page is not indexed by Google', 'pages are not indexed by Google') : '') +
      (noClicks ? pages(noClicks, 'page had no Google clicks in the last ' + g.days + ' days', 'pages had no Google clicks in the last ' + g.days + ' days') : '') +
      (thin ? pages(thin, 'page has fewer than ' + thinAt + ' words', 'pages have fewer than ' + thinAt + ' words') : '');
    var coming = '<li>Reading time and scores appear once a page gets <b>' + o.min + '</b> real human visits.</li>' +
      '<li>Pages with lighter traffic still show their full Search Console data.</li>';
    var veil = document.createElement('div');
    veil.className = 'esq-veil';
    veil.innerHTML = '<div class="esq-hello" role="dialog" aria-modal="true" aria-labelledby="esq-hello-t"><h2 id="esq-hello-t">You’re all set. Here’s where to start.</h2>' +
      (ready ? '<section class="g"><header><b>' + icon(I.search, 13, 'currentColor', 2.6) + 'Already spotted on your site</b><span>Ready now</span></header><ul>' + ready + '</ul></section>' : '') +
      '<section class="m"><header><b>' + icon(I.clock, 13, 'currentColor', 2.6) + 'Live engagement tracking</b><span>Active</span></header><ul>' + coming + '</ul></section>' +
      '<footer>' + (c.r5 ? '<button type="button" class="go" data-hello="go">View ' + num(c.r5) + (c.r5 === 1 ? ' unindexed page' : ' unindexed pages') + '</button>' : '') +
      '<button type="button" data-hello="close">Open dashboard</button></footer></div>';
    function shut(go) {
      veil.remove();
      document.removeEventListener('keydown', key);
      cfg.hello = false;
      api('welcomed');
      if (go) setTab('r5');
    }
    function key(e) { if (e.key === 'Escape') shut(false); }
    veil.addEventListener('click', function (e) {
      e.stopPropagation();
      var t = e.target.closest('[data-hello]');
      if (t) shut(t.getAttribute('data-hello') === 'go');
    });
    document.addEventListener('keydown', key);
    root.appendChild(veil);
    var first = veil.querySelector('button');
    if (first) first.focus();
  }

  // ---------- the big graph: the site's quality over time, where the list and the pane under it are

  // The six figures above the graph, and the four small graphs under it with a colour each.
  var TILES = [['s', 4, 'User Experience'], ['t', 1, 'Time on page'], ['q', 2, 'Quick exits'], ['k', 5, 'Clicked through'], ['e', 3, 'Reached end'], ['v', 0, '']];
  var MINI = [['t', 1, 'Time on page', '#4f78e0'], ['q', 2, 'Quick exits', '#f08a24'], ['k', 5, 'Clicked through', '#8b6ae0'], ['v', 0, '', '#1aa3a8']];
  var BAND = { 1: '#fbdde3', 2: '#fff3df', 3: '#e5f6ee' };

  // A line through the points that bends gently and never swings past the figures it joins.
  function smooth(p) {
    function f(v) { return v.toFixed(1); }
    var n = p.length, d = 'M' + f(p[0][0]) + ' ' + f(p[0][1]), i;
    if (n < 3) return d + (n === 2 ? 'L' + f(p[1][0]) + ' ' + f(p[1][1]) : '');
    var dx = [], m = [], t = [];
    for (i = 0; i < n - 1; i++) { dx[i] = p[i + 1][0] - p[i][0]; m[i] = (p[i + 1][1] - p[i][1]) / dx[i]; }
    t[0] = m[0]; t[n - 1] = m[n - 2];
    for (i = 1; i < n - 1; i++) t[i] = m[i - 1] * m[i] <= 0 ? 0 : 3 * (dx[i - 1] + dx[i]) / ((2 * dx[i] + dx[i - 1]) / m[i - 1] + (dx[i] + 2 * dx[i - 1]) / m[i]);
    for (i = 0; i < n - 1; i++) {
      d += 'C' + f(p[i][0] + dx[i] / 3) + ' ' + f(p[i][1] + t[i] * dx[i] / 3) + ' ' + f(p[i + 1][0] - dx[i] / 3) + ' ' + f(p[i + 1][1] - t[i + 1] * dx[i] / 3) + ' ' + f(p[i + 1][0]) + ' ' + f(p[i + 1][1]);
    }
    return d;
  }
  // The steps of a timeline that have a figure, as runs of neighbours: a step without one breaks the line.
  function runs(vals, x, y) {
    var out = [], run = null;
    for (var i = 0; i < vals.length; i++) {
      if (vals[i] == null) { run = null; continue; }
      if (!run) { run = []; out.push(run); }
      run.push([x(i), y(vals[i])]);
    }
    return out;
  }
  // The lines and soft fills of those runs, down to the height "floor". A step alone is a dot.
  function strokes(list, floor, line, fill) {
    return list.map(function (run) {
      if (run.length === 1) return '<circle cx="' + run[0][0].toFixed(1) + '" cy="' + run[0][1].toFixed(1) + '" r="3" ' + line.replace('stroke=', 'fill=').replace('fill="none"', '') + '></circle>';
      var d = smooth(run);
      return '<path d="' + d + 'L' + run[run.length - 1][0].toFixed(1) + ' ' + floor + 'L' + run[0][0].toFixed(1) + ' ' + floor + 'z" ' + fill + '></path><path d="' + d + '" fill="none" ' + line + '></path>';
    }).join('');
  }

  // Lines the person can lay over the score, each in a colour of On-Page.ai's own charts: the visits by people,
  // the ones from Google and the programs kept out of the figures, day by day whatever the graph's step, read on
  // one scale of their own at the right, so the three can be compared; and the site score, read on the score's scale. None is drawn until its box is ticked; that is kept in this browser.
  var OVER = [['hv', 'Human visits', '#387abb', '1 6', 3.2], ['gv', 'Google visits', '#5e35b1', '1 6', 3.2], ['bv', 'Bots filtered', '#f48668', '1 6', 3.2], ['ss', 'Site score', '#303778', '7 5', 2]];
  function lineOn(k) { return UI.lines[k] === true; }
  // Their figures. Visits: one per day. A day before the measuring began has none, and neither has today, which
  // is not over yet. Site score: one per step; a step without kept pages by level has none, and the last step's
  // is the one on the screen now.
  function overVals(s) {
    var both = about.site, start = dayNumber(s.start), first = about.first ? dayNumber(about.first) : start, n = s.v.length, days = n * s.step;
    function daily(list) { return (list || []).map(function (v, d) { return start + d < first || d >= days - 1 ? null : v; }); }
    var ss = (s.p || []).map(function (c) { return c ? L.siteScore({ good: c[0], fair: c[1], low: c[2], scored: c[3] }) : null; });
    while (ss.length < n) ss.push(null);
    if (!S.range && counts) ss[n - 1] = L.siteScore(counts);
    return { hv: daily(both.all.dv), gv: daily(both.google.dv), bv: daily(both.bots), ss: ss };
  }
  function anyOf(list) { for (var i = 0; i < list.length; i++) if (list[i] != null) return true; return false; }
  // The top of the visits' scale: a round figure at or over the most visits of a step, that halves evenly.
  function roundTop(most) {
    if (most <= 4) return 4;
    var p = Math.pow(10, Math.floor(Math.log(most) / Math.LN10 + 1e-9)), m = most / p;
    return (m <= 1 ? 1 : m <= 2 ? 2 : m <= 4 ? 4 : m <= 6 ? 6 : m <= 8 ? 8 : 10) * p;
  }
  // A short piece of a line, for the names above the graph and the card under the pointer.
  function lineKey(c) {
    return '<svg width="22" height="8" viewBox="0 0 22 8" aria-hidden="true"><path d="M2 4H20" fill="none" stroke="' + c[2] + '" stroke-width="' + c[4] + '" stroke-linecap="round" stroke-dasharray="' + c[3] + '"></path></svg>';
  }
  // The names of the lines, above the graph. The score's own line is always there; the others switch on and off.
  function legend(s) {
    var over = overVals(s);
    return '<div class="esq-legend" role="group" aria-label="Lines on the graph"><span class="k">' + lineKey([0, 0, QCOLOR[levelOf(siteScore(s))] || '#c3cad8', 'none', 4]) + 'User Experience</span>' +
      OVER.filter(function (c) { return anyOf(over[c[0]]); }).map(function (c) {
        var on = lineOn(c[0]);
        return '<button type="button" class="k" data-line="' + c[0] + '" aria-pressed="' + on + '"' + tipOf(TIPS[c[0]]) + '>' +
          '<i class="box" style="' + (on ? 'background:' + c[2] + ';box-shadow:none' : '') + '">' + (on ? icon(I.check, 10, '#fff', 3.4) : '') + '</i>' + lineKey(c) + c[1] + '</button>';
      }).join('') + '</div>';
  }

  // The huge graph: the score from 0 to 100 on three soft bands, the line in the colour of the level it is in.
  var bigAt = null;   // what the pointer needs to find the step under it
  function bigPlot(s, w, h) {
    var over = overVals(s), most = 0, vals = s.s, n = vals.length, i;
    // The visits' scale at the right, with its name over it, while one of their lines is shown: as high as the
    // busiest day of the lines that are.
    var scale = false;
    ['hv', 'gv', 'bv'].forEach(function (k) {
      if (!lineOn(k) || !anyOf(over[k])) return;
      scale = true;
      over[k].forEach(function (v) { if (v > most) most = v; });
    });
    var top = roundTop(most);
    var Lm = 38, Rm = scale ? Math.max(40, num(top).length * (7 + textPlus * .6) + 16) : 10, T = scale ? 24 : 8, B = 26, pw = w - Lm - Rm, ph = h - T - B;
    var low = about.low || 50, good = about.good || 70;
    // The first step sits on the left edge and the last on the right one, so the line runs the whole width.
    function x(i) { return Lm + pw * (n > 1 ? i / (n - 1) : 0.5); }
    // A share of the timeline's width, as shadeOf() gives it, on that same scale.
    function xs(part) { return Lm + pw * Math.max(0, Math.min(1, n > 1 ? (part * n - 0.5) / (n - 1) : part)); }
    function y(v) { return T + ph * (1 - v / 100); }
    function band(from, to, lv, name) {
      return '<rect x="' + Lm + '" y="' + y(to).toFixed(1) + '" width="' + pw + '" height="' + (y(from) - y(to)).toFixed(1) + '" fill="' + BAND[lv] + '"></rect>' +
        (y(from) - y(to) > 26 ? '<text class="bn" x="' + (Lm + 10) + '" y="' + (y(to) + 17).toFixed(1) + '" fill="' + INK[lv] + '">' + name + '</text>' : '');
    }
    function yv(v) { return T + ph * (1 - v / top); }
    // A day's place. A step's point stands on the last of its days, so by week the days run up to each week's
    // point, and the few days before the first week's point fall outside the graph.
    function xd(d) { return n > 1 ? Lm + pw * (d - (s.step - 1)) / (s.step * (n - 1)) : x(0); }
    var shade = shadeOf(s), marks = '';
    // One colour per level, changing where the line crosses from one band into the next.
    var defs = '<defs><linearGradient id="esq-lv" gradientUnits="userSpaceOnUse" x1="0" y1="' + T + '" x2="0" y2="' + (T + ph) + '">' +
      [[0, 3], [1 - good / 100, 3], [1 - good / 100, 2], [1 - low / 100, 2], [1 - low / 100, 1], [1, 1]].map(function (g) { return '<stop offset="' + g[0] + '" stop-color="' + QCOLOR[g[1]] + '"></stop>'; }).join('') +
      '</linearGradient>' +
      // The same colours for the soft fill under the line, fainter the further down it goes.
      '<linearGradient id="esq-lvf" gradientUnits="userSpaceOnUse" x1="0" y1="' + T + '" x2="0" y2="' + (T + ph) + '">' +
      [[0, 3, .3], [1 - good / 100, 3, .3], [1 - good / 100, 2, .3], [1 - low / 100, 2, .22], [1 - low / 100, 1, .1], [1, 1, .02]].map(function (g) { return '<stop offset="' + g[0] + '" stop-color="' + QCOLOR[g[1]] + '" stop-opacity="' + g[2] + '"></stop>'; }).join('') +
      '</linearGradient></defs>';
    var last = -1;
    for (i = 0; i < n; i++) if (vals[i] != null) last = i;
    // Along the bottom: about a dozen days, evenly apart.
    var every = Math.max(1, Math.ceil(n / 13)), axis = '';
    for (i = 0; i < n; i += every) {
      axis += '<path class="tk" d="M' + x(i).toFixed(1) + ' ' + (T + ph) + 'v4"></path><text class="ax" x="' + x(i).toFixed(1) + '" y="' + (T + ph + 18) + '" text-anchor="middle">' + shortDay(dayAfter(s.start, i * s.step)) + '</text>';
    }
    [0, low, good, 100].forEach(function (v) { marks += '<text class="ax" x="' + (Lm - 8) + '" y="' + (y(v) + 4).toFixed(1) + '" text-anchor="end">' + v + '</text>'; });
    if (scale) {
      [0, top / 2, top].forEach(function (v) { marks += '<text class="ax" x="' + (Lm + pw + 8) + '" y="' + (yv(v) + 4).toFixed(1) + '">' + num(v) + '</text>'; });
      marks += '<text class="ax an" x="' + w + '" y="11" text-anchor="end">Visits a day</text>';
    }
    // The dotted lines. The site score joins the days it was kept on; the visits break where nothing was measured.
    var lines = OVER.map(function (c) {
      var list = over[c[0]];
      if (!lineOn(c[0]) || !anyOf(list)) return '';
      var pieces;
      if (c[0] === 'ss') { pieces = [[]]; list.forEach(function (v, k) { if (v != null) pieces[0].push([x(k), y(v)]); }); }
      else pieces = runs(list.map(function (v, d) { return d < s.step - 1 ? null : v; }), xd, yv);
      return pieces.map(function (run) {
        if (run.length === 1) return '<circle cx="' + run[0][0].toFixed(1) + '" cy="' + run[0][1].toFixed(1) + '" r="3.5" fill="' + c[2] + '" stroke="#fff" stroke-width="1.5"></circle>';
        return '<path d="' + smooth(run) + '" fill="none" stroke="' + c[2] + '" stroke-width="' + c[4] + '" stroke-linecap="round" stroke-linejoin="round" stroke-dasharray="' + c[3] + '"></path>';
      }).join('');
    }).join('');
    bigAt = { s: s, x: x, y: y, xd: xd, Lm: Lm, pw: pw, floor: T + ph, top: T, over: over };
    var sa = shade ? xs(shade[0]) : 0, sb = shade ? xs(shade[1]) : 0;
    return '<svg class="esq-bigplot" width="' + w + '" height="' + h + '" role="img" aria-label="' + esc('Score by ' + (s.step === 1 ? 'day' : 'week')) + '">' + defs +
      band(good, 100, 3, 'GOOD') + band(low, good, 2, 'FAIR') + band(0, low, 1, 'LOW') +
      (shade ? '<rect class="sh" x="' + sa.toFixed(1) + '" y="' + T + '" width="' + (sb - sa).toFixed(1) + '" height="' + ph + '"></rect>' +
        (sb - sa > 90 ? '<text class="shn" x="' + ((sa + sb) / 2).toFixed(1) + '" y="' + (T + 20) + '" text-anchor="middle">' + periodLabel() + '</text>' : '') : '') +
      strokes(runs(vals, x, y), T + ph, 'stroke="url(#esq-lv)" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"', 'fill="url(#esq-lvf)"') +
      lines +
      (last >= 0 ? '<circle cx="' + x(last).toFixed(1) + '" cy="' + y(vals[last]).toFixed(1) + '" r="5.5" fill="' + QCOLOR[levelOf(vals[last])] + '" stroke="#fff" stroke-width="2"></circle>' : '') +
      marks + axis + '<path class="drop" d=""></path><circle class="at" r="7" cx="-20" cy="-20"></circle></svg>';
  }
  // One of the four small graphs: its name, the figure of the chosen days, a line in its own colour.
  function miniPlot(s, c, w, h) {
    var vals = s[c[0]], n = vals.length, lo = Infinity, hi = -Infinity, i, last = -1;
    for (i = 0; i < n; i++) if (vals[i] != null) { last = i; if (vals[i] < lo) lo = vals[i]; if (vals[i] > hi) hi = vals[i]; }
    if (last < 0) return '<div class="esq-empty" style="height:' + h + 'px">Not enough visits</div>';
    if (c[0] === 'v') lo = 0;
    var room = (hi - lo) * 0.18 || Math.max(1, hi * 0.1);
    hi += room; if (c[0] !== 'v') lo = Math.max(0, lo - room);
    function x(k) { return 6 + (w - 12) * (k + 0.5) / n; }
    function y(v) { return h - 2 - (v - lo) / (hi - lo) * (h - 10); }
    return '<svg width="' + w + '" height="' + h + '" role="img" aria-label="' + esc((c[2] || chartName(c)) + ' by ' + (s.step === 1 ? 'day' : 'week')) + '">' +
      strokes(runs(vals, x, y), h, 'stroke="' + c[3] + '" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"', 'fill="' + c[3] + '" opacity=".14"') +
      '<circle cx="' + x(last).toFixed(1) + '" cy="' + y(vals[last]).toFixed(1) + '" r="4" fill="' + c[3] + '" stroke="#fff" stroke-width="1.5"></circle></svg>';
  }
  function drawBig() {
    var s = siteNow();
    var head = '<header class="esq-bh"><button type="button" class="esq-back" data-go="urls">' + icon(I.left, 14, 'currentColor', 2.4) + 'Back to the URLs</button>' +
      '<h2>User Experience over time</h2>' + (s ? '<span>' + timeNote(s) + '</span>' : '') + '</header>';
    if (!s) { el.big.innerHTML = head + '<div class="esq-empty esq-bnone">Not enough visits</div>'; return; }
    var score = siteScore(s), before = siteScore(s, 'was');
    var tiles = '<div class="esq-tiles">' + TILES.map(function (c) {
      var now = c[0] === 's' ? score : s.now[c[1]], was = c[0] === 's' ? before : (s.was ? s.was[c[1]] : null);
      return '<div><span>' + chartName(c) + '</span><b' + (c[0] === 's' && now != null ? ' style="color:' + INK[levelOf(now)] + '"' : '') + '>' + (say(c[0], now) || '&nbsp;') + '</b>' + (wasChip(c[0], now, was) || '<i class="esq-was">&nbsp;</i>') + '</div>';
    }).join('') + '</div>';
    var w = el.big.clientWidth - 32, small = 64, mw = Math.floor((w - 36) / 4) - 26;
    el.big.innerHTML = head + tiles + legend(s) + '<div class="esq-bwrap"></div>' +
      '<div class="esq-minis">' + MINI.map(function (c) {
        return '<div><header><span>' + chartName(c) + '</span><b style="color:' + c[3] + '">' + say(c[0], s.now[c[1]]) + '</b></header>' + miniPlot(s, c, mw, small) + '</div>';
      }).join('') + '</div>';
    // The graph takes the height that is left between the figures above it and the four small graphs under it.
    var wrap = el.big.querySelector('.esq-bwrap');
    wrap.innerHTML = bigPlot(s, w, Math.max(170, wrap.clientHeight)) + '<div class="esq-tip" role="status"></div>';
    wireBig();
  }
  // Resting on the graph shows that step: a ring on the line, a dashed line down to its day, and a small card.
  function wireBig() {
    var svg = el.big.querySelector('.esq-bigplot'), tip = el.big.querySelector('.esq-tip');
    if (!svg || !tip || !bigAt) return;
    var at = svg.querySelector('.at'), drop = svg.querySelector('.drop'), b = bigAt, s = b.s, n = s.s.length;
    function off() { tip.style.display = 'none'; at.setAttribute('cx', -20); drop.setAttribute('d', ''); }
    svg.addEventListener('mouseleave', off);
    svg.addEventListener('mousemove', function (e) {
      var box = svg.getBoundingClientRect(), part = (e.clientX - box.left - b.Lm) / b.pw, i = Math.round(part * (n - 1));
      // With a line of visits laid over the score the pointer goes day by day; without one, step by step.
      var byDay = lineOn('hv') || lineOn('gv') || lineOn('bv'), d = -1, any = byDay || lineOn('ss');
      if (byDay) {
        d = Math.round(part * s.step * (n - 1)) + s.step - 1;
        if (d < s.step - 1 || d >= n * s.step) { off(); return; }
        i = Math.floor(d / s.step);
      }
      if (i < 0 || i >= n) { off(); return; }
      var v = s.s[i], px = b.x(i), py = v == null ? b.floor : b.y(v), lv = levelOf(v), dx = byDay ? b.xd(d) : px;
      at.setAttribute('cx', v == null ? -20 : px.toFixed(1)); at.setAttribute('cy', py.toFixed(1));
      at.setAttribute('stroke', v == null ? 'none' : QCOLOR[lv]);
      drop.setAttribute('d', 'M' + dx.toFixed(1) + ' ' + (v == null || dx !== px ? b.top : py + 7).toFixed(1) + 'V' + b.floor);
      var week = shortDay(dayAfter(s.start, i * s.step));
      // Nothing laid over the score: the card as it always was. Otherwise one line of the card for each line of the graph.
      tip.innerHTML = '<b>' + (byDay ? shortDay(dayAfter(s.start, d)) + (s.step === 7 ? ', week of ' + week : '') : (s.step === 7 ? 'Week of ' : '') + week) + '</b>' +
        (!any ? '<span>' + (v == null ? 'Not enough visits' : 'Score <b style="color:' + INK[lv] + '">' + v + '</b>') + '</span><span>' + num(s.v[i]) + (s.v[i] === 1 ? ' visit' : ' visits') + '</span>'
          : '<span class="kr">' + lineKey([0, 0, v == null ? '#c3cad8' : QCOLOR[lv], 'none', 4]) + 'User Experience' + (v == null ? '<em>Not enough visits</em>' : '<b style="color:' + INK[lv] + '">' + v + '</b>') + '</span>' +
            OVER.map(function (c) {
              var f = lineOn(c[0]) ? b.over[c[0]][c[0] === 'ss' ? i : d] : null;
              return f == null ? '' : '<span class="kr">' + lineKey(c) + c[1] + '<b>' + num(f) + '</b></span>';
            }).join(''));
      tip.style.display = 'block';
      // Above the point and to its left, or wherever there is room for it.
      var tw = tip.offsetWidth, th = tip.offsetHeight, left = px - tw - 14, top = py - th - 14;
      tip.style.left = (left < b.Lm ? px + 14 : left) + 'px';
      tip.style.top = Math.max(0, top) + 'px';
    });
  }

  // ---------- "How is this worked out?": the three rules, and this site's own visits counted by them

  // A panel over the screen. Closes with its X, a press beside it, or Escape. Returns the panel's own box.
  function overlay(cls, html, label) {
    var veil = document.createElement('div');
    veil.className = 'esq-veil';
    veil.innerHTML = '<div class="' + cls + '" role="dialog" aria-modal="true" aria-label="' + label + '">' + html + '</div>';
    function shut() { veil.remove(); document.removeEventListener('keydown', key); }
    function key(e) { if (e.key === 'Escape') shut(); }
    veil.addEventListener('click', function (e) {
      e.stopPropagation();
      if (e.target === veil || e.target.closest('[data-shut]')) shut();
    });
    document.addEventListener('keydown', key);
    root.appendChild(veil);
    veil.shut = shut;
    return veil;
  }
  function closeX() { return '<button type="button" class="esq-x" data-shut="1" aria-label="Close" title="Close">' + icon(I.close, 20, 'currentColor', 2) + '</button>'; }

  var HOW_TIME = ['Under 5 s', '5 to 10 s', '10 to 15 s', '15 to 20 s', '20 to 30 s', '30 to 45 s', '45 to 60 s', 'A minute or more'];
  function openHow() {
    var both = about.site || {}, s = siteNow(), other = S.google ? both.all : both.google, credit = (about.credit || [0, 10, 25, 40, 55, 75, 90]).concat([100]);
    var dist = s && s.dist ? s.dist : credit.map(function () { return 0; }), most = Math.max.apply(null, dist.concat([1]));
    var n = s ? s.now[6] || 0 : 0, score = siteScore(s), need = about.site_min || 30;
    var host = String(cfg.site).replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, '');
    function rule(k, bold, rest) { return '<li><i>' + k + '</i><p><b>' + bold + '</b>' + rest + '</p></li>'; }
    var rows = HOW_TIME.map(function (name, i) {
      var lv = levelOf(credit[i]);
      return '<div><span>' + name + '</span><b style="color:' + INK[lv] + '">' + credit[i] + '</b><u>' + (dist[i] ? '<i style="width:' + (100 * dist[i] / most) + '%;background:' + QCOLOR[lv] + '"></i>' : '') + '</u><b>' + num(dist[i]) + '</b></div>';
    }).join('');
    var otherScore = siteScore(other), otherN = other ? other.now[6] || 0 : 0;
    // The site score's own table: the pages by level, what each counts, and the pages that are left out.
    var site = L.siteScore(counts), judged = counts.good + counts.fair + counts.low, mostPages = Math.max(counts.good, counts.fair, counts.low, counts.nev, counts.dor, 1);
    function level(name, lv, worth, pages) {
      return '<div><span>' + name + '</span><b' + (lv ? ' style="color:' + INK[lv] + '"' : '') + '>' + worth + '</b><u>' + (pages ? '<i style="width:' + (100 * pages / mostPages) + '%;background:' + (lv ? QCOLOR[lv] : '#c3cad8') + '"></i>' : '') + '</u><b>' + num(pages) + '</b></div>';
    }
    var veil = overlay('esq-how', '<header><h2>How the scores are worked out</h2>' + closeX() + '</header>' +
      '<div class="esq-htabs" role="tablist"><button type="button" role="tab" data-how-tab="site" class="on" aria-selected="true">Site score</button><button type="button" role="tab" data-how-tab="ux" aria-selected="false">User Experience</button></div>' +
      '<div class="esq-hcols" data-how-pane="site"><div>' +
        '<ol>' +
          rule(1, 'Every page with a level counts:', ' a good page 100, a fair page ' + L.SITE_FAIR + ', a low quality page 0.') +
          rule(2, 'The site score is the average of those pages.', '') +
        '</ol><p class="box">Pages still gathering visitor data are left out.</p></div>' +
        '<div class="esq-htable" style="--esq-vw:' + Math.max(40, num(mostPages).length * 9 + 4) + 'px"><h3>' + esc(host) + ', ' + periodLabel().replace(/^Last/, 'last') + ', ' + (S.google ? 'Google visits' : 'all visits') + '</h3>' +
          '<div class="hd"><span>Level</span><span>Counts</span><span>Pages</span></div>' +
          level('Good', 3, 100, counts.good) + level('Fair', 2, L.SITE_FAIR, counts.fair) + level('Low quality', 1, 0, counts.low) + (linked() ? level(L.QUALITY[4], 0, '', counts.dor) : '') + level('Not enough visits', 0, '', counts.nev) +
          '<footer><b>' + num(judged) + (judged === 1 ? ' page with a level' : ' pages with a level') + '</b>' +
            (site != null ? '<span>Score <b style="color:' + INK[levelOf(site)] + '">' + site + '</b></span>' : '<span class="gather">Gathering visitor data ' + num(counts.scored) + '/' + L.SITE_PAGES + '</span>') + '</footer>' +
        '</div></div>' +
      '<div class="esq-hcols" data-how-pane="ux" hidden><div>' +
      '<ol>' +
        rule(1, 'Every visit by a person counts between 0 and 100', ' by how long the person used the page. Under 5 seconds counts 0, a minute or more counts 100.') +
        rule(2, 'A visit that ends with a click on a link to another page counts 100', ' whatever its length.') +
        rule(3, 'Recent visits count more.', ' A visit counts half after ' + (about.half || 30) + ' days.') +
      '</ol><p class="box">The length of the page plays no part.</p>' +
      '<p>A page’s score is the same reading of its own visits. User Experience is all of them together.</p></div>' +
      // The visits column is as wide as its largest figure needs.
      '<div class="esq-htable" style="--esq-vw:' + Math.max(40, num(most).length * 9 + 4) + 'px"><h3>' + esc(host) + ', ' + periodLabel().replace(/^Last/, 'last') + ', ' + (S.google ? 'Google visits' : 'all visits') + '</h3>' +
        '<div class="hd"><span>Time on the page</span><span>Counts</span><span>Visits</span></div>' + rows +
        '<footer><b>' + num(n) + (n === 1 ? ' visit' : ' visits') + '</b>' +
          (score != null ? '<span>Score <b style="color:' + INK[levelOf(score)] + '">' + score + '</b></span>' : '<span class="gather">Gathering visitor data ' + num(n) + '/' + need + '</span>') + '</footer>' +
        (otherScore != null ? '<small>' + (S.google ? 'All visits' : 'Google visits alone') + ': ' + num(otherN) + ' visits, score <b>' + otherScore + '</b></small>' : '') +
      '</div></div>', 'How the scores are worked out');
    veil.addEventListener('click', function (e) {
      var t = e.target.closest('[data-how-tab]');
      if (!t) return;
      var which = t.getAttribute('data-how-tab');
      veil.querySelectorAll('[data-how-tab]').forEach(function (b) { var on = b === t; b.classList.toggle('on', on); b.setAttribute('aria-selected', on); });
      veil.querySelectorAll('[data-how-pane]').forEach(function (d) { d.hidden = d.getAttribute('data-how-pane') !== which; });
    });
    veil.querySelector('.esq-x').focus();
  }

  // ---------- Settings: where the entry sits in WordPress's menu, clearing the collected data, and putting
  // everything back as on the day of install

  function storagePanel(panel) {
    function size(bytes) {
      var units = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
      while (bytes >= 1000 && i < 4) { i++; bytes /= 1000; }
      return (Math.round(bytes * 10) / 10) + ' ' + units[i];
    }
    function unavailable() { panel.textContent = 'Storage information unavailable.'; }
    api('storage').then(function (a) {
      if (!a || !a.groups) { unavailable(); return; }
      var names = {healthy: 'Healthy', working: 'Catching up', attention: 'Check required', paused: 'Paused', pending: 'First run pending'};
      var labels = {visits: 'Recent visits', history: 'Compact history', search: 'Search Console', activity: 'Readers and edits', other: 'Pages and other data'};
      var total = Number(a.bytes) || 0;
      function stat(name, value) {
        return '<div><span>' + esc(name) + '</span><b>' + esc(value) + '</b></div>';
      }
      var details = Object.keys(labels).map(function (k) { return stat(labels[k], size(a.groups[k])); }).join('');
      if (a.oldest) details += stat('First visit date', a.oldest);
      details += stat('Rows compacted this cycle', num(a.moved)) + stat('Expired rows removed', num(a.removed));
      if (a.reused) details += stat('Days reused at last refresh', num(a.reused));
      var status = names[a.status] || 'Unknown';
      panel.innerHTML = '<div><h3>Storage</h3><span class="esq-health ' + esc(a.status) + '">' + status + '</span></div>' +
        '<details><summary>' + size(total) + ' estimated table space</summary>' + details + '<small>MySQL can reuse allocated space after cleanup.</small></details>' +
        (a.completed ? '<small>Last cleanup ' + esc(new Date(a.completed * 1000).toLocaleString()) + '</small>' : '') +
        (a.overdueDays ? '<p>Oldest expired data is ' + num(a.overdueDays) + (a.overdueDays === 1 ? ' day' : ' days') + ' past retention.</p>' : '') +
        (a.note ? '<p>' + esc(a.note) + '</p>' : '');
    }, unavailable);
  }

  function openSettings(button) {
    closeMenu();
    menu = document.createElement('div');
    menu.className = 'esq-menu esq-settings';
    menu.setAttribute('role', 'dialog');
    menu.setAttribute('aria-label', 'Settings');
    menu.innerHTML = '<header><h2>Settings</h2><button type="button" class="esq-x" data-shut="1" aria-label="Close" title="Close">' + icon(I.close, 18, 'currentColor', 2) + '</button></header>' +
      '<section><h3 id="esq-place-l">Menu position</h3><div class="esq-seg" role="group" aria-labelledby="esq-place-l">' +
        [['top', 'Top of the menu'], ['tools', 'Under Tools']].map(function (p) {
          var on = (cfg.menu === 'tools' ? 'tools' : 'top') === p[0];
          return '<button type="button" class="' + (on ? 'on' : '') + '" aria-pressed="' + on + '" data-place="' + p[0] + '">' + p[1] + '</button>';
        }).join('') + '</div></section>' +
      '<section class="esq-storage" aria-live="polite">Checking storage…</section>' +
      '<section><button type="button" class="esq-danger" data-ask="clear">Clear the collected data</button>' +
        '<p>Every measured visit is deleted and counting starts again from now. The Search Console connection and your choices stay.</p></section>' +
      '<section><button type="button" class="esq-danger" data-ask="reset">Reset everything</button>' +
        '<p>Also disconnects Search Console and puts every choice back as on the day of install.</p></section>';
    storagePanel(menu.querySelector('.esq-storage'));
    menu.addEventListener('click', function (e) {
      e.stopPropagation();
      var t = e.target.closest('button');
      if (!t) return;
      var place = t.getAttribute('data-place');
      if (place) {
        // The menu is WordPress's own: the screen loads again, and the entry is where it was put.
        if (place === (cfg.menu === 'tools' ? 'tools' : 'top')) return;
        var both = t.parentNode.querySelectorAll('button');
        both.forEach(function (b) { b.disabled = true; });
        api('menu', { place: place }).then(function (a) { if (a && a.ok) window.location.reload(); else both.forEach(function (b) { b.disabled = false; }); },
          function () { both.forEach(function (b) { b.disabled = false; }); });
        return;
      }
      var ask = t.getAttribute('data-ask');
      closeMenu();
      if (ask) confirmClear(ask);
    });
    root.appendChild(menu);
  }
  // The box that asks before anything is deleted: what is there, that it cannot be undone, and a tick to say so.
  function confirmClear(what) {
    var reset = what === 'reset', title = reset ? 'Reset everything' : 'Clear the collected data', days = measuredDays();
    var veil = overlay('esq-sure', '<h2>' + title + '</h2>' +
      '<div class="has">' + (days ? '<p>' + days + (days === 1 ? ' day' : ' days') + ' of measuring, since ' + dayText(about.first) + '</p>' : '') +
        '<p>' + num(about.timed || 0) + ' timed visits by people</p>' +
        (reset && tally('plan') ? '<p>Plans and notes for ' + num(tally('plan')) + ' URLs</p>' : '') + '</div>' +
      '<p class="never">This cannot be undone.</p>' +
      '<label><input type="checkbox"><span>I understand</span></label>' +
      '<footer><button type="button" data-shut="1">Keep the data</button><button type="button" class="go" disabled>' + (reset ? 'Reset everything' : 'Clear the data') + '</button></footer>', title);
    var tick = veil.querySelector('input'), go = veil.querySelector('.go');
    tick.addEventListener('change', function () { go.disabled = !tick.checked; });
    go.addEventListener('click', function () {
      if (!tick.checked) return;
      go.disabled = true; tick.disabled = true;
      api(what, { sure: 1 }).then(function (a) {
        if (!a || !a.ok) { go.disabled = false; tick.disabled = false; return; }
        if (reset) {
          // What this browser kept of the person's arrangement goes too: panel sizes, columns, zoom, the view in the address.
          try { window.localStorage.removeItem('esq-panels'); window.localStorage.removeItem('esq-zoom'); } catch (e) { /* nothing was kept */ }
          window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
        window.location.reload();
      }, function () { go.disabled = false; tick.disabled = false; });
    });
    veil.querySelector('[data-shut]').focus();
  }

  // ---------- keeping the summary up to date on the server

  // Asks the server to bring the summary up to date, a few seconds of work per call, and takes the new
  // summary when there is one. What is on screen stays usable the whole time.
  // choice: {period: 28} or {from: '2026-11-03', to: '2026-11-20'} when the person has just chosen other days.
  function build(choice, force) {
    var calls = 0, last = -1;
    choice = choice || {};
    function step() {
      calls++;
      return api('refresh', calls === 1 ? { period: choice.period || null, from: choice.from || null, to: choice.to || null, force: force ? 1 : null } : {}).then(function (a) {
        // The server has the last word on which days are chosen (a range it cannot use is not taken).
        var label = periodLabel();
        S.period = a.period || S.period;
        if (a.span) S.range = a.range || null;
        if (label !== periodLabel()) { drawTabs(); drawHead(); drawScore(); }
        el.progress.style.opacity = a.done ? '0' : '1';
        el.progress.style.width = (a.done ? 100 : Math.max(4, Math.round(100 * a.share))) + '%';
        if (a.paged && !cfg.paged) { cfg.paged = true; S.view = 'list'; pageKey = ''; }
        if (a.done) return a;
        // A summary for this period is already there and nothing is on screen yet: show it while the newer one is made.
        if (a.ready && !DATA && !fetches) fetchData();
        // No progress means another window is doing the work: ask again in a moment instead of at once.
        var wait = a.share === last ? 1500 : 0;
        last = a.share;
        return new Promise(function (go) { setTimeout(go, wait); }).then(step);
      });
    }
    return step().then(function (a) {
      setTimeout(function () { el.progress.style.width = '0'; }, 500);
      if (!DATA || a.num !== about.num || a.span !== about.period) return fetchData();
      root.classList.remove('esq-busy');
    }).then(null, function () { root.classList.remove('esq-busy'); });
  }

  // While the screen is open and Search Console is connected, fetch what Google has in small slices:
  // first clicks and impressions, then the index checks. The list is refreshed as results come in.
  var working = false;
  // Google's work has come to rest: what the panel for the first day says is as complete as it gets today.
  function rest() { working = false; setFetching(null); drawFoot(); hello(); }
  function googleWork() {
    if (!linked() || working) return;
    working = true;
    // Nothing of Google's for the chosen days is here yet: say so at once, before the first answer is back.
    if (cfg.google && !cfg.google.end && !cfg.google.none) setFetching({ step: 'figures' });
    var fresh = false, n = 0;
    (function step() {
      api('google_work').then(function (a) {
        n++;
        if (cfg.google && 'daily' in a) {
          cfg.google.paused = !!a.paused;
          cfg.google.daily = a.daily; cfg.google.reported = a.reported;
          cfg.google.limited = a.limited; cfg.google.yearLimited = a.yearLimited;
          drawHead();
        }
        if (cfg.google && 'end' in a && (cfg.google.end !== a.end || cfg.google.days !== a.days || cfg.google.start !== a.start || !cfg.google.none !== !a.none)) {
          cfg.google.end = a.end; cfg.google.days = a.days; cfg.google.start = a.start; cfg.google.none = a.none;
          drawHead();
        }
        fresh = fresh || !!a.changed;
        var more = a.left > 0 && !a.error && n < 300;
        setFetching(more && a.step ? { step: a.step, checked: a.checked, pages: a.pages } : null);
        if (fresh && (!more || n % 6 === 0)) {
          fresh = false;
          build(null, true).then(function () { if (more) step(); else rest(); });
          return;
        }
        if (more) step(); else rest();
      }, function () { rest(); });
    })();
  }

  // ---------- what the person does

  function setTab(tab) { S.tab = tab; S.time = false; root.classList.remove('esq-time'); S.sel = null; unpick(); drawOverview(); show(); }
  // The big graph of the site's quality over time takes the place of the list and the pane under it, and gives it back.
  function setTime(on) {
    S.time = on;
    root.classList.toggle('esq-time', on);
    closeMenu();
    drawOverview();
    if (on) { drawTabs(); drawBig(); writeAddress(); } else show(true);
  }

  // All visits by people, or the ones that came from Google. Everything needed is already in the browser.
  function setVisits(google) {
    if (S.google === google) return;
    S.google = google;
    P = L.fields(google);
    // A list sorted on the visits follows the visits being shown, and goes back with them.
    if (google && S.sort === 'visits') { S.sort = 'google'; followed = true; }
    else if (!google && followed && S.sort === 'google') S.sort = 'visits';
    if (!google) followed = false;
    if (DATA) sift();
    unpick();
    drawOverview();
    drawTrend();
    show();
    if (S.time) drawBig();
  }

  // ---------- zoom: all text a step smaller or larger

  // Five notches. 0 is the screen's own size (one step up from the first design); the person moves it from there.
  var ZOOM = [-2, -1, 0, 1, 2];
  function zoomNow() {
    try { var z = Number(window.localStorage.getItem('esq-zoom')); return ZOOM.indexOf(z) >= 0 ? z : 0; } catch (e) { return 0; }
  }
  var zoomAt = 0, zoomFrame = 0;
  function useZoom(z, keep) {
    zoomAt = z;
    var slide = root.querySelector('.esq-zs');
    if (slide) {
      slide.setAttribute('aria-valuenow', String(z));
      slide.querySelector('em').style.left = ((z + 2) * 25) + '%';
    }
    if (keep) { try { window.localStorage.setItem('esq-zoom', String(z)); } catch (e) { /* not kept */ } }
    // The list is laid out again once a frame at most, however fast the thumb moves.
    if (zoomFrame) return;
    zoomFrame = window.requestAnimationFrame(function () {
      zoomFrame = 0;
      // The text sizes in browser.css were written for 13px rows; the screen's own size is one pixel more.
      root.style.setProperty('--esq-plus', (zoomAt + 1) + 'px');
      textPlus = zoomAt + 1;
      fitTabs();
      sizeGrid();
      fit();
    });
  }
  function wireZoom() {
    var slide = root.querySelector('.esq-zs'), dragging = false;
    function at(x) {
      var r = slide.getBoundingClientRect();
      return Math.max(-2, Math.min(2, Math.round((x - r.left) / r.width * 4) - 2));
    }
    slide.addEventListener('pointerdown', function (e) {
      if (e.button > 0) return;
      e.preventDefault();
      dragging = true;
      slide.focus();
      try { slide.setPointerCapture(e.pointerId); } catch (err) { /* carry on */ }
      slide.classList.add('on');
      var z = at(e.clientX);
      if (z !== zoomAt) useZoom(z, true);
    });
    slide.addEventListener('pointermove', function (e) {
      if (!dragging) return;
      var z = at(e.clientX);
      if (z !== zoomAt) useZoom(z, true);
    });
    function stop() { dragging = false; slide.classList.remove('on'); }
    slide.addEventListener('pointerup', stop);
    slide.addEventListener('pointercancel', stop);
    slide.addEventListener('keydown', function (e) {
      var z = e.key === 'ArrowLeft' || e.key === 'ArrowDown' ? zoomAt - 1 : e.key === 'ArrowRight' || e.key === 'ArrowUp' ? zoomAt + 1 : e.key === 'Home' ? -2 : e.key === 'End' ? 2 : null;
      if (z === null) return;
      e.preventDefault();
      z = Math.max(-2, Math.min(2, z));
      if (z !== zoomAt) useZoom(z, true);
    });
  }


  // ---------- the note under a heading or a graph line's name, while the pointer rests on it

  var hintEl = null, hintWait = 0, hintFor = null;
  function hideHint() { clearTimeout(hintWait); hintFor = null; if (hintEl) hintEl.style.display = 'none'; }
  function showHint(t) {
    if (!hintEl) { hintEl = document.createElement('div'); hintEl.className = 'esq-hint'; hintEl.setAttribute('role', 'tooltip'); root.appendChild(hintEl); }
    hintEl.textContent = t.getAttribute('data-tip');
    hintEl.style.display = 'block';
    var a = t.getBoundingClientRect(), o = root.getBoundingClientRect(), w = hintEl.offsetWidth;
    hintEl.style.left = Math.round(Math.max(8, Math.min(o.width - w - 8, a.left - o.left + (a.width - w) / 2))) + 'px';
    hintEl.style.top = Math.round(a.bottom - o.top + 6) + 'px';
  }
  function wireHints() {
    function over(e, now) {
      // Not on a column's edge, where the pointer is about to size the column.
      var t = e.target.closest && !e.target.closest('.esq-cr') ? e.target.closest('[data-tip]') : null;
      if (t === hintFor) return;
      hideHint();
      if (!t || root.classList.contains('esq-col-drag')) return;
      hintFor = t;
      hintWait = setTimeout(function () { if (hintFor === t && root.contains(t)) showHint(t); }, now ? 0 : 350);
    }
    root.addEventListener('mouseover', function (e) { over(e, false); });
    root.addEventListener('mouseleave', hideHint);
    root.addEventListener('pointerdown', hideHint, true);
    root.addEventListener('wheel', hideHint, { passive: true, capture: true });
    // With the keyboard: the note of the heading that has the focus.
    root.addEventListener('focusin', function (e) { if (e.target.matches && e.target.matches('[data-tip]:focus-visible')) over(e, true); });
    root.addEventListener('focusout', hideHint);
  }

  // ---------- sizing the list's columns by dragging the edge between two headings

  var eatClick = false;
  function wireColumns() {
    var drag = null;
    el.gh.addEventListener('pointerdown', function (e) {
      var t = e.target.closest('.esq-cr');
      if (!t || e.button > 0) return;
      e.preventDefault();
      e.stopPropagation();
      var k = t.getAttribute('data-cr');
      drag = { k: k, key: colKey(k), at: e.clientX, width: t.parentNode.getBoundingClientRect().width, t: t };
      try { t.setPointerCapture(e.pointerId); } catch (err) { /* carry on */ }
      root.classList.add('esq-col-drag');
    });
    el.gh.addEventListener('pointermove', function (e) {
      if (!drag) return;
      var least = drag.k === 'address' ? 120 : 36;
      UI.cols[drag.key] = Math.round(Math.max(least, Math.min(900, drag.width + e.clientX - drag.at)));
      sizeGrid();
    });
    function stop() {
      if (!drag) return;
      root.classList.remove('esq-col-drag');
      // The press that ended the drag is not also a press on the heading (which would sort).
      eatClick = true;
      setTimeout(function () { eatClick = false; }, 300);
      drag = null;
      savePanels();
      fit();
    }
    el.gh.addEventListener('pointerup', stop);
    el.gh.addEventListener('pointercancel', stop);
    // Pressing the edge twice puts the column back to its own width.
    el.gh.addEventListener('dblclick', function (e) {
      var t = e.target.closest('.esq-cr');
      if (!t) return;
      e.preventDefault();
      delete UI.cols[colKey(t.getAttribute('data-cr'))];
      sizeGrid(); savePanels(); fit();
    });
  }

  // ---------- the panels: fold them away, or drag the divider between two of them

  function savePanels() { try { window.localStorage.setItem('esq-panels', JSON.stringify(UI)); } catch (e) { /* nothing is kept */ } }
  function applyPanels() {
    root.classList.toggle('esq-no-pane', UI.noPane);
    root.classList.toggle('esq-no-side', UI.noSide);
    if (UI.pane) root.style.setProperty('--esq-pane', UI.pane + 'px'); else root.style.removeProperty('--esq-pane');
    if (UI.side) root.style.setProperty('--esq-side', UI.side + 'px'); else root.style.removeProperty('--esq-side');
    ['over', 'trend', 'why'].forEach(function (k) { el[k].classList.toggle('shut', isShut(k)); });
    var label = UI.noSide ? 'Show the right-hand panels' : 'Hide the right-hand panels';
    el.sidebtn.setAttribute('aria-label', label);
    el.sidebtn.setAttribute('title', label);
    el.sidebtn.setAttribute('aria-expanded', !UI.noSide);
  }
  // The panels changed shape: what is drawn to fit them is drawn again.
  var fitting = 0;
  function fit() {
    if (fitting) return;
    fitting = window.requestAnimationFrame(function () {
      fitting = 0;
      draw();
      // URL details and Over time are laid out for the room there is: drawn again when that changes.
      if (S.dtab < 2 || UI.noPane || !el.dbody.innerHTML) drawDetail();
      drawTrend(); drawScore();
      fitLatest();
      if (S.time) drawBig();
    });
  }
  // Sets the bottom panel's height or the right-hand column's width. Dragged nearly shut, a panel folds away.
  function setSize(pane, want) {
    if (pane) {
      UI.noPane = want < 100;
      if (!UI.noPane) UI.pane = Math.round(Math.max(130, Math.min(el.left.clientHeight - 12 - 240, want)));
    } else {
      UI.noSide = want < 150;
      if (!UI.noSide) UI.side = Math.round(Math.max(220, Math.min(640, el.cols.clientWidth - 12 - 640, want)));
    }
    applyPanels();
    fit();
  }
  function wirePanels() {
    var drag = null;
    function sizeOf(pane) { return pane ? el.detail.offsetHeight : (UI.noSide ? 0 : el.right.offsetWidth); }
    root.addEventListener('pointerdown', function (e) {
      var t = e.target.closest('.esq-split');
      if (!t || e.button > 0) return;
      e.preventDefault();
      var pane = t.getAttribute('data-split') === 'pane';
      drag = { t: t, pane: pane, at: pane ? e.clientY : e.clientX, size: sizeOf(pane) };
      // Keeps the drag with the divider when the pointer runs ahead of it. Not every pointer can be kept; the drag works without.
      try { t.setPointerCapture(e.pointerId); } catch (err) { /* carry on */ }
      t.classList.add('drag');
      root.classList.add('esq-dragging');
    });
    root.addEventListener('pointermove', function (e) {
      if (drag) setSize(drag.pane, drag.size + drag.at - (drag.pane ? e.clientY : e.clientX));
    });
    function stop() {
      if (!drag) return;
      drag.t.classList.remove('drag');
      root.classList.remove('esq-dragging');
      drag = null;
      savePanels();
      fit();
    }
    root.addEventListener('pointerup', stop);
    root.addEventListener('pointercancel', stop);
    // Pressing a divider twice puts its panel back to the size it was designed with.
    root.addEventListener('dblclick', function (e) {
      var t = e.target.closest('.esq-split');
      if (!t) return;
      if (t.getAttribute('data-split') === 'pane') { UI.pane = 0; UI.noPane = false; } else { UI.side = 0; UI.noSide = false; }
      applyPanels(); savePanels(); fit();
    });
    // The arrow keys move a divider that has the keyboard.
    root.addEventListener('keydown', function (e) {
      var t = e.target.closest ? e.target.closest('.esq-split') : null;
      if (!t) return;
      var pane = t.getAttribute('data-split') === 'pane';
      var by = pane ? (e.key === 'ArrowUp' ? 24 : e.key === 'ArrowDown' ? -24 : 0) : (e.key === 'ArrowLeft' ? 24 : e.key === 'ArrowRight' ? -24 : 0);
      if (!by) return;
      e.preventDefault();
      setSize(pane, sizeOf(pane) + by);
      savePanels();
    });
  }

  root.addEventListener('click', function (e) {
    if (e.target.closest('[data-recheck]')) { recheckIndex(selRow); return; }
    var button = e.target.closest('[data-actions],[data-impact],[data-stage]');
    if (button) {
      closeMenu();
      if (button.hasAttribute('data-actions')) {
        var box = button.getBoundingClientRect();
        openContext({ target: button, clientX: box.left, clientY: box.bottom, preventDefault: function () {} });
        if (e.detail === 0 && menu) menu.querySelector('button').focus();
        return;
      }
      if (button.hasAttribute('data-stage')) S.stage = button.getAttribute('data-stage');
      else { S.sort = S.sort === 'impact' ? 'visits' : 'impact'; S.order = 'desc'; }
      S.sel = null; unpick(); show(); return;
    }
    var turn = e.target.closest('[data-page]');
    if (turn) {
      var go = turn.getAttribute('data-page');
      if (go !== 'retry') goPage(go);
      else fetchData(false);
      return;
    }
    var t = e.target.closest('[data-tab],[data-view],[data-sort],[data-folder],[data-i],[data-dtab],[data-menu],[data-open],[data-connect],[data-visits],[data-toggle],[data-card],[data-pick],[data-copy],[data-go],[data-how],[data-settings],[data-filter],[data-cond],[data-line],[data-cache],[data-console]');
    if (!t || (menu && menu.contains(t))) { if (menu && !(e.target.closest('.esq-menu'))) closeMenu(); return; }
    if (t.hasAttribute('data-menu')) {
      if (menu) { closeMenu(); return; }
      if (t.getAttribute('data-menu') === 'google') {
        openMenu(t, cfg.demo ? [] : [['off', 'Disconnect']], '', function () {
          if (cfg.demo) return;
          api('disconnect').then(function (a) { cfg.google = a; drawGoogle(); build(null, true); });
        }, coverageNote());
      } else if (t.getAttribute('data-menu') === 'period') {
        openRange(t);
      } else if (t.getAttribute('data-menu') === 'copy') {
        openMenu(t, [['table', 'Table for spreadsheets', /Mac|iPhone|iPad/.test(window.navigator.platform || '') ? '\u2318C' : 'Ctrl+C'], ['md', 'Markdown table'], ['json', 'JSON'], ['addr', 'Addresses only']], '', function (v) { copyRows(v); });
      } else if (t.getAttribute('data-menu') === 'export') {
        var n = pickedN || VIEW.length;
        var what = !n ? 'No rows in this view' : pickedN ? (n === 1 ? 'The selected row' : 'The ' + num(n) + ' selected rows') : (n === 1 ? 'The row in this view' : 'All ' + num(n) + ' rows in this view');
        if (about.page && !pickedN) what = 'This page · ' + num(n) + ' rows';
        var formats = n ? [['csv', 'CSV'], ['json', 'JSON'], ['md', 'Markdown']] : [];
        if (!pickedN && about.page && about.page.total > n) {
          formats = formats.concat(formats.map(function (format) {
            return ['all-' + format[0], format[1] + ' · All ' + num(about.page.total)];
          }));
        }
        openMenu(t, formats, '', saveRows, what);
      } else {
        var onReason = /^r/.test(S.tab);
        openMenu(t, [['', 'All reasons']].concat(reasons().map(function (k) { return ['r' + k, REASON[k]]; })), onReason ? S.tab : '', function (v) {
          // "All reasons" only undoes a reason; on any other tab there is nothing to undo.
          if (v) setTab(v); else if (onReason) setTab('low');
        });
      }
      e.stopPropagation();
      return;
    }
    if (t.hasAttribute('data-cache')) { dropNote(t); cfg.cache = false; api('cache_told'); return; }
    if (t.hasAttribute('data-console')) {
      // Either button ends the line for good. "Connect" then goes on to Google, once the site has noted that.
      var toGoogle = t.getAttribute('data-console') === 'connect';
      dropNote(t); cfg.console = false;
      var told = api('console_told');
      if (toGoogle) { var go = function () { api('connect').then(function (a) { if (a.url) window.location.href = a.url; }); }; told.then(go, go); }
      return;
    }
    if (t.hasAttribute('data-settings')) { if (menu) closeMenu(); else openSettings(t); e.stopPropagation(); return; }
    if (t.hasAttribute('data-filter')) { if (menu) closeMenu(); else openFilter(t); e.stopPropagation(); return; }
    if (t.hasAttribute('data-cond')) {
      // A badge's cross takes its condition away; "Clear all" takes every one.
      var which = t.getAttribute('data-cond');
      closeMenu();
      if (which === 'all') S.conds = []; else S.conds.splice(Number(which), 1);
      S.sel = null; unpick(); show();
      return;
    }
    closeMenu();
    if (t.hasAttribute('data-go')) { setTime(t.getAttribute('data-go') === 'time'); return; }
    if (t.hasAttribute('data-line')) { UI.lines[t.getAttribute('data-line')] = !lineOn(t.getAttribute('data-line')); savePanels(); drawBig(); return; }
    if (t.hasAttribute('data-how')) { openHow(); return; }
    if (t.hasAttribute('data-connect')) {
      t.disabled = true;
      api('connect').then(function (a) { if (a.url) window.location.href = a.url; else t.disabled = false; });
      return;
    }
    if (t.hasAttribute('data-visits')) { setVisits(t.getAttribute('data-visits') === 'google'); return; }
    if (t.hasAttribute('data-toggle')) {
      if (t.getAttribute('data-toggle') === 'pane') UI.noPane = !UI.noPane; else UI.noSide = !UI.noSide;
      applyPanels(); savePanels(); drawDetail(); fit();
      return;
    }
    if (t.hasAttribute('data-card')) {
      var card = t.getAttribute('data-card');
      UI.shut[card] = !isShut(card);
      applyPanels(); savePanels(); drawOverview(); drawTrend();
      return;
    }
    if (t.hasAttribute('data-tab')) { setTab(t.getAttribute('data-tab')); return; }
    if (t.hasAttribute('data-pick')) {
      if (t.getAttribute('data-pick') === 'all') { picked = {}; VIEW.forEach(function (r) { picked[r[F.PATH]] = true; }); pickedN = VIEW.length; } else unpick();
      drawBar(); draw();
      return;
    }
    if (t.hasAttribute('data-copy')) { if (selRow) toClipboard(paneText(selRow), t); return; }
    if (t.hasAttribute('data-view')) {
      var view = t.getAttribute('data-view');
      if (view === S.view) return;
      if (cfg.paged && view === 'tree' && !window.confirm('Tree view loads the entire URL list into this browser. Continue?')) return;
      S.view = view; S.sel = null; unpick();
      if (cfg.paged) fetchData(false); else show();
      return;
    }
    if (t.hasAttribute('data-sort') && (eatClick || e.target.closest('.esq-cr'))) { eatClick = false; return; }
    if (t.hasAttribute('data-sort')) {
      var key = t.getAttribute('data-sort');
      if (S.sort === key) S.order = S.order === 'asc' ? 'desc' : 'asc'; else { S.sort = key; S.order = key === 'address' || key === 'quality' ? 'asc' : 'desc'; }   // quality: worst first
      S.sel = null; show(); return;
    }
    if (t.hasAttribute('data-folder')) { toggleFolder(t.getAttribute('data-folder')); return; }
    if (t.hasAttribute('data-i')) {
      var at = Number(t.getAttribute('data-i')), seg = segAt(at);
      if (!seg || seg.kind !== 'p') return;
      var hit = seg.rows[at - seg.start], more = e.metaKey || e.ctrlKey;
      // With shift a run of rows is picked, with cmd or ctrl one more row. The page shown below stays the same.
      if (e.shiftKey) { pickRun(anchor < 0 ? at : anchor, at, more); return; }
      if (more) { pickOne(hit, at); return; }
      if (pickedN) unpick();
      anchor = at;
      drawBar();
      select(hit, S.view === 'list' ? at : -1);
      return;
    }
    if (t.hasAttribute('data-dtab')) {
      S.dtab = Number(t.getAttribute('data-dtab'));
      // Choosing a tab of a panel that is folded away brings the panel back.
      if (UI.noPane) { UI.noPane = false; applyPanels(); savePanels(); fit(); }
      drawDetail();
      return;
    }
    if (t.hasAttribute('data-open')) {
      if (paged() && !window.confirm('Tree view loads the entire URL list into this browser. Continue?')) return;
      var prefix = t.getAttribute('data-open');
      S.view = 'tree'; S.tab = 'low'; S.sel = null; S.time = false; root.classList.remove('esq-time');
      unpick();
      open = {}; open[prefix] = true;
      if (cfg.paged) fetchData(false); else { drawOverview(); show(); } return;
    }
  });
  function goPage(value) {
    if (!about.page || !value || pendingKey) return;
    pageNumber = Math.max(1, Math.min(Math.ceil(about.page.total / about.page.size), parseInt(value, 10) || 1));
    if (pageNumber === about.page.page) return;
    S.sel = null; unpick(); fetchData(false);
  }
  document.addEventListener('change', function (e) {
    if (e.target.matches('#esq .esq-pages input')) goPage(e.target.value);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && e.target.matches('#esq .esq-pages input')) { e.preventDefault(); e.target.blur(); return; }
    if (e.key === 'Escape') { closeMenu(); return; }
    // Cmd or Ctrl with C copies the picked rows (or the open one) as a table. Text someone has marked, and a
    // box they are typing in, are left to the browser.
    if ((e.key === 'c' || e.key === 'C') && (e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey) {
      var where = document.activeElement, tag = where ? where.tagName : '';
      if (tag === 'INPUT' || tag === 'TEXTAREA' || (where && where.isContentEditable)) return;
      if (String(window.getSelection ? window.getSelection() : '') !== '') return;
      if (!root.offsetParent || !copyRows('table')) return;
      e.preventDefault();
    }
  });

  function wire() {
    el.grid.addEventListener('scroll', function () { window.requestAnimationFrame(function () { draw(); fitLatest(); }); });
    window.addEventListener('resize', fit);
    var typing = 0;
    el.search.addEventListener('input', function () {
      clearTimeout(typing);
      typing = setTimeout(function () { S.q = el.search.value.trim(); S.sel = null; unpick(); show(); }, paged() ? 240 : 80);
    });
    el.grid.addEventListener('contextmenu', openContext);
    // A list that was opened at the pointer does not stay behind when the rows move under it.
    el.grid.addEventListener('scroll', function () { if (menu && !/esq-range|esq-fpanel/.test(menu.className)) closeMenu(); });
    window.addEventListener('blur', function () { if (menu && !/esq-range|esq-fpanel/.test(menu.className)) closeMenu(); });
    // Shift, cmd or ctrl with a press on a row picks rows; without this the browser would mark text as well.
    el.grid.addEventListener('mousedown', function (e) {
      if ((e.shiftKey || e.metaKey || e.ctrlKey) && e.target.closest('.esq-row')) e.preventDefault();
    });
    // Arrow keys walk the list one address at a time.
    el.grid.addEventListener('keydown', function (e) {
      if (e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10')) {
        var action = el.grid.querySelector('.esq-row.sel [data-actions]');
        if (action) { e.preventDefault(); action.click(); }
        return;
      }
      if (S.view !== 'list' || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) return;
      e.preventDefault();
      var i = Math.max(0, Math.min(VIEW.length - 1, S.selIndex + (e.key === 'ArrowDown' ? 1 : -1)));
      if (!VIEW[i]) return;
      var top = i * ROW, view = el.grid.clientHeight - HEAD;
      if (top < el.grid.scrollTop) el.grid.scrollTop = top;
      else if (top + ROW > el.grid.scrollTop + view) el.grid.scrollTop = top + ROW - view;
      select(VIEW[i], i);
    });
  }

  frame();
  wireNav();
  wire();
  wireLive();
  wireColumns();
  wireHints();
  useZoom(zoomNow(), false);
  wireZoom();
  wirePanels();
  applyPanels();
  readAddress();
  drawGoogle();
  // A small site's summary came with the screen and is shown at once. A large one starts with a page.
  if (cfg.ready && cfg.data) use(cfg.data);
  else { show(); if (cfg.ready) fetchData(); }
  build().then(googleWork);
})();
