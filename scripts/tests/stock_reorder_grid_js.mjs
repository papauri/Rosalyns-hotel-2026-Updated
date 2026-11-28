// Drives the REAL admin/js/stock-reorder-grid.js (no browser) for scripts/tests/stock_reorder_grid.php.
// Usage: node scripts/tests/stock_reorder_grid_js.mjs <page.html> <changes.json> <supplierId>
// Reads #roGridData from the rendered Reorder page, boots the grid file with a stand-in grid that reports the given
// changes, then fires the supplier form's submit and prints what the form would post: {"chunks":[...],"blocked":bool}.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const html = readFileSync(process.argv[2], 'utf8');
const changes = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const sid = String(process.argv[4]);
const m = /<script type="application\/json" id="roGridData">([\s\S]*?)<\/script>/.exec(html);
if (!m) { console.log(JSON.stringify({ error: 'no roGridData' })); process.exit(0); }

const stub = (extra) => Object.assign({ hidden: true, isConnected: true, textContent: '', appendChild() {}, setAttribute() {}, removeAttribute() {}, closest() { return null; } }, extra || {});
const els = { roGridHost: stub(), roViewBar: stub(), roGroups: stub(), roGridNote: stub(), roGridData: stub({ textContent: m[1] }) };
const listeners = {};
const document = {
    readyState: 'complete',
    getElementById: (id) => els[id] || null,
    addEventListener: (t, f) => { (listeners[t] = listeners[t] || []).push(f); },
    removeEventListener: () => {},
    createElement: () => ({ setAttribute() {} })
};
const grid = { toolbar: stub(), getChanges: () => changes, commit: () => true, destroy() {}, setRows() {} };
const window = {
    RhSheetGrid: {
        create: () => grid,
        viewSwitch: (key, cb) => { cb.onGrid(); return { el: stub(), destroy() {} }; }
    },
    addEventListener() {},
    console
};
vm.runInNewContext(readFileSync(join(root, 'admin/js/stock-reorder-grid.js'), 'utf8'), { window, document, console, JSON, Number, Object, String, Math, isFinite });

// The supplier's form as the page prints it: its own packed lines, then the button.
const own = [...html.matchAll(new RegExp('data-ro-supplier="' + sid + '"[\\s\\S]*?</form>', 'g'))][0];
const existing = own ? [...own[0].matchAll(/name="lines_json\[\]" value="([^"]*)"/g)].map((x) => ({ value: x[1], removed: false, remove() { this.removed = true; } })) : [];
const added = [];
const btn = { type: 'submit' };
const form = {
    getAttribute: (n) => (n === 'data-ro-supplier' ? sid : null),
    hasAttribute: (n) => n === 'data-ro-supplier',
    querySelectorAll: (sel) => (sel.indexOf('lines_json') >= 0 ? existing.filter((e) => !e.removed) : []),
    querySelector: () => btn,
    insertBefore: (h) => { added.push(h); }
};
let blocked = false;
(listeners.submit || []).forEach((f) => f({ target: form, preventDefault() { blocked = true; }, stopImmediatePropagation() {} }));
const left = existing.filter((e) => !e.removed).map((e) => e.value.replace(/&quot;/g, '"'));
console.log(JSON.stringify({ blocked, chunks: left.concat(added.map((h) => h.value)), names: added.map((h) => h.name), rewritten: added.length > 0 }));
