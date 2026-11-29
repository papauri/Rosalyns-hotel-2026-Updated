// Drives the REAL admin/js/stock-recipes-grid.js without a browser, for scripts/tests/stock_recipes_grid.php.
// Usage: node scripts/tests/stock_recipes_grid_js.mjs <page.html> <case.json>
//   case = {changes: [{id, key, old, new}] (what the grid reports), resp: {...} (what the server answers), cells: {...}
//           (a row's cells to work the line cost out for)}
// Prints {rows, lineCost, review, sent, action, csrf, reloaded, note, result, noop}: the grid rows it started from, the
// worked-out line cost, the review list Save showed, what its Save posted, whether the page reloaded, the note shown, what
// the save promise gave, and what Save does when every change was typed back to the saved value.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const html = readFileSync(process.argv[2], 'utf8');
const cs = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const dm = /<script type="application\/json" id="rgGridData">([\s\S]*?)<\/script>/.exec(html);
if (!dm) { console.log(JSON.stringify({ error: 'no rgGridData' })); process.exit(0); }

const attrs = {};
const page = { setAttribute: (k, v) => { attrs[k] = v; }, removeAttribute: (k) => { delete attrs[k]; } };
const stub = (more) => Object.assign({ hidden: true, isConnected: true, textContent: '', appendChild() {}, setAttribute() {}, removeAttribute() {} }, more || {});
const els = { rgGridHost: stub({ closest: (s) => (s === '.stock-recipes-page' ? page : null) }), rgViewBar: stub(), rgGridNote: stub(), rgGridData: stub({ textContent: dm[1] }) };
let opts = null;
let sw = null;
const reviews = [];
const posts = [];
let reloaded = false;
const grid = { toolbar: stub(), getChanges: () => (cs.changes || []).slice(), destroy() {} };
class FormData { constructor() { this.e = {}; } append(k, v) { this.e[k] = String(v); } }
const window = {
    RhSheetGrid: { wanted: () => true, create: (h, o) => { opts = o; return grid; }, viewSwitch: (k, cb) => { sw = cb; return { el: stub(), destroy() {} }; } },
    RhSheetReview: { open: (o) => reviews.push(o) },
    location: { pathname: '/admin/stock-recipes.php', reload: () => { reloaded = true; } },
    addEventListener() {},
    console
};
const fetch = (url, o) => { posts.push(o.body.e); return Promise.resolve({ json: () => Promise.resolve(cs.resp || { ok: true }) }); };
const document = { readyState: 'complete', getElementById: (id) => els[id] || null, addEventListener() {}, createElement: () => stub() };
const ctx = vm.createContext({ window, document, console, JSON, Number, Object, String, Math, isFinite, Array, Promise, Error, RegExp, FormData, fetch });
vm.runInContext(readFileSync(join(root, 'admin/js/stock-recipes-grid.js'), 'utf8'), ctx);

sw.onGrid();
const rows = {};
(opts.rows || []).forEach((r) => { rows[r.id] = { readOnly: r.readOnly, q: r.cells.q, y: r.cells.y, cpu: r.cells.cpu, sale_cost: r.cells.sale_cost, dish: r.cells.dish }; });
const lineCost = cs.cells ? opts.computed(cs.cells).line_cost : null;
const gridOn = attrs['data-rg-grid'] === '1';

let result = null;
const p = opts.onSave(cs.changes || []);
let review = reviews.length ? reviews[0].changes : [];
if (reviews.length) {
    try { await reviews[0].onConfirm(); } catch (e) { result = 'threw: ' + e.message; }
}
if (result === null) result = await Promise.race([p, Promise.resolve('pending')]);
const sent = posts.length ? JSON.parse(posts[0].rows_json) : null;

// Every change typed back to the saved value: nothing to review, nothing sent.
const before = reviews.length;
const noopRes = await opts.onSave((cs.changes || []).map((c) => ({ id: c.id, key: c.key, old: c.old, new: c.old })));
const noop = { result: noopRes, reviewed: reviews.length > before, posts: posts.length };

console.log(JSON.stringify({ rows, lineCost, gridOn, review, sent, action: posts.length ? posts[0].action : null, csrf: posts.length ? posts[0].csrf_token : null,
    reloaded, note: els.rgGridNote.textContent, result, noop }));
