// One page of pairs, one selected pair. The full URL browser is not needed here.
(function () {
  'use strict';
  var root = document.getElementById('esq'), cfg = window.__esqAdmin;
  if (!root || !cfg || (cfg.demo && location.hash !== '#competing')) return;
  var back = cfg.back || '', report, selected, serial = 0, history = [''], timer;
  function esc(value) {
    return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  function num(value) { return Number(value).toLocaleString('en-US'); }
  function date(value) {
    return new Date(value + 'T00:00:00Z').toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
  }
  function range(from, to) { return from && to ? date(from) + ' – ' + date(to) + ', ' + to.slice(0, 4) : ''; }
  function button(label, action, cls) {
    return '<button type="button" class="cp-btn ' + (cls || '') + '" data-act="' + action + '">' + label + '</button>';
  }
  function api(action, args) {
    var body = new URLSearchParams(Object.assign({ action: 'erics_site_quality', nonce: cfg.nonce, do: 'compete_' + action }, args));
    return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('Refresh Site Quality and try again.');
      return r.json();
    }).then(function (data) {
      if (!data || data.error) throw new Error(data.error || 'Report unavailable.');
      return data;
    });
  }
  root.classList.add('esq-compete');
  root.innerHTML = '<header class="esq-head"><a class="cp-back" href="' + esc(back) + '#tab=all">‹ All URLs</a>' +
    '<h2>Competing pages</h2><span id="cp-range"></span><div id="cp-tools"></div></header>' +
    '<div id="cp-status" role="status">Loading report…</div><div id="cp-list"></div><section id="cp-detail"></section>';
  function el(id) { return root.querySelector('#cp-' + id); }
  function fail(e) { el('status').innerHTML = esc(e.message) + button('Refresh', 'refresh'); }
  function marker(letter) { return '<b class="cp-mark cp-' + letter + '">' + letter + '</b>'; }
  function bar(value) {
    return '<span class="cp-share"><i style="width:' + Math.min(100, Number(value)) + '%"></i><b>' + num(value) + '%</b></span>';
  }
  function load(action) {
    var ticket = ++serial;
    clearTimeout(timer);
    api(action || 'list', {cursor: history[history.length - 1]}).then(function (data) {
      if (ticket !== serial) return;
      report = data;
      var shown = data.shown, available = shown && shown.days, ongoing = data.enabled && (data.days < 28 || data.phase === 'rank');
      el('range').textContent = available ? range(shown.from, shown.end) : '';
      el('tools').innerHTML = (history.length > 1 ? button('‹ Previous', 'prev') : '') + (data.next ? button('Next 25 ›', 'next') : '') +
        (data.enabled && !cfg.demo ? button('Stop and clear', 'clear') : '') + button('How it works', 'help');
      el('list').innerHTML = el('detail').innerHTML = '';
      root.classList.toggle('cp-empty', !data.rows.length);
      if (!data.enabled) {
        el('status').textContent = '';
        el('list').innerHTML = '<div class="cp-intro"><h2>Find pages that rank for the same searches</h2>' +
          (data.connected ? '<p>Scan 28 days of Search Console data. Search phrases, URLs and performance metrics stay in your WordPress database. Future scans run daily until you stop and clear them.</p>' +
          button('Start scan', 'start', 'primary') : '<p>Connect Search Console to compare search phrases across your pages.</p>' +
          button('Connect Search Console', 'connect', 'primary')) + '</div>';
        return;
      }
      var progress = ongoing ? (data.phase === 'rank' ? 'Ranking pairs' : 'Importing search data') + ' · ' + data.days + ' of 28 days' : '';
      el('status').textContent = data.errorNote || progress || ('Search Console omits some queries. ' +
        (shown && shown.capped ? shown.capped + ' days reached the daily row limit. ' : '') + 'Shared rankings can be healthy. Check intent before merging.');
      if (ongoing && !data.rows.length) timer = setTimeout(function () {
        if (!root.querySelector('dialog')) load();
      }, 15000);
      if (ongoing || data.errorNote) el('status').insertAdjacentHTML('beforeend', button('Refresh', 'refresh'));
      if (!data.rows.length) {
        el('list').innerHTML = '<div class="cp-intro"><h2>' + (available ? 'No qualifying pairs for these dates' : 'Scan queued in WordPress') +
          '</h2>' + (ongoing ? '<p>You can leave this screen. The first results appear after one day of data is processed.</p>' : '') + '</div>';
        return;
      }
      el('list').innerHTML = '<div class="cp-grid cp-label"><span>Page A</span><span>Page B</span><span>Shared queries</span>' +
        '<span>Overlap A</span><span>Overlap B</span><span>Priority ↓</span></div>' + data.rows.map(function (r, i) {
          return '<button class="cp-grid cp-row" data-pair="' + i + '" type="button" aria-pressed="false">' +
            '<span title="' + esc(r.ax) + '">' + esc(r.ax) + '</span><span title="' + esc(r.bx) + '">' + esc(r.bx) +
            '</span><span>' + num(r.shared) + '</span>' + bar(r.ao) + bar(r.bo) + '<strong>' + num(r.priority) + '</strong></button>';
        }).join('');
      el('list').scrollTop = 0;
      open(0);
    }).catch(function (e) { if (ticket === serial) fail(e); });
  }
  function evidence(row, data) {
    function metric(label, key, unit) {
      return '<tr><td>' + label + '</td>' + data.pages.map(function (p) {
        return '<td>' + (p[key] == null ? '—' : num(p[key]) + (unit || '')) + '</td>';
      }).join('') + '</tr>';
    }
    var planned = data.pages.some(function (p) { return Number(p.plan); });
    return '<div class="cp-compare"><h2>Visits from Google</h2><small>' + esc(range(data.from, data.to)) + ' · Page totals</small>' +
      '<table><thead><tr><th>Engagement</th><th>' + marker('A') + '</th><th>' + marker('B') + '</th></tr></thead><tbody>' +
      metric('Visits', 'google') + metric('Score', 'gscore') + metric('Median time', 'gmed', 's') + metric('Quick exits', 'gquick', '%') +
      metric('Reached end', 'gfin', '%') + '</tbody></table><div id="cp-plan">' +
      (planned ? '<a href="' + esc(back) + '#tab=plan">Review existing plans ›</a>' : button('Plan merge', 'plan', 'primary')) + '</div></div>' +
      '<div class="cp-queries"><h2>Shared queries' + (row.shared > 50 ? ' · Top 50 of ' + num(row.shared) : '') + '</h2>' +
      '<div class="cp-paths">' + data.pages.map(function (page, i) {
        return '<span>' + marker(i ? 'B' : 'A') + '<a href="' + esc(cfg.origin + page.path) +
          '" target="_blank" rel="noopener noreferrer" title="' + esc(page.path) + '">' + esc(page.path) + '</a></span>';
      }).join('') + '</div><table><thead><tr><th>Search query</th>' +
      ['Impressions', 'Clicks', 'Avg. position'].map(function (label) { return '<th colspan="2">' + label + '</th>'; }).join('') +
      '</tr><tr><th></th>' + ('<th>' + marker('A') + '</th><th>' + marker('B') + '</th>').repeat(3) + '</tr></thead><tbody>' +
      data.terms.map(function (r) {
        return '<tr><td>' + esc(r.phrase) + '</td>' + ['ai','bi','ac','bc','ap','bp'].map(function (k) {
          return '<td>' + num(r[k]) + '</td>';
        }).join('') + '</tr>';
      }).join('') + '</tbody></table></div>';
  }
  function pairArgs(row) { return {gen: report.shown.gen, key: report.shown.key || '', a: row.a, b: row.b}; }
  function open(index) {
    var ticket = ++serial, row = report.rows[index];
    selected = row;
    root.querySelectorAll('[data-pair]').forEach(function (b, i) { b.setAttribute('aria-pressed', i === index); });
    el('detail').textContent = 'Loading query details…';
    api('detail', pairArgs(row)).then(function (data) {
      if (serial === ticket) el('detail').innerHTML = evidence(row, data);
    }).catch(function (e) { if (serial === ticket) el('detail').textContent = e.message; });
  }
  function dialog(title, text, actions) {
    var box = document.createElement('dialog');
    box.className = 'cp-box';
    box.setAttribute('aria-label', title);
    box.innerHTML = '<h2>' + title + '</h2>' + text + '<footer>' + actions + '</footer>';
    box.onclose = function () { box.remove(); };
    root.appendChild(box);
    box.showModal();
  }
  function handle(e) {
    var b = e.target.closest('button');
    if (!b) return;
    if (b.hasAttribute('data-pair')) { open(Number(b.dataset.pair)); return; }
    var act = b.dataset.act, box = root.querySelector('dialog');
    if (act === 'next') { history.push(report.next); load(); }
    if (act === 'prev') { history.pop(); load(); }
    if (act === 'start' || act === 'refresh' || act === 'remove') {
      if (box) box.close();
      b.disabled = true;
      history = [''];
      el('status').textContent = 'Loading…';
      load(act === 'remove' ? 'clear' : act === 'start' ? 'start' : 'list');
    }
    if (act === 'connect') {
      b.disabled = true;
      fetch(cfg.ajax, {method: 'POST', body: new URLSearchParams({action: 'erics_site_quality', nonce: cfg.nonce, do: 'connect'})})
        .then(function (r) { return r.json(); }).then(function (data) {
          if (!data.url) throw new Error('Connection unavailable.');
          location.assign(data.url);
        }).catch(function (e) { b.disabled = false; fail(e); });
    }
    if (act === 'help') dialog('How pairs are ranked',
      '<p>For each search, we compare up to five published URLs by impressions. Both need at least five impressions and the smaller count must reach 10% of the larger one.</p>' +
      '<p>Pairs need two shared searches, or one with at least 100 impressions each. Priority adds the smaller count for every shared search.</p>' +
      '<p>Overlap is the share of each page’s reported impressions from those searches. Google omits some queries. Two pages can serve different needs even when they appear together.</p>', button('Close','cancel'));
    if (act === 'clear') { clearTimeout(timer); dialog('Stop and clear this report?', '<p>This deletes imported phrases, daily query data and ranked pairs. Your plans and regular Search Console connection stay in place.</p>',
      button('Cancel','cancel') + button('Stop and clear','remove','primary')); }
    if (act === 'cancel') box.close();
    if (act === 'plan') dialog('Which page should stay?', '<p>Save a plan only. Both pages stay online and no redirect is created.</p>' +
      '<label><input type="radio" name="destination" value="a">Keep ' + esc(selected.ax) + '</label>' +
      '<label><input type="radio" name="destination" value="b">Keep ' + esc(selected.bx) + '</label><p role="status"></p>',
      button('Cancel','cancel') + button('Save plan','save','primary'));
    if (act === 'save') {
      var choice = box.querySelector('input:checked'), status = box.querySelector('[role=status]');
      if (!choice) { status.textContent = 'Choose the destination first.'; return; }
      var args = pairArgs(selected);
      args.source = choice.value === 'a' ? selected.b : selected.a;
      b.disabled = true;
      api('merge', args).then(function () {
        box.close();
        if (selected.a === args.a && selected.b === args.b) el('plan').innerHTML =
          '<a href="' + esc(back) + '#tab=plan&stage=open">Merge planned · View plan ›</a>';
      }).catch(function (e) { status.textContent = e.message; b.disabled = false; });
    }
  }
  root.addEventListener('click', handle);
  if (cfg.demo) window.addEventListener('hashchange', function () {
    ++serial;
    root.removeEventListener('click', handle);
    root.classList.remove('esq-compete', 'cp-empty');
  }, {once: true});
  load();
})();
