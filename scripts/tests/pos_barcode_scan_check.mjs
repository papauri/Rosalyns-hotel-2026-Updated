// Headless check of the till barcode scanning (wedge + camera), owner 2026-12-03. Liwonde only. No DB writes:
// barcodes are set in page memory, the assign/lookup server calls are stubbed, the camera decoder is a stub.
// 1. php -S 127.0.0.1:8000 -t . scripts/tests/dev-router.php   2. node scripts/tests/pos_barcode_scan_check.mjs [1400|390]
// Old code (before 2026-12-03) fails 12 of these checks; T14-T17 (gap fixes, same day) fail on 9c368d5. Camera checks depend on timing: run 3 times at each width.
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const W = Number(process.argv[2] || 1400), H = W < 700 ? 844 : 1000;
const port = 9341;
const profile = mkdtempSync(join(tmpdir(), 'cdp-scan-'));
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
  '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', `--window-size=${W},${H}`, 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
let targets;
for (let i = 0; i < 50; i++) { try { targets = await (await fetch(`http://127.0.0.1:${port}/json`)).json(); if (targets.length) break; } catch {} await sleep(200); }
const ws = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
await new Promise(r => ws.addEventListener('open', r));
let id = 0; const pending = new Map(); const logs = [];
ws.addEventListener('message', (ev) => {
  const m = JSON.parse(ev.data);
  if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); return; }
  if (m.method === 'Runtime.consoleAPICalled' && (m.params.type === 'error')) logs.push('[console.error] ' + m.params.args.map(a => a.value ?? a.description ?? '').join(' '));
  if (m.method === 'Runtime.exceptionThrown') logs.push('[exception] ' + (m.params.exceptionDetails.exception?.description || m.params.exceptionDetails.text));
  if (m.method === 'Page.javascriptDialogOpening') { logs.push('[dialog] ' + m.params.message); send('Page.handleJavaScriptDialog', { accept: false }); }
});
function send(method, params = {}) { const i = ++id; ws.send(JSON.stringify({ id: i, method, params })); return new Promise(r => pending.set(i, r)); }
async function ev(expr) { const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true }); return r.result?.result?.value ?? r.result?.exceptionDetails?.exception?.description; }
async function key(k, text) {
  const vk = { Enter: 13 }[k] || (text ? text.toUpperCase().charCodeAt(0) : 0);
  await send('Input.dispatchKeyEvent', { type: 'keyDown', key: k, code: k === 'Enter' ? 'Enter' : '', windowsVirtualKeyCode: vk, text: text ?? (k === 'Enter' ? '\r' : undefined) });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', key: k, windowsVirtualKeyCode: vk });
}
async function burst(code, gap = 8) { for (const ch of code) { await key(ch, ch); await sleep(gap); } await key('Enter'); await sleep(250); }
async function typeSlow(text, gap = 140) { for (const ch of text) { await key(ch, ch); await sleep(gap); } }
let fails = 0;
function check(label, cond, extra = '') { console.log((cond ? 'PASS ' : 'FAIL ') + label + (extra ? '  ' + extra : '')); if (!cond) fails++; }

await send('Runtime.enable'); await send('Page.enable');
await send('Emulation.setDeviceMetricsOverride', { width: W, height: H, deviceScaleFactor: 1, mobile: W < 700 });
await send('Page.addScriptToEvaluateOnNewDocument', { source: `
  try { localStorage.setItem('pos_barcode_scanner_enabled','1'); } catch(e) {}
  window.__fakeCode = null; window.__detectCalls = 0; window.__detectInFlight = 0; window.__detectMaxInFlight = 0;
  window.BarcodeDetector = class { constructor(){} static async getSupportedFormats(){ return ['ean_13']; }
    async detect(){ window.__detectCalls++; window.__detectInFlight++; window.__detectMaxInFlight = Math.max(window.__detectMaxInFlight, window.__detectInFlight);
      await new Promise(r => setTimeout(r, 300)); window.__detectInFlight--; if (window.__fakeAlt) { const a = window.__fakeAlt; return [{ rawValue: a[window.__detectCalls % a.length] }]; }
      if (window.__fakeBoth) return window.__fakeBoth.map(v => ({ rawValue: v }));
      return window.__fakeCode ? [{ rawValue: window.__fakeCode }] : []; } };
  window.__fetchLog = [];
  const _f = window.fetch; window.fetch = function(u, o){ const s = String(u);
    if (s.includes('assign_barcode')) { window.__fetchLog.push('assign'); return Promise.resolve(new Response(JSON.stringify({error:'stubbed save'}), {headers:{'Content-Type':'application/json'}})); }
    if (s.includes('lookup_barcode')) { window.__fetchLog.push('lookup'); const r = new Response(JSON.stringify({found:false}), {headers:{'Content-Type':'application/json'}}); return window.__lookupDelay ? new Promise(ok => setTimeout(() => ok(r), window.__lookupDelay)) : Promise.resolve(r); }
    return _f.apply(this, arguments); };
` });
await send('Page.navigate', { url: 'http://localhost:8000/__devlogin?to=pos.php' });
await sleep(6000);
console.log('URL', await ev('location.href'), 'viewport', W);

// Pick three sellable items in the current mode; give them test barcodes in page memory only.
const pick = await ev(`(() => { const ok = menuList.filter(m => m.is_available && menuItemVisibleInMode(m));
  if (ok.length < 3) return 'only ' + ok.length + ' sellable items';
  ok[0].barcode = 'TESTA1111'; ok[1].barcode = '012345678905'; ok[2].barcode = 'TESTC3333';
  window.__A = ok[0]; window.__B = ok[1]; window.__C = ok[2]; cart.splice(0); renderCart(); renderMenu();
  window.__toasts = []; const t = window.posToast; window.posToast = function(msg){ window.__toasts.push(String(msg)); return t.apply(this, arguments); };
  return [ok[0].name, ok[1].name, ok[2].name].join(' | '); })()`);
console.log('ITEMS', pick);
const qty = (v) => ev(`(cart.find(c => c.id === ${v}.id && c.type === ${v}.type) || {qty:0}).qty`);

// T1: a tile has focus (tapped last); a scan of B must add B once and must not add the focused tile again.
await ev(`(() => { const t = [...document.querySelectorAll('[role=button][tabindex]')].find(x => x.textContent.includes(__A.name)); if (t) t.focus(); return !!t && document.activeElement === t; })()`).then(v => console.log('tile focused', v));
await burst('12345678905'); // UPC-A form of EAN 012345678905
check('T1 scan with a tile focused adds B once', await qty('__B') === 1, 'B=' + await qty('__B'));
check('T1 focused tile A not added by the Enter', await qty('__A') === 0, 'A=' + await qty('__A'));

// T2: the scanner toggle button has focus; the Enter must not press it.
await ev(`(() => { const b = document.getElementById('barcodeToggleBtn'); b.focus(); return document.activeElement === b; })()`).then(v => console.log('toggle focused', v));
await burst('TESTC3333');
check('T2 scanner still on after a scan with its button focused', await ev('barcodeScannerEnabled') === true);
check('T2 C added once', await qty('__C') === 1, 'C=' + await qty('__C'));

// T3: cashier typed "co" in the menu search, then scans: search goes back to "co", item added.
await ev(`(() => { const s = document.getElementById('search'); s.value = ''; s.focus(); return document.activeElement === s; })()`);
await typeSlow('co');
await sleep(400);
await burst('TESTA1111');
check('T3 scan from the search box adds A', await qty('__A') === 1, 'A=' + await qty('__A'));
check('T3 search box put back to "co"', await ev(`document.getElementById('search').value`) === 'co', JSON.stringify(await ev(`document.getElementById('search').value`)));

// T4: a person types "abc" + Enter in search: no scan, text stays.
await ev(`(() => { const s = document.getElementById('search'); s.value = ''; s.focus(); renderMenu(); return true; })()`);
const cartBefore = await ev('JSON.stringify(cart.map(c => [c.id, c.qty]))');
await typeSlow('abc', 130); await key('Enter'); await sleep(300);
check('T4 human typing in search is not a scan', await ev('JSON.stringify(cart.map(c => [c.id, c.qty]))') === cartBefore);
check('T4 search keeps "abc"', await ev(`document.getElementById('search').value`) === 'abc');
await ev(`(() => { const s = document.getElementById('search'); s.value = ''; s.blur(); renderMenu(); return true; })()`);

// T5: Assign Barcode box: a scan of B's code must not add B to the cart; Enter saves (stubbed server).
await ev(`(() => { posShowBarcodeAssignModal(__A); return document.activeElement && document.activeElement.id; })()`).then(v => console.log('assign focus', v));
const bBefore = await qty('__B');
await burst('TESTC3333'); await sleep(300);
check('T5 scan in the Assign box adds nothing to the cart', await qty('__C') === 1 && await qty('__B') === bBefore);
check('T5 Enter in the Assign box saves', (await ev('__fetchLog.join(",")')).includes('assign'), await ev('__fetchLog.join(",")'));
await ev(`(() => { document.querySelectorAll('.pos-modal-overlay').forEach(m => m.remove()); return true; })()`);

// T6: camera. Hold B in view 2.5 s (slow 300 ms decoder): added exactly once, never two decodes at once.
await ev(`(() => { cart.splice(0); renderCart(); renderMenu(); return true; })()`);
await ev('posCamScanOpen().then(() => document.getElementById("posCamScanOverlay").style.display)').then(v => console.log('camera overlay', v));
await ev(`window.__fakeCode = '0012345678905'; true`); // EAN-13 with an extra leading zero, same item
await sleep(2500);
check('T6 held item added once', await qty('__B') === 1, 'B=' + await qty('__B'));
check('T6 decodes never overlap', await ev('__detectMaxInFlight') === 1, 'max in flight ' + await ev('__detectMaxInFlight') + ', calls ' + await ev('__detectCalls'));
// T7: a different item right after: added quickly (< 1.2 s).
await ev(`window.__fakeCode = 'TESTC3333'; true`); await sleep(1200);
check('T7 next item added within 1.2 s', await qty('__C') === 1, 'C=' + await qty('__C'));
// T8: B out of view 1.3 s, then back: second B counted.
await ev(`window.__fakeCode = null; true`); await sleep(2000); // out of view: 3 decodes and 1 s
await ev(`window.__fakeCode = '012345678905'; true`); await sleep(1200);
check('T8 same item again after leaving view: counted', await qty('__B') === 2, 'B=' + await qty('__B'));
// T9: unknown code held 2 s: one server lookup only.
const lookupsBefore = await ev(`__fetchLog.filter(x => x === 'lookup').length`);
await ev(`window.__fakeCode = 'UNKNOWN9999'; true`); await sleep(2000);
const lookups = (await ev(`__fetchLog.filter(x => x === 'lookup').length`)) - lookupsBefore;
check('T9 unknown code held 2 s looked up once', lookups === 1, 'lookups ' + lookups);
// T10: feed cards: one card for B (both label forms) with the item name; unknown card warns; 86'd card warns.
await ev(`window.__fakeCode = null; __A.is_available = false; true`); await sleep(1200);
await ev(`window.__fakeCode = 'TESTA1111'; true`); await sleep(1200);
await ev(`window.__fakeCode = null; true`); await sleep(400);
const feed = await ev(`[...document.querySelectorAll('#posCamFeed .pos-cam-feed-item')].map(e => (e.classList.contains('is-unknown') ? 'WARN:' : 'OK:') + e.querySelector('.fi-name').textContent + ' / ' + (e.querySelector('.fi-qty-label') || {}).textContent)`);
console.log('FEED', JSON.stringify(feed));
check('T10 one card for B, ticked, qty 2', feed.filter(f => f.includes(pick.split(' | ')[1])).length === 1 && feed.some(f => f.startsWith('OK:' + pick.split(' | ')[1]) && f.includes('2 ×')));
check('T10 unknown card warns', feed.some(f => f.startsWith('WARN:UNKNOWN9999')));
check('T10 86 card warns, A not added', feed.some(f => f.startsWith('WARN:' + pick.split(' | ')[0]) && f.includes("86'd")) && await qty('__A') === 0);
// T11: × on B's card removes B's line.
await ev(`(() => { const c = [...document.querySelectorAll('#posCamFeed .pos-cam-feed-item')].find(e => !e.classList.contains('is-unknown') && e.textContent.includes(__B.name)); c.querySelector('.fi-rm').click(); return true; })()`);
check('T11 × on the card removes B', await qty('__B') === 0);
// T12: mini cart + at the stock limit uses the new wording (forced snapshot 0 for C).
await ev(`(() => { stockSnapshot[__C.type + ':' + __C.id] = 1; const i = cart.findIndex(c => c.id === __C.id && c.type === __C.type); __toasts.length = 0; posCamBump(i, 1); return true; })()`);
const toasts = await ev('__toasts.join(" || ")');
check('T12 + at the stock limit says ask a manager', toasts.includes('no stock on record: ask a manager') && !toasts.includes('None on record'), toasts);
// T14: one label read in its UPC-A / EAN-13 forms on different frames, held 3 s: B added once.
await ev(`(() => { cart.splice(0); renderCart(); return true; })()`); await sleep(1200);
await ev(`window.__fakeAlt = ['12345678905', '012345678905', '0012345678905']; true`); await sleep(3000);
check('T14 one label read in two forms, held: added once', await qty('__B') === 1, 'B=' + await qty('__B'));
await ev(`window.__fakeAlt = null; true`); await sleep(2000); // out of view: 3 decodes and 1 s
// T15: a package with two codes in view (decoder switches between them), held 3 s: each added once.
await ev(`(() => { cart.splice(0); renderCart(); return true; })()`);
await ev(`window.__fakeAlt = ['TESTC3333', '012345678905']; true`); await sleep(3000);
check('T15 two codes in view, held: each added once', await qty('__B') === 1 && await qty('__C') === 1, 'B=' + await qty('__B') + ' C=' + await qty('__C'));
await ev(`window.__fakeAlt = null; true`); await sleep(2000); // out of view: 3 decodes and 1 s
// T15b: two codes returned in one frame: both taken, once each.
await ev(`(() => { cart.splice(0); renderCart(); return true; })()`);
await ev(`window.__fakeBoth = ['TESTC3333', '012345678905']; true`); await sleep(3000);
check('T15b two codes in one frame, held: each added once', await qty('__B') === 1 && await qty('__C') === 1, 'B=' + await qty('__B') + ' C=' + await qty('__C'));
await ev(`window.__fakeBoth = null; true`); await sleep(2000); // out of view: 3 decodes and 1 s
// T15c: B held next to an unknown label whose server lookup takes 1.5 s: B still added once.
await ev(`(() => { cart.splice(0); renderCart(); window.__lookupDelay = 1500; return true; })()`);
await ev(`window.__fakeBoth = ['012345678905', 'UNKNOWN7777']; true`); await sleep(4000);
check('T15c held item next to a slow lookup: added once', await qty('__B') === 1, 'B=' + await qty('__B'));
await ev(`window.__fakeBoth = null; window.__lookupDelay = 0; true`); await sleep(300);await ev('posCamScanClose(); true'); await sleep(300);
const callsAfterClose = await ev('__detectCalls'); await sleep(800);
check('T13 no decodes after close', await ev('__detectCalls') === callsAfterClose);
// T16: Keep open unticked: scan, close, reopen within 3 s: the new session stays open.
await ev(`(() => { cart.splice(0); renderCart(); return true; })()`);
await ev('posCamScanOpen().then(() => { document.getElementById("posCamKeepOpen").checked = false; return true; })');
await ev(`window.__fakeCode = 'TESTC3333'; true`); await sleep(900);
await ev(`window.__fakeCode = null; posCamScanClose(); true`); await sleep(300);
await ev('posCamScanOpen().then(() => true)'); await sleep(3500);
check('T16 reopened camera not closed by the earlier scan', await ev('document.getElementById("posCamScanOverlay").style.display') === 'flex', await ev('document.getElementById("posCamScanOverlay").style.display'));
await ev('posCamScanClose(); true'); await sleep(300);
// T16b: Keep open unticked, scan, then tick Keep open within the 3 s: camera stays open.
await ev('posCamScanOpen().then(() => { document.getElementById("posCamKeepOpen").checked = false; return true; })');
await ev(`window.__fakeCode = 'TESTA1111'; true`); await sleep(900);
await ev(`window.__fakeCode = null; document.getElementById("posCamKeepOpen").checked = true; true`); await sleep(3500);
check('T16b ticking Keep open after a scan keeps the camera open', await ev('document.getElementById("posCamScanOverlay").style.display') === 'flex');
await ev('document.getElementById("posCamKeepOpen").checked = true; posCamScanClose(); true'); await sleep(300);

// T17: a quick typist rolls "tea" (8 ms gaps) + quick Enter in the search box: not a scan, text stays.
await ev(`(() => { __B.barcode = 'TEA'; cart.splice(0); renderCart(); const s = document.getElementById('search'); s.value = ''; s.focus(); return true; })()`);
await burst('tea');
check('T17 fast short typing in search is not a scan', await qty('__B') === 0 && await ev(`document.getElementById('search').value`) === 'tea', 'B=' + await qty('__B') + ' search=' + JSON.stringify(await ev(`document.getElementById('search').value`)));

if (logs.length) console.log(logs.join('\n'));
check('no console errors / exceptions', !logs.some(l => l.startsWith('[exception]') || l.startsWith('[console.error]')));
console.log(fails ? `${fails} FAILED` : 'ALL PASSED');
ws.close(); chrome.kill(); process.exit(fails ? 1 : 0);
