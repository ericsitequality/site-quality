// A picture of the URL browser on the local test copy after something was done on it (a menu opened, rows picked),
// at twice the size, for looking closely. Headless Chrome, driven directly; nothing outside this computer is asked.
//   node tests/snap.mjs out.png "<part after #>" "<JavaScript to run on the screen first>" [width] [height]
// ESQ_PORT=8794 points it at the separate copy (.local/load) when that one is being served.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const [out, hash = '', script = '', width = '1455', height = '770'] = process.argv.slice(2);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'esq-snap-'));
const port = 9300 + Math.floor(Math.random() * 500);
const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
  '--headless=new', '--disable-gpu', '--no-first-run', '--hide-scrollbars', '--user-data-dir=' + profile,
  '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--force-device-scale-factor=2',
  '--window-size=' + width + ',' + height, '--remote-debugging-port=' + port, 'about:blank',
], { stdio: 'ignore' });
const wait = (ms) => new Promise((go) => setTimeout(go, ms));
try {
  let target = null;
  for (let i = 0; i < 50 && !target; i++) {
    await wait(200);
    try { target = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find((t) => t.type === 'page'); } catch (e) { /* not up yet */ }
  }
  const ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((go) => ws.addEventListener('open', go));
  let id = 0;
  const waiting = new Map();
  ws.addEventListener('message', (m) => { const a = JSON.parse(m.data); if (waiting.has(a.id)) { waiting.get(a.id)(a); waiting.delete(a.id); } });
  const send = (method, params = {}) => new Promise((go) => { waiting.set(++id, go); ws.send(JSON.stringify({ id, method, params })); });
  await send('Page.enable');
  await send('Page.navigate', { url: 'http://127.0.0.1:' + (process.env.ESQ_PORT || '8793') + '/wp-admin/admin.php?page=erics-site-quality#' + hash });
  await wait(3500);
  if (script) {
    const done = await send('Runtime.evaluate', { expression: '(async () => {' + script + '})()', awaitPromise: true, returnByValue: true });
    if (done.result && done.result.exceptionDetails) console.log('script failed: ' + JSON.stringify(done.result.exceptionDetails.exception));
    else if (done.result && done.result.result && done.result.result.value !== undefined) console.log(String(done.result.result.value));
    await wait(600);
  }
  const shot = await send('Page.captureScreenshot', { format: 'png' });
  fs.writeFileSync(out, Buffer.from(shot.result.data, 'base64'));
  console.log(fs.statSync(out).size + ' ' + out);
  ws.close();
} finally {
  chrome.kill();
  await wait(300);
  fs.rmSync(profile, { recursive: true, force: true });
}
