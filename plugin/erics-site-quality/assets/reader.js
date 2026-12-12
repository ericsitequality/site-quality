// Admin only. Draw in a shadow root so theme styles and reader indicators stay separate.
(function () {
  'use strict';
  var cfg = window.__esqReader;
  if (!cfg || !window.esqSections) return;
  var host = document.createElement('div');
  host.style.cssText = 'all:initial;position:fixed;inset:0;z-index:2147483640;pointer-events:none';
  document.body.appendChild(host);
  var root = host.attachShadow({mode:'open'}), article = window.esqSections(document);
  function num(value) { return Number(value).toLocaleString('en-US'); }
  function pct(n,total) { return total ? Math.round(100*n/total)+'%' : '—'; }
  function node(tag, label, cls) {
    var el = document.createElement(tag);
    el.textContent = label;
    if (cls) el.className = cls;
    return el;
  }
  root.innerHTML = '<style>' +
    ':host{font:14px/1.4 system-ui,sans-serif}*{box-sizing:border-box}button{font:inherit;cursor:pointer;border:0;background:transparent;color:inherit}' +
    'aside{position:absolute;right:18px;top:58px;width:min(340px,calc(100vw - 28px));border:1px solid #d8dfec;background:white;border-radius:14px;box-shadow:0 10px 40px #0e24562b;color:#202942;pointer-events:auto;font:14px/1.45 system-ui,sans-serif;overflow:hidden}' +
    'header{display:flex;align-items:center;padding:12px 14px 12px 18px;background:#29356e;color:white;gap:8px;font-size:16px;font-weight:650}' +
    'header strong{margin-right:auto}header button{border-radius:5px;color:white;font-size:19px;line-height:26px;width:28px}header button:hover{background:#ffffff26}' +
    'main{max-height:calc(100vh - 144px);overflow:auto;overscroll-behavior:contain}p{margin:14px 18px}small,footer{color:#62708a;font-size:12px}small{display:block;margin-top:2px}footer{padding:12px 18px}' +
    '.row{display:grid;width:100%;grid-template-columns:1fr 54px;gap:4px 10px;align-items:center;padding:10px 18px;text-align:left;border-bottom:1px solid #edf1f7;overflow-wrap:anywhere}.row b{text-align:right;color:var(--tone)}.row:hover{background:#edf3ff}' +
    '.track{background:#eff2f8;height:4px;border-radius:4px;overflow:hidden;grid-column:1/-1}.track i{display:block;background:var(--tone);height:100%}' +
    '.loss{background:#fff0ef;color:#962e36;padding:12px 16px;margin:0;text-align:left;width:100%;font-size:13px;line-height:1.5}.loss b{display:block;font-size:15px}.loss:hover{background:#ffe4e1}' +
    '.flags{position:absolute;inset:0;overflow:hidden}.badge{position:absolute;color:white;background:var(--tone);border-radius:7px;padding:4px 7px;font:600 12px/1.4 system-ui;box-shadow:0 1px 4px #0002}' +
    '.band{position:absolute;background:#e45c5112;border-left:3px solid #d4514a}.fold main{display:none}.fold{width:210px} @media(max-width:760px){aside{top:auto;bottom:12px;right:12px}main{max-height:42vh}}' +
    '</style><div class="flags"></div><aside><header><strong>Reader X-Ray</strong><button aria-label="Minimize">−</button><button aria-label="Close">×</button></header><main><p>Loading reader activity…</p></main></aside>';
  var pane = root.querySelector('aside'), flags = root.querySelector('.flags'), main = root.querySelector('main');
  var controls = root.querySelectorAll('header button'), frame = 0;
  controls[0].onclick = function () {
    var folded = pane.classList.toggle('fold');
    controls[0].textContent = folded ? '+' : '−';
    controls[0].setAttribute('aria-label', folded ? 'Expand' : 'Minimize');
  };
  controls[1].onclick = function () {
    window.removeEventListener('scroll', schedule);
    window.removeEventListener('resize', schedule);
    host.remove();
    if (!cfg.demo) {
      var url = new URL(location.href);
      url.searchParams.delete('esq_readers');
      history.replaceState(null,'',url.href);
    }
  };
  if (!article) {
    main.firstChild.textContent = 'No article sections found. This view needs H2 or H3 headings inside the article.';
    return;
  }
  var marks = [], biggest = -1, band;
  function position() {
    frame = 0;
    marks.forEach(function (badge,i) {
      var r = article.nodes[i].getBoundingClientRect();
      badge.style.top = (r.left > 72 ? r.top : r.top-25)+'px';
      badge.style.left = Math.max(4,r.left-64)+'px';
      if (i === biggest) {
        var end = article.nodes[i+1].getBoundingClientRect().top;
        band.style.cssText = 'left:'+Math.max(0,r.left-12)+'px;top:'+r.top+'px;width:'+(r.width+20)+'px;height:'+Math.max(0,end-r.top)+'px';
      }
    });
  }
  function schedule() { if (!frame && host.isConnected) frame = requestAnimationFrame(position); }
  function jump(i) {
    return function () {
      if (innerWidth<761 && !pane.classList.contains('fold')) controls[0].click();
      var top = (i<0 ? article.start : article.nodes[i]).getBoundingClientRect().top;
      window.scrollBy({top:top-110,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
    };
  }
  function render(data) {
    if (data.error) throw new Error(data.error);
    if (!data.views) {
      main.firstChild.textContent = 'No reader data yet for these headings. New visits appear after the updated page is served. A heading change can take until the next UTC day.';
      return;
    }
    main.innerHTML = '';
    var sampled = data.samples !== data.views;
    var intro = node('p', num(data.views)+(sampled?' estimated visits':' visits'));
    intro.appendChild(node('small', 'Last 28 days · '+(sampled?num(data.samples)+' samples':'Current headings')));
    main.appendChild(intro);
    var loss = 0;
    article.nodes.forEach(function (h,i) {
      var pair = data.sections[i], remaining = pair[0], lost = remaining - pair[1];
      if (i+1<article.nodes.length && remaining*data.samples/data.views>=20 && lost>loss) {
        biggest=i;
        loss=lost;
      }
    });
    if (biggest>=0) {
      band = node('div','','band');
      flags.appendChild(band);
    }
    function row(i,label,number) {
      var portion = Math.min(1,number/data.views), color = portion>=0.8?'#107656':portion>=0.5?'#9b650e':'#b84042';
      var button = node('button','','row');
      button.style.setProperty('--tone',color);
      button.appendChild(node('span',label));
      button.appendChild(node('b',pct(number,data.views)));
      var track = node('div','','track'), fill = node('i','');
      fill.style.width = 100*portion+'%';
      track.appendChild(fill);
      button.appendChild(track);
      button.title = num(number)+' visits';
      button.onclick = jump(i);
      main.appendChild(button);
      if (i<0) return;
      var badge = node('div',pct(number,data.views),'badge');
      badge.style.setProperty('--tone',color);
      flags.appendChild(badge);
      marks.push(badge);
      if (i === biggest) {
        var alert = node('button','','loss');
        alert.appendChild(node('b',pct(loss,number)+' didn’t reach the next section'));
        alert.appendChild(node('span',num(number)+' reached this section. '+num(number-loss)+' continued to “'+article.labels[i+1]+'”.'));
        alert.onclick = jump(i);
        main.appendChild(alert);
      }
    }
    row(-1,'Article opened',data.views);
    article.labels.forEach(function (label,i) { row(i,label,data.sections[i][0]); });
    main.appendChild(node('footer','Measured section exposure, including jumps. The largest loss by visit count is highlighted after about 20 samples.' +
      (article.nodes.length===20?' Showing the first 20 headings.':'')));
    window.addEventListener('scroll',schedule,{passive:true});
    window.addEventListener('resize',schedule);
    position();
  }
  var request = cfg.demo ? Promise.resolve(cfg.demo) : fetch(cfg.ajax,{method:'POST',body:new URLSearchParams({
    action:'erics_site_quality',nonce:cfg.nonce,do:'readers',pid:cfg.pid,layout:article.layout
  })}).then(function (r) { if (!r.ok) throw new Error('Reload this article while signed in as an administrator.'); return r.json(); });
  request.then(function (data) { if (host.isConnected) render(data); }).catch(function (e) { main.textContent=e.message; });
})();
