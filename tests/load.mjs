// Sends made-up visits to a collector at a steady pace, the way a busy site would: each visitor leaves a page
// (one message), and every second one reads on and leaves again (a second message that carries the collector's
// note). Says how many messages were answered, how long the answers took, and how many visitors were told to
// send no more because the site was too busy to count every one.
//   node tests/load.mjs <collector address> <visits a second> <seconds> [pages] [tag]
const [url, perSecond = '100', seconds = '10', pages = '500', tag = 'load'] = process.argv.slice(2);
const origin = new URL(url).origin;
const headers = { 'Content-Type': 'text/plain', Origin: origin, 'User-Agent': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Safari/605.1.15' };
const day = new Date().toISOString().slice(0, 10);
const times = [];
let sent = 0, answered = 0, failed = 0, visits = 0, left = 0, turned = 0, quiet = 0;
async function post(body) {
  const t = performance.now();
  sent++;
  try {
    const r = await fetch(url, { method: 'POST', headers, body: JSON.stringify(body) });
    // WordPress's own entrance hands the note over in quotes.
    const text = (await r.text()).replace(/^"|"$/g, '');
    times.push(performance.now() - t);
    if (r.status === 200 || r.status === 204) answered++; else failed++;
    return text;
  } catch (e) { failed++; return ''; }
}
async function visit(i) {
  const u = '/' + tag + '/' + (i % Number(pages)) + '/';
  let note = await post({ v: 3, p: 0, u, r: i % 3 === 0 ? 1 : 0, d: day, c: [1, 2, 1, 0], o: 0, k: '' });
  visits++;
  if (note === '-') { turned++; return; }
  if (!note) return;
  if (note.endsWith('!')) { quiet++; note = note.slice(0, -1); }
  if (i % 2) return;
  await new Promise((go) => setTimeout(go, 150));
  await post({ v: 3, p: 0, u, r: i % 3 === 0 ? 1 : 0, d: day, c: [1, 3, 1, 0], o: [1, 2, 1, 0], k: note });
  left++;
}
const total = Number(perSecond) * Number(seconds), gap = 1000 / Number(perSecond), started = performance.now(), running = [];
for (let i = 0; i < total; i++) {
  const due = started + i * gap, wait = due - performance.now();
  if (wait > 1) await new Promise((go) => setTimeout(go, wait));
  running.push(visit(i));
}
await Promise.all(running);
times.sort((a, b) => a - b);
const at = (p) => (times[Math.min(times.length - 1, Math.floor(times.length * p))] || 0).toFixed(1);
console.log(`${visits} visits (${sent} messages) in ${((performance.now() - started) / 1000).toFixed(1)} s: ${answered} answered, ${failed} failed; answer times: half under ${at(0.5)} ms, 99 in 100 under ${at(0.99)} ms, slowest ${at(1)} ms`);
console.log(`${turned} visitors were told to send no more, ${quiet} were told not to check in`);
