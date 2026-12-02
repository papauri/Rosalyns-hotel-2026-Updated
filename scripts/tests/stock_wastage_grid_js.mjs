// Drives the REAL admin/js/stock-wastage-grid.js (no browser) for scripts/tests/stock_wastage_grid.php.
// Usage: node scripts/tests/stock_wastage_grid_js.mjs <page.html> <changes.json>
// Reads #wsGridData from the rendered Wastage page, boots the grid file with a stand-in grid that reports the given
// changes and a stand-in form (the page's own "Add row" fields), presses "Save wastage", confirms the review list and
// prints what the form would post: {"review":[...],"blockedFirst":bool,"sent":bool,"post":{ingredient_id,quantity,reason}},
// plus the estimated cost added under each review line and the total (estimates, totals) and the pure estimate (pure).
// Also checks: Grid -> List writes the same lines into the typed rows; List -> Grid takes them back unchanged.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const html = readFileSync(process.argv[2], 'utf8');
const changes = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const m = /<script type="application\/json" id="wsGridData">([\s\S]*?)<\/script>/.exec(html);
if (!m) { console.log(JSON.stringify({ error: 'no wsGridData' })); process.exit(0); }
const data = JSON.parse(m[1]);
const ingIds = new Set(data.rows.map((r) => String(r.id)));

// A field that keeps only values it offers (a <select>) or anything (an <input>).
const field = (name, allowed) => {
    let v = '';
    return { name, get value() { return v; }, set value(x) { x = String(x); if (!allowed || allowed(x)) v = x; } };
};
const rowsEl = {
    children: [],
    get firstChild() { return this.children[0] || null; },
    get lastElementChild() { return this.children[this.children.length - 1] || null; },
    removeChild(c) { this.children.splice(this.children.indexOf(c), 1); },
    querySelectorAll(sel) { return sel === '.form-row' ? this.children.slice() : []; }
};
function addRow() {
    const f = {
        'select[name="ingredient_id[]"]': field('ingredient_id[]', (x) => x === '' || ingIds.has(x)),
        'input[name="quantity[]"]': field('quantity[]'),
        'select[name="reason[]"]': field('reason[]', (x) => data.reasons.includes(x))
    };
    f['select[name="reason[]"]'].value = data.reasons[0];
    rowsEl.children.push({ querySelector: (s) => f[s] || null, f });
}
const posted = () => {
    const out = { ingredient_id: [], quantity: [], reason: [] };
    rowsEl.children.forEach((r) => {
        out.ingredient_id.push(r.f['select[name="ingredient_id[]"]'].value);
        out.quantity.push(r.f['input[name="quantity[]"]'].value);
        out.reason.push(r.f['select[name="reason[]"]'].value);
    });
    return out;
};

const stub = (extra) => Object.assign({ hidden: true, isConnected: true, textContent: '', appendChild() {}, setAttribute() {}, removeAttribute() {} }, extra || {});
const clicks = [];
let invalid = false, reported = 0;
const form = stub({ addEventListener: (t, f) => { if (t === 'click') clicks.push(f); }, removeEventListener() {},
    checkValidity: () => !invalid, reportValidity: () => { reported++; return !invalid; } });
const els = { wsGridHost: stub(), wsViewBar: stub(), wsGridNote: stub(), wastageForm: form, rows: rowsEl, wsGridData: stub({ textContent: m[1] }),
    'wastage-recorded-date': stub({ value: '2026-11-28' }) };
// The engine's pure logic (phpRound), loaded as the page loads it.
const engine = (() => { const sb = { module: { exports: {} } }; vm.runInNewContext(readFileSync(join(root, 'admin/js/sheet-grid.js'), 'utf8'), sb); return sb.module.exports; })();
const shown = []; // switches made with show(): for now only, never stored
let current = changes.slice();
const grid = { toolbar: stub(), getChanges: () => current.slice(), commit: () => true, clearChanges() { current = []; }, destroy() {},
    setRows(rows) { grid.lastRows = rows; } };
let sw = null;
const reviews = [];
const reviewDom = { items: [], after: [], swap: false };
const timers = [];
const window = {
    RhSheetGrid: { create: (h, o) => { grid.lastRows = o.rows; return grid; }, logic: engine,
        viewSwitch: (k, cb) => { sw = cb; return { el: stub({ querySelector: () => null }), destroy() {},
            show: (v) => { shown.push(v); if (v === 'list') cb.onList(); else if (v === 'grid') cb.onGrid(); } }; } },
    RhSheetReview: { open: (o) => {
        reviews.push(o);
        // The review list's shape as the shared list draws it: one item per change, then the list's parent.
        // swap: the names come in the reverse order, so no line may get an estimate (they are matched by item).
        const names = (o.changes || []).map((c) => c.item);
        if (reviewDom.swap) names.reverse();
        reviewDom.items = names.map((nm) => ({ added: [], appendChild(n) { this.added.push(n); },
            querySelector: (s) => (s === '.rh-review__name' ? { textContent: nm } : null) }));
        reviewDom.after = [];
        const ul = { nextSibling: null, parentNode: { insertBefore(n) { reviewDom.after.push(n); } } };
        return { el: { querySelectorAll: (s) => (s === '.rh-review__item' ? reviewDom.items : []), querySelector: (s) => (s === '.rh-review__list' ? ul : null) } };
    } },
    addRow,
    addEventListener() {},
    console
};
const document = {
    readyState: 'complete',
    getElementById: (id) => els[id] || null,
    addEventListener() {}, removeEventListener() {},
    createElement: () => stub()
};
vm.runInNewContext(readFileSync(join(root, 'admin/js/stock-wastage-grid.js'), 'utf8'), { window, document, console, JSON, Number, Object, String, Math, isFinite, Array,
    setTimeout: (f) => timers.push(f), Error });
addRow(); // the page starts with one empty row
sw.onGrid();

let sent = false;
const btn = { isConnected: true, closest: (s) => (s === '#wastageSaveBtn' ? btn : null) };
const press = () => {
    const ev = { target: btn, prevented: false, preventDefault() { this.prevented = true; }, stopPropagation() {} };
    clicks.forEach((f) => f(ev));
    return ev;
};
btn.click = () => { if (!press().prevented) sent = true; };
const first = press();
const review = reviews.length ? reviews[0].changes : [];
if (reviews.length) reviews[0].onConfirm();
while (timers.length) timers.shift()();
const post = posted();

// Grid -> List writes the lines as typed rows; List -> Grid takes them back (no change marks, same amounts).
const sentAgain = sent;
current = changes.slice();
sw.onList();
const listRows = posted();
sw.onGrid();
const back = {};
(grid.lastRows || []).forEach((r) => { if (r.cells.q !== null) back[r.id] = { q: r.cells.q, reason: r.cells.reason }; });

const estimates = reviewDom.items.map((it) => it.added.map((n) => n.className + ':' + n.textContent).join('|'));
const totals = reviewDom.after.map((n) => n.className + ':' + n.textContent);
// Second open with the review list's names in another order: nothing is added.
reviewDom.swap = true;
current = changes.slice();
press();
const swapped = { reviews: reviews.length, added: reviewDom.items.reduce((n, it) => n + it.added.length, 0) + reviewDom.after.length };
const pure = window.RhStockWastageGrid._estimate([{ q: '0.333', cpu: 1.005 }, { q: '1', cpu: 0.005 }, { q: '2.5', cpu: 'x' }]);
// argv[4] (optional): [{q, cpu}] half-cent cases; the parent checks them against PHP's round().
const halfCases = process.argv[4] ? JSON.parse(readFileSync(process.argv[4], 'utf8')) : [];
const half = window.RhStockWastageGrid._estimate(halfCases);
const lines = reviews.length ? reviews[0].lines : null;

// A row the browser refuses (hidden behind the grid): no review list, List view shown for now, the browser's message.
const shownBefore = shown.length;
current = changes.slice();
invalid = true;
const nReviews = reviews.length;
press();
const invalidCase = { reviewOpened: reviews.length > nReviews, shown: shown.slice(shownBefore), reported };
invalid = false;

// The same item on two typed lines: List view stays for now (show), never stored.
sw.onList();
while (rowsEl.children.length) rowsEl.children.pop();
const someId = String(data.rows[0].id);
addRow(); rowsEl.children[0].f['select[name="ingredient_id[]"]'].value = someId; rowsEl.children[0].f['input[name="quantity[]"]'].value = '1';
addRow(); rowsEl.children[1].f['select[name="ingredient_id[]"]'].value = someId; rowsEl.children[1].f['input[name="quantity[]"]'].value = '2';
const shownBeforeDup = shown.length;
sw.onGrid();
const dupCase = { shown: shown.slice(shownBeforeDup), note: els.wsGridNote.textContent };
console.log(JSON.stringify({ blockedFirst: first.prevented, review, sent: sentAgain, post, listRows, back, estimates, totals, pure, swapped, half, lines, invalidCase, dupCase }));
