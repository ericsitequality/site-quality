// Site Quality: measures how long a page is on screen and in use.
// No cookies, no storage, no visitor ID. Nothing is sent on arrival: one small send when the page is left, and on
// phones, where that send is the one that gets lost, up to three check-ins while the page is being read.
// A program that gives itself away is the one exception: it says so once, as soon as its page is on screen.
// Lines that start with two slashes are removed before the script is printed into a page.
(function (w, d) {
  var c = w.__esq;
  if (!c || c.on) return;
  c.on = 1;
  var nav = w.navigator, P = w.performance, loc = w.location;
  // The clock keeps counting for this long after the last sign of use, then waits.
  var IDLE = 30000;
  // Longest visit recorded, in seconds.
  var CAP = 7200;
  // t: counted time in ms. mark: counted up to here. until: counting stops here unless there is a new sign of use.
  // seen: the page has been on screen at least once.
  var t = 0, mark = 0, until = 0, vis = false, seen = 0;
  // human: a real input event was seen. far: how far down the reader got, 0 to 4. seenAt: last depth reading.
  // went: the visitor followed a link to another page, or sent a form. A visit that leads somewhere did its job,
  // however short it was.
  var human = 0, far = 0, seenAt = -1e9, went = 0;
  // prev: what the collector is known to hold for this visit: its answer to a send said so. day: the day of the
  // first send. tok: the collector's signed note of that. It goes back with the next send: only a send that
  // carries it can replace what was said before. seq: which send an answer belongs to.
  // busy: when a send went out that is not answered yet. Nothing else is sent meanwhile, because only the answer
  // says what the next send may replace. One unanswered for WAIT ms is taken for lost.
  var prev = 0, day = '', tok = '', seq = 0, busy = 0, WAIT = 20000;
  // Counted seconds at which a phone checks in. 60 is where a visit counts in full, so nothing later is needed.
  var MARKS = [10, 30, 60];
  // off: nothing more is sent. next: the check-in that comes next. timer: the wait for it.
  var off = 0, next = 0, timer = 0;
  // Can a send outlive the page and still be answered? Then sends are made that way and the answer is read.
  var KA = !!(w.fetch && w.Request && 'keepalive' in w.Request.prototype);
  // Check-ins are for touch devices, and only where their answers can be read.
  var touch = KA && nav.maxTouchPoints > 0 &&
    (/Mobi|Android/i.test(nav.userAgent || '') || !!(w.matchMedia && w.matchMedia('(pointer: coarse)').matches));

  // Where the visit came from: 0 none, 1 Google, 2 another search engine, 3 another site, 4 this site, 5 an AI
  // assistant. An assistant's app sends no referrer, and ChatGPT marks its links in the address (utm_source):
  // that mark counts where the referrer says nothing more.
  var src = (function () {
    var r = d.referrer, h, n, m,
      AI = /(^|\.)(chatgpt\.com|openai\.com|perplexity\.ai|claude\.ai|gemini\.google\.com|copilot\.microsoft\.com|grok\.com|deepseek\.com|meta\.ai|mistral\.ai|you\.com)$/;
    try {
      n = P.getEntriesByType('navigation')[0];
      if (n && (n.type === 'reload' || n.type === 'back_forward')) return 0;
    } catch (e) {}
    m = /[?&]utm_source=([^&#]+)/.exec(loc.search || '');
    m = m && AI.test(m[1].toLowerCase()) ? 5 : 0;
    if (!r) return m;
    if (r.indexOf('android-app://com.google.android.googlequicksearchbox') === 0) return 1;
    try { h = new w.URL(r).hostname; } catch (e) { return m || 3; }
    if (h.replace(/^www\./, '') === loc.hostname.replace(/^www\./, '')) return 4;
    if (/^(www\.)?google\.[a-z.]{2,6}$/.test(h)) return 1;
    if (AI.test(h)) return 5;
    if (/(^|\.)(bing\.com|duckduckgo\.com|search\.yahoo\.com|search\.brave\.com|yandex\.[a-z.]{2,6}|baidu\.com|ecosia\.org|startpage\.com|qwant\.com|kagi\.com|naver\.com)$/.test(h)) return 2;
    return m || 3;
  })();

  function count() {
    var x = P.now(), e;
    if (vis) {
      e = x < until ? x : until;
      if (e > mark) t += e - mark;
    }
    mark = x;
    return x;
  }

  // Ordered section exposure is measured only while visible and active. A jump past a
  // section never marks it as read. Only two small bit masks and a layout hash leave the page.
  var article, reached = 0, continued = 0, began = [], lastSection = '', sectionTimer = 0;
  function sections(event) {
    if (!c.sections || !vis || off || !w.esqSections || d.readyState === 'loading') return;
    if (sectionTimer) { w.clearTimeout(sectionTimer); sectionTimer = 0; }
    var now = P.now(), height = w.innerHeight, wait = 0;
    if (now > until) { began = []; return; }
    if (article === undefined) {
      try { article = w.esqSections(d); } catch (err) { article = null; }
    }
    if (!article) return;
    var nodes = article.nodes, top = nodes[0].getBoundingClientRect().top, bottom, i;
    for (i = 0; i < nodes.length; i++, top = bottom) {
      bottom = (nodes[i + 1] || article.end).getBoundingClientRect().top;
      if (reached & (1 << i)) continue;
      var span = Math.max(1, bottom - top), shown = Math.min(height, bottom) - Math.max(0, top);
      var clicked = event && event.isTrusted && event.target && event.target.nodeType === 1 &&
        (article.start.compareDocumentPosition(event.target) & 4) && (article.end.compareDocumentPosition(event.target) & 2) &&
        event.clientY >= top && event.clientY < bottom;
      if (shown < Math.min(height * 0.25, span * 0.5) && !clicked) { began[i] = null; continue; }
      if (began[i] == null) began[i] = now;
      var left = Math.min(1800, 600 + 400 * span / Math.max(1, height)) - (now - began[i]);
      if (clicked || left <= 0) {
        if (i > 0 && (reached & (1 << (i - 1)))) continued |= 1 << (i - 1);
        reached |= 1 << i;
      } else if (!wait || left < wait) wait = left;
    }
    if (wait) sectionTimer = w.setTimeout(sections, Math.ceil(wait) + 5);
  }
  function mask(value) { return ('00000' + value.toString(16)).slice(-5); }
  function sample() { return article ? article.layout + mask(reached) + mask(continued) : ''; }
  if (c.sections) {
    d.addEventListener('DOMContentLoaded', function () { sections(); });
    w.addEventListener('resize', function () { sections(); });
    w.addEventListener('click', sections, { passive: true, capture: true });
  }

  // How far down the reader got, measured against the end of the content.
  function depth() {
    // This script sits at the top of the page and runs before the page below it exists. A reading taken
    // then would see an empty page and call it finished, so wait until the page is there.
    if (d.readyState === 'loading' || !d.body) return;
    var el = d.getElementById('esq-end'), y = w.pageYOffset || 0, end, r, f;
    if (!el) el = (c.s && d.querySelector(c.s)) || d.querySelector('article');
    if (el) {
      r = el.getBoundingClientRect();
      end = (el.id === 'esq-end' ? r.top : r.bottom) + y;
    } else {
      end = d.documentElement.scrollHeight;
    }
    f = end > 0 ? (y + w.innerHeight) / end : 1;
    f = f >= 1 ? 4 : f >= 0.75 ? 3 : f >= 0.5 ? 2 : f >= 0.25 ? 1 : 0;
    if (f > far) far = f;
  }

  // Any sign of use. Scroll events can be made by scripts, so only real input marks a visitor as human.
  function act(e) {
    if (!vis) return;
    var x = count();
    until = x + IDLE;
    plan();
    if (e.type === 'scroll') {
      if (x - seenAt > 200) { seenAt = x; depth(); sections(); }
      else if (c.sections) {
        if (sectionTimer) w.clearTimeout(sectionTimer);
        sectionTimer = w.setTimeout(sections, 205);
      }
    } else if (e.isTrusted) {
      human = 1;
    }
  }

  // A real click (or a tap, or Enter) on a link that leads to another page: on this site or away from it, also in a
  // new tab. A jump within this page is not another page, and a click on anything that is not a link says nothing.
  function follow(e) {
    var u;
    if (!e.isTrusted || e.defaultPrevented || (e.type === 'auxclick' && e.button !== 1)) return;
    try {
      if (e.type !== 'submit') {
        u = new w.URL(e.target.closest('a[href],area[href]').href, loc.href);
        if (/^http/.test(u.protocol) ? u.href.split('#')[0] === loc.href.split('#')[0] : !/^(mailto|tel|sms):/.test(u.protocol)) return;
      }
      went = 1;
    } catch (x) {}
  }

  // A browser that is being driven by a program, or that claims to be something it cannot be:
  // a phone with no touch screen, a browser with no language, a window or a screen with no size.
  function fake() {
    var u = nav.userAgentData, b = (u && u.brands) || [], i;
    for (i = 0; i < b.length; i++) if (/headless/i.test(b[i].brand || '')) return true;
    return nav.webdriver || /headless/i.test(nav.userAgent || '') || w._phantom || w.callPhantom || w.__nightmare || d.__selenium_unwrapped ||
      d.__webdriver_evaluate || d.__driver_evaluate ||
      (/iPhone|iPod|Android.+Mobile/.test(nav.userAgent || '') && nav.maxTouchPoints === 0) ||
      (nav.languages && nav.languages.length === 0) ||
      !w.innerWidth || !w.innerHeight ||
      (w.screen && (!w.screen.width || !w.screen.height)) || nav.hardwareConcurrency === 0;
  }

  // A browser that says it is years old yet can do what only a newer one can is a program wearing an old name.
  // What a browser can draw cannot be added by a page's own scripts, so that is what is asked. Each ability is
  // only held against a browser that claims to be older than the two releases before the one that brought it.
  // This only ever counts against a visitor who has touched nothing.
  // ":has()" came with Chrome 105, "anchor-name" with Chrome 125.
  var OLD = [[103, ['selector(:has(a))']], [123, ['anchor-name', '--a']]];
  function old() {
    var ua = nav.userAgent || '', m = /Chrome\/(\d+)\./.exec(ua), a = /Android (\d+)(?:\.(\d+))?/.exec(ua), i;
    try {
      // Android 4.3 and older never ran a browser that knows ":has()" (the last Chrome for them was 71).
      if (a && (+a[1] < 4 || (+a[1] === 4 && +(a[2] || 0) < 4)) && w.CSS.supports('selector(:has(a))')) return true;
      if (m) for (i = 0; i < OLD.length; i++) if (+m[1] < OLD[i][0] && w.CSS.supports.apply(w.CSS, OLD[i][1])) return true;
    } catch (e) {}
    return false;
  }

  // Programs that say what they are in their name. The collector keeps the same list (erics_site_quality_is_bot).
  var BOT = /bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|preview|scrape|fetch|curl|wget|python|httpclient|phantom|selenium|puppeteer|playwright|compatible;|googleother|mediapartners-google|facebookexternalhit|chatgpt-user|claude-user|perplexity-user/i;
  // A program that gives itself away says so once and then nothing more, so the site can count the programs it
  // kept out of its figures. It cannot wait for the leaving send: a program rarely leaves a page the way a reader does.
  function tell() {
    var body = JSON.stringify({ v: 3, p: c.p || 0, u: loc.pathname, r: src, d: new Date().toISOString().slice(0, 10), c: [3, 0, 0, 0] });
    off = 1;
    try {
      if (KA) w.fetch(c.u, { method: 'POST', body: body, keepalive: true, credentials: 'omit' }).then(function () {}, function () {});
      else if (nav.sendBeacon) nav.sendBeacon(c.u, body);
    } catch (e) {}
  }

  // The collector's answer to the send that said cur: its signed note. "-" (or nothing at all): this visit is not
  // being counted, send no more. An answer that is neither (an error page): what the collector kept is unknown,
  // so nothing more is said rather than risk counting twice. A "!" at the end: no more check-ins, the server is busy.
  function note(x, cur, snapshot) {
    busy = 0;
    x = typeof x === 'string' ? x.replace(/^"|"$/g, '') : '';
    if (x === '' || x === '-') {
      off = 1;
      if (timer) { w.clearTimeout(timer); timer = 0; }
      return;
    }
    if (x.charAt(x.length - 1) === '!') { next = MARKS.length; x = x.slice(0, -1); }
    tok = x;
    prev = cur;
    lastSection = snapshot;
    // The reader left while that send was on its way: now the collector can be told how the visit ended.
    if (!vis) send();
  }

  function send() {
    var s = Math.round(t / 1000), cur, body, id;
    if (off || (busy && P.now() - busy < WAIT)) return;
    if (fake()) { off = 1; return; }
    // Nothing is said about a visitor who wears an old name until they touch the page.
    if (!human && old()) return;
    if (s > CAP) s = CAP;
    cur = [human ? 1 : 2, s, far, went];
    var snapshot = sample();
    if (prev && snapshot === lastSection && prev[0] === cur[0] && prev[1] === cur[1] && prev[2] === cur[2] && prev[3] === cur[3]) return;
    if (!day) day = new Date().toISOString().slice(0, 10);
    body = JSON.stringify({ v: 3, p: c.p || 0, u: loc.pathname, r: src, d: day, c: cur, o: prev, k: tok, x: snapshot || undefined, y: lastSection || undefined });
    id = ++seq;
    if (KA) {
      try {
        busy = P.now() || 1;
        // A send that never got through leaves prev and tok as they were: the next send says it all again.
        w.fetch(c.u, { method: 'POST', body: body, keepalive: true, credentials: 'omit' })
          .then(function (r) { return r.status === 200 ? r.text() : r.status === 204 ? '' : null; })
          .then(function (x) { if (id === seq) note(x, cur, snapshot); }, function () { if (id === seq) busy = 0; });
        return;
      } catch (e) { busy = 0; }
    }
    // No answer can be read here, and the collector takes a later send only with its note: this one is the visit.
    try { if (nav.sendBeacon) nav.sendBeacon(c.u, body); } catch (e) {}
    off = 1;
  }

  // Sets the wait for the next check-in: the counted time still to go, while the clock is running.
  function plan() {
    if (timer || off || !touch || !vis || next >= MARKS.length) return;
    var need = MARKS[next] * 1000 - t;
    if (P.now() >= until) return;
    timer = w.setTimeout(tick, need > 0 ? need : 0);
  }

  function tick() {
    timer = 0;
    if (!vis) return;
    count();
    if (t >= MARKS[next] * 1000) {
      while (next < MARKS.length && t >= MARKS[next] * 1000) next++;
      depth();
      send();
    }
    plan();
  }

  function show() {
    if (vis) return;
    vis = true;
    if (!seen && !off && (fake() || BOT.test(nav.userAgent || ''))) tell();
    seen = 1;
    mark = P.now();
    until = mark + IDLE;
    depth();
    sections();
    plan();
  }

  function hide() {
    if (vis) {
      count();
      depth();
      sections();
      began = [];
      vis = false;
      if (timer) { w.clearTimeout(timer); timer = 0; }
    }
    // Also when the page was hidden already and is now closed: a send that failed then gets its second chance.
    // A tab that was never looked at has nothing to say.
    if (seen) send();
  }

  function change() {
    if (d.visibilityState === 'visible') show(); else hide();
  }

  var names = ['pointerdown', 'pointermove', 'mousemove', 'keydown', 'wheel', 'touchstart', 'scroll'], i;
  for (i = 0; i < names.length; i++) w.addEventListener(names[i], act, { passive: true, capture: true });
  names = ['click', 'auxclick', 'submit'];
  for (i = 0; i < 3; i++) w.addEventListener(names[i], follow, { passive: true });
  d.addEventListener('visibilitychange', change);
  w.addEventListener('pagehide', hide);
  w.addEventListener('pageshow', function (e) { if (e.persisted) change(); });
  // A page Chrome loads ahead of time only starts its clock when the visitor really opens it.
  if (d.prerendering) d.addEventListener('prerenderingchange', change, { once: true }); else change();
})(window, document);
