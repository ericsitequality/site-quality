// Shared by the public measurement script and the private overlay.
window.esqSections = function (doc) {
  var start = doc.getElementById('esq-start'), end = doc.getElementById('esq-end');
  if (!start || !end) return null;
  var nodes = [], labels = [], hash = 2166136261, text, i, j;
  var headings = doc.querySelectorAll('h2,h3');
  for (i = 0; i < headings.length && nodes.length < 20; i++) {
    var h = headings[i];
    if (!(start.compareDocumentPosition(h) & 4) || !(end.compareDocumentPosition(h) & 2) ||
        h.closest('nav,aside,footer,[hidden],[aria-hidden="true"],.wp-block-table-of-contents') || !h.getClientRects().length) continue;
    text = h.textContent.trim().replace(/\s+/g, ' ');
    if (!text) continue;
    nodes.push(h);
    labels.push(text);
    text = h.tagName + '|' + text + '\n';
    for (j = 0; j < text.length; j++) hash = Math.imul(hash ^ text.charCodeAt(j), 16777619);
  }
  return nodes.length ? { start: start, end: end, nodes: nodes, labels: labels, layout: ('00000000' + (hash >>> 0).toString(16)).slice(-8) } : null;
};
