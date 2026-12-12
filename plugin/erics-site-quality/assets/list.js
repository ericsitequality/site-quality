// Site Quality: the list's own work, done in the browser.
// Small inventories, work queues and folder trees use local filtering. Server-paged
// lists share the same row, filter and file formats.
//
// Every address carries its verdict and reading figures twice: read from all visits by people, and read from
// the visits that came from Google alone. The functions below take "g" (true for Google's visitors) to say
// which of the two a view is about, so switching between them is as quick as choosing a tab.
(function (root) {
  'use strict';

  // What sits where in a row as the server sends it. RANK and DIR are added here. EXCLUDED is 1 for a page the person
  // excluded from every count and score (the server sends it only then), else 0. Places 28 to 33 hold what URL
  // details and the filter show beyond the columns: the day the page was last changed (20190303), Google's clicks
  // of the last 3 months and of the last 12, its impressions of the 12, its average place times ten, and the day
  // Google last read the page. The server leaves them off where a row ends with nothing known.
  // Places 14 and 22 hold every sign
  // noted on the page, one bit each (SIGN below), from all visits and from Google's. The level (CLS,
  // GCLS) is 0 not enough visits, 1 low, 2 good, 3 fair, 4 no score yet and no visits from Google.
  // Places 35 to 39 hold the page's plan, for a page that has one (the server sends them only then): what the
  // person plans to do with it (PLANS below), their note, the day the plan was marked done (20261112), and the
  // score the page had that day, from all visits and from Google's. PWORD is the plan in words, added here.
  var PATH = 0, CLS = 1, WHY = 2, GOOGLE = 3, VISITS = 4, MED = 5, WORDS = 6, QUICK = 7, END = 8, PUB = 9,
    IDX = 10, IMPR = 11, CLICKS = 12, COV = 13, SIGNS = 14, DET = 15, PID = 16,
    GCLS = 17, GWHY = 18, GMED = 19, GQUICK = 20, GEND = 21, GSIGNS = 22, GDET = 23,
    SCORE = 24, WENT = 25, GSCORE = 26, GWENT = 27, MOD = 28, RC = 29, YC = 30, YI = 31, POS = 32, READ = 33,
    EXCLUDED = 34, PLAN = 35, NOTE = 36, PDONE = 37, WAS = 38, GWAS = 39, PWORD = 40, RANK = 41, DIR = 42;
  // The row value behind each column that can be sorted.
  var SORT = {
    address: PATH, quality: CLS, reason: WHY, google: GOOGLE, visits: VISITS, time: MED, quick: QUICK,
    end: END, words: WORDS, published: PUB, indexed: IDX, impressions: IMPR, clicks: CLICKS, score: SCORE, went: WENT,
    plan: PLAN, done: PDONE, before: WAS
  };
  // The same columns when the figures are those of Google's visitors.
  var GSORT = { quality: GCLS, reason: GWHY, time: GMED, quick: GQUICK, end: GEND, score: GSCORE, went: GWENT, before: GWAS };
  var ALL = { CLS: CLS, WHY: WHY, SIGNS: SIGNS, MED: MED, QUICK: QUICK, END: END, DET: DET, SCORE: SCORE, WENT: WENT, WAS: WAS };
  var FROM_GOOGLE = { CLS: GCLS, WHY: GWHY, SIGNS: GSIGNS, MED: GMED, QUICK: GQUICK, END: GEND, DET: GDET, SCORE: GSCORE, WENT: GWENT, WAS: GWAS };
  // What a person can plan to do with a page, by the number kept for each. 6: the page has a note and no plan.
  var PLANS = { 1: 'Update', 2: 'Merge', 3: 'Redirect', 4: 'Remove', 5: 'Keep', 6: 'Note' };
  // Writes a plan into a row: [plan, note, the day it was marked done, the score then, Google's score then], or
  // null for a page that has none.
  function plan(r, p) {
    r[PLAN] = p ? p[0] : null; r[NOTE] = p && p[1] ? p[1] : null; r[PDONE] = p && p[2] ? p[2] : null;
    r[WAS] = p && p[3] != null ? p[3] : null; r[GWAS] = p && p[4] != null ? p[4] : null;
    r[PWORD] = p ? PLANS[p[0]] || null : null;
    return r;
  }
  // The levels from worst to best, for sorting on quality: low, fair, good. A page with no level yet is not the
  // worst page: it goes last whichever way the list is sorted.
  var LEVEL = [9, 1, 3, 2, 8];
  // What is noted on a page, strongest first: its bit in SIGNS, its name. A page can carry several. The first
  // three are signs of low quality; the ones about Google's visits say how well the page is found, and never
  // make it low quality.
  var SIGN = [[1, 'Not indexed'], [2, 'Readers leave fast'], [32, 'Thin'], [4, 'No Google visits'], [8, 'Never shown by Google'], [16, 'Lost its Google visits']];
  // The names of a page's signs, strongest first. Rows from before the signs were kept carry their one reason.
  function signs(r, g) {
    var bits = r[g ? GSIGNS : SIGNS], why = r[g ? GWHY : WHY], out = [];
    if (!bits) return why ? [REASON[why]] : out;
    for (var i = 0; i < SIGN.length; i++) if (bits & SIGN[i][0]) out.push(SIGN[i][1]);
    return out;
  }
  // How bad a low quality page is, for "worst first": more signs first, and among as many, the stronger sign.
  var STRONG = { 5: 4, 2: 3, 1: 2, 4: 1 };
  function badness(r, g) {
    var bits = r[g ? GSIGNS : SIGNS] || 0, why = r[g ? GWHY : WHY], n = !bits && why ? 1 : 0;
    for (; bits; bits >>= 1) n += bits & 1;
    return n * 10 + (STRONG[why] || 0);
  }

  // Where the verdict and the reading figures sit: for all visits, or for Google's visitors.
  function fields(g) { return g ? FROM_GOOGLE : ALL; }

  // The folder an address sits in: "/2021/03/audit/" is in "/2021/03/", "/about/" and "/" are in "/".
  function dir(path) {
    var t = path.charAt(path.length - 1) === '/' ? path.slice(0, -1) : path;
    var cut = t.lastIndexOf('/');
    return cut < 0 ? '/' : t.slice(0, cut + 1);
  }

  // Puts the rows in address order once and notes each one's place and folder. Equal figures then fall back
  // on that place, a number, which keeps every later sort quick.
  function prepare(rows) {
    rows.sort(function (a, b) { return a[PATH] < b[PATH] ? -1 : a[PATH] > b[PATH] ? 1 : 0; });
    for (var i = 0; i < rows.length; i++) {
      for (var k = rows[i].length; k < RANK; k++) rows[i][k] = null;
      rows[i][EXCLUDED] = rows[i][EXCLUDED] ? 1 : 0;
      plan(rows[i], rows[i][PLAN] ? [rows[i][PLAN], rows[i][NOTE], rows[i][PDONE], rows[i][WAS], rows[i][GWAS]] : null);
      rows[i][RANK] = i;
      rows[i][DIR] = dir(rows[i][PATH]);
    }
    return rows;
  }

  // How many addresses each tab holds.
  function counts(rows, g) {
    var cls = g ? GCLS : CLS, why = g ? GWHY : WHY, score = g ? GSCORE : SCORE;
    // scored: the pages whose own visits gave them a score, whatever their level.
    var c = { all: rows.length, low: 0, fair: 0, good: 0, nev: 0, dor: 0, scored: 0, r1: 0, r2: 0, r3: 0, r4: 0, r5: 0 };
    for (var i = 0; i < rows.length; i++) {
      var r = rows[i];
      if (r[score] != null) c.scored++;
      if (r[cls] === 1) c.low++; else if (r[cls] === 2) c.good++; else if (r[cls] === 3) c.fair++; else if (r[cls] === 4) c.dor++; else c.nev++;
      if (r[why] > 0) c['r' + r[why]]++;
    }
    return c;
  }

  // The top folders by low quality addresses: [folder, how many], most first.
  function topFolders(rows, most, g) {
    var cls = g ? GCLS : CLS, by = {};
    for (var i = 0; i < rows.length; i++) {
      var r = rows[i];
      if (r[cls] !== 1 || r[DIR] === '/') continue;
      var seg = r[DIR].slice(0, r[DIR].indexOf('/', 1) + 1);
      by[seg] = (by[seg] || 0) + 1;
    }
    return Object.keys(by).map(function (k) { return [k, by[k]]; })
      .sort(function (a, b) { return b[1] - a[1] || (a[0] < b[0] ? -1 : 1); })
      .slice(0, most || 12);
  }

  function inTab(tab, g) {
    var cls = g ? GCLS : CLS, why = g ? GWHY : WHY;
    if (tab === 'low') return function (r) { return r[cls] === 1; };
    if (tab === 'good') return function (r) { return r[cls] === 2; };
    if (tab === 'fair') return function (r) { return r[cls] === 3; };
    if (tab === 'nev') return function (r) { return r[cls] === 0; };
    if (tab === 'dor') return function (r) { return r[cls] === 4; };
    if (/^r[1-5]$/.test(tab)) { var n = Number(tab.charAt(1)); return function (r) { return r[why] === n; }; }
    return null;
  }

  // The rows of a view, in the order they are shown. Addresses with no figure for the sorted column go last
  // whichever way it is sorted; equal figures are in address order.
  // The site's score, 0 to 100, from the levels of its pages: a good page counts 100, a fair one 50, a low quality
  // one 0, and the score is their average. Pages still gathering visits have no level and are left out. Null until
  // `need` pages have a score from their own visits: before that the only pages with a level are the ones Google's
  // figures or their length marked low, and the average of those alone would say 0 on the first day.
  var SITE_FAIR = 50, SITE_PAGES = 5;
  function siteScore(c, need) {
    var judged = c ? c.good + c.fair + c.low : 0;
    if (!judged || c.scored < (need == null ? SITE_PAGES : need)) return null;
    return Math.round((100 * c.good + SITE_FAIR * c.fair) / judged);
  }

  // more: a test every row must pass as well (the conditions of the filter, see matcher()); null for none.
  // words: the words the Status cell shows for a row ('' for none). With it, a sort on Status goes by those
  // words, so rows that say the same thing sit together; rows that say nothing go last either way.
  // The same traffic basis in both views, with the score for the selected audience.
  // Unscored pages have no known weakness and sort last.
  function impact(r, g) {
    var score = r[g ? GSCORE : SCORE];
    return score == null ? null : (r[GOOGLE] || 0) * (100 - score);
  }
  function planView(rows, stage) {
    return !stage ? rows : rows.filter(function (r) { return !!r[PDONE] === (stage === 'done'); });
  }
  function comparison(result, google) {
    var key = google ? 'google' : 'all', a = result && result.before, b = result && result.after;
    var before = a && a[key] ? a[key].score : null, after = b && b[key] ? b[key].score : null;
    return { prior: before, after: after, delta: before == null || after == null ? null : after - before,
      clickDelta: !a || !b || a.clicks == null || b.clicks == null ? null : b.clicks - a.clicks };
  }
  function outcomes(rows, get, today, google) {
    var since = Date.parse(today) - 89 * 86400000, seen = new Set();
    var totals = { improved: 0, declined: 0, unchanged: 0, waiting: 0, before: 0, after: 0, pairs: 0 };
    rows.forEach(function (r) {
      if (!r[PDONE] || Date.parse(day(r[PDONE])) < since || Date.parse(day(r[PDONE])) > Date.parse(today)) return;
      var data = get(r), c = comparison(data, google);
      if (data && data.group) {
        if (seen.has(data.group)) return;
        seen.add(data.group);
      }
      totals[c.delta == null ? 'waiting' : c.delta > 0 ? 'improved' : c.delta < 0 ? 'declined' : 'unchanged']++;
      if (c.clickDelta != null) {
        totals.pairs++;
        totals.before += data.before.clicks;
        totals.after += data.after.clicks;
      }
    });
    return totals;
  }

  function view(rows, tab, q, sort, order, g, more, words, result) {
    var keep = inTab(tab, g), text = String(q || '').trim().toLowerCase(), out = [], i;
    if (!keep && !text && !more) {
      out = rows.slice();
    } else {
      for (i = 0; i < rows.length; i++) {
        var r = rows[i];
        if (keep && !keep(r)) continue;
        if (text && r[PATH].toLowerCase().indexOf(text) < 0) continue;
        if (more && !more(r)) continue;
        out.push(r);
      }
    }
    var col = g && GSORT.hasOwnProperty(sort) ? GSORT[sort] : SORT.hasOwnProperty(sort) ? SORT[sort] : VISITS, up = order === 'asc';
    if (sort === 'impact' || (result && /^(prior|after|delta|clickDelta)$/.test(sort))) {
      var values = out.map(function (r) { return [r, sort === 'impact' ? impact(r, g) : comparison(result(r), g)[sort]]; });
      return values.sort(function (a, b) {
        if (a[1] === b[1]) return (a[0][RANK] || 0) - (b[0][RANK] || 0);
        if (a[1] == null) return 1;
        if (b[1] == null) return -1;
        return up ? a[1] - b[1] : b[1] - a[1];
      }).map(function (pair) { return pair[0]; });
    }
    if (col === PATH) return up ? out : out.reverse();
    if (sort === 'reason' && words) {
      var said = out.map(function (r) { return [String(words(r) || '').toLowerCase(), r]; });
      said.sort(function (a, b) {
        if (a[0] === b[0]) return a[1][RANK] - b[1][RANK];
        if (!a[0]) return 1;
        if (!b[0]) return -1;
        return (a[0] < b[0] ? -1 : 1) * (up ? 1 : -1);
      });
      return said.map(function (pair) { return pair[1]; });
    }
    if (col === CLS || col === GCLS) {
      // Worst first going up: low quality pages, the ones with the most signs on top, then fair, then good.
      // Pages with no level go last either way: first the ones Google sends nobody to, then the rest.
      return out.sort(function (a, b) {
        var x = LEVEL[a[col]], y = LEVEL[b[col]];
        if (x !== y) return x >= 8 || y >= 8 || up ? x - y : y - x;
        var d = x === 1 ? badness(b, col === GCLS) - badness(a, col === GCLS) : 0;
        return d ? (up ? d : -d) : a[RANK] - b[RANK];
      });
    }
    return out.sort(function (a, b) {
      var x = a[col], y = b[col];
      if (x === y) return a[RANK] - b[RANK];
      if (x == null) return 1;
      if (y == null) return -1;
      return up ? x - y : y - x;
    });
  }

  // ---------- conditions on the figures: "Words is under 300", "Published is before 2015", "Address contains tips"
  //
  // A figure that can carry a condition: its name, the kind of value (n a number, t a time, p a percent, d a day,
  // x Google's place, kept times ten, s words to look for), where it sits in a row, where it sits for Google's
  // visitors when that differs, whether it is one of Search Console's (shown only with it connected), and whether
  // it is part of a page's plan (shown only once a page has one).
  // A page's title is not in its row: the screen fetches the titles once, the first time one is asked about, and
  // hands them to matcher() by the post's number.
  var FIGURE = {
    address: ['Address', 's', PATH], title: ['Title', 's', -1],
    score: ['Score', 'n', SCORE, GSCORE], impressions: ['Impressions', 'n', IMPR, null, 1], clicks: ['Clicks', 'n', CLICKS, null, 1],
    visits: ['Human visits', 'n', VISITS], google: ['From Google', 'n', GOOGLE], time: ['Time on page', 't', MED, GMED],
    quick: ['Quick exits', 'p', QUICK, GQUICK], went: ['Clicked through', 'p', WENT, GWENT], end: ['Reached end', 'p', END, GEND],
    words: ['Words', 'n', WORDS], published: ['Published', 'd', PUB], changed: ['Last changed', 'd', MOD],
    clicks3: ['Clicks, last 3 months', 'n', RC, null, 1], clicks12: ['Clicks, last 12 months', 'n', YC, null, 1],
    impr12: ['Impressions, last 12 months', 'n', YI, null, 1], place: ['Average place in Google', 'x', POS, null, 1],
    read: ['Last read by Google', 'd', READ, null, 1],
    plan: ['Plan', 's', PWORD, null, 0, 1], note: ['Note', 's', NOTE, null, 0, 1], done: ['Done', 'd', PDONE, null, 0, 1],
    before: ['Score before', 'n', WAS, GWAS, 0, 1]
  };
  var FIGURES = ['address', 'title', 'words', 'published', 'changed', 'visits', 'google', 'score', 'time', 'quick', 'went', 'end',
    'impressions', 'clicks', 'clicks3', 'clicks12', 'impr12', 'place', 'read', 'plan', 'note', 'done', 'before'];
  // The comparisons a figure takes: [what the address bar says, as chosen, as the badge says it].
  function comparisons(key) {
    return FIGURE[key] && FIGURE[key][1] === 's' ? [['has', 'contains', 'contains'], ['not', 'does not contain', 'does not contain']]
      : FIGURE[key] && FIGURE[key][1] === 'd' ? [['lt', 'is before', 'before'], ['gt', 'is after', 'after']]
      : [['lt', 'is under', 'under'], ['gt', 'is over', 'over'], ['eq', 'is exactly', 'exactly']];
  }
  // What someone typed, read as the figure's kind of value: [lowest, highest] it stands for, as the rows hold
  // it. "2015" is the whole year; "0:30" and "30" are both half a minute; "1,200" and "45%" read as numbers.
  // Words to look for are taken as typed, in small letters. Null when it cannot be read.
  function typed(key, text) {
    var f = FIGURE[key], t = String(text == null ? '' : text).trim().replace(/[,\s]/g, ''), m;
    if (!f || t === '') return null;
    if (f[1] === 's') return [String(text).trim().toLowerCase()];
    if (f[1] === 'd') {
      if ((m = /^(\d{4})$/.exec(t))) return [Number(m[1]) * 10000 + 101, Number(m[1]) * 10000 + 1231];
      if ((m = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(t)) && m[2] >= 1 && m[2] <= 12 && m[3] >= 1 && m[3] <= 31) { var d = Number(m[1]) * 10000 + Number(m[2]) * 100 + Number(m[3]); return [d, d]; }
      return null;
    }
    if (f[1] === 't' && (m = /^(\d+):([0-5]?\d)$/.exec(t))) { var s = Number(m[1]) * 60 + Number(m[2]); return [s, s]; }
    if (f[1] === 'p') t = t.replace(/%$/, '');
    if (!/^\d+(\.\d+)?$/.test(t)) return null;
    var n = Number(t);
    if (f[1] === 'x') n = Math.round(n * 10);
    return [n, n];
  }
  // A condition as the badge above the list says it: "Words under 300", "Published before 2015".
  function said(c) {
    var f = FIGURE[c.f], v = typed(c.f, c.t), word = '';
    if (!f || !v) return '';
    comparisons(c.f).forEach(function (o) { if (o[0] === c.op) word = o[2]; });
    var t = String(c.t).trim();
    if (f[1] === 's') t = t.replace(/\s+/g, ' ');
    else if (f[1] === 't') t = clock(v[0]);
    else if (f[1] === 'p') t = v[0] + '%';
    else if (f[1] === 'x') t = String(v[0] / 10);
    else if (f[1] === 'n') t = commas(v[0]);
    return word ? f[0] + ' ' + word + ' ' + t : '';
  }
  // The test a row must pass for a list of conditions {f: figure, op: 'lt' | 'gt' | 'eq', t: what was typed}: all
  // of them hold. A page whose figure is not known passes no condition on it. Conditions that cannot be read yet
  // (nothing typed) are left out; null when none is left.
  // titles: every post's title in small letters by the post's number, for conditions on the title. Until the screen
  // has them (null) those conditions are left out as well; with them, a page that has no title passes none.
  function matcher(conds, g, titles) {
    var tests = [];
    (conds || []).forEach(function (c) {
      var f = FIGURE[c.f], v = typed(c.f, c.t);
      if (!f || !v || !comparisons(c.f).some(function (o) { return o[0] === c.op; })) return;
      if (f[1] === 's') {
        if (f[2] < 0 && !titles) return;
        tests.push([f[2], c.op === 'has' ? 3 : 4, v[0]]);
        return;
      }
      tests.push([g && f[3] != null ? f[3] : f[2], c.op === 'lt' ? 0 : c.op === 'gt' ? 1 : 2, v[0], v[1]]);
    });
    if (!tests.length) return null;
    return function (r) {
      for (var i = 0; i < tests.length; i++) {
        var t = tests[i], x = t[0] < 0 ? titles[r[PID]] : r[t[0]];
        if (x == null || x === '') return false;
        if (t[1] > 2) {
          if ((String(x).toLowerCase().indexOf(t[2]) >= 0) !== (t[1] === 3)) return false;
        } else if (t[1] === 0 ? x >= t[2] : t[1] === 1 ? x <= t[3] : x !== t[2]) return false;
      }
      return true;
    };
  }
  // Conditions as the address bar keeps them, "words.lt.300,published.lt.2015", and read back from it. Words to
  // look for may hold a comma or a space, so they are kept the way an address keeps them ("address.has.first%20date").
  function condsText(conds) {
    return (conds || []).filter(function (c) { return said(c) !== ''; }).map(function (c) {
      var t = String(c.t).trim();
      return c.f + '.' + c.op + '.' + (FIGURE[c.f][1] === 's' ? encodeURIComponent(t) : t.replace(/[,\s]/g, ''));
    }).join(',');
  }
  function condsFrom(text) {
    var out = [];
    String(text || '').split(',').forEach(function (part) {
      var m = /^([a-z0-9]+)\.(lt|gt|eq|has|not)\.(.+)$/.exec(part), c = m ? { f: m[1], op: m[2], t: m[3] } : null;
      if (c && FIGURE[c.f] && FIGURE[c.f][1] === 's') { try { c.t = decodeURIComponent(c.t); } catch (e) { c = null; } }
      if (c && said(c) !== '' && out.length < 12) out.push(c);
    });
    return out;
  }

  // The folders of a view. Each folder knows the folders directly inside it (by name), the rows directly in it
  // (in the view's order) and the figures of everything below it: [folder, addresses, reason 1..4, from Google, visits,
  // reason 5]. Reason 5 ("Not indexed") came later and sits at the end so the places before it stay what they were.
  function tree(rows, g) {
    var why = g ? GWHY : WHY;
    var nodes = { '/': { prefix: '/', level: -1, folders: [], rows: [], stat: ['/', 0, 0, 0, 0, 0, 0, 0, 0] } };
    function node(prefix) {
      var n = nodes[prefix];
      if (n) return n;
      var parent = node(dir(prefix));
      n = nodes[prefix] = { prefix: prefix, level: parent.level + 1, parent: parent, folders: [], rows: [], stat: [prefix, 0, 0, 0, 0, 0, 0, 0, 0] };
      parent.folders.push(prefix);
      return n;
    }
    for (var i = 0; i < rows.length; i++) {
      var r = rows[i], n = node(r[DIR]);
      n.rows.push(r);
      for (; n; n = n.parent) {
        var s = n.stat;
        s[1]++;
        if (r[why] > 0) s[r[why] === 5 ? 8 : 1 + r[why]]++;
        s[6] += r[GOOGLE];
        s[7] += r[VISITS];
      }
    }
    Object.keys(nodes).forEach(function (k) { nodes[k].folders.sort(); });
    return nodes;
  }

  // What the bottom pane shows for one row: the visits by time group, by how far readers got, and by source.
  // For Google's visitors the first two are theirs alone; the sources are always those of every visit.
  function detail(r, g) {
    function numbers(text) { return text ? String(text).split(',').map(Number) : []; }
    var all = numbers(r[DET]), n = g ? numbers(r[GDET]) : all;
    function part(list, from, len) { var out = []; for (var i = 0; i < len; i++) out.push(list[from + i] || 0); return out; }
    return { time: part(n, 0, 6), depth: part(n, 6, 5), source: part(all, 11, 6) };
  }

  // How many of a page's visits said how long they lasted: these are the ones a score is read from.
  function timed(r, g) {
    var text = r[g ? GDET : DET];
    if (!text) return 0;
    var n = String(text).split(','), sum = 0;
    for (var i = 0; i < 6; i++) sum += Number(n[i]) || 0;
    return sum;
  }

  // ---------- when a page will have enough visits to be judged on reading
  //
  // o: g (true for Google's visitors), min (visits a page needs), period (the chosen days, a number of them),
  // clickDays (how many days Search Console's clicks cover; 0 when there are none to go by) and measured (how many
  // of the chosen days have been measured; visits so far are gone by once there are 7).

  // Visits a day a page can expect: its clicks in Google search per day, or what it got per day so far, whichever
  // says more. 0 when there is nothing to go by yet.
  function rate(r, o) {
    var a = o.clickDays > 0 && r[CLICKS] != null ? r[CLICKS] / o.clickDays : 0;
    var b = o.measured >= 7 ? (o.g ? r[GOOGLE] : r[VISITS]) / o.measured : 0;
    return a > b ? a : b;
  }
  // Days until a page has its visits: 0 when it has them, null when the chosen days are too few for it ever to
  // (ten visits in 28 days takes a page that gets at least ten in 28 days) or nothing says how often it is visited.
  function daysUntil(r, o) {
    var n = o.g ? r[GOOGLE] : r[VISITS];
    if (n >= o.min) return 0;
    var per = rate(r, o);
    if (per <= 0 || per * o.period < o.min) return null;
    return Math.ceil((o.min - n) / per);
  }
  // "about 3 days", "about 4 weeks".
  function waitText(days) {
    if (days < 28) return 'about ' + days + (days === 1 ? ' day' : ' days');
    var w = Math.round(days / 7);
    return 'about ' + w + ' weeks';
  }
  // How many pages have their visits now and after each of the given numbers of days, and how many never will
  // within the chosen days: { now, at: [..], never }.
  function arrivals(rows, o, steps) {
    var out = { now: 0, at: steps.map(function () { return 0; }), never: 0 };
    for (var i = 0; i < rows.length; i++) {
      var d = daysUntil(rows[i], o);
      if (d === null) { out.never++; continue; }
      if (d === 0) out.now++;
      for (var k = 0; k < steps.length; k++) if (d <= steps[k]) out.at[k]++;
    }
    return out;
  }

  // ---------- rows as text: for the clipboard and for files
  //
  // o says what the rows are about: g (true for Google's visitors), linked (Search Console is connected, so its
  // three columns exist), origin ("https://example.com", put in front of every address), site (the site's
  // address as shown), from and to (first and last of the days the figures cover, "2026-11-01"), plans (a page
  // has a plan, so the plan's columns exist).

  var REASON = { 1: 'No Google visits', 2: 'Readers leave fast', 4: 'Thin', 5: 'Not indexed' };
  var QUALITY = { 1: 'Low', 2: 'Good', 3: 'Fair', 4: 'Dormant' };
  var MONTH = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  // The columns in the screen's order: heading, the name in a JSON file, whether it holds a number, whether it
  // is only in the files, whether it is part of a page's plan.
  var OUT = [
    ['address', 'Address', 'address', 0], ['quality', 'Quality', 'quality', 0], ['reason', 'Reason', 'reason', 0], ['score', 'Score', 'score', 1],
    ['before', 'Score before', 'score_before', 1, 0, 1], ['plan', 'Plan', 'plan', 0, 0, 1], ['note', 'Note', 'note', 0, 0, 1], ['done', 'Done', 'done', 0, 0, 1],
    ['indexed', 'Indexed', 'indexed', 0], ['impressions', 'Impressions', 'impressions', 1], ['clicks', 'Clicks', 'clicks', 1],
    ['visits', 'Human visits', 'human_visits', 1], ['google', 'From Google', 'from_google', 1], ['time', 'Time on page', 'time_on_page_seconds', 1],
    ['quick', 'Quick exits', 'quick_exits_percent', 1], ['went', 'Clicked through', 'clicked_through_percent', 1], ['end', 'Reached end', 'reached_end_percent', 1],
    ['words', 'Words', 'words', 1], ['published', 'Published', 'published', 0],
    // Only in the files (CSV, JSON): what URL details shows beyond the columns.
    ['changed', 'Last changed', 'last_changed', 0, 1], ['clicks3', 'Clicks, last 3 months', 'clicks_last_3_months', 1, 1],
    ['clicks12', 'Clicks, last 12 months', 'clicks_last_12_months', 1, 1], ['impr12', 'Impressions, last 12 months', 'impressions_last_12_months', 1, 1],
    ['place', 'Average place in Google', 'average_place_in_google', 1, 1], ['read', 'Last read by Google', 'last_read_by_google', 0, 1]
  ];
  var MEANS = {
    quality: 'Low, Fair, Good, Dormant (no score yet and no visits from Google), or null when there are not enough visits to say',
    reason: 'What is noted about the page: every sign it carries',
    score: '0 to 100. Every visit by a person counts by how long the person used the page (under 5 seconds 0, a minute or more 100), or 100 when it ended with a click on a link to another page. Recent visits count more.',
    score_before: 'Score saved from the dashboard before the page went offline or when work was marked done',
    score_before_28d: 'Score over 28 complete days before the change',
    score_after_28d: 'Score over 28 complete days after the change',
    score_change: 'Score change in points across the two complete periods',
    google_clicks_change: 'Change in Google clicks across the two complete periods',
    plan: 'What is planned for the page: Update, Merge, Redirect, Remove or Keep',
    note: 'The note kept with the page',
    done: 'Day the plan was marked done',
    indexed: 'Google has the page in its index (Search Console)',
    impressions: 'Times the page was shown in Google search (Search Console)',
    clicks: 'Clicks from Google search (Search Console)',
    human_visits: 'Visits by people, bots left out',
    from_google: 'Human visits that came from Google',
    time_on_page_seconds: 'The middle visit: half stayed longer, half less',
    quick_exits_percent: 'Visits that left in under 15 seconds without clicking through',
    clicked_through_percent: 'Visits that ended with a click on a link to another page',
    reached_end_percent: 'Visits where the end of the article came on screen',
    words: 'Words in the page\'s own text',
    published: 'Year the page was published',
    last_changed: 'Day the page was last changed in WordPress',
    clicks_last_3_months: 'Clicks from Google search in the last 3 months (Search Console)',
    clicks_last_12_months: 'Clicks from Google search in the last 12 months (Search Console)',
    impressions_last_12_months: 'Times the page was shown in Google search in the last 12 months (Search Console)',
    average_place_in_google: 'Average place in Google search over the last 3 months (Search Console)',
    last_read_by_google: 'Day Google last read the page (Search Console)'
  };
  // files: for a file, which also carries the figures beyond the columns.
  function outCols(o, files) {
    var columns = OUT;
    if (o.result) {
      columns = OUT.concat([['prior', 'Before (28 days)', 'score_before_28d', 1], ['after', 'After (28 days)', 'score_after_28d', 1],
        ['delta', 'Score change', 'score_change', 1]], o.linked ? [['clickDelta', 'Google clicks change', 'google_clicks_change', 1]] : []);
    }
    return columns.filter(function (c) { return (files || !c[4]) && (o.plans || !c[5]) && (o.linked || (c[0] !== 'indexed' && !(FIGURE[c[0]] && FIGURE[c[0]][4]))); });
  }
  // 20190303 as "2019-03-03".
  function day(d) { if (d == null) return ''; d = String(d); return d.slice(0, 4) + '-' + d.slice(4, 6) + '-' + d.slice(6, 8); }
  function clock(s) { return s == null ? '' : Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function commas(n) { return n == null ? '' : String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function plain(n) { return n == null ? '' : String(n); }
  // "Nov 3 to Nov 20 2026"; the first day carries its year too when the two differ.
  function daysText(from, to) {
    var a = String(from).split('-'), b = String(to).split('-');
    return MONTH[Number(a[1]) - 1] + ' ' + Number(a[2]) + (a[0] !== b[0] ? ' ' + a[0] : '') + ' to ' + MONTH[Number(b[1]) - 1] + ' ' + Number(b[2]) + ' ' + b[0];
  }

  // One row's cells. screen: written as the list shows them (1,920 and 2018, an empty quality for "not enough
  // visits"); otherwise as a spreadsheet wants them (1920 and 2018-05-02, the verdict always in words).
  function cells(r, o, screen, files) {
    var P = fields(o.g), n = screen ? commas : plain;
    return outCols(o, files).map(function (c) {
      switch (c[0]) {
        case 'address': return o.origin + r[PATH];
        case 'quality':
          // A page that is offline ("Changed" tab) has no figures, so no verdict either.
          if (o.state && o.state[r[PID]] && r[VISITS] == null) return '';
          return QUALITY[r[P.CLS]] || (screen ? '' : 'Not enough visits');
        case 'reason':
          // The "Changed" tab: the page's state there ("Draft, redirects to /x/"), as its Status column shows it.
          if (o.state && o.state[r[PID]]) return o.state[r[PID]];
          return r[P.WHY] ? signs(r, o.g).join(', ') : screen && r[P.CLS] === 0 ? 'Not enough visits' : '';
        case 'prior': case 'after': case 'delta': case 'clickDelta': return plain(comparison(o.result(r), o.g)[c[0]]);
        case 'score': return plain(r[P.SCORE]);
        case 'before': return plain(r[P.WAS]);
        case 'plan': return r[PLAN] && r[PLAN] < 6 ? PLANS[r[PLAN]] : '';
        case 'note': return r[NOTE] || '';
        case 'done': return day(r[PDONE]);
        case 'indexed': return r[IDX] === 1 ? 'Yes' : r[IDX] === 2 ? 'No' : '';
        case 'impressions': return n(r[IMPR]);
        case 'clicks': return n(r[CLICKS]);
        case 'visits': return n(r[VISITS]);
        case 'google': return n(r[GOOGLE]);
        case 'time': return clock(r[P.MED]);
        case 'quick': return r[P.QUICK] == null ? '' : r[P.QUICK] + '%';
        case 'went': return r[P.WENT] == null ? '' : r[P.WENT] + '%';
        case 'end': return r[P.END] == null ? '' : r[P.END] + '%';
        case 'words': return n(r[WORDS]);
        case 'published':
          if (r[PUB] == null) return '';
          var d = String(r[PUB]);
          return screen ? d.slice(0, 4) : d.slice(0, 4) + '-' + d.slice(4, 6) + '-' + d.slice(6, 8);
        case 'changed': return day(r[MOD]);
        case 'clicks3': return n(r[RC]);
        case 'clicks12': return n(r[YC]);
        case 'impr12': return n(r[YI]);
        case 'place': return r[POS] == null ? '' : String(r[POS] / 10);
        case 'read': return day(r[READ]);
      }
      return '';
    });
  }

  function heads(o, files) { return outCols(o, files).map(function (c) { return c[1]; }); }

  // Comma separated, the way spreadsheets open it: a cell with a comma, a quote or a line break sits in quotes.
  function toCSV(rows, o) {
    function q(v) { v = String(v); return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
    var out = [heads(o, true).map(q).join(',')];
    for (var i = 0; i < rows.length; i++) out.push(cells(rows[i], o, false, true).map(q).join(','));
    return out.join('\n') + '\n';
  }

  // Tab separated with headings: pasted into a spreadsheet, every figure lands in its own cell.
  function toTable(rows, o) {
    function q(v) { return String(v).replace(/[\t\n\r]+/g, ' '); }
    var out = [heads(o).join('\t')];
    for (var i = 0; i < rows.length; i++) out.push(cells(rows[i], o, false).map(q).join('\t'));
    return out.join('\n');
  }

  // A Markdown table, written as the list shows the rows, under one line that says what they are.
  function toMarkdown(rows, o) {
    var cols = outCols(o);
    function q(v) { return String(v).replace(/\|/g, '\\|').replace(/[\n\r]+/g, ' '); }
    var out = [o.site + ', ' + daysText(o.from, o.to) + ', ' + (o.g ? 'Google visits only' : 'all visits'), '',
      '| ' + cols.map(function (c) { return c[1]; }).join(' | ') + ' |',
      '| ' + cols.map(function (c) { return c[3] ? '---:' : '---'; }).join(' | ') + ' |'];
    for (var i = 0; i < rows.length; i++) out.push('| ' + cells(rows[i], o, true).map(q).join(' | ') + ' |');
    return out.join('\n') + '\n';
  }

  // JSON for a program or an AI agent: what the file is about, what each figure means, then one entry per page.
  // Times are in seconds, a figure that is not there is null.
  function toJSON(rows, o) {
    var P = fields(o.g), cols = outCols(o, true), means = {};
    cols.forEach(function (c) { if (MEANS[c[2]]) means[c[2]] = MEANS[c[2]]; });
    function nul(v) { return v == null ? null : v; }
    var pages = rows.map(function (r) {
      var all = {
        address: o.origin + r[PATH],
        quality: QUALITY[r[P.CLS]] || null,
        reason: o.state && o.state[r[PID]] ? o.state[r[PID]] : r[P.WHY] ? signs(r, o.g).join(', ') : null,
        score: nul(r[P.SCORE]),
        score_before: nul(r[P.WAS]), plan: r[PLAN] && r[PLAN] < 6 ? PLANS[r[PLAN]] : null, note: r[NOTE] || null, done: day(r[PDONE]) || null,
        indexed: r[IDX] === 1 ? true : r[IDX] === 2 ? false : null,
        impressions: nul(r[IMPR]), clicks: nul(r[CLICKS]),
        human_visits: r[VISITS], from_google: r[GOOGLE],
        time_on_page_seconds: nul(r[P.MED]), quick_exits_percent: nul(r[P.QUICK]), clicked_through_percent: nul(r[P.WENT]), reached_end_percent: nul(r[P.END]),
        words: nul(r[WORDS]), published: r[PUB] == null ? null : Math.floor(r[PUB] / 10000),
        last_changed: day(r[MOD]) || null, clicks_last_3_months: nul(r[RC]), clicks_last_12_months: nul(r[YC]), impressions_last_12_months: nul(r[YI]),
        average_place_in_google: r[POS] == null ? null : r[POS] / 10, last_read_by_google: day(r[READ]) || null
      }, one = {};
      if (o.result) {
        var info = comparison(o.result(r), o.g);
        all.score_before_28d = info.prior; all.score_after_28d = info.after;
        all.score_change = info.delta; all.google_clicks_change = info.clickDelta;
      }
      cols.forEach(function (c) { one[c[2]] = all[c[2]]; });
      return one;
    });
    return JSON.stringify({
      made_by: 'Site Quality by Eric Lancheres', site: o.site, days: { from: o.from, to: o.to },
      visits: o.g ? 'google' : 'all', fields: means, pages: pages
    }, null, 2) + '\n';
  }

  // The addresses alone, one to a line.
  function toAddresses(rows, o) {
    return rows.map(function (r) { return o.origin + r[PATH]; }).join('\n');
  }

  // The words in a page's address, as a search phrase: "/guides/best-running-shoes/" gives "best running shoes".
  // Empty when the last part of the address holds no word (a number, a date, the front page).
  function words(path) {
    var parts = String(path || '').split(/[?#]/)[0].split('/').filter(Boolean), last = parts.length ? parts[parts.length - 1] : '';
    try { last = decodeURIComponent(last); } catch (e) {}
    last = last.replace(/\.(html?|php|aspx?)$/i, '').replace(/[-_+.\s]+/g, ' ').trim().toLowerCase();
    return last.replace(/[\d\s!-\/:-@\[-`{-~]/g, '').length < 2 ? '' : last.slice(0, 100).trim();
  }

  root.esqList = {
    F: { PATH: PATH, CLS: CLS, WHY: WHY, GOOGLE: GOOGLE, VISITS: VISITS, MED: MED, WORDS: WORDS, QUICK: QUICK, END: END, PUB: PUB, IDX: IDX, IMPR: IMPR, CLICKS: CLICKS, COV: COV, DET: DET, PID: PID, GCLS: GCLS, GWHY: GWHY, GMED: GMED, GQUICK: GQUICK, GEND: GEND, GDET: GDET, SCORE: SCORE, WENT: WENT, GSCORE: GSCORE, GWENT: GWENT, MOD: MOD, RC: RC, YC: YC, YI: YI, POS: POS, READ: READ, OUT: EXCLUDED, PLAN: PLAN, NOTE: NOTE, PDONE: PDONE, WAS: WAS, GWAS: GWAS, PWORD: PWORD, RANK: RANK, DIR: DIR },
    fields: fields, dir: dir, prepare: prepare, counts: counts, topFolders: topFolders, view: view, tree: tree, detail: detail, timed: timed, siteScore: siteScore, SITE_FAIR: SITE_FAIR, SITE_PAGES: SITE_PAGES,
    impact: impact, planView: planView, comparison: comparison, outcomes: outcomes,
    PLANS: PLANS, plan: plan, REASON: REASON, SIGN: SIGN, signs: signs, badness: badness, QUALITY: QUALITY, daysText: daysText, rate: rate, daysUntil: daysUntil, waitText: waitText, arrivals: arrivals, toCSV: toCSV, toTable: toTable, toMarkdown: toMarkdown, toJSON: toJSON, toAddresses: toAddresses,
    FIGURE: FIGURE, FIGURES: FIGURES, comparisons: comparisons, typed: typed, said: said, matcher: matcher, condsText: condsText, condsFrom: condsFrom, day: day, words: words
  };
})(typeof window !== 'undefined' ? window : globalThis);
