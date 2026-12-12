(function () {
  'use strict';
  var root = document.getElementById('esq'), cfg = window.__esqAdmin;
  if (!root || !cfg) return;
  var offset = 0, report, seq = 0;
  var labels = {up: 'Improved', down: 'Declined', flat: 'Steady', pending: 'Gathering data', limited: 'Limited history'};
  function esc(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  function num(n) { return n == null ? '—' : Number(n).toLocaleString('en-US'); }
  function delta(n) { return n == null ? '—' : (n > 0 ? '+' : '') + num(n); }
  function date(day) { return new Date(day+'T00:00:00Z').toLocaleDateString('en-US',{month:'short',day:'numeric',timeZone:'UTC'}); }
  function call(action, params) {
    return fetch(cfg.ajax, {method: 'POST', body: new URLSearchParams(Object.assign({
      action: 'erics_site_quality', nonce: cfg.nonce, do: action
    }, params))}).then(function (r) {
      if (!r.ok) throw new Error('Reload Site Quality and try again.');
      return r.json();
    }).then(function (data) {
      if (!data || data.error) throw new Error(data.error || 'Updates unavailable.');
      return data;
    });
  }
  function graph(h) {
    var start = Date.parse(h.from), end = Date.parse(h.to), max = 1, bars = '', marks = '', axis = '';
    var n = Math.round((end-start)/86400000)+1, step = 1000/n;
    Object.keys(h.days).forEach(function (d) { max = Math.max(max, Number(h.days[d])); });
    for (var i=0; i<n; i++) {
      var day = new Date(start+i*86400000).toISOString().slice(0,10);
      var x = step*i, count = Number(h.days[day] || 0), height = 122*count/max;
      var tracked = h.first && h.first <= day, edited = h.edits.indexOf(day) !== -1;
      bars += '<rect x="'+x+'" y="'+(136-height)+'" width="'+step*0.76+'" height="'+height+'" rx="1.2" fill="#7a9fe9"/>';
      if (edited) marks += '<path d="M'+(x+step/2)+' 10V136" stroke="#7748bf" stroke-width="2" stroke-dasharray="4 3"/>' +
        '<circle cx="'+(x+step/2)+'" cy="9" r="4" fill="#7748bf"/>';
      axis += '<rect class="eu-hit" x="'+x+'" y="0" width="'+step+'" height="136"><title>'+date(day)+' · '+
        (tracked ? num(count)+' visits' : 'No history')+(edited?' · Article updated':'')+'</title></rect>';
    }
    return '<div class="eu-graph"><span>'+num(max)+'</span><span>0</span><svg role="img" aria-label="Daily visits and article edits" viewBox="0 0 1000 137" preserveAspectRatio="none">' +
      '<path d="M0 14H1000 M0 75H1000 M0 136H1000" stroke="#e1e8f1"/>'+bars+marks+axis+'</svg></div>' +
      '<div class="eu-axis"><span>'+date(h.from)+'</span><strong>Updated '+h.edits.map(date).join(', ')+'</strong><span>'+date(h.to)+'</span></div>';
  }
  function el(id) { return root.querySelector('#eu-'+id); }
  function select(index) {
    var r = report.rows[index], ticket = ++seq;
    root.querySelectorAll('[data-edit]').forEach(function (node,i) { node.setAttribute('aria-pressed',i === index); });
    var url = new URL(cfg.origin + r.path);
    url.searchParams.set('esq_readers','1');
    el('detail').innerHTML = '<div class="eu-title"><h2>Daily visits</h2><a target="_blank" rel="noopener noreferrer" href="' +
      esc(cfg.readerDemo || cfg.origin + r.path)+'">'+esc(r.path)+'</a><a class="cp-btn" href="'+esc(cfg.readerDemo || url.href)+'" rel="noopener noreferrer" target="_blank">View reader activity</a></div>' +
      '<div id="eu-chart">Loading history…</div><div class="eu-notes"><span>Words <b>'+num(r.words_before)+' → '+num(r.words_after)+'</b></span>' +
      '<span>Visits <b>'+num(r.old_visits)+' → '+num(r.new_visits)+'</b></span><span>Google clicks <b>'+num(r.old_clicks)+' → '+num(r.new_clicks)+'</b></span>' +
      (Number(r.changes)>1?'<span>Latest of '+num(r.changes)+' changes</span>':'')+'</div>';
    call('edit_history',{pid:r.pid}).then(function (h) {
      if (ticket===seq) el('chart').innerHTML = graph(h);
    }).catch(function (e) { if(ticket===seq) el('chart').textContent = e.message; });
  }
  function load() {
    var ticket = ++seq;
    call('updates',{offset:offset}).then(function (data) {
      if (ticket!==seq) return;
      report=data;
      var s=data.summary, total=Number(s.total), flat=total-s.improved-s.declined-s.pending-(s.limited||0);
      el('summary').innerHTML = '<h2>'+num(total)+' '+(total===1?'article':'articles')+' updated</h2>' +
        [['up',s.improved],['down',s.declined],['flat',flat],['pending',s.pending],['limited',s.limited]].filter(function (item) { return Number(item[1])>0; }).map(function (item) {
          return '<span class="eu-stat eu-'+item[0]+'"><b>'+num(item[1])+'</b> '+labels[item[0]]+'</span>';
        }).join('') + (Number(s.matched)?'<div class="eu-clicks"><b>'+delta(s.delta)+'</b> Google clicks across '+num(s.matched)+' comparable '+(Number(s.matched)===1?'page':'pages')+'</div>':'');
      el('pager').innerHTML = (offset ? '<button class="cp-btn" data-move="-25">‹ Previous</button>' : '') +
        (offset+25<total?'<button class="cp-btn" data-move="25">Next 25 ›</button>':'');
      el('detail').innerHTML = '';
      if (!data.rows.length) {
        el('list').innerHTML = '<div class="cp-intro"><h2>No substantial updates yet</h2><p>Content changes to published articles will appear here automatically. Tracking begins when this version is installed.</p></div>';
        return;
      }
      el('list').innerHTML = '<div class="eu-row eu-head"><span>Article</span><span>Last edit</span><span>Before</span><span>After</span><span>Score Δ</span><span>Clicks Δ</span><span>Result</span></div>' +
        data.rows.map(function (r,i) {
          var score = r.prior==null||r.later==null ? null : r.later-r.prior;
          var clicks = r.new_clicks==null||r.old_clicks==null ? null : r.new_clicks-r.old_clicks;
          var status = labels[r.trend];
          return '<button class="eu-row" data-edit="'+i+'"><span title="'+esc(r.path)+'">'+esc(r.path)+'</span><span>'+date(r.day)+'</span><span>'+num(r.prior)+
            '</span><span>'+num(r.later)+'</span><b class="eu-'+r.trend+'">'+delta(score)+'</b><span>'+delta(clicks)+'</span><span class="eu-stat eu-'+r.trend+'">'+status+'</span></button>';
        }).join('');
      el('list').scrollTop=0;
      // Open a measured comparison when the current page has one.
      var first = data.rows.findIndex(function (r) { return r.trend !== 'pending' && r.trend !== 'limited'; });
      select(first >= 0 && first < 9 ? first : 0);
    }).catch(function (e) { el('summary').textContent=e.message; });
  }
  root.classList.add('esq-updates');
  root.innerHTML = '<header class="esq-head">' + (cfg.back ? '<a href="'+esc(cfg.back)+'#tab=all">‹ All URLs</a>' : '') + '<h2>Article updates</h2><span>Last 90 days</span><div id="eu-pager"></div></header>' +
    '<div id="eu-summary">Loading updates…</div><div id="eu-list"></div><section id="eu-detail"></section>' +
    '<footer>28 full days before and after the latest edit. A score change of 5 points counts as improved or declined. Missing data appears as —.</footer>';
  root.addEventListener('click',function (e) {
    var row=e.target.closest('[data-edit]'), move=e.target.closest('[data-move]');
    if (row) select(Number(row.dataset.edit));
    if (move) { offset=Math.max(0,offset+Number(move.dataset.move)); load(); }
  });
  load();
})();
