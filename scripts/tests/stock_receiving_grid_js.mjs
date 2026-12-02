// Drives the REAL admin/js/po-receive-grid.js and the page's REAL rcPackLines() (taken from the rendered page) without
// a browser, for scripts/tests/stock_receiving_grid.php.
// Usage: node scripts/tests/stock_receiving_grid_js.mjs <page.html> <case.json>
//   case = {changes: [{id, key, new}] (what the grid reports), direct: {lineId: {q, qi, c, ci, e, n}} (the same values typed
//           straight into the List view inputs), mode: 'grid' | 'list', wanted: bool (false = a phone)}
// Prints {rows, blockedFirst, review, sent, gridPost, directPost, listDom, back, note}: what the grid started from, whether
// "Receive stock" waited for the review list, the list, whether its Save sent the form, the lines_json the form would
// send from the grid and from inputs typed directly, the inputs after Grid -> List, and the grid rows after List -> Grid.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const html = readFileSync(process.argv[2], 'utf8');
const cs = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const dm = /<script type="application\/json" id="rcGridData">([\s\S]*?)<\/script>/.exec(html);
if (!dm) { console.log(JSON.stringify({ error: 'no rcGridData' })); process.exit(0); }
// case.patch = {lineId: {unit_cost, pack}}: change a line's printed facts (odd pack sizes and prices for the rounding check).
let gridData = dm[1];
if (cs.patch) {
    const d = JSON.parse(gridData);
    (d.rows || []).forEach((r) => { Object.assign(r, cs.patch[String(r.id)] || {}); });
    gridData = JSON.stringify(d);
}
// The engine's pure logic (phpRound), loaded as the page loads it.
const engine = (() => { const sb = { module: { exports: {} } }; vm.runInNewContext(readFileSync(join(root, 'admin/js/sheet-grid.js'), 'utf8'), sb); return sb.module.exports; })();

// The page's own rcPackLines(form), cut out of the rendered page by brace matching.
const at = html.indexOf('function rcPackLines(form)');
if (at < 0) { console.log(JSON.stringify({ error: 'no rcPackLines' })); process.exit(0); }
let depth = 0, end = -1;
for (let i = html.indexOf('{', at); i < html.length; i++) {
    if (html[i] === '{') depth++;
    else if (html[i] === '}') { depth--; if (depth === 0) { end = i + 1; break; } }
}
const packSrc = html.slice(at, end);

// The receive inputs of each order line as rendered: {id: {receive_qty, receive_qty_in, receive_cost, receive_cost_in}}.
function renderedLines() {
    const out = {};
    const re = /<input type="hidden" name="line_id\[\]" value="(\d+)">/g;
    const marks = [];
    let m;
    while ((m = re.exec(html))) marks.push([m[1], m.index]);
    marks.forEach(([id, pos], k) => {
        const seg = html.slice(pos, k + 1 < marks.length ? marks[k + 1][1] : html.indexOf('</tbody>', pos));
        const val = (n) => { const x = new RegExp('<input[^>]*name="' + n + '\\[\\]"[^>]*?value="([^"]*)"').exec(seg); return x ? x[1] : ''; };
        const sel = (n) => {
            const s = new RegExp('<select name="' + n + '\\[\\]"[\\s\\S]*?</select>').exec(seg);
            if (!s) return val(n);
            const o = /<option value="([^"]*)" selected>/.exec(s[0]);
            return o ? o[1] : '';
        };
        out[id] = { receive_qty: val('receive_qty'), receive_qty_in: sel('receive_qty_in'), receive_cost: val('receive_cost'),
            receive_cost_in: sel('receive_cost_in'), expiry_date: '', over_note: '' };
    });
    return out;
}

const timers = [];
let extra = [];
const mkEl = (name, value) => {
    const attrs = {};
    const e = { name, value: String(value), disabled: false, type: 'text',
        getAttribute: (k) => (k in attrs ? attrs[k] : null), setAttribute: (k, v) => { attrs[k] = String(v); },
        remove() { extra = extra.filter((x) => x !== e); } };
    return e;
};
function buildForm() {
    const lines = renderedLines();
    const idEls = [], all = [];
    Object.keys(lines).forEach((id) => {
        const fields = {};
        Object.keys(lines[id]).forEach((n) => { fields[n + '[]'] = mkEl(n + '[]', lines[id][n]); all.push(fields[n + '[]']); });
        const tr = { fields, querySelector: (s) => { const x = /\[name="([^"]+)"\]/.exec(s); return x ? fields[x[1]] || null : null; } };
        const idEl = mkEl('line_id[]', id);
        idEl.closest = (s) => (s === 'tr' ? tr : null);
        idEls.push(idEl);
        all.push(idEl);
    });
    const clicks = [];
    const attrs = {};
    const form = {
        lines, idEls, posts: [],
        querySelector: (s) => { const x = /input\[name="line_id\[\]"\]\[value="(\d+)"\]/.exec(s); return x ? idEls.find((e) => e.value === x[1]) || null : null; },
        querySelectorAll: (s) => {
            if (s === 'input[data-rc-packed]') return extra.slice();
            if (s === '[name$="[]"]') return idEls.concat(all.filter((e) => e.name !== 'line_id[]'));
            if (s === 'input[name="line_id[]"]') return idEls.slice();
            return [];
        },
        appendChild: (h) => { extra.push(h); },
        addEventListener: (t, f) => { if (t === 'click') clicks.push(f); },
        removeEventListener() {},
        setAttribute: (k, v) => { attrs[k] = v; }, removeAttribute: (k) => { delete attrs[k]; }, attrs,
        checkValidity: () => !cs.invalid, reportValidity: () => { reported++; return !cs.invalid; },
        clicks,
        field: (id, n) => idEls.find((e) => e.value === String(id)).closest('tr').fields[n + '[]']
    };
    form.requestSubmit = () => { ctx.rcPackLines(form); form.posts.push(extra.map((h) => h.value)); };
    return form;
}
const stub = (more) => Object.assign({ hidden: true, isConnected: true, textContent: '', appendChild() {}, setAttribute() {}, removeAttribute() {} }, more || {});

let form = buildForm();
const els = { rcGridHost: stub(), rcViewBar: stub(), rcGridNote: stub(), receiveForm: form, rcGridData: stub({ textContent: gridData }) };
let current = (cs.changes || []).slice();
const grid = { toolbar: stub(), getChanges: () => current.slice(), commit: () => true, clearChanges() { current = []; }, destroy() {},
    setRows(rows) { grid.lastRows = rows; } };
let sw = null;
const reviews = [];
const shown = []; // switches made with show(): for now only, never stored
let reported = 0;
const window = {
    RhSheetGrid: { wanted: () => cs.wanted !== false, create: (h, o) => { grid.lastRows = o.rows; return grid; }, logic: engine,
        viewSwitch: (k, cb) => { sw = cb; return { el: stub({ querySelector: () => null }), destroy() {},
            show: (v) => { shown.push(v); if (v === 'list') cb.onList(); else if (v === 'grid') cb.onGrid(); } }; } },
    RhSheetReview: { open: (o) => reviews.push(o) },
    addEventListener() {},
    console
};
const document = {
    readyState: 'complete',
    getElementById: (id) => els[id] || null,
    addEventListener() {}, removeEventListener() {},
    createElement: () => mkEl('', '')
};
const ctx = vm.createContext({ window, document, console, JSON, Number, Object, String, Math, isFinite, Array, Date, RegExp, Error, parseInt, parseFloat,
    setTimeout: (f) => { timers.push(f); } });
vm.runInContext(packSrc + '\nthis.rcPackLines = rcPackLines;', ctx);
vm.runInContext(readFileSync(join(root, 'admin/js/po-receive-grid.js'), 'utf8'), ctx);
const drain = () => { let n = 0; while (timers.length && n++ < 50) timers.shift()(); };
const typeDirect = (f) => {
    Object.keys(cs.direct || {}).forEach((id) => {
        const d = cs.direct[id];
        const map = { q: 'receive_qty', qi: 'receive_qty_in', c: 'receive_cost', ci: 'receive_cost_in', e: 'expiry_date', n: 'over_note' };
        Object.keys(d).forEach((k) => { f.field(id, map[k]).value = String(d[k]); });
    });
};

if (cs.mode === 'list') { sw.onList(); typeDirect(form); } else { sw.onGrid(); }
const rows = {};
(grid.lastRows || []).forEach((r) => { rows[r.id] = { q: r.cells.q, q_in: r.cells.q_in, c: r.cells.c, c_in: r.cells.c_in, order_price: r.cells.order_price }; });

let sent = false;
const btn = { isConnected: true, closest: (s) => (s === '#rcReceiveBtn' ? btn : null) };
btn.click = () => { const ev = press(); if (!ev.prevented) sent = true; };
function press() {
    const ev = { target: btn, prevented: false, preventDefault() { this.prevented = true; }, stopPropagation() {} };
    form.clicks.forEach((f) => f(ev));
    return ev;
}
const first = press();
const review = reviews.length ? reviews[0].changes : [];
if (reviews.length) reviews[0].onConfirm();
drain();
if (form.posts.length) sent = true;
const gridPost = form.posts.length ? JSON.parse(form.posts[0][0] || '[]') : null;
const note = els.rcGridNote.textContent;

// The same values typed straight into a fresh form: what the page sends without the grid.
const direct = buildForm();
typeDirect(direct);
extra = [];
ctx.rcPackLines(direct);
const directPost = extra.length ? JSON.parse(extra[0].value) : null;
drain();

// Grid -> List writes the values into the inputs; List -> Grid takes them back.
let listDom = null, back = null;
if (cs.mode !== 'list') {
    current = (cs.changes || []).slice();
    sw.onList();
    listDom = {};
    form.idEls.forEach((e) => {
        const f = e.closest('tr').fields;
        listDom[e.value] = { q: f['receive_qty[]'].value, c: f['receive_cost[]'].value, e: f['expiry_date[]'].value, n: f['over_note[]'].value };
    });
    sw.onGrid();
    back = {};
    (grid.lastRows || []).forEach((r) => { back[r.id] = { q: r.cells.q, c: r.cells.c, e: r.cells.e, n: r.cells.n }; });
}

console.log(JSON.stringify({ rows, blockedFirst: first.prevented, review, sent, gridPost, directPost, listDom, back, note, shown, reported }));
