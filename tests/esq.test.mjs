// Tests for the page script, run with a pretend page and a clock the test controls.
//   node --test tests/esq.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import fs from 'node:fs';

const src = fs.readFileSync(new URL('../plugin/erics-site-quality/assets/esq.js', import.meta.url), 'utf8');

function page(opts = {}) {
  let clock = 0;
  const sent = [];
  // The collector's answers. Each is handed over at once unless the test holds them back (opts.hold) to hand
  // them over itself, in the order it likes. A small stand-in for a promise, so no test has to wait.
  const later = () => {
    const fns = [];
    let done = 0, val;
    // done 1: it came. done 2: it failed, which goes to the first step that has a second function.
    const run = () => fns.splice(0).forEach(([f, g, next]) => {
      if (done === 1) next.give(f ? f(val) : val); else if (g) next.give(g(val)); else next.fail(val);
    });
    return {
      then(f, g) { const next = later(); fns.push([f, g, next]); if (done) run(); return next; },
      give(v) { done = 1; val = v; run(); },
      fail(v) { done = 2; val = v; run(); },
    };
  };
  const held = [];
  // Waits the script has set, fired by the test's own clock.
  const timers = [];
  let timerId = 0;
  const onWindow = {};
  const onDocument = {};
  const window = {
    __esq: { u: '/c', p: opts.p ?? 7 },
    navigator: {
      userAgent: opts.userAgent ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15',
      maxTouchPoints: opts.touchPoints ?? 0,
      languages: opts.languages ?? ['en-US', 'en'],
      webdriver: !!opts.webdriver,
      hardwareConcurrency: opts.cores ?? 8,
      userAgentData: opts.brands ? { brands: opts.brands.map((brand) => ({ brand })) } : undefined,
      sendBeacon: opts.noBeacon ? undefined : (u, b) => { sent.push({ url: u, via: 'beacon', ...JSON.parse(b) }); return true; },
    },
    // A browser whose sends can outlive the page and still be answered says so here.
    Request: opts.noKeepalive ? undefined : Object.assign(function Request() {}, { prototype: { keepalive: false } }),
    matchMedia: () => ({ matches: !!opts.coarse }),
    CSS: opts.noCSS ? undefined : { supports: (...a) => (opts.supports ?? []).includes(a.join(':')) },
    screen: { width: opts.screenWidth ?? 1200, height: 800 },
    _phantom: opts.phantom,
    setTimeout: (fn, ms) => { timers.push({ id: ++timerId, at: clock + ms, fn }); return timerId; },
    clearTimeout: (id) => { const i = timers.findIndex((x) => x.id === id); if (i >= 0) timers.splice(i, 1); },
    performance: { now: () => clock, getEntriesByType: () => [{ type: opts.navType ?? 'navigate' }] },
    location: { hostname: 'www.example.com', host: 'www.example.com', pathname: opts.path ?? '/a-post/', search: opts.search ?? '', href: 'https://www.example.com' + (opts.path ?? '/a-post/') + (opts.search ?? '') },
    URL,
    innerHeight: opts.windowHeight ?? 800,
    innerWidth: opts.windowWidth ?? 1200,
    pageYOffset: 0,
    fetch: (u, o) => {
      const n = sent.length;
      sent.push({ url: u, via: 'fetch', keepalive: o.keepalive, ...JSON.parse(o.body) });
      const a = (opts.answers && opts.answers[n]) || { status: 200, text: 'NOTE-' + n };
      const d = later();
      const give = () => (a.fail ? d.fail(new Error('no connection')) : d.give({ status: a.status ?? 200, text: () => a.text ?? '' }));
      if (opts.hold) held[n] = give; else give();
      return d;
    },
    addEventListener: (name, fn) => { (onWindow[name] ||= []).push(fn); },
  };
  if (opts.sections) {
    window.__esq.sections = true;
    const node = top => ({getBoundingClientRect: () => ({top: top-window.pageYOffset})});
    window.esqSections = () => ({layout:'adcf1234',nodes:opts.sections.map(node),
      start:{compareDocumentPosition:()=>4},end:{...node(6200),compareDocumentPosition:()=>2}});
  }
  let loading = !!opts.loading;
  const document = {
    get readyState() { return loading ? 'loading' : 'complete'; },
    get body() { return loading ? null : {}; },
    referrer: opts.referrer ?? '',
    visibilityState: opts.hidden ? 'hidden' : 'visible',
    prerendering: !!opts.prerendering,
    // While a page is still arriving it has no content yet: no end marker, and no height beyond the window.
    documentElement: { get scrollHeight() { return loading ? 800 : (opts.docHeight ?? 4000); } },
    getElementById: (id) => (!loading && id === 'esq-end' && opts.endTop != null
      ? { id: 'esq-end', getBoundingClientRect: () => ({ top: opts.endTop - window.pageYOffset, bottom: opts.endTop - window.pageYOffset }) }
      : null),
    querySelector: () => null,
    addEventListener: (name, fn) => { (onDocument[name] ||= []).push(fn); },
  };
  vm.runInNewContext(src, { window, document });
  const fire = (set, name, e) => (set[name] || []).forEach((fn) => fn({ type: name, isTrusted: true, ...e }));
  return {
    sent,
    answer: (n) => held[n](),
    // Lets time pass; the waits that come due on the way are fired at their own moment.
    wait: (ms) => {
      const end = clock + ms;
      for (;;) {
        const due = timers.filter((x) => x.at <= end).sort((a, b) => a.at - b.at)[0];
        if (!due) break;
        timers.splice(timers.indexOf(due), 1);
        clock = Math.max(clock, due.at);
        due.fn();
      }
      clock = end;
    },
    input: (name = 'pointermove', e = {}) => fire(onWindow, name, e),
    scrollTo: (y) => { window.pageYOffset = y; fire(onWindow, 'scroll', {}); },
    hide: () => { document.visibilityState = 'hidden'; fire(onDocument, 'visibilitychange', {}); },
    show: () => { document.visibilityState = 'visible'; fire(onDocument, 'visibilitychange', {}); },
    pagehide: () => fire(onWindow, 'pagehide', {}),
    pageshow: (persisted) => fire(onWindow, 'pageshow', { persisted }),
    openPrerendered: () => { document.prerendering = false; fire(onDocument, 'prerenderingchange', {}); },
    finishLoading: () => { loading = false; },
  };
}

test('a visitor who touches nothing is still timed, as unknown', () => {
  const p = page();
  p.wait(10000);
  p.hide();
  assert.equal(p.sent.length, 1);
  assert.deepEqual(p.sent[0].c.slice(0, 2), [2, 10]);
  assert.equal(p.sent[0].v, 3);
  assert.equal(p.sent[0].o, 0);
  assert.equal(p.sent[0].p, 7);
  assert.equal(p.sent[0].u, '/a-post/');
  assert.match(p.sent[0].d, /^\d{4}-\d\d-\d\d$/);
});

test('with no sign of use the clock stops after 30 seconds', () => {
  const p = page();
  p.wait(300000);
  p.hide();
  assert.equal(p.sent[0].c[1], 30);
});

test('regular input keeps the clock running and marks the visitor human', () => {
  const p = page();
  for (let i = 0; i < 6; i++) { p.wait(20000); p.input('pointermove'); }
  p.hide();
  assert.deepEqual(p.sent[0].c.slice(0, 2), [1, 120]);
});

test('a pause longer than 30 seconds is not counted, then counting resumes', () => {
  const p = page();
  p.wait(50000);
  p.input('keydown');
  p.wait(10000);
  p.hide();
  assert.equal(p.sent[0].c[1], 40);
});

test('time in another tab is not counted, and the second send replaces the first', () => {
  const p = page();
  p.wait(10000);
  p.hide();
  p.wait(60000);
  p.input('pointermove');
  p.show();
  p.input('touchstart');
  p.wait(5000);
  p.hide();
  assert.equal(p.sent.length, 2);
  assert.deepEqual(p.sent[1].c.slice(0, 2), [1, 15]);
  assert.deepEqual(p.sent[1].o.slice(0, 2), [2, 10]);
  assert.equal(p.sent[1].d, p.sent[0].d);
});

test('a tab opened in the background and never looked at sends nothing', () => {
  const p = page({ hidden: true });
  p.wait(60000);
  p.pagehide();
  assert.equal(p.sent.length, 0);
});

test('a page loaded ahead of time starts its clock only when it is opened', () => {
  const p = page({ prerendering: true });
  p.wait(20000);
  p.openPrerendered();
  p.wait(4000);
  p.hide();
  assert.equal(p.sent[0].c[1], 4);
});

test('scrolling alone does not make a visitor human, but it is a sign of use', () => {
  const p = page({ endTop: 4000 });
  p.wait(25000);
  p.scrollTo(500);
  p.wait(25000);
  p.hide();
  assert.deepEqual(p.sent[0].c.slice(0, 2), [2, 50]);
});

test('how far the reader got is measured against the end of the content', () => {
  const far = (y) => {
    const p = page({ endTop: 4000 });
    p.wait(1000);
    p.scrollTo(y);
    p.hide();
    return p.sent[0].c[2];
  };
  assert.equal(far(0), 0);
  assert.equal(far(300), 1);
  assert.equal(far(1300), 2);
  assert.equal(far(2300), 3);
  assert.equal(far(3200), 4);
});

test('the deepest point is kept when the reader scrolls back up', () => {
  const p = page({ endTop: 4000 });
  p.wait(1000);
  p.scrollTo(3200);
  p.wait(1000);
  p.scrollTo(0);
  p.hide();
  assert.equal(p.sent[0].c[2], 4);
});

test('a short page whose end is on screen at once counts as reached', () => {
  const p = page({ endTop: 600 });
  p.wait(2000);
  p.hide();
  assert.equal(p.sent[0].c[2], 4);
});

test('where the visit came from', () => {
  const from = (referrer, navType, search) => {
    const p = page({ referrer, navType, search });
    p.wait(1000);
    p.hide();
    return p.sent[0].r;
  };
  assert.equal(from(''), 0);
  assert.equal(from('https://www.google.com/'), 1);
  assert.equal(from('https://www.google.co.uk/'), 1);
  assert.equal(from('https://google.com.au/search?q=x'), 1);
  assert.equal(from('android-app://com.google.android.googlequicksearchbox/'), 1);
  assert.equal(from('https://mail.google.com/'), 3);
  assert.equal(from('https://www.bing.com/search?q=x'), 2);
  assert.equal(from('https://duckduckgo.com/'), 2);
  assert.equal(from('https://search.brave.com/'), 2);
  assert.equal(from('https://www.reddit.com/r/x'), 3);
  assert.equal(from('https://example.com/another-post/'), 4);
  assert.equal(from('https://www.example.com/another-post/'), 4);
  assert.equal(from('https://www.google.com/', 'reload'), 0);
  assert.equal(from('https://www.google.com/', 'back_forward'), 0);
  // AI assistants: by the site the visitor came from, or, where that says nothing more, by the mark in the address.
  assert.equal(from('https://chatgpt.com/'), 5);
  assert.equal(from('https://chat.openai.com/'), 5);
  assert.equal(from('https://www.perplexity.ai/search/x'), 5);
  assert.equal(from('https://claude.ai/chat/x'), 5);
  assert.equal(from('https://gemini.google.com/app'), 5);
  assert.equal(from('https://copilot.microsoft.com/'), 5);
  assert.equal(from('https://grok.com/'), 5);
  assert.equal(from('https://thankyou.com/'), 3);
  assert.equal(from('', undefined, '?utm_source=chatgpt.com'), 5);
  assert.equal(from('', undefined, '?x=1&utm_source=ChatGPT.com&y=2'), 5);
  assert.equal(from('android-app://com.openai.chatgpt/', undefined, '?utm_source=chatgpt.com'), 5);
  assert.equal(from('', undefined, '?utm_source=newsletter'), 0);
  assert.equal(from('https://www.reddit.com/r/x', undefined, '?utm_source=newsletter'), 3);
  assert.equal(from('https://www.google.com/', undefined, '?utm_source=chatgpt.com'), 1);
  assert.equal(from('https://example.com/another-post/', undefined, '?utm_source=chatgpt.com'), 4);
  assert.equal(from('', 'reload', '?utm_source=chatgpt.com'), 0);
});

test('an automated browser says once, on arrival, that it is a program, and nothing more', () => {
  const p = page({ webdriver: true });
  assert.equal(p.sent.length, 1);
  assert.deepEqual(p.sent[0].c, [3, 0, 0, 0]);
  assert.equal(p.sent[0].u, '/a-post/');
  assert.equal(p.sent[0].keepalive, true);
  p.wait(3000);
  p.input('pointermove');
  p.hide();
  p.show();
  p.wait(3000);
  p.pagehide();
  assert.equal(p.sent.length, 1);
});

test('a program that names itself says so once on arrival; a person\'s browser says nothing on arrival', () => {
  assert.equal(program({ userAgent: 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' }), 1);
  assert.equal(program({ userAgent: 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.3; +https://openai.com/gptbot)' }), 1);
  assert.equal(program({ userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Chrome-Lighthouse' }), 1);
  for (const opts of [{}, { userAgent: PHONE, touchPoints: 5 }, { userAgent: ANDROID, touchPoints: 5 }, { userAgent: chrome(150) }]) {
    const p = page(opts);
    p.wait(4000);
    assert.equal(p.sent.length, 0);
  }
});

test('a program in a tab never looked at, or on a page loaded ahead of time and never opened, says nothing', () => {
  const hidden = page({ webdriver: true, hidden: true });
  hidden.wait(60000); hidden.pagehide();
  assert.equal(hidden.sent.length, 0);
  const ahead = page({ webdriver: true, prerendering: true });
  ahead.wait(20000);
  assert.equal(ahead.sent.length, 0);
  ahead.openPrerendered();
  assert.equal(ahead.sent.length, 1);
});

test('a program whose browser cannot keep a send alive uses the beacon, once', () => {
  const p = page({ webdriver: true, noKeepalive: true });
  assert.equal(p.sent.length, 1);
  assert.equal(p.sent[0].via, 'beacon');
  p.hide();
  assert.equal(p.sent.length, 1);
});

test('a send is made so that it outlives the page and its answer can be read; an older browser uses the beacon', () => {
  const p = page();
  p.wait(3000);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[0].via, p.sent[0].keepalive], [1, 'fetch', true]);
  const q = page({ noKeepalive: true });
  q.wait(3000);
  q.hide();
  assert.deepEqual([q.sent.length, q.sent[0].via], [1, 'beacon']);
});

test('leaving the page fires two events but sends once', () => {
  const p = page();
  p.wait(3000);
  p.pagehide();
  p.hide();
  assert.equal(p.sent.length, 1);
});

test('coming back with the back button continues the same visit', () => {
  const p = page();
  p.wait(8000);
  p.pagehide();
  p.wait(40000);
  p.pageshow(true);
  p.input('pointerdown');
  p.wait(6000);
  p.pagehide();
  assert.equal(p.sent.length, 2);
  assert.deepEqual(p.sent[1].c.slice(0, 2), [1, 14]);
  assert.deepEqual(p.sent[1].o.slice(0, 2), [2, 8]);
});

test('a visit is never recorded as longer than two hours', () => {
  const p = page();
  for (let i = 0; i < 1000; i++) { p.wait(20000); p.input('pointermove'); }
  p.hide();
  assert.equal(p.sent[0].c[1], 7200);
});

test('a page that is not a single post sends its path and no post number', () => {
  const p = page({ p: 0, path: '/category/dating/' });
  p.wait(2000);
  p.hide();
  assert.equal(p.sent[0].p, 0);
  assert.equal(p.sent[0].u, '/category/dating/');
});

test('the script runs before the page exists: no depth is read from the empty page', () => {
  // As on a real site: the script is at the top of the page, the content arrives after it.
  const p = page({ loading: true, endTop: 4000 });
  p.finishLoading();
  p.input();
  p.wait(11000);
  p.hide();
  assert.deepEqual(p.sent[0].c, [1, 11, 0, 0]);
});

test('after the page has arrived, reaching the end is still seen', () => {
  const p = page({ loading: true, endTop: 4000 });
  p.finishLoading();
  p.input();
  p.wait(5000);
  p.scrollTo(3300);
  p.wait(5000);
  p.hide();
  assert.deepEqual(p.sent[0].c, [1, 10, 4, 0]);
});

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';
const ANDROID = 'Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';
const kindOf = (opts) => { const p = page(opts); p.wait(4000); p.hide(); return p.sent[0].c[0]; };
const sends = (opts, touch) => { const p = page(opts); if (touch) p.input('touchstart'); p.wait(4000); p.hide(); return p.sent.length; };
// A program's whole say: one send on arrival that names it a program, and nothing after it. 1 when that is so.
const program = (opts, touch) => {
  const p = page(opts);
  const first = p.sent.length === 1 && p.sent[0].c.join() === '3,0,0,0' && p.sent[0].o === undefined && p.sent[0].k === undefined;
  if (touch) p.input('touchstart');
  p.wait(4000); p.hide(); p.show(); p.wait(4000); p.pagehide();
  return first && p.sent.length === 1 ? 1 : 0;
};

test('a real phone that is not touched is a person, not a bot', () => {
  assert.equal(kindOf({ userAgent: PHONE, touchPoints: 5 }), 2);
  assert.equal(kindOf({ userAgent: ANDROID, touchPoints: 5 }), 2);
});

test('a browser that says it is a phone but has no touch screen is a program: it says so once', () => {
  assert.equal(program({ userAgent: PHONE, touchPoints: 0 }), 1);
  assert.equal(program({ userAgent: ANDROID, touchPoints: 0 }), 1);
});

test('an Android television or a computer without a touch screen is not mistaken for a bot', () => {
  assert.equal(kindOf({ userAgent: 'Mozilla/5.0 (Linux; Android 14; BRAVIA 4K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', touchPoints: 0 }), 2);
  assert.equal(kindOf({}), 2);
});

test('a browser with no language, no window, no screen or no processor is a program: it says so once', () => {
  assert.equal(program({ languages: [] }), 1);
  assert.equal(program({ windowWidth: 0 }), 1);
  assert.equal(program({ windowHeight: 0 }), 1);
  assert.equal(program({ screenWidth: 0 }), 1);
  assert.equal(program({ cores: 0 }), 1);
  assert.equal(program({}), 0);
  assert.equal(sends({}), 1);
});

test('a browser that is run without a screen, or by a known driver, is a program', () => {
  assert.equal(program({ brands: ['Chromium', 'HeadlessChrome'] }), 1);
  assert.equal(program({ userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/150.0.0.0 Safari/537.36' }), 1);
  assert.equal(program({ phantom: {} }), 1);
  assert.equal(sends({ brands: ['Chromium', 'Google Chrome', 'Not_A Brand'] }), 1);
});

test('a pretend phone stays a program even when it fakes a touch', () => {
  assert.equal(program({ userAgent: PHONE, touchPoints: 0 }, true), 1);
});

const chrome = (n) => `Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/${n}.0.0.0 Safari/537.36`;
const HAS = 'selector(:has(a))', ANCHOR = 'anchor-name:--a';

test('a browser that claims to be years old yet does what only newer ones can says nothing until it is touched', () => {
  assert.equal(sends({ userAgent: chrome(99), supports: [HAS, ANCHOR] }), 0);
  assert.equal(sends({ userAgent: chrome(121), supports: [HAS, ANCHOR] }), 0);
  assert.equal(sends({ userAgent: 'Mozilla/5.0 (Linux; Android 4.3; SM-N900T Build/JSS15J) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Mobile Safari/537.36', touchPoints: 5, supports: [HAS] }), 0);
  // The same visitors with a real touch are people: the browser's name alone never counts against a person.
  assert.equal(sends({ userAgent: chrome(99), supports: [HAS, ANCHOR] }, true), 1);
  const p = page({ userAgent: chrome(99), supports: [HAS, ANCHOR] });
  p.input('pointerdown');
  p.wait(4000);
  p.hide();
  assert.equal(p.sent[0].c[0], 1);
});

test('an old browser that really is old, and a current one, are people', () => {
  assert.equal(sends({ userAgent: chrome(99), supports: [] }), 1);
  assert.equal(sends({ userAgent: chrome(121), supports: [HAS] }), 1);
  assert.equal(sends({ userAgent: chrome(150), supports: [HAS, ANCHOR] }), 1);
  // Two releases of leeway before the one that brought an ability.
  assert.equal(sends({ userAgent: chrome(103), supports: [HAS] }), 1);
  assert.equal(sends({ userAgent: chrome(123), supports: [HAS, ANCHOR] }), 1);
  assert.equal(sends({ userAgent: chrome(99), noCSS: true }), 1);
  assert.equal(sends({ userAgent: 'Mozilla/5.0 (Linux; Android 4.4.4; Nexus 5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/81.0.4044.138 Mobile Safari/537.36', touchPoints: 5, supports: [] }), 1);
});

test('nothing is sent on arrival; the first send is the leaving one, and the next carries the note of the first', () => {
  const p = page({ referrer: 'https://www.google.com/' });
  assert.equal(p.sent.length, 0);
  p.input();
  p.wait(20000);
  assert.equal(p.sent.length, 0);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[0].v, p.sent[0].o, p.sent[0].k, p.sent[0].r, p.sent[0].p], [1, 3, 0, '', 1, 7]);
  p.show();
  p.wait(5000);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].k, p.sent[1].d], [2, p.sent[0].c, 'NOTE-0', p.sent[0].d]);
});

test('a tab never looked at sends nothing', () => {
  const p = page({ hidden: true });
  p.wait(60000);
  p.pagehide();
  assert.equal(p.sent.length, 0);
});

test('a page loaded ahead of time sends nothing until it is opened and left', () => {
  const p = page({ prerendering: true });
  p.wait(60000);
  assert.equal(p.sent.length, 0);
  p.openPrerendered();
  p.wait(4000);
  p.hide();
  assert.deepEqual(p.sent[0].c.slice(0, 2), [2, 4]);
});

// ---------- the collector's answers

test('told that the visit is not being counted, the page sends no more', () => {
  for (const answer of [{ status: 200, text: '-' }, { status: 204, text: '' }]) {
    const p = page({ answers: [answer] });
    p.wait(3000);
    p.hide();
    p.show();
    p.input();
    p.wait(9000);
    p.hide();
    assert.equal(p.sent.length, 1);
  }
});

test('an answer that is not the collector\'s (a server error page): what was kept is unknown, so the page says no more', () => {
  const p = page({ answers: [{ status: 502, text: '<html>Bad gateway</html>' }] });
  p.wait(3000);
  p.hide();
  p.show();
  p.wait(4000);
  p.hide();
  assert.equal(p.sent.length, 1);
});

test('a note that comes back in quotes (WordPress\'s own entrance) is read without them', () => {
  const p = page({ answers: [{ status: 200, text: '"NOTE-A"' }] });
  p.wait(3000);
  p.hide();
  p.show();
  p.wait(4000);
  p.hide();
  assert.equal(p.sent[1].k, 'NOTE-A');
});

test('nothing is sent while a send is unanswered; the answer brings the note, and then the rest is said', () => {
  const p = page({ hold: true });
  p.wait(3000);
  p.hide();
  p.show();
  p.wait(4000);
  p.hide();
  p.pagehide();
  assert.equal(p.sent.length, 1);
  p.answer(0);
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].k, p.sent[1].c[1]], [2, p.sent[0].c, 'NOTE-0', 7]);
  // Answered while the reader is back on the page: nothing more until they leave.
  const q = page({ hold: true });
  q.wait(3000);
  q.hide();
  q.show();
  q.answer(0);
  q.wait(2000);
  assert.equal(q.sent.length, 1);
  q.hide();
  assert.deepEqual([q.sent[1].o, q.sent[1].k, q.sent[1].c[1]], [q.sent[0].c, 'NOTE-0', 5]);
});

test('a send that never got through is said again in full by the next one', () => {
  const p = page({ answers: [{ fail: true }] });
  p.wait(3000);
  p.hide();
  p.show();
  p.wait(4000);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].k, p.sent[1].c[1]], [2, 0, '', 7]);
  p.show();
  p.wait(2000);
  p.hide();
  assert.deepEqual([p.sent[2].o, p.sent[2].k, p.sent[2].c[1]], [p.sent[1].c, 'NOTE-1', 9]);
});

test('a send that failed when the tab was hidden gets a second chance when the tab is closed', () => {
  const p = page({ answers: [{ fail: true }] });
  p.wait(3000);
  p.hide();
  p.pagehide();
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].c[1]], [2, 0, 3]);
  // One that got through is not said twice.
  const q = page();
  q.wait(3000);
  q.hide();
  q.pagehide();
  assert.equal(q.sent.length, 1);
});

test('a send unanswered for 20 seconds is taken for lost, and its late answer is not used', () => {
  const p = page({ hold: true });
  p.wait(3000);
  p.hide();
  p.show();
  p.input();
  p.wait(25000);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].k], [2, 0, '']);
  p.answer(0);
  p.answer(1);
  p.show();
  p.input();
  p.wait(2000);
  p.hide();
  assert.deepEqual([p.sent[2].o, p.sent[2].k], [p.sent[1].c, 'NOTE-1']);
});

// ---------- check-ins on phones

const reading = (p, seconds) => { for (let i = 0; i < seconds; i += 5) { p.input('touchstart'); p.wait(5000); } };

test('a phone checks in at 10, 30 and 60 seconds of reading, each time with the note of the last', () => {
  const p = page({ userAgent: ANDROID, touchPoints: 5 });
  reading(p, 9);
  assert.equal(p.sent.length, 1);
  assert.deepEqual([p.sent[0].c.slice(0, 2), p.sent[0].o, p.sent[0].via], [[1, 10], 0, 'fetch']);
  reading(p, 20);
  assert.deepEqual([p.sent.length, p.sent[1].c[1], p.sent[1].o, p.sent[1].k], [2, 30, p.sent[0].c, 'NOTE-0']);
  reading(p, 30);
  assert.deepEqual([p.sent.length, p.sent[2].c[1], p.sent[2].k], [3, 60, 'NOTE-1']);
  reading(p, 300);
  assert.equal(p.sent.length, 3);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[3].c[1], p.sent[3].o, p.sent[3].k], [4, 360, p.sent[2].c, 'NOTE-2']);
});

test('an iPad, which names itself a Mac, checks in too; a computer with a touch screen does not', () => {
  const mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15';
  const ipad = page({ userAgent: mac, touchPoints: 5, coarse: true });
  reading(ipad, 12);
  assert.equal(ipad.sent.length, 1);
  const laptop = page({ userAgent: chrome(150), touchPoints: 10, coarse: false });
  reading(laptop, 100);
  assert.equal(laptop.sent.length, 0);
  const desktop = page();
  reading(desktop, 100);
  assert.equal(desktop.sent.length, 0);
});

test('check-ins go by the time counted, not by the clock on the wall', () => {
  // A phone left lying: the clock stops 30 seconds after the last sign of use, so the 60 seconds are never reached.
  const p = page({ userAgent: ANDROID, touchPoints: 5 });
  p.wait(600000);
  assert.deepEqual(p.sent.map((m) => m.c[1]), [10, 30]);
  p.hide();
  assert.equal(p.sent.length, 2);
  // Time in another app is not reading time.
  const q = page({ userAgent: ANDROID, touchPoints: 5 });
  reading(q, 5);
  q.hide();
  q.wait(120000);
  q.show();
  assert.deepEqual(q.sent.map((m) => m.c[1]), [5]);
  reading(q, 5);
  assert.deepEqual(q.sent.map((m) => m.c[1]), [5, 10]);
});

test('a phone reader who leaves while a check-in is unanswered, or after one failed, is still counted to the end', () => {
  const p = page({ userAgent: ANDROID, touchPoints: 5, hold: true });
  reading(p, 10);
  p.input('touchstart');
  p.wait(2000);
  p.hide();
  assert.deepEqual(p.sent.map((m) => m.c[1]), [10]);
  p.answer(0);
  assert.deepEqual([p.sent.length, p.sent[1].o, p.sent[1].k, p.sent[1].c[1]], [2, p.sent[0].c, 'NOTE-0', 12]);
  // The 10 second check-in never gets through: the 30 second one is the visit's first word.
  const q = page({ userAgent: ANDROID, touchPoints: 5, answers: [{ fail: true }] });
  reading(q, 40);
  assert.deepEqual(q.sent.map((m) => [m.c[1], m.o, m.k]), [[10, 0, ''], [30, 0, '']]);
  q.hide();
  assert.deepEqual([q.sent[2].o, q.sent[2].k, q.sent[2].c[1]], [q.sent[1].c, 'NOTE-1', 40]);
});

test('the collector can call the check-ins off, and the leaving send still goes out', () => {
  const p = page({ userAgent: ANDROID, touchPoints: 5, answers: [{ status: 200, text: 'NOTE-0!' }] });
  reading(p, 100);
  assert.equal(p.sent.length, 1);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[1].c[1], p.sent[1].k], [2, 100, 'NOTE-0']);
});

test('a phone whose browser cannot read an answer does not check in', () => {
  const p = page({ userAgent: ANDROID, touchPoints: 5, noKeepalive: true });
  reading(p, 100);
  assert.equal(p.sent.length, 0);
  p.hide();
  assert.deepEqual([p.sent.length, p.sent[0].via, p.sent[0].c[1]], [1, 'beacon', 100]);
});

test('a phone that is a program does not check in', () => {
  const p = page({ userAgent: ANDROID, touchPoints: 5, webdriver: true });
  reading(p, 100);
  p.hide();
  assert.equal(p.sent.length, 1);
  assert.equal(p.sent[0].c[0], 3);
});

// ---------- following a link

// A click on something inside a link, as the browser reports it: the nearest link around what was clicked.
const on = (href) => ({ target: { closest: () => (href == null ? null : { href }) } });

test('a click on a link to another page of the site is noted, however short the visit', () => {
  const p = page();
  p.wait(2000);
  p.input('click', on('https://www.example.com/next-page/'));
  p.hide();
  assert.deepEqual(p.sent[0].c, [2, 2, 0, 1]);
});

test('a link to another site, a link opened in a new tab, a phone number and a sent form all count', () => {
  for (const [name, e] of [['click', on('https://shop.example.org/thing')], ['auxclick', { ...on('/next-page/'), button: 1 }], ['click', on('tel:+15550100')], ['click', on('mailto:someone@example.com')], ['submit', { target: {} }]]) {
    const p = page();
    p.wait(3000);
    p.input(name, e);
    p.hide();
    assert.equal(p.sent[0].c[3], 1, name + ' ' + JSON.stringify(e.target.closest ? e.target.closest().href : 'form'));
  }
});

test('a click on nothing, a jump within the page and a click made by a script do not count', () => {
  for (const [name, e] of [['click', on(null)], ['click', on('https://www.example.com/a-post/#part-two')], ['click', on('#top')], ['click', on('javascript:void(0)')], ['click', { ...on('/next-page/'), isTrusted: false }], ['submit', { target: {}, isTrusted: false }]]) {
    const p = page();
    p.wait(3000);
    p.input(name, e);
    p.hide();
    assert.equal(p.sent[0].c[3], 0, name);
  }
});

test('right-click and cancelled actions do not earn click-through credit', () => {
  for (const [name, e] of [['auxclick', { ...on('/next/'), button: 2 }], ['click', { ...on('/next/'), defaultPrevented: true }], ['submit', { defaultPrevented: true }]]) {
    const p = page();
    p.input(name, e);
    p.hide();
    assert.equal(p.sent[0].c[3], 0);
  }
});

test('the same address with another question after it is another page', () => {
  const p = page({ path: '/shop/', search: '?page=1' });
  p.wait(3000);
  p.input('click', on('/shop/?page=2'));
  p.hide();
  assert.equal(p.sent[0].c[3], 1);
});

test('a link followed in a new tab is sent again when the visitor reads on: the later send replaces the first', () => {
  const p = page();
  p.wait(4000);
  p.input('auxclick', { ...on('/next-page/'), button: 1 });
  p.hide();
  p.show();
  p.wait(20000);
  p.hide();
  assert.deepEqual(p.sent.map((m) => m.c), [[2, 4, 0, 1], [2, 24, 0, 1]]);
  assert.deepEqual(p.sent[1].o, [2, 4, 0, 1]);
});

test('section exposure records a direct jump without inventing intermediate readers', () => {
  const p=page({sections:[0,1000,2000,3000]});
  p.wait(1400); p.scrollTo(3000); p.wait(2300); p.hide();
  assert.equal(p.sent.length,1);
  assert.equal(p.sent[0].x, 'adcf12340000900000');
});
test('section exposure counts adjacency in reading order and only once', () => {
  const p=page({sections:[0,1000,2000]});
  p.wait(1500); p.scrollTo(1000); p.wait(1700); p.scrollTo(0); p.wait(2000); p.hide();
  assert.equal(p.sent[0].x,'adcf12340000300001');
});
test('rapid scroll and background time do not qualify a section', () => {
  const p=page({sections:[0,1000,2000]});
  p.wait(200); p.scrollTo(1000); p.wait(150); p.hide(); p.wait(10000);
  assert.equal(p.sent[0].x, 'adcf12340000000000');
});
test('a deliberate click in a section qualifies without a long dwell', () => {
  const p=page({sections:[0,1000,2000]});
  p.input('click',{clientY:250,target:{nodeType:1}}); p.hide();
  assert.equal(p.sent[0].x,'adcf12340000100000');
});
test('phone follow-up binds the previous exposure to its check-in', () => {
  const p=page({sections:[0,1000,2000],touchPoints:3,coarse:true});
  p.wait(17000); p.scrollTo(1000); p.wait(2800); p.hide();
  assert.ok(p.sent.length>1);
  assert.equal(p.sent[1].y,p.sent[0].x);
  assert.equal(p.sent.at(-1).x,'adcf12340000300001');
});
