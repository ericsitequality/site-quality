// Tests for the list's own work in the browser: tabs, search, sorting, folders, the bottom pane's figures.
//   node --test tests/list.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import fs from 'node:fs';

const src = fs.readFileSync(new URL('../plugin/erics-site-quality/assets/list.js', import.meta.url), 'utf8');
const window = {};
vm.runInNewContext(src, { window });
const L = window.esqList;
const same = (got, want) => assert.deepEqual(JSON.parse(JSON.stringify(got)), want);

// address, verdict, reason, from Google, visits, middle time, words, quick exits, reached end, published,
// indexed, impressions, clicks, Google's words, an empty place, bottom pane, the post behind it;
// then the reading from Google's visitors alone: verdict, reason, middle time, quick exits, reached end,
// an empty place, bottom pane. g gives that verdict, reason and middle time; left out, they are the same.
// Last: the score and the visits that followed a link, of all visits and of Google's. m gives those four.
const row = (path, cls, why, google, visits, med, words = 1000, pub = 20200101, m = null, g = [cls, why, med]) =>
  [path, cls, why, google, visits, med, words, null, null, pub, null, null, null, null, null, null, 0, g[0], g[1], g[2], null, null, null, null].concat(m || [null, null, null, null]);
const site = () => L.prepare([
  row('/zebra/', 2, 0, 9, 50, 225),
  row('/about/', 1, 4, 0, 40, 30, 120),
  row('/', 0, 0, 1, 3, 4),
  row('/category/b/x/', 1, 1, 0, 12, 20),
  row('/category/a/', 2, 0, 15, 15, 90),
  row('/Category/Mixed-Case/', 0, 0, 0, 0, null),
  row('/2021/03/audit/', 1, 2, 5, 40, 8),
  row('/2021/03/', 1, 2, 2, 11, 6),
  row('/2021/04/plan', 0, 0, 0, 0, null),
  row('/100%-true/', 0, 0, 0, 1, null),
]);
const paths = (rows) => rows.map((r) => r[0]);

test('the folder an address sits in', () => {
  assert.equal(L.dir('/2021/03/audit/'), '/2021/03/');
  assert.equal(L.dir('/about/'), '/');
  assert.equal(L.dir('/'), '/');
  assert.equal(L.dir('/a/b'), '/a/');
});

test('tab counts add up', () => {
  const c = L.counts(site());
  same(c, { all: 10, low: 4, fair: 0, good: 2, nev: 4, dor: 0, scored: 0, r1: 1, r2: 2, r3: 0, r4: 1, r5: 0 });
  assert.equal(c.low + c.fair + c.good + c.nev, c.all);
  assert.equal(c.r1 + c.r2 + c.r3 + c.r4, c.low);
});

test('top folders by low quality addresses, most first', () => {
  same(L.topFolders(site()), [['/2021/', 2], ['/category/', 1]]);
  same(L.topFolders(site(), 1), [['/2021/', 2]]);
});

test('a tab keeps only its rows', () => {
  const rows = site();
  assert.equal(L.view(rows, 'all', '', 'visits', 'desc').length, 10);
  same(paths(L.view(rows, 'low', '', 'visits', 'desc')), ['/2021/03/audit/', '/about/', '/category/b/x/', '/2021/03/']);
  same(paths(L.view(rows, 'good', '', 'visits', 'desc')), ['/zebra/', '/category/a/']);
  same(paths(L.view(rows, 'r2', '', 'visits', 'desc')), ['/2021/03/audit/', '/2021/03/']);
  assert.equal(L.view(rows, 'nev', '', 'visits', 'desc').length, 4);
  assert.equal(L.view(rows, 'r3', '', 'visits', 'desc').length, 0);
});

test('search looks inside the address, whatever the capitals, and takes % as a plain character', () => {
  const rows = site();
  same(paths(L.view(rows, 'all', 'category/', 'address', 'asc')), ['/Category/Mixed-Case/', '/category/a/', '/category/b/x/']);
  same(paths(L.view(rows, 'all', '  MIXED ', 'address', 'asc')), ['/Category/Mixed-Case/']);
  same(paths(L.view(rows, 'all', '%', 'address', 'asc')), ['/100%-true/']);
  same(paths(L.view(rows, 'low', '2021', 'visits', 'desc')), ['/2021/03/audit/', '/2021/03/']);
  assert.equal(L.view(rows, 'all', 'nothing-like-this', 'visits', 'desc').length, 0);
});

test('sorting: most first, equal figures in address order', () => {
  const rows = site();
  same(paths(L.view(rows, 'all', '', 'visits', 'desc')).slice(0, 4), ['/zebra/', '/2021/03/audit/', '/about/', '/category/a/']);
  same(paths(L.view(rows, 'all', '', 'visits', 'asc')).slice(0, 3), ['/2021/04/plan', '/Category/Mixed-Case/', '/100%-true/']);
});

test('sorting: addresses without a figure go last, whichever way', () => {
  const rows = site();
  const up = L.view(rows, 'all', '', 'time', 'asc'), down = L.view(rows, 'all', '', 'time', 'desc');
  assert.equal(up[0][0], '/');
  assert.equal(down[0][0], '/zebra/');
  same(paths(up).slice(-3), ['/100%-true/', '/2021/04/plan', '/Category/Mixed-Case/']);
  same(paths(down).slice(-3), ['/100%-true/', '/2021/04/plan', '/Category/Mixed-Case/']);
});

test('sorting: by address both ways, and a column that does not exist falls back on visits', () => {
  const rows = site();
  assert.equal(L.view(rows, 'all', '', 'address', 'asc')[0][0], '/');
  assert.equal(L.view(rows, 'all', '', 'address', 'desc')[0][0], '/zebra/');
  assert.equal(L.view(rows, 'all', '', 'x; DROP', 'desc')[0][0], '/zebra/');
  assert.equal(L.view(rows, 'all', '', 'toString', 'desc')[0][0], '/zebra/');
  // Expected is not a column of the list: asking to sort by it falls back on visits.
  assert.equal(L.view(rows, 'all', '', 'expected', 'desc')[0][0], '/zebra/');
});

// Four pages with a score: one of each level, and one that has no score yet.
const scored = () => L.prepare([
  row('/low/', 1, 2, 3, 20, 6, 1000, 20200101, [22, 0, 35, 0], [1, 2, 6]),
  row('/fair/', 3, 0, 3, 20, 31, 1000, 20200101, [55, 8, 71, 20], [2, 0, 50]),
  row('/good/', 2, 0, 3, 20, 80, 1000, 20200101, [84, 40, 41, 10], [3, 0, 20]),
  row('/new/', 0, 0, 0, 2, null),
]);

test('three levels: Fair has a tab and a count of its own, and quality sorts from low to good', () => {
  const rows = scored();
  same(L.counts(rows), { all: 4, low: 1, fair: 1, good: 1, nev: 1, dor: 0, scored: 3, r1: 0, r2: 1, r3: 0, r4: 0, r5: 0 });
  same(paths(L.view(rows, 'fair', '', 'visits', 'desc')), ['/fair/']);
  same(paths(L.view(rows, 'fair', '', 'visits', 'desc', true)), ['/good/']);
  // A page with no level yet is not the worst page: it goes last both ways.
  same(paths(L.view(rows, 'all', '', 'quality', 'asc')), ['/low/', '/fair/', '/good/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'quality', 'desc')), ['/good/', '/fair/', '/low/', '/new/']);
  // Google's visitors: /fair/ is good, /good/ is fair, /low/ stays low.
  same(paths(L.view(rows, 'all', '', 'quality', 'desc', true)), ['/fair/', '/good/', '/low/', '/new/']);
});

test('a page with no score that Google sends nobody to has a level of its own: not low, its own tab, after the judged pages', () => {
  const rows = L.prepare([row('/low/', 1, 2, 5, 40, 8), row('/quiet/', 4, 1, 0, 3, 94), row('/new/', 0, 0, 1, 3, 4), row('/good/', 2, 1, 0, 9, 130)]);
  const c = L.counts(rows);
  same(c, { all: 4, low: 1, fair: 0, good: 1, nev: 1, dor: 1, scored: 0, r1: 2, r2: 1, r3: 0, r4: 0, r5: 0 });
  same(paths(L.view(rows, 'dor', '', 'visits', 'desc')), ['/quiet/']);
  same(paths(L.view(rows, 'low', '', 'visits', 'desc')), ['/low/']);
  same(paths(L.view(rows, 'nev', '', 'visits', 'desc')), ['/new/']);
  // It is not a fourth level: it goes after the judged pages both ways, and before the pages with nothing noted.
  same(paths(L.view(rows, 'all', '', 'quality', 'asc')), ['/low/', '/good/', '/quiet/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'quality', 'desc')), ['/good/', '/low/', '/quiet/', '/new/']);
  assert.equal(L.QUALITY[4], 'Dormant');
  // It is left out of the site score: one good page and one low quality page make 50.
  assert.equal(L.siteScore(c, 0), 50);
  // A sign of low quality is named before what Google's visits say.
  const P = L.fields(false), r = rows.find((x) => x[0] === '/quiet/');
  r[P.SIGNS] = 4 | 32;
  same(L.signs(r), ['Thin', 'No Google visits']);
});

test('the score and the visits that followed a link sort like any figure, a page without them last', () => {
  const rows = scored();
  same(paths(L.view(rows, 'all', '', 'score', 'desc')), ['/good/', '/fair/', '/low/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'score', 'asc')), ['/low/', '/fair/', '/good/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'score', 'desc', true)), ['/fair/', '/good/', '/low/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'went', 'desc')), ['/good/', '/fair/', '/low/', '/new/']);
  same(paths(L.view(rows, 'all', '', 'went', 'desc', true)), ['/fair/', '/good/', '/low/', '/new/']);
  // The folder and the place in address order sit after the figures and leave them as they came.
  same([rows[0][L.F.SCORE], rows[0][L.F.WENT], rows[0][L.F.GSCORE], rows[0][L.F.GWENT]], [55, 8, 71, 20]);
  assert.equal(rows[0][L.F.DIR], '/');
  assert.equal(L.fields(true).SCORE, L.F.GSCORE);
});

test('how many of a page\'s visits were timed', () => {
  const r = row('/a/', 0, 0, 3, 9, 8);
  r[L.F.DET] = '1,1,0,0,2,0,4,0,0,0,0,0,3,0,1,0';
  r[L.F.GDET] = '1,0,0,0,2,0,3,0,0,0,0';
  assert.equal(L.timed(r, false), 4);
  assert.equal(L.timed(r, true), 3);
  assert.equal(L.timed(row('/b/', 0, 0, 0, 0, null), false), 0);
});

test('sorting leaves the rows it was given in address order', () => {
  const rows = site();
  L.view(rows, 'all', '', 'visits', 'desc');
  L.view(rows, 'all', '', 'address', 'desc');
  same(paths(rows), paths(rows.slice().sort((a, b) => (a[0] < b[0] ? -1 : 1))));
});

test('the tree: folders with the figures of everything below them', () => {
  const rows = site();
  const t = L.tree(L.view(rows, 'all', '', 'visits', 'desc'));
  same(t['/'].folders, ['/2021/', '/Category/', '/category/']);
  same(paths(t['/'].rows), ['/zebra/', '/about/', '/', '/100%-true/']);
  // folder, addresses, reasons 1 to 4, from Google, visits
  same(t['/2021/'].stat, ['/2021/', 3, 0, 2, 0, 0, 7, 51, 0]);
  same(t['/category/'].stat, ['/category/', 2, 1, 0, 0, 0, 15, 27, 0]);
  same(t['/2021/'].folders, ['/2021/03/', '/2021/04/']);
  // A page at /2021/03/ sits in /2021/, beside the folder of the same name.
  same(paths(t['/2021/'].rows), ['/2021/03/']);
  same(paths(t['/2021/03/'].rows), ['/2021/03/audit/']);
  same(paths(t['/2021/'].folders.map((k) => t[k].rows).flat()), ['/2021/03/audit/', '/2021/04/plan']);
  assert.equal(t['/'].level, -1);
  assert.equal(t['/2021/'].level, 0);
  assert.equal(t['/2021/03/'].level, 1);
  assert.equal(t['/'].stat[1], 10);
});

test('the tree of a tab holds only folders with something in them', () => {
  const t = L.tree(L.view(site(), 'low', '', 'visits', 'desc'));
  same(t['/'].folders, ['/2021/', '/category/']);
  same(t['/category/'].folders, ['/category/b/']);
  same(t['/category/b/'].stat, ['/category/b/', 1, 1, 0, 0, 0, 0, 12, 0]);
  same(paths(t['/category/'].rows), []);
  same(paths(t['/'].rows), ['/about/']);
  // A page at /2021/03/ sits in /2021/, beside the folder of the same name.
  same(paths(t['/2021/'].rows), ['/2021/03/']);
});

test('the bottom pane reads its figures from the row', () => {
  const r = row('/a/', 1, 2, 40, 40, 8);
  r[15] = '15,9,0,0,16,0,36,0,0,0,4,0,40,0,0,0';
  same(L.detail(r), { time: [15, 9, 0, 0, 16, 0], depth: [36, 0, 0, 0, 4], source: [0, 40, 0, 0, 0, 0] });
  same(L.detail(row('/b/', 0, 0, 0, 0, null)), { time: [0, 0, 0, 0, 0, 0], depth: [0, 0, 0, 0, 0], source: [0, 0, 0, 0, 0, 0] });
});

// The same addresses as Google's visitors saw them: /zebra/ is good for everyone and left fast by them,
// /about/ has too few of them to say, /category/a/ is read longest by them.
const googleSite = () => L.prepare([
  row('/zebra/', 2, 0, 30, 50, 225, 1000, 20200101, null, [1, 2, 9]),
  row('/about/', 1, 4, 3, 40, 30, 120, 20200101, null, [0, 0, null]),
  row('/', 0, 0, 1, 3, 4, 1000, 20200101, null, [0, 0, null]),
  row('/category/a/', 2, 0, 15, 15, 90, 1000, 20200101, null, [2, 0, 140]),
  row('/2021/03/audit/', 1, 2, 12, 40, 8, 1000, 20200101, null, [2, 0, 61]),
]);

test('Google visitors: the tabs count their verdicts', () => {
  const rows = googleSite();
  same(L.counts(rows), { all: 5, low: 2, fair: 0, good: 2, nev: 1, dor: 0, scored: 0, r1: 0, r2: 1, r3: 0, r4: 1, r5: 0 });
  same(L.counts(rows, true), { all: 5, low: 1, fair: 0, good: 2, nev: 2, dor: 0, scored: 0, r1: 0, r2: 1, r3: 0, r4: 0, r5: 0 });
  const c = L.counts(rows, true);
  assert.equal(c.low + c.fair + c.good + c.nev, c.all);
});

test('Google visitors: a tab holds the addresses with that verdict from them, sorted on their figures', () => {
  const rows = googleSite();
  same(paths(L.view(rows, 'low', '', 'visits', 'desc', true)), ['/zebra/']);
  same(paths(L.view(rows, 'low', '', 'visits', 'desc', false)), ['/2021/03/audit/', '/about/']);
  same(paths(L.view(rows, 'r2', '', 'visits', 'desc', true)), ['/zebra/']);
  same(paths(L.view(rows, 'nev', '', 'address', 'asc', true)), ['/', '/about/']);
  // Time on page: theirs, with the addresses that have none last.
  same(paths(L.view(rows, 'all', '', 'time', 'desc', true)), ['/category/a/', '/2021/03/audit/', '/zebra/', '/', '/about/']);
  same(paths(L.view(rows, 'all', '', 'time', 'desc', false)), ['/zebra/', '/category/a/', '/about/', '/2021/03/audit/', '/']);
  // Columns that are not about reading are the same either way.
  same(paths(L.view(rows, 'all', '', 'google', 'desc', true)), paths(L.view(rows, 'all', '', 'google', 'desc', false)));
});

test('Google visitors: folders, top folders and the place of each figure', () => {
  const rows = googleSite();
  same(L.tree(L.view(rows, 'all', '', 'visits', 'desc', true), true)['/2021/'].stat, ['/2021/', 1, 0, 0, 0, 0, 12, 40, 0]);
  same(L.tree(L.view(rows, 'all', '', 'visits', 'desc', false), false)['/2021/'].stat, ['/2021/', 1, 0, 1, 0, 0, 12, 40, 0]);
  same(L.topFolders(rows, 0, false), [['/2021/', 1]]);
  same(L.topFolders(rows, 0, true), []);
  assert.equal(L.fields(false).MED, L.F.MED);
  assert.equal(L.fields(true).MED, L.F.GMED);
  assert.equal(L.fields(true).CLS, L.F.GCLS);
});

test('Google visitors: the bottom pane reads their times and depths, and everyone\'s sources', () => {
  const r = row('/a/', 1, 2, 30, 40, 8);
  r[L.F.DET] = '15,9,0,0,16,0,36,0,0,0,4,0,30,0,10,0';
  r[L.F.GDET] = '10,5,0,0,15,0,27,0,0,0,3';
  same(L.detail(r, true), { time: [10, 5, 0, 0, 15, 0], depth: [27, 0, 0, 0, 3], source: [0, 30, 0, 10, 0, 0] });
  same(L.detail(r, false), { time: [15, 9, 0, 0, 16, 0], depth: [36, 0, 0, 0, 4], source: [0, 30, 0, 10, 0, 0] });
  same(L.detail(row('/b/', 0, 0, 0, 0, null), true), { time: [0, 0, 0, 0, 0, 0], depth: [0, 0, 0, 0, 0], source: [0, 0, 0, 0, 0, 0] });
});

test('100,000 addresses: every click is answered in well under a second', () => {
  let seed = 7;
  const rnd = (n) => { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed % n; };
  const big = [];
  for (let i = 0; i < 100000; i++) {
    const visits = rnd(10) < 6 ? 0 : rnd(400);
    const cls = visits < 10 ? (rnd(3) ? 0 : 1) : 1 + rnd(2);
    big.push(row(`/${2010 + rnd(15)}/${String(1 + rnd(12)).padStart(2, '0')}/post-${i}-a-longer-name-like-real-ones/`, cls, cls === 1 ? 1 + rnd(4) : 0, rnd(visits + 1), visits, visits ? rnd(600) : null, 200 + rnd(3000), 20100101 + rnd(150000)));
  }
  const took = {};
  const time = (name, fn) => { const t = performance.now(); const out = fn(); took[name] = Math.round(performance.now() - t); return out; };
  const rows = time('take the summary in', () => L.prepare(big));
  time('tab counts and top folders', () => { L.counts(rows); L.topFolders(rows); });
  const all = time('All, by visits', () => L.view(rows, 'all', '', 'visits', 'desc'));
  time('Low quality, by visits', () => L.view(rows, 'low', '', 'visits', 'desc'));
  time('All, by time on page, least first', () => L.view(rows, 'all', '', 'time', 'asc'));
  time('All, by address', () => L.view(rows, 'all', '', 'address', 'desc'));
  time('switch to Google visitors', () => { L.counts(rows, true); L.topFolders(rows, 0, true); L.view(rows, 'low', '', 'google', 'desc', true); });
  const found = time('search "post-4242"', () => L.view(rows, 'all', 'post-4242', 'visits', 'desc'));
  const t = time('the tree of All', () => L.tree(all));
  console.log(took);
  assert.equal(all.length, 100000);
  assert.equal(found.length, 11);
  assert.equal(t['/'].stat[1], 100000);
  for (const k of Object.keys(took)) assert.ok(took[k] < 1000, `${k} took ${took[k]} ms`);
});

// ---------- rows as text: copies and files

// A full row as the server sends one: the reading from all visits, then the one from Google's visitors.
const full = (path, o = {}) => {
  // A figure given as null stays null (the page has none); one left out gets the usual value.
  const v = (k, usual) => (k in o ? o[k] : usual);
  return [path, v('cls', 2), v('why', 0), v('google', 412), v('visits', 3490), v('med', 64), v('words', 1920), v('quick', 16), v('end', 44),
    v('pub', 20180502), v('idx', 1), v('impr', 8576), v('clicks', 36), 1, null, null, 5, v('gcls', 1), v('gwhy', 2), v('gmed', 9), v('gquick', 67), v('gend', 6), null, null,
    v('score', 74), v('went', 12), v('gscore', 31), v('gwent', 4)];
};
const four = () => L.prepare([
  full('/how-women-want-men-to-approach-them/'),
  full('/first-date-ideas/', { cls: 1, why: 1, google: 0, visits: 2950, med: 52, words: 1340, quick: 22, end: 31, pub: 20220110, clicks: 0, impr: 5391 }),
  full('/new, "quoted" page/', { cls: 0, why: 0, google: 0, visits: 3, med: null, words: null, quick: null, end: null, pub: null, idx: 0, impr: null, clicks: null, gcls: 0, gwhy: 0, gmed: null, gquick: null, gend: null, score: null, went: null, gscore: null, gwent: null }),
  full('/a|b/', { cls: 1, why: 2, idx: 2, score: 22 }),
]);
const about = { g: false, linked: true, origin: 'https://www.example.com', site: 'https://www.example.com/', from: '2026-11-01', to: '2026-11-28' };

test('a file of comma separated rows', () => {
  const lines = L.toCSV(four(), about).split('\n');
  assert.equal(lines[0], 'Address,Quality,Reason,Score,Indexed,Impressions,Clicks,Human visits,From Google,Time on page,Quick exits,Clicked through,Reached end,Words,Published,Last changed,"Clicks, last 3 months","Clicks, last 12 months","Impressions, last 12 months",Average place in Google,Last read by Google');
  assert.equal(lines.length, 6);   // heading, four rows, and the file ends with a line break
  assert.equal(lines[5], '');
  assert.equal(lines[1], 'https://www.example.com/a|b/,Low,Readers leave fast,22,No,8576,36,3490,412,1:04,16%,12%,44%,1920,2018-05-02,,,,,,');
  assert.equal(lines[2], 'https://www.example.com/first-date-ideas/,Low,No Google visits,74,Yes,5391,0,2950,0,0:52,22%,12%,31%,1340,2022-01-10,,,,,,');
  // An address with a comma and quotes sits in quotes, its own quotes doubled; missing figures are empty.
  assert.equal(lines[4], ['"https://www.example.com/new, ""quoted"" page/"', 'Not enough visits', '', '', '', '', '', '3', '0', '', '', '', '', '', '', '', '', '', '', '', ''].join(','));
});

test('without Search Console its three columns are left out everywhere', () => {
  const o = { ...about, linked: false };
  assert.equal(L.toCSV(four(), o).split('\n')[0], 'Address,Quality,Reason,Score,Human visits,From Google,Time on page,Quick exits,Clicked through,Reached end,Words,Published,Last changed');
  assert.equal(L.toTable(four(), o).split('\n')[1].split('\t').length, 12);
  assert.ok(!L.toMarkdown(four(), o).includes('Impressions'));
  const json = JSON.parse(L.toJSON(four(), o));
  assert.ok(!('clicks' in json.pages[0]) && !('indexed' in json.fields) && 'words' in json.fields);
});

test('a table for spreadsheets: a tab between cells, headings first, plain numbers', () => {
  const lines = L.toTable(four().slice(0, 2), about).split('\n');
  assert.equal(lines.length, 3);
  assert.equal(lines[0].split('\t').length, 15);
  same(lines[1].split('\t'), ['https://www.example.com/a|b/', 'Low', 'Readers leave fast', '22', 'No', '8576', '36', '3490', '412', '1:04', '16%', '12%', '44%', '1920', '2018-05-02']);
});

test('a Markdown table, written as the list shows the rows', () => {
  const lines = L.toMarkdown(four(), about).split('\n');
  assert.equal(lines[0], 'https://www.example.com/, Nov 1 to Nov 28 2026, all visits');
  assert.equal(lines[1], '');
  assert.equal(lines[2], '| Address | Quality | Reason | Score | Indexed | Impressions | Clicks | Human visits | From Google | Time on page | Quick exits | Clicked through | Reached end | Words | Published |');
  assert.equal(lines[3], '| --- | --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |');
  assert.equal(lines[4], '| https://www.example.com/a\\|b/ | Low | Readers leave fast | 22 | No | 8,576 | 36 | 3,490 | 412 | 1:04 | 16% | 12% | 44% | 1,920 | 2018 |');
  // As on the screen: no verdict, and the reason column says there are not enough visits.
  assert.equal(lines[7], '| https://www.example.com/new, "quoted" page/ |  | Not enough visits |  |  |  |  | 3 | 0 |  |  |  |  |  |  |');
});

test('JSON: what the file is about, what the figures mean, a page per entry', () => {
  const json = JSON.parse(L.toJSON(four(), about));
  same(Object.keys(json), ['made_by', 'site', 'days', 'visits', 'fields', 'pages']);
  same([json.made_by, json.site, json.days, json.visits], ['Site Quality by Eric Lancheres', 'https://www.example.com/', { from: '2026-11-01', to: '2026-11-28' }, 'all']);
  same(Object.keys(json.fields), ['quality', 'reason', 'score', 'indexed', 'impressions', 'clicks', 'human_visits', 'from_google', 'time_on_page_seconds', 'quick_exits_percent', 'clicked_through_percent', 'reached_end_percent', 'words', 'published', 'last_changed', 'clicks_last_3_months', 'clicks_last_12_months', 'impressions_last_12_months', 'average_place_in_google', 'last_read_by_google']);
  same(json.pages[1], {
    address: 'https://www.example.com/first-date-ideas/', quality: 'Low', reason: 'No Google visits', score: 74, indexed: true, impressions: 5391, clicks: 0,
    human_visits: 2950, from_google: 0, time_on_page_seconds: 52, quick_exits_percent: 22, clicked_through_percent: 12, reached_end_percent: 31, words: 1340, published: 2022, last_changed: null, clicks_last_3_months: null, clicks_last_12_months: null, impressions_last_12_months: null, average_place_in_google: null, last_read_by_google: null,
  });
  // A figure that is not there is null, never 0 or an empty text.
  same(json.pages[3], {
    address: 'https://www.example.com/new, "quoted" page/', quality: null, reason: null, score: null, indexed: null, impressions: null, clicks: null,
    human_visits: 3, from_google: 0, time_on_page_seconds: null, quick_exits_percent: null, clicked_through_percent: null, reached_end_percent: null, words: null, published: null, last_changed: null, clicks_last_3_months: null, clicks_last_12_months: null, impressions_last_12_months: null, average_place_in_google: null, last_read_by_google: null,
  });
  assert.equal(json.pages[0].indexed, false);
});

test('with Google\'s visitors on, every format holds their verdict and figures', () => {
  const o = { ...about, g: true }, rows = four().slice(1, 2);
  assert.equal(L.toCSV(rows, o).split('\n')[1], 'https://www.example.com/first-date-ideas/,Low,Readers leave fast,31,Yes,5391,0,2950,0,0:09,67%,4%,6%,1340,2022-01-10,,,,,,');
  assert.equal(L.toMarkdown(rows, o).split('\n')[0], 'https://www.example.com/, Nov 1 to Nov 28 2026, Google visits only');
  const json = JSON.parse(L.toJSON(rows, o));
  same([json.visits, json.pages[0].reason, json.pages[0].time_on_page_seconds, json.pages[0].quick_exits_percent], ['google', 'Readers leave fast', 9, 67]);
});

test('addresses only, and how days are written', () => {
  assert.equal(L.toAddresses(four().slice(0, 2), about), 'https://www.example.com/a|b/\nhttps://www.example.com/first-date-ideas/');
  assert.equal(L.daysText('2026-11-03', '2026-11-20'), 'Nov 3 to Nov 20 2026');
  assert.equal(L.daysText('2025-12-20', '2026-01-05'), 'Dec 20 2025 to Jan 5 2026');
});

test('100,000 rows become a file quickly', () => {
  const many = [];
  for (let i = 0; i < 100000; i++) many.push(full('/folder-' + (i % 300) + '/page-' + i + '/', { visits: i % 5000, med: i % 600 }));
  const rows = L.prepare(many), t = Date.now();
  const csv = L.toCSV(rows, about), json = L.toJSON(rows, about), md = L.toMarkdown(rows, about);
  assert.equal(csv.split('\n').length, 100002);
  assert.equal(JSON.parse(json).pages.length, 100000);
  assert.equal(md.split('\n').length, 100005);
  assert.ok(Date.now() - t < 5000, 'took ' + (Date.now() - t) + ' ms');
});

// ---------- "Not indexed", and when a page will have its visits

test('a page Google keeps out of its index has a reason and a tab of its own', () => {
  const rows = L.prepare([full('/in/'), full('/out/a/', { cls: 1, why: 5, gcls: 1, gwhy: 5 }), full('/out/b/', { cls: 1, why: 5, gcls: 1, gwhy: 5 }), full('/quiet/', { cls: 1, why: 1 })]);
  same(L.counts(rows), { all: 4, low: 3, fair: 0, good: 1, nev: 0, dor: 0, scored: 4, r1: 1, r2: 0, r3: 0, r4: 0, r5: 2 });
  same(paths(L.view(rows, 'r5', '', 'address', 'asc')), ['/out/a/', '/out/b/']);
  // In a folder's figures it sits at the end, so the older places keep their meaning.
  same(L.tree(rows)['/out/'].stat, ['/out/', 2, 0, 0, 0, 0, 824, 6980, 2]);
  assert.equal(L.toCSV(rows, about).split('\n')[2].split(',')[2], 'Not indexed');
});

test('copies and files made on the "Changed" tab say the state of each page, as its Status column does', () => {
  const rows = L.prepare([full('/kept/', { cls: 1, why: 1 }), full('/gone/'), full('/plain/', { cls: 1, why: 1 })]);
  rows.forEach(r => { r[L.F.PID] = { '/kept/': 7, '/gone/': 9, '/plain/': 11 }[r[0]]; });
  const o = Object.assign({}, about, { state: { 7: 'Noindex', 9: 'Draft, redirects to /kept/' } });
  const csv = L.toCSV(rows, o).split('\n'), at = p => csv.find(l => l.split(',')[0].endsWith(p));
  assert.ok(at('/kept/').indexOf(',Noindex,') > 0, at('/kept/'));
  assert.ok(at('/gone/').indexOf(',"Draft, redirects to /kept/",') > 0, at('/gone/'));
  // A page with no state there keeps its own reason, and so does every row when there is no state at all.
  assert.equal(at('/plain/').split(',')[2], L.toCSV(rows, about).split('\n').find(l => l.split(',')[0].endsWith('/plain/')).split(',')[2]);
  const pages = JSON.parse(L.toJSON(rows, o)).pages;
  assert.equal(pages.find(x => /\/gone\/"/.test(JSON.stringify(x))).reason, 'Draft, redirects to /kept/');
  assert.ok(L.toTable(rows, o).indexOf('Draft, redirects to /kept/') > 0);
});

test('how long until a page has its ten visits', () => {
  const o = { g: false, min: 10, period: 28, clickDays: 28, measured: 2 };
  const page = (visits, clicks, google = 0) => full('/p/', { visits, clicks, google });
  assert.equal(L.daysUntil(page(10, 132), o), 0);          // it has them
  assert.equal(L.daysUntil(page(3, 70), o), 3);            // 7 more at 2.5 a day
  assert.equal(L.daysUntil(page(0, 35), o), 8);
  assert.equal(L.daysUntil(page(0, 10), o), 28);
  // Nine clicks in 28 days never make ten visits in 28 days: nothing is promised.
  assert.equal(L.daysUntil(page(0, 9), o), null);
  assert.equal(L.daysUntil(page(2, 0), o), null);
  // Over 90 days the same page gets there.
  assert.equal(L.daysUntil(page(0, 9), { ...o, period: 90 }), 32);
  // No Search Console and two days measured: nothing to go by yet.
  assert.equal(L.daysUntil(page(4, null), { ...o, clickDays: 0 }), null);
  // After a week of measuring the visits so far are gone by, and whichever says more wins.
  assert.equal(L.daysUntil(page(7, null), { ...o, clickDays: 0, measured: 7 }), 3);
  assert.equal(L.daysUntil(page(7, 14), { ...o, measured: 7 }), 3);
  // Google's visitors: their count, the same clicks.
  assert.equal(L.daysUntil(page(9, 28, 2), { ...o, g: true }), 8);
});

test('the wait in words', () => {
  same([1, 3, 27, 28, 32, 60, 90].map(L.waitText), ['about 1 day', 'about 3 days', 'about 27 days', 'about 4 weeks', 'about 5 weeks', 'about 9 weeks', 'about 13 weeks']);
});

test('how many pages have their visits now, in a week, in four weeks, and never within the chosen days', () => {
  const o = { g: false, min: 10, period: 28, clickDays: 28, measured: 2 };
  const rows = L.prepare([[10, 132], [3, 70], [0, 35], [2, 27], [3, 19], [0, 10], [0, 9], [1, 0], [0, null]].map(([visits, clicks], i) => full('/p' + i + '/', { visits, clicks })));
  same(L.arrivals(rows, o, [7, 14, 28]), { now: 1, at: [2, 5, 6], never: 3 });
  same(L.arrivals(rows, { ...o, period: 90 }, [7, 14, 28, 90]), { now: 1, at: [2, 5, 6, 7], never: 2 });
});

test('a page carries every sign that it is low quality, and quality sorts the worst first', () => {
  const rows = L.prepare([
    row('/a-thin/', 1, 4, 0, 0, null, 120, 20200101),
    row('/b-not-indexed/', 1, 5, 0, 0, null, 900, 20200101),
    row('/c-dead-and-never-shown/', 1, 1, 0, 0, null, 900, 20200101),
    row('/d-lost/', 1, 1, 0, 0, null, 900, 20200101),
    row('/e-not-indexed-and-thin/', 1, 5, 0, 0, null, 120, 20200101),
    row('/f-fair/', 3, 0, 3, 20, 31, 1000, 20200101),
    row('/g-new/', 0, 0, 0, 2, null),
    row('/h-old-row/', 1, 2, 3, 20, 6, 1000, 20200101),
  ]);
  const F = L.F, set = (path, bits) => { rows.find((r) => r[F.PATH] === path)[14] = bits; };
  set('/a-thin/', 32); set('/b-not-indexed/', 1); set('/c-dead-and-never-shown/', 4 | 8); set('/d-lost/', 16); set('/e-not-indexed-and-thin/', 1 | 32);
  const of = (path) => L.signs(rows.find((r) => r[F.PATH] === path));
  same(of('/a-thin/'), ['Thin']);
  same(of('/c-dead-and-never-shown/'), ['No Google visits', 'Never shown by Google']);
  same(of('/d-lost/'), ['Lost its Google visits']);
  same(of('/e-not-indexed-and-thin/'), ['Not indexed', 'Thin']);
  same(of('/f-fair/'), []);
  // A row from before the signs were kept still says its one reason.
  same(of('/h-old-row/'), ['Readers leave fast']);
  // Worst first: two signs before one, and among as many the stronger sign; then fair; no level yet goes last.
  same(paths(L.view(rows, 'all', '', 'quality', 'asc')), ['/e-not-indexed-and-thin/', '/c-dead-and-never-shown/', '/b-not-indexed/', '/h-old-row/', '/d-lost/', '/a-thin/', '/f-fair/', '/g-new/']);
  same(paths(L.view(rows, 'all', '', 'quality', 'desc')), ['/f-fair/', '/a-thin/', '/d-lost/', '/h-old-row/', '/b-not-indexed/', '/c-dead-and-never-shown/', '/e-not-indexed-and-thin/', '/g-new/']);
  // The export names every sign.
  const csv = L.toCSV(rows.filter((r) => r[F.PATH] === '/e-not-indexed-and-thin/'), { origin: 'https://x.test', linked: true });
  assert.ok(csv.includes('"Not indexed, Thin"'), csv);
});

test('the site score reads the pages: good 100, fair 50, low quality 0, the rest left out', () => {
  const c = (good, fair, low, nev, scored) => ({ all: good + fair + low + nev, good, fair, low, nev, scored });
  assert.equal(L.siteScore(c(4, 8, 206, 69, 16)), 4);      // (400 + 400) / 218
  assert.equal(L.siteScore(c(100, 14, 147, 23, 180)), 41); // (10000 + 700) / 261
  assert.equal(L.siteScore(c(70, 20, 10, 0, 100)), 80);
  assert.equal(L.siteScore(c(10, 0, 0, 990, 10)), 100, 'pages still gathering visits do not pull it down');
  assert.equal(L.siteScore(c(0, 0, 8, 276, 0)), null, 'no score while no page has been scored from its own visits');
  assert.equal(L.siteScore(c(1, 1, 8, 270, 4)), null, 'four scored pages are one too few');
  assert.equal(L.siteScore(c(2, 1, 8, 270, 5)), 23, 'five are enough');
  assert.equal(L.siteScore(c(0, 0, 0, 12, 0)), null);
  assert.equal(L.siteScore(null), null);
});

test('an excluded page is marked 1, every other 0, whatever the server left out', () => {
  const short = (path) => { const r = new Array(28).fill(0); r[0] = path; return r; };
  // The server leaves off what is not known at the end of a row; an excluded page carries all of it and the mark.
  const rows = L.prepare([short('/b/').concat([20190303, 0, 25, 3180, 493, 20261112, 1]), short('/a/'), short('/c/').concat([20200101])]);
  same(rows.map((r) => [r[L.F.PATH], r[L.F.MOD], r[L.F.YC], r[L.F.READ], r[L.F.OUT], r[L.F.RANK], r[L.F.DIR], r.length]),
    [['/a/', null, null, null, 0, 0, '/', 43], ['/b/', 20190303, 25, 20261112, 1, 1, '/', 43], ['/c/', 20200101, null, null, 0, 2, '/', 43]]);
});

test('a page\'s plan: read from its row, sorted, filtered, and in copies and files only once a page has one', () => {
  const page = (path, o, plan) => { const r = new Array(34).fill(null); r[0] = path; Object.keys(o).forEach((k) => { r[L.F[k]] = o[k]; }); return plan ? r.concat([0], plan) : r; };
  // A planned page's row carries every value, then: plan, note, day done, score then, Google's score then.
  const rows = L.prepare([
    page('/a/', { VISITS: 9, SCORE: 96, GSCORE: 90, CLS: 2 }, [1, 'Add the 2026 figures', 20261112, 41, 38]),
    page('/b/', { VISITS: 8, SCORE: 24, CLS: 1 }, [2, '', null, null, null]),
    page('/c/', { VISITS: 7, SCORE: 70, CLS: 2 }),
    page('/d/', { VISITS: 6, SCORE: 58, CLS: 3 }, [1, '', 20261120, 27, null]),
    page('/e/', { VISITS: 5 }, [6, 'Ask the author', null, null, null]),
  ]);
  const F = L.F, plan = (r) => [r[F.PLAN], r[F.NOTE], r[F.PDONE], r[F.WAS], r[F.GWAS], r[F.PWORD], r[F.OUT]];
  same(rows.map(plan), [[1, 'Add the 2026 figures', 20261112, 41, 38, 'Update', 0], [2, null, null, null, null, 'Merge', 0],
    [null, null, null, null, null, null, 0], [1, null, 20261120, 27, null, 'Update', 0], [6, 'Ask the author', null, null, null, 'Note', 0]]);
  assert.equal(L.fields(false).WAS, F.WAS);
  assert.equal(L.fields(true).WAS, F.GWAS);
  // Sorted by the plan, the day done or the score before: pages without one go last either way.
  const order = (sort, way, g) => L.view(rows, 'plan', '', sort, way, !!g).map((r) => r[0]);
  same(order('plan', 'asc'), ['/a/', '/d/', '/b/', '/e/', '/c/']);
  same(order('done', 'desc'), ['/d/', '/a/', '/b/', '/c/', '/e/']);
  same(order('before', 'asc'), ['/d/', '/a/', '/b/', '/c/', '/e/']);
  same(order('before', 'asc', true), ['/a/', '/b/', '/c/', '/d/', '/e/']);
  // The filter: the plan and the note by their words, the day done as a day, the score before as a number.
  const pass = (conds, g) => L.view(rows, 'all', '', 'address', 'asc', !!g, L.matcher(conds, !!g)).map((r) => r[0]);
  same(pass([{ f: 'plan', op: 'has', t: 'update' }]), ['/a/', '/d/']);
  same(pass([{ f: 'note', op: 'has', t: 'figures' }]), ['/a/']);
  same(pass([{ f: 'done', op: 'gt', t: '2026-11-12' }]), ['/d/']);
  same(pass([{ f: 'before', op: 'lt', t: '40' }]), ['/d/']);
  same(pass([{ f: 'before', op: 'lt', t: '40' }], true), ['/a/']);
  assert.equal(L.said({ f: 'before', op: 'lt', t: '40' }), 'Score before under 40');
  // Copies and files: the plan's columns are there once a page has a plan, and only then.
  const o = { ...about, linked: false };
  assert.equal(L.toCSV(rows, o).split('\n')[0], 'Address,Quality,Reason,Score,Human visits,From Google,Time on page,Quick exits,Clicked through,Reached end,Words,Published,Last changed');
  const lines = L.toCSV(rows, { ...o, plans: true }).split('\n');
  assert.equal(lines[0], 'Address,Quality,Reason,Score,Score before,Plan,Note,Done,Human visits,From Google,Time on page,Quick exits,Clicked through,Reached end,Words,Published,Last changed');
  assert.equal(lines[1], 'https://www.example.com/a/,Good,,96,41,Update,Add the 2026 figures,2026-11-12,9,,,,,,,,');
  assert.equal(lines[5], 'https://www.example.com/e/,Not enough visits,,,,,Ask the author,,5,,,,,,,,');
  assert.equal(L.toTable(rows, { ...o, plans: true }).split('\n')[0].split('\t').slice(3, 8).join(','), 'Score,Score before,Plan,Note,Done');
  const json = JSON.parse(L.toJSON(rows, { ...o, plans: true }));
  same([json.pages[0].plan, json.pages[0].note, json.pages[0].done, json.pages[0].score_before, json.pages[2].plan, json.pages[4].plan, json.pages[4].note],
    ['Update', 'Add the 2026 figures', '2026-11-12', 41, null, null, 'Ask the author']);
  assert.equal(typeof json.fields.score_before, 'string');
  assert.equal('plan' in JSON.parse(L.toJSON(rows, o)).pages[0], false);
  // A plan written into a row, and taken out of it again.
  L.plan(rows[2], [3, 'Send to /b/', null, null, null]);
  same(plan(rows[2]), [3, 'Send to /b/', null, null, null, 'Redirect', 0]);
  L.plan(rows[2], null);
  same(plan(rows[2]), [null, null, null, null, null, null, 0]);
});

test('conditions on the figures: what is typed, what the badge says, which rows pass', () => {
  const page = (path, o) => { const r = new Array(34).fill(null); r[0] = path; Object.keys(o).forEach((k) => { r[L.F[k]] = o[k]; }); return r; };
  const rows = L.prepare([
    page('/a/', { WORDS: 180, PUB: 20090512, VISITS: 214, MED: 41, QUICK: 20, POS: 493, GMED: 9 }),
    page('/b/', { WORDS: 1400, PUB: 20090512, VISITS: 900, MED: 95, QUICK: 60, POS: 62 }),
    page('/c/', { WORDS: 240, PUB: 20150101, VISITS: 96, MED: 7, QUICK: 81 }),
    page('/d/', { WORDS: null, PUB: null, VISITS: 61 }),
    page('/e/', { WORDS: 90, PUB: 20141231, VISITS: 50, MED: 30 }),
  ]);
  const pass = (conds, g) => L.view(rows, 'all', '', 'address', 'asc', !!g, L.matcher(conds, !!g)).map((r) => r[0]);
  same(pass([{ f: 'words', op: 'lt', t: '300' }, { f: 'published', op: 'lt', t: '2015' }, { f: 'visits', op: 'gt', t: '50' }]), ['/a/']);
  // A page whose figure is not known passes no condition on it; the edges themselves do not pass under or over.
  same(pass([{ f: 'words', op: 'lt', t: '300' }]), ['/a/', '/c/', '/e/']);
  same(pass([{ f: 'published', op: 'gt', t: '2014' }]), ['/c/']);
  same(pass([{ f: 'published', op: 'lt', t: '2014-12-31' }]), ['/a/', '/b/']);
  same(pass([{ f: 'visits', op: 'eq', t: '50' }]), ['/e/']);
  same(pass([{ f: 'time', op: 'lt', t: '0:30' }]), ['/c/']);
  same(pass([{ f: 'time', op: 'gt', t: '40' }]), ['/a/', '/b/']);
  same(pass([{ f: 'time', op: 'lt', t: '0:30' }], true), ['/a/']);   // with Google's visitors on, their time
  same(pass([{ f: 'quick', op: 'gt', t: '50%' }]), ['/b/', '/c/']);
  same(pass([{ f: 'place', op: 'gt', t: '20' }]), ['/a/']);
  same(pass([{ f: 'visits', op: 'gt', t: '1,000' }]), []);
  // Nothing typed yet, or something that is not a value: the condition is left out, the list stays whole.
  assert.equal(L.matcher([{ f: 'words', op: 'lt', t: '' }, { f: 'published', op: 'lt', t: 'last year' }, { f: 'published', op: 'eq', t: '2015' }], false), null);
  assert.equal(pass([{ f: 'words', op: 'lt', t: '' }]).length, 5);
  same([{ f: 'words', op: 'lt', t: '300' }, { f: 'published', op: 'lt', t: '2015' }, { f: 'visits', op: 'gt', t: '1,200' }, { f: 'time', op: 'lt', t: '90' }, { f: 'quick', op: 'gt', t: '50' }, { f: 'place', op: 'gt', t: '20.5' }, { f: 'clicks', op: 'eq', t: '0' }, { f: 'words', op: 'lt', t: 'x' }].map(L.said),
    ['Words under 300', 'Published before 2015', 'Human visits over 1,200', 'Time on page under 1:30', 'Quick exits over 50%', 'Average place in Google over 20.5', 'Clicks exactly 0', '']);
  // The address bar keeps them, and gives them back; what cannot be read is dropped.
  const kept = L.condsText([{ f: 'words', op: 'lt', t: '300' }, { f: 'visits', op: 'gt', t: '1,200' }, { f: 'changed', op: 'lt', t: '2019-03-03' }, { f: 'words', op: 'lt', t: '' }]);
  assert.equal(kept, 'words.lt.300,visits.gt.1200,changed.lt.2019-03-03');
  same(L.condsFrom(kept + ',nonsense,words.xx.3,score.gt.'), [{ f: 'words', op: 'lt', t: '300' }, { f: 'visits', op: 'gt', t: '1200' }, { f: 'changed', op: 'lt', t: '2019-03-03' }]);
});

test('conditions on the address and the title: contains, does not contain', () => {
  const page = (path, pid) => { const r = new Array(34).fill(null); r[0] = path; r[L.F.PID] = pid; r[L.F.VISITS] = 1; r[L.F.WORDS] = 100 * pid; return r; };
  const rows = L.prepare([page('/first-date-tips/', 1), page('/blog/Kissing-Guide/', 2), page('/about/', 3), page('/category/dating/', 0), page('/no-title/', 5)]);
  const titles = { 1: 'what to say on a first date', 2: 'how to kiss, step by step', 3: 'about chris', 5: '' };
  const pass = (conds, t) => L.view(rows, 'all', '', 'address', 'asc', false, L.matcher(conds, false, t)).map((r) => r[0]);
  same(L.FIGURES.slice(0, 2), ['address', 'title']);
  same(L.comparisons('address'), [['has', 'contains', 'contains'], ['not', 'does not contain', 'does not contain']]);
  same(L.comparisons('title'), JSON.parse(JSON.stringify(L.comparisons('address'))));
  // Any part of the address, capitals or not.
  same(pass([{ f: 'address', op: 'has', t: 'date' }]), ['/first-date-tips/']);
  same(pass([{ f: 'address', op: 'has', t: ' KISSING ' }]), ['/blog/Kissing-Guide/']);
  same(pass([{ f: 'address', op: 'has', t: '/blog/' }]), ['/blog/Kissing-Guide/']);
  same(pass([{ f: 'address', op: 'not', t: 'a' }]), ['/blog/Kissing-Guide/', '/no-title/']);
  same(pass([{ f: 'address', op: 'has', t: 'dat' }, { f: 'address', op: 'not', t: 'category' }]), ['/first-date-tips/']);
  // The title: by the post's number. A page with no title (an archive, or a post without one) passes no condition on it.
  same(pass([{ f: 'title', op: 'has', t: 'Kiss' }], titles), ['/blog/Kissing-Guide/']);
  same(pass([{ f: 'title', op: 'has', t: 'first date' }], titles), ['/first-date-tips/']);
  same(pass([{ f: 'title', op: 'has', t: 'step by' }, { f: 'address', op: 'has', t: 'blog' }, { f: 'words', op: 'lt', t: '300' }], titles), ['/blog/Kissing-Guide/']);
  same(pass([{ f: 'title', op: 'not', t: 'kiss' }], titles), ['/about/', '/first-date-tips/']);
  same(pass([{ f: 'title', op: 'has', t: 'zebra' }], titles), []);
  // Until the titles are in hand a condition on them narrows nothing; the others still do.
  assert.equal(L.matcher([{ f: 'title', op: 'has', t: 'kiss' }], false, null), null);
  same(pass([{ f: 'title', op: 'has', t: 'kiss' }, { f: 'address', op: 'has', t: 'about' }], null), ['/about/']);
  // A comparison that is not the figure's own is left out.
  assert.equal(L.matcher([{ f: 'address', op: 'lt', t: 'date' }, { f: 'words', op: 'has', t: '300' }], false, titles), null);
  same([{ f: 'address', op: 'has', t: ' first  date ' }, { f: 'title', op: 'not', t: 'Kiss' }, { f: 'address', op: 'has', t: '' }, { f: 'address', op: 'lt', t: 'x' }].map(L.said),
    ['Address contains first date', 'Title does not contain Kiss', '', '']);
  // The address bar keeps them, commas, dots and spaces included.
  const kept = L.condsText([{ f: 'address', op: 'has', t: 'first, date.html' }, { f: 'title', op: 'not', t: 'a b' }, { f: 'words', op: 'lt', t: '1,200' }]);
  assert.equal(kept, 'address.has.first%2C%20date.html,title.not.a%20b,words.lt.1200');
  same(L.condsFrom(kept + ',address.has.%E0%A4%A,address.lt.x,words.has.3'), [{ f: 'address', op: 'has', t: 'first, date.html' }, { f: 'title', op: 'not', t: 'a b' }, { f: 'words', op: 'lt', t: '1200' }]);
});

test('the files carry the figures beyond the columns, the copies do not', () => {
  const r = new Array(34).fill(null); r[0] = '/x/'; r[L.F.VISITS] = 5; r[L.F.GOOGLE] = 1;
  [20190303, 0, 25, 3180, 493, 20261112].forEach((v, i) => { r[28 + i] = v; });
  const rows = L.prepare([r]);
  assert.ok(L.toCSV(rows, about).split('\n')[1].endsWith(',2019-03-03,0,25,3180,49.3,2026-11-12'));
  same(Object.entries(JSON.parse(L.toJSON(rows, about)).pages[0]).slice(-6), [['last_changed', '2019-03-03'], ['clicks_last_3_months', 0], ['clicks_last_12_months', 25], ['impressions_last_12_months', 3180], ['average_place_in_google', 49.3], ['last_read_by_google', '2026-11-12']]);
  assert.equal(L.toTable(rows, about).split('\n')[0].split('\t').length, 15);
  assert.ok(!L.toMarkdown(rows, about).includes('Last changed'));
  // Without Search Console only the page's own day is added.
  assert.ok(L.toCSV(rows, { ...about, linked: false }).split('\n')[0].endsWith(',Published,Last changed'));
});

test('the words in a page address, for the On-Page.ai lines of the row menu', () => {
  same(['/comparisons/best-analytics-tools-for-wordpress/', '/blog/how_to+rank.html', '/caf%C3%A9-menu/', '/seo/?utm=x#top', '/%E6%97%A5%E6%9C%AC%E8%AA%9E/'].map(L.words),
    ['best analytics tools for wordpress', 'how to rank', 'café menu', 'seo', '日本語']);
  // No word in the last part: nothing (the page's title stands in on the screen).
  same(['/', '/?p=123', '/2024/05/', '/product/123/', '/a/', '/12345-67/', '', null].map(L.words), ['', '', '', '', '', '', '', '']);
  // Never longer than On-Page.ai's keyword box, and an address that cannot be decoded is taken as written.
  assert.ok(L.words('/' + 'long-word-'.repeat(30)).length <= 100);
  assert.equal(L.words('/%zz-bad/'), '%zz bad');
});

test('a sort on Status goes by the words the cell shows: the same words sit together, no words go last', () => {
  const rows = site();
  const text = { '/zebra/': 'Crawled - currently not indexed', '/about/': 'URL is unknown to Google', '/category/a/': 'Crawled - currently not indexed', '/2021/03/': 'Discovered - currently not indexed', '/2021/03/audit/': 'URL is unknown to Google' };
  const words = r => text[r[0]] || '';
  const shown = (order) => L.view(rows, 'all', '', 'reason', order, false, null, words).map(words);
  const up = shown('asc'), down = shown('desc');
  same(up.slice(0, 5), ['Crawled - currently not indexed', 'Crawled - currently not indexed', 'Discovered - currently not indexed', 'URL is unknown to Google', 'URL is unknown to Google']);
  same(down.slice(0, 5), ['URL is unknown to Google', 'URL is unknown to Google', 'Discovered - currently not indexed', 'Crawled - currently not indexed', 'Crawled - currently not indexed']);
  assert.ok(up.slice(5).every(t => t === '') && down.slice(5).every(t => t === ''));
  assert.equal(up.length, 10);
  // Without the words (a caller that has none), the old order by the reason's number still stands.
  assert.equal(L.view(rows, 'all', '', 'reason', 'asc').length, 10);
});

test('highest impact weighs weakness by Google visits and leaves unmeasured pages last', () => {
  const input = L.prepare([row('/low/',1,2,8,900,3,300,20200101,[12,0,2,0]),
    row('/busy/',1,2,12000,13000,22,300,20200101,[38,0,97,0]), row('/thin/',1,4,50,50,null)]);
  same(paths(L.view(input, 'low', '', 'impact', 'desc', false)), ['/busy/','/low/','/thin/']);
  assert.equal(L.impact(input[0], true), 36000);
});

test('plan stages and 90-day comparisons count a combined destination once', () => {
  const rows = site().slice(0,5);
  [20261015,20261015,20261028,20260601,null].forEach((date,i) => L.plan(rows[i], [2,'',date,56,52]));
  assert.equal(L.planView(rows, 'done').length, 4);
  assert.equal(L.planView(rows, 'open').length, 1);
  const get = r => r === rows[2] ? null : {group:'common',before:{all:{score:0},google:{score:40},clicks:40},after:{all:{score:80},google:{score:null},clicks:68}};
  same(L.outcomes(rows,get,'2026-12-11',false),{improved:1,declined:0,unchanged:0,waiting:1,before:40,after:68,pairs:1});
  assert.equal(L.comparison(get(rows[0]),true).delta,null);
  assert.equal(L.comparison(get(rows[0]),false).delta,80);
  assert.equal(L.comparison(get(rows[0]),false).clickDelta,28);
});

test('Planned exports keep the original saved score separate from fixed comparisons', () => {
  const rows = site().slice(0,1);
  L.plan(rows[0],[1, 'Update charts', 20261025, 53, 50]);
  const o = { site:'https://example.com/', origin:'https://example.com', plans:true, linked:true, g:false,
    result: () => ({before:{all:{score:51},clicks:40},after:{all:{score:75},clicks:65}}) };
  const r = JSON.parse(L.toJSON(rows,o)).pages[0];
  same([r.score_before,r.score_before_28d,r.score_after_28d,r.score_change,r.google_clicks_change],[53,51,75,24,25]);
  assert.ok(L.toCSV(rows,o).trim().endsWith(',51,75,24,25'));
  assert.equal('google_clicks_change' in JSON.parse(L.toJSON(rows,{...o,linked:false})).pages[0],false);
});
