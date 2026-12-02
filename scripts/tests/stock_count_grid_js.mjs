// Unit costs changed in the Stock Count grid always pass the review list before the form is sent (SHEET_VIEW_PLAN S2,
// review fix): drives the REAL admin/js/stock-count-grid.js with a stand-in page, grid and review list (no browser,
// no database). Usage: node scripts/tests/stock_count_grid_js.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'admin/js/stock-count-grid.js'), 'utf8');
let pass = 0, fail = 0;
const check = (c, l, d) => { if (c) { pass++; console.log('PASS ' + l); } else { fail++; console.log('FAIL ' + l + (d ? ': ' + d : '')); } };

function page() {
    const input = (v) => ({ value: v, defaultValue: v, dispatchEvent() {} });
    const lines = {
        1: { actual: input(''), cost: input('50.0000'), reason: input(''), notes: input('') },
        2: { actual: input(''), cost: input('8.0000'), reason: input(''), notes: input('') }
    };
    const form = {
        querySelector(sel) {
            const m = /^\[name="line\[(\d+)\]\[(\w+)\]"\]$/.exec(sel);
            if (m) return (lines[m[1]] || {})[m[2]] || null;
            return sel === '.sc-actionbar' ? action : null;
        },
        setAttribute() {}, removeAttribute() {}
    };
    const listeners = [];
    const action = { addEventListener(t, f) { if (t === 'click') listeners.push(f); }, removeEventListener() {} };
    const data = { opening: true, readOnly: false, blind: true, currency: 'MWK', reasons: [],
        rows: [{ id: 1, name: 'Flour', category: 'Dry', unit: 'kg', cost: 50 }, { id: 2, name: 'Salt', category: 'Dry', unit: 'kg', cost: 8 },
            { id: 3, name: 'Gin', category: 'Spirits', unit: 'bottle', cost: 900, m: { big: 'bottles', small: 'shots', n: 25, side: 'big', measure_big_name: 'bottle', measure_small_name: 'shot' } },
            { id: 4, name: 'Wine', category: 'Wine', unit: 'litre', cost: 50, m: { big: 'cases', small: 'glasses', n: 12, side: 'small', measure_big_name: 'case', measure_small_name: 'glass' } }] };
    const stub = () => ({ hidden: true, isConnected: true, textContent: '', appendChild() {}, setAttribute() {} });
    const els = { scGridHost: stub(), scViewBar: stub(), countForm: form, scGridData: { textContent: JSON.stringify(data) } };
    let changes = [];
    const grid = { toolbar: stub(), commit: () => true, getChanges: () => changes.slice(), clearChanges() { changes = []; }, setRows() {}, destroy() {} };
    const reviews = [];
    const created = { opts: null };
    let sw = null;
    const timers = [];
    const window = {
        RhSheetGrid: { create: (host, o) => { created.opts = o; return grid; }, viewSwitch: (k, cb) => { sw = cb; return { el: stub(), destroy() {} }; } },
        RhSheetReview: { open: (o) => { reviews.push(o); } }
    };
    const document = {
        readyState: 'complete', getElementById: (id) => els[id] || null, querySelector: () => null,
        addEventListener() {}, createElement: () => stub()
    };
    vm.runInNewContext(src, { window, document, console, JSON, Number, Object, String, Math, isFinite, Event: function () {},
        setTimeout: (f) => timers.push(f) });
    const sent = [];
    const btn = { isConnected: true, closest: () => btn };
    btn.click = () => { const ev = click(); if (!ev.prevented) sent.push('save'); };
    function click() {
        const ev = { target: btn, prevented: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() {} };
        listeners.forEach((f) => f(ev));
        return ev;
    }
    return {
        lines, reviews, sent, timers, created,
        grid: () => sw.onGrid(), list: () => sw.onList(),
        set: (c) => { changes = c; },
        save: () => { const ev = click(); if (!ev.prevented) sent.push('save'); return ev; },
        runTimers: () => { while (timers.length) timers.shift()(); }
    };
}

// 1. Cost pasted in the grid, then List view, then Save readings: the review list, and Cancel sends nothing.
let p = page();
p.grid();
p.set([{ id: 1, key: 'cost', item: 'Flour', old: 50, new: 60 }]);
p.list();
check(p.lines[1].cost.value === '60.0000', 'Grid cost goes into the list input on the switch to List view', p.lines[1].cost.value);
let ev = p.save();
check(ev.prevented && p.reviews.length === 1, 'List view Save readings: stopped, review list shown', JSON.stringify(p.reviews.map((r) => r.changes)));
const ch = (p.reviews[0] || {}).changes || [];
check(ch.length === 1 && ch[0].item === 'Flour' && ch[0].old === '50.0000' && ch[0].new === '60.0000' && ch[0].price === true, 'Review lists Flour 50.0000 -> 60.0000 as a price', JSON.stringify(ch));
if (p.reviews[0] && p.reviews[0].onCancel) p.reviews[0].onCancel();
p.runTimers();
check(p.sent.length === 0, 'Cancel: nothing submitted');
// 1b. Save from the review list sends the form once.
p.reviews[0].onConfirm();
p.runTimers();
check(p.sent.length === 1 && p.reviews.length === 1, 'Review Save: the form is sent once, no second review', JSON.stringify(p.sent));

// 2. Cost typed only in the list: no review (the list works as before).
p = page();
p.grid(); p.list();
p.lines[2].cost.value = '9';
ev = p.save();
check(!ev.prevented && p.reviews.length === 0 && p.sent.length === 1, 'List-only cost edit: saved as before, no review');

// 3. Grid -> List -> Grid (rows rebuilt, grid changes cleared): Save in Grid view still shows the review.
p = page();
p.grid();
p.set([{ id: 1, key: 'cost', item: 'Flour', old: 50, new: 61 }]);
p.list(); p.grid();
ev = p.save();
check(ev.prevented && p.reviews.length === 1 && p.reviews[0].changes[0].new === '61.0000', 'Grid -> List -> Grid: the cost still goes through the review', JSON.stringify(p.reviews.map((r) => r.changes)));

// 4. Typed back to the saved cost: no change, no review.
p = page();
p.grid();
p.set([{ id: 1, key: 'cost', item: 'Flour', old: 50, new: 60 }]);
p.list(); p.grid();
p.set([{ id: 1, key: 'cost', item: 'Flour', old: 60, new: '50.00' }]);
ev = p.save();
check(!ev.prevented && p.reviews.length === 0 && p.lines[1].cost.value === '50.0000', 'Cost typed back to the saved 50: no review, saved as normal');

// 5. Grid view, cost changed and saved straight away: review first.
p = page();
p.grid();
p.set([{ id: 2, key: 'cost', item: 'Salt', old: 8, new: 12.5 }]);
ev = p.save();
check(ev.prevented && p.reviews.length === 1 && p.sent.length === 0 && p.lines[2].cost.value === '12.5000', 'Grid view Save readings: review first, nothing sent yet');

// 6. Small unit column (owner 2026-11-29): read-only, right after Unit, from the line's count measure.
p = page();
p.grid();
const o6 = p.created.opts || { columns: [], rows: [] };
const ci = o6.columns.map((c) => c.key);
const su = o6.columns.find((c) => c.key === 'small_unit') || {};
const cell = (id) => ((o6.rows || []).find((r) => r.id === id) || { cells: {} }).cells.small_unit;
check(ci.indexOf('small_unit') === ci.indexOf('unit') + 1 && su.readOnly === true, 'Small unit column sits after Unit, read-only', ci.join(','));
check(cell(3) === 'shot, 25 per bottle' && cell(4) === 'glass, 12 per case' && cell(1) === '\u2013', 'Small unit: the page\'s singular names as saved ("shot, 25 per bottle", "glass, 12 per case"); no measure shows a dash', cell(3) + ' / ' + cell(4) + ' / ' + cell(1));
check(typeof su.sortValue === 'function' && su.sortValue(cell(1), { _m: null }) === null && su.sortValue(cell(3), { _m: {} }) === cell(3), 'Small unit sorts lines without a measure last');

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
