// Pure logic of admin/js/sheet-grid.js and admin/js/sheet-review.js (SHEET_VIEW_PLAN Phase S1, Bundle A).
// No DOM, no DB. Run: node scripts/tests/sheet_grid_test.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
function load(rel) {
    const sandbox = { module: { exports: {} } };
    vm.runInNewContext(readFileSync(join(root, rel), 'utf8'), sandbox);
    return sandbox.module.exports;
}
const L = load('admin/js/sheet-grid.js');
const R = load('admin/js/sheet-review.js');

let pass = 0, fail = 0;
function ok(label, cond, detail) {
    if (cond) { pass++; console.log('[PASS] ' + label); }
    else { fail++; console.log('[FAIL] ' + label + (detail !== undefined ? ' :: ' + JSON.stringify(detail) : '')); }
}
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const num = (t, col) => { const p = L.parseNumber(t, col); return p.ok ? p.value : 'REFUSED'; };
const COUNT = { key: 'counted', label: 'Counted', type: 'number', min: 0, step: 0.01 };
const COST = { key: 'cost', label: 'Unit cost', type: 'money' };

// ---- clipboard
ok('clipboard: trailing newline does not add a blank row', eq(L.parseClipboard('1\t2\n3\t4\n'), [['1', '2'], ['3', '4']]));
ok('clipboard: \\r\\n and \\n both split rows', eq(L.parseClipboard('a\r\nb\nc'), [['a'], ['b'], ['c']]));
ok('clipboard: trailing \\r\\n does not add a blank row', eq(L.parseClipboard('a\tb\r\n'), [['a', 'b']]));
ok('clipboard: only ONE trailing newline is dropped', eq(L.parseClipboard('a\n\n'), [['a'], ['']]));
ok('clipboard: quoted cell holding a tab is one cell', eq(L.parseClipboard('"a\tb"\tc'), [['a\tb', 'c']]));
ok('clipboard: quoted cell holding a newline is one cell', eq(L.parseClipboard('"line1\nline2"\tx\ny\tz'), [['line1\nline2', 'x'], ['y', 'z']]));
ok('clipboard: "" inside quotes is one quote', eq(L.parseClipboard('"say ""hi"""\t2'), [['say "hi"', '2']]));
ok('clipboard: a quote mid-cell is literal (12" pizza)', eq(L.parseClipboard('12" pizza\t5'), [['12" pizza', '5']]));
ok('clipboard: an unclosed quote is literal', eq(L.parseClipboard('"abc\tdef'), [['"abc', 'def']]));
ok('clipboard: empty text = no rows', eq(L.parseClipboard(''), []));
ok('clipboard: empty cells kept in place', eq(L.parseClipboard('1\t\t3'), [['1', '', '3']]));
ok('TSV round trip (tab, newline and quote cells)', eq(L.parseClipboard(L.toTSV([['a\tb', 'x"y'], ['"q', 'l1\nl2']])), [['a\tb', 'x"y'], ['"q', 'l1\nl2']]));

// ---- numbers
ok('8,500.00 -> 8500 (money)', num('8,500.00', COST) === 8500);
ok('MK 8,500 -> 8500', num('MK 8,500', COST) === 8500);
ok('MWK8,500.50 -> 8500.5', num('MWK8,500.50', COST) === 8500.5);
ok('K 250 -> 250 and $12.5 -> 12.5', num('K 250', COST) === 250 && num('$12.5', COST) === 12.5);
ok('1,234,567.5 -> 1234567.5 (number, no step)', num('1,234,567.5', { type: 'number' }) === 1234567.5);
ok('whitespace (and a non-breaking space) trimmed', num('  12.5 \t', COUNT) === 12.5 && num('\u00a07\u00a0', COUNT) === 7);
for (const bad of ['8,5', '1.234,56', '8.500,00', '1,23', '12abc', '', '--5', '1,2345', '0,500', '1 000', 'MK', '1.2.3', ',500']) {
    ok(`refused, never guessed: '${bad}'`, num(bad, bad === '' ? COST : { type: 'number' }) === 'REFUSED', L.parseNumber(bad, { type: 'number' }));
}
ok("'8,5' reason says it is not a clear number", L.parseNumber('8,5', COUNT).reason === 'is not a clear number');
ok('blank is reported as blank', L.parseNumber('   ', COUNT).blank === true);
ok('negative refused at min 0', num('-5', COUNT) === 'REFUSED' && num('-5', COST) === 'REFUSED');
ok('negative refused by default (no min given)', num('-1', { type: 'number' }) === 'REFUSED' && num('MK -3', { type: 'money' }) === 'REFUSED');
ok('negative allowed when min is below 0', num('-5', { type: 'number', min: -10 }) === -5 && num('-11', { type: 'number', min: -10 }) === 'REFUSED');
ok('-0 is 0, not a negative', Object.is(num('-0', { type: 'number', min: -1 }), 0));
ok('max honoured', num('101', { type: 'number', max: 100 }) === 'REFUSED' && num('100', { type: 'number', max: 100 }) === 100);
ok('step 0.01: 2 decimals ok, 3 refused', num('1.25', COUNT) === 1.25 && num('1.255', COUNT) === 'REFUSED');
ok('step 1: whole numbers only', num('3', { type: 'number', step: 1 }) === 3 && L.parseNumber('3.5', { type: 'number', step: 1 }).reason === 'must be a whole number');
ok('step 0.001 (written form) allows 3 decimals', num('0.125', { type: 'number', step: '0.001' }) === 0.125);
ok('stepDecimals of 1e-7 is 7', L.stepDecimals(1e-7) === 7 && L.stepDecimals('any') === null);
ok('money: 3 decimals refused, 2 kept exactly', num('12.345', COST) === 'REFUSED' && num('12.34', COST) === 12.34 && num('0.1', COST) === 0.1);
ok('.5 accepted as 0.5', num('.5', COUNT) === 0.5);

// ---- select / bool / text
const CAT = { key: 'cat', label: 'Category', type: 'select', options: [{ value: 'bar', label: 'Bar' }, { value: 'kitchen', label: 'Kitchen stores' }] };
ok('select by label, case-insensitive, trimmed', eq(L.parseCell('  kitchen STORES ', CAT), { ok: true, value: 'kitchen' }));
ok('select by value', L.parseCell('BAR', CAT).value === 'bar');
ok('select: unknown refused', L.parseCell('Cellar', CAT).ok === false);
const B = { type: 'bool' };
ok('bool yes/no/true/false/1/0/y/n', ['yes', 'TRUE', '1', 'Y'].every(t => L.parseCell(t, B).value === true) && ['no', 'False', '0', 'n'].every(t => L.parseCell(t, B).value === false));
ok('bool: other text refused', L.parseCell('maybe', B).ok === false);
ok('text kept (trimmed)', L.parseCell('  Hello  ', { type: 'text' }).value === 'Hello');

// ---- display
ok('money shows 2 decimals and commas', L.formatMoney(8500) === '8,500.00' && L.formatMoney(1234567.5) === '1,234,567.50');
ok('money keeps extra decimals of an old value (never hidden)', L.formatMoney(0.0125) === '0.0125');
ok('number shown plainly', L.formatValue(7.5, COUNT) === '7.5' && L.formatValue(12, COUNT) === '12');
ok('displayed money parses back to the same value', num(L.formatMoney(98765.43), COST) === 98765.43);

// ---- paste plan
const cols = [
    { key: 'name', label: 'Name', type: 'text' },
    COUNT, COST,
    { key: 'value', label: 'Value', type: 'money', readOnly: true }
];
const snap = () => ({
    readOnly: false, columns: cols,
    rows: [
        { id: 1, label: 'Gin', cells: { name: 'Gin', counted: 5, cost: 1000, value: 5000 }, readOnly: false },
        { id: 2, label: 'Rum', cells: { name: 'Rum', counted: null, cost: 2000, value: null }, readOnly: true },
        { id: 3, label: 'Vodka', cells: { name: 'Vodka', counted: 2, cost: 1500, value: 3000 }, readOnly: ['cost'] }
    ]
});
{
    const p = L.planPaste(snap(), { r: 0, c: 1 }, L.parseClipboard('7\t8,500.00\n9\t1\n3\t2500\n'));
    ok('paste: good cells applied with old values', eq(p.apply, [{ id: 1, key: 'counted', old: 5, new: 7 }, { id: 1, key: 'cost', old: 1000, new: 8500 }, { id: 3, key: 'counted', old: 2, new: 3 }]), p.apply);
    ok('paste: read-only row and read-only cell skipped and listed', p.skipped.length === 3 && p.skipped.every(s => s.reason === 'cannot be changed here'), p.skipped);
}
{
    const p = L.planPaste(snap(), { r: 0, c: 1 }, L.parseClipboard('\t\n'));
    ok('paste: a blank cell is skipped, never clears', p.apply.length === 0 && p.skipped.length === 0);
    const p2 = L.planPaste(snap(), { r: 0, c: 1 }, [['', '  ']]);
    ok('paste: whitespace-only cell counts as blank', p2.apply.length === 0 && p2.skipped.length === 0);
}
{
    const p = L.planPaste(snap(), { r: 0, c: 1 }, [['8,5']]);
    ok('paste: refused value skipped with its reason', p.apply.length === 0 && p.skipped[0].reason === 'is not a clear number');
    ok('message: "1 cell not pasted: Row \'Gin\' Counted: \'8,5\' is not a clear number"',
        L.skippedMessage(p.skipped, 'pasted') === "1 cell not pasted: Row 'Gin' Counted: '8,5' is not a clear number", L.skippedMessage(p.skipped));
}
{
    const p = L.planPaste(snap(), { r: 2, c: 2 }, [['1', '2', '3'], ['4', '5', '6']]);
    const edge = p.skipped.filter(s => s.edge);
    ok('paste never goes past the last row or column (listed as skipped)', edge.length === 4 && p.apply.length === 0, p.skipped);
    ok('past-edge reasons name row or column', edge.some(s => s.reason === 'is past the last row shown') && edge.some(s => s.reason === 'is past the last column'));
    ok('message lists the count and cuts long lists', /^6 cells not pasted: /.test(L.skippedMessage(p.skipped, 'pasted', 2)) && /and 4 more$/.test(L.skippedMessage(p.skipped, 'pasted', 2)));
}
{
    const s = snap(); s.readOnly = true;
    const p = L.planPaste(s, { r: 0, c: 1 }, [['9']]);
    ok('paste into a read-only grid applies nothing', p.apply.length === 0 && p.skipped.length === 1);
}
ok('paste of the same value is not a change', L.planPaste(snap(), { r: 0, c: 1 }, [['5']]).apply.length === 0);
ok('paste into a computed column is skipped', L.planPaste(snap(), { r: 0, c: 3 }, [['1']]).skipped[0].reason === 'cannot be changed here');

// ---- fill down
{
    const s = snap();
    s.rows.push({ id: 4, label: 'Wine', cells: { name: 'Wine', counted: 1, cost: 900 }, readOnly: false });
    const p = L.planFill(s, { r1: 0, c1: 1, r2: 3, c2: 2 });
    ok('fill down copies the top value to editable cells below', eq(p.apply, [{ id: 3, key: 'counted', old: 2, new: 5 }, { id: 4, key: 'counted', old: 1, new: 5 }, { id: 4, key: 'cost', old: 900, new: 1000 }]), p.apply);
    ok('fill down skips and lists read-only cells', p.skipped.length === 3, p.skipped);
    const blankTop = L.planFill(s, { r1: 1, c1: 1, r2: 3, c2: 1 });
    ok('fill down from a blank top cell changes nothing', blankTop.apply.length === 0);
}

// ---- clear
{
    const p = L.planClear(snap(), [{ r: 0, c: 1 }, { r: 1, c: 1 }, { r: 2, c: 2 }, { r: 0, c: 3 }]);
    ok('clear: only editable, non-blank cells', eq(p.apply, [{ id: 1, key: 'counted', old: 5, new: null }]) && p.skipped.length === 3, p);
}

// ---- undo / redo
{
    const h = L.createHistory();
    const cells = { 1: { counted: 5 }, 2: { counted: 1 } };
    const b1 = [{ id: 1, key: 'counted', old: 5, new: 7 }, { id: 2, key: 'counted', old: 1, new: 2 }];
    L.applyBatch(cells, b1); h.push(b1);
    const b2 = [{ id: 1, key: 'counted', old: 7, new: 9 }];
    L.applyBatch(cells, b2); h.push(b2);
    L.applyBatch(cells, h.undo());
    ok('undo reverts the last step', cells[1].counted === 7 && cells[2].counted === 2);
    L.applyBatch(cells, h.undo());
    ok('undo again reverts the paste as ONE step', cells[1].counted === 5 && cells[2].counted === 1);
    ok('nothing left to undo', h.undo() === null && !h.canUndo());
    L.applyBatch(cells, h.redo());
    ok('redo puts the paste back', cells[1].counted === 7 && cells[2].counted === 2);
    const b3 = [{ id: 2, key: 'counted', old: 2, new: 4 }];
    L.applyBatch(cells, b3); h.push(b3);
    ok('a new edit empties redo', !h.canRedo() && h.redo() === null);
}

// ---- changes list
{
    const rows = [{ id: 1, label: 'Gin', base: { name: 'Gin', counted: 5, cost: 1000, value: 5000 }, cells: { name: 'Gin', counted: 5, cost: 1100, value: 5500 } },
        { id: 2, label: 'Rum', base: { name: 'Rum', counted: 0.0125, cost: 0.0125 }, cells: { name: 'Rum', counted: 0.0125, cost: 0.0125 } }];
    const d = L.diffChanges(rows, cols);
    ok('changes: only edited cells, computed column left out, with labels and kind', eq(d, [{ id: 1, key: 'cost', old: 1000, new: 1100, item: 'Gin', field: 'Unit cost', kind: 'money' }]), d);
    rows[0].cells.cost = 1000;
    ok('editing back to the old value drops the change', L.diffChanges(rows, cols).length === 0);
}

// ---- filter / pages
{
    const rows = [{ cells: { name: 'Gin', counted: 5 } }, { cells: { name: 'Gin tonic', counted: null } }, { cells: { name: 'Rum', counted: 2 } }];
    ok('filter box matches words', L.filterRows(rows, cols, 'gin', {}).length === 2);
    ok('column filter: not counted', L.filterRows(rows, cols, '', { counted: '\u0000blank' }).length === 1);
    ok('column filter: counted', L.filterRows(rows, cols, '', { counted: '\u0000set' }).length === 2);
    ok('pages of 10 from 60 rows', eq(L.pageSlice(60, 2, 10), { start: 10, end: 20, page: 2, pages: 6 }));
    ok('page size All', eq(L.pageSlice(60, 3, 0), { start: 0, end: 60, page: 1, pages: 1 }));
}

// ---- review list (money)
ok('review: money first, order kept', eq(R.sortChanges([{ kind: 'text', item: 'a' }, { kind: 'money', item: 'b' }, { kind: 'number', item: 'c' }, { kind: 'money', item: 'd' }]).map(c => c.item), ['b', 'd', 'a', 'c']));
ok('review: "12 changes, 5 prices"', R.summary(Array.from({ length: 12 }, (_, i) => ({ kind: i < 5 ? 'money' : 'text' }))) === '12 changes, 5 prices');
ok('review: "1 change, 1 price" and "3 changes"', R.summary([{ kind: 'money' }]) === '1 change, 1 price' && R.summary([{ kind: 'text' }, { kind: 'text' }, { kind: 'number' }]) === '3 changes');
const m = (o, n) => R.flag({ kind: 'money', old: o, new: n });
ok('flag: +50% exactly is not flagged, more is', !m(100, 150) && m(100, 150.01));
ok('flag: -50% exactly is not flagged, more is', !m(100, 50) && m(100, 49.99));
ok('flag: from or to 0 (blank = 0)', m(0, 10) && m(10, 0) && m(null, 10) && m(10, ''));
ok('flag: small move not flagged; non-money never', !m(8500, 9000) && !R.flag({ kind: 'number', old: 1, new: 100 }));
ok('review: money shown "8,500.00 -> 9,000.00" style', R.formatValue(8500, 'money') === '8,500.00' && R.formatValue(null, 'money') === '(blank)');
ok('review and grid format money the same', [0, 0.5, 12.3, 8500, 1234567.89, 0.0125].every(v => R.formatValue(v, 'money') === L.formatMoney(v)));

// ---- the page's own editor (column option editor, Bundle B1: stock count "big + small" lines)
{
    const open = () => null;
    const OWN = { key: 'counted', label: 'Counted', type: 'number', min: 0, step: 0.000001, editor: (cells) => (cells.mode === 'both' ? open : null) };
    const NAME = { key: 'name', label: 'Item', type: 'text', readOnly: true };
    const snap = { readOnly: false, columns: [NAME, OWN], rows: [
        { id: 1, label: 'Gin', cells: { name: 'Gin', counted: 2, mode: 'both' }, readOnly: false },
        { id: 2, label: 'Rum', cells: { name: 'Rum', counted: 3, mode: 'stock' }, readOnly: false }] };
    ok('own editor: found only where editor() returns a function', L.customEditor(OWN, snap.rows[0]) === open && L.customEditor(OWN, snap.rows[1]) === null);
    ok('own editor: no editor option = null', L.customEditor(COUNT, snap.rows[0]) === null);
    ok('own editor: an editor() that throws = typed as usual', L.customEditor({ editor: () => { throw new Error('x'); } }, snap.rows[0]) === null);
    const p = L.planPaste(snap, { r: 0, c: 1 }, [['5'], ['6']]);
    ok('own editor: paste skips that cell with the reason, the next row still pastes',
        p.apply.length === 1 && p.apply[0].id === 2 && p.apply[0].new === 6 && p.skipped.length === 1 && /own editor/.test(p.skipped[0].reason) && p.skipped[0].rowLabel === 'Gin', p);
    const f = L.planFill({ readOnly: false, columns: [NAME, OWN], rows: [snap.rows[1], snap.rows[0]] }, { r1: 0, c1: 1, r2: 1, c2: 1 });
    ok('own editor: fill down does not fill into it', f.apply.length === 0 && f.skipped.length === 1 && /own editor/.test(f.skipped[0].reason), f);
    const cl = L.planClear(snap, [{ r: 0, c: 1 }, { r: 1, c: 1 }]);
    ok('own editor: clear leaves it as it is, clears the others', cl.apply.length === 1 && cl.apply[0].id === 2 && cl.skipped.length === 1 && /own editor/.test(cl.skipped[0].reason), cl);
    ok('own editor: read-only wins over own editor (reason)', L.planPaste({ ...snap, readOnly: true }, { r: 0, c: 1 }, [['5']]).skipped[0].reason === 'cannot be changed here');
    ok('own editor: skipped message names the row', /Row 'Gin' Counted: '5' needs its own editor/.test(L.skippedMessage(p.skipped, 'pasted')));
}

// ---- column-head sort (owner 2026-11-29)
{
    const QTY = { key: 'qty', label: 'Qty', type: 'number' };
    const NAMEC = { key: 'name', label: 'Name', type: 'text' };
    const mk = (list) => list.map((c, i) => ({ id: i + 1, label: String(c.name || i + 1), cells: c, base: { ...c }, readOnly: false }));
    const ids = (rows) => rows.map(r => r.id);
    const by = (rows, col, dir, cols) => L.sortRows(rows, cols || [col], dir ? { key: col.key, dir } : null);

    const nums = mk([{ qty: 100 }, { qty: 9 }, { qty: '10' }]);
    ok('sort: numbers 9 / 10 / 100 sort as numbers', eq(by(nums, QTY, 'asc').map(r => Number(r.cells.qty)), [9, 10, 100]));
    ok('sort: numbers high to low', eq(by(nums, QTY, 'desc').map(r => Number(r.cells.qty)), [100, 10, 9]));
    ok('sort: money "1,234.50" is a number', eq(by(mk([{ c: '1,234.50' }, { c: 999 }]), { key: 'c', type: 'money' }, 'asc').map(r => r.id), [2, 1]));

    const names = mk([{ name: 'Item 10' }, { name: 'item 2' }, { name: 'Item 1' }]);
    ok('sort: "Item 2" before "Item 10", case ignored', eq(by(names, NAMEC, 'asc').map(r => r.cells.name), ['Item 1', 'item 2', 'Item 10']));
    ok('sort: natural compare helper', L.naturalCompare('Item 2', 'Item 10') < 0 && L.naturalCompare('abc', 'ABC') === 0);

    const SEL = { key: 's', type: 'select', options: [{ value: '1', label: 'Zebra' }, { value: '2', label: 'Apple' }] };
    ok('sort: select sorts by the label shown', eq(by(mk([{ s: '1' }, { s: '2' }]), SEL, 'asc').map(r => r.cells.s), ['2', '1']));
    const BOOL = { key: 'b', type: 'bool' };
    ok('sort: yes first when A to Z', eq(by(mk([{ b: 'no' }, { b: 'yes' }, { b: 0 }, { b: 1 }]), BOOL, 'asc').map(r => r.id), [2, 4, 1, 3]));

    const gaps = mk([{ qty: 5 }, { qty: '' }, { qty: 1 }, { qty: null }, { qty: 3 }]);
    ok('sort: blanks last (A to Z)', eq(ids(by(gaps, QTY, 'asc')), [3, 5, 1, 2, 4]));
    ok('sort: blanks last (Z to A) too', eq(ids(by(gaps, QTY, 'desc')), [1, 5, 3, 2, 4]));
    ok('sort: blank text last both ways', eq(ids(by(mk([{ name: '' }, { name: 'b' }, { name: '  ' }, { name: 'a' }]), NAMEC, 'desc')), [2, 4, 1, 3]));

    const ties = mk([{ qty: 2, name: 'a' }, { qty: 1, name: 'b' }, { qty: 2, name: 'c' }, { qty: 1, name: 'd' }]);
    ok('sort: equal rows keep their order (A to Z)', eq(by(ties, QTY, 'asc').map(r => r.cells.name), ['b', 'd', 'a', 'c']));
    ok('sort: equal rows keep their order (Z to A)', eq(by(ties, QTY, 'desc').map(r => r.cells.name), ['a', 'c', 'b', 'd']));

    let s = L.nextSort(null, 'qty');
    const s1 = s; s = L.nextSort(s, 'qty'); const s2 = s; s = L.nextSort(s, 'qty');
    ok('sort: three clicks = A to Z, Z to A, back to the original', s1.dir === 'asc' && s2.dir === 'desc' && s === null
        && eq(ids(L.sortRows(nums, [QTY], s)), ids(nums)));
    ok('sort: another column starts at A to Z', eq(L.nextSort({ key: 'qty', dir: 'desc' }, 'name'), { key: 'name', dir: 'asc' }));

    const SV = { key: 'amt', type: 'text', sortValue: (v, cells) => cells._n };
    const svRows = mk([{ amt: 'MK 50 (booked)', _n: 50 }, { amt: 'MK 120 (late)', _n: 120 }, { amt: 'MK 9', _n: 9 }, { amt: '-', _n: null }]);
    ok('sort: sortValue is used instead of the shown text', eq(ids(by(svRows, SV, 'desc')), [2, 1, 3, 4]));
    ok('sort: sortValue gets a copy of the cells', (() => { const c = { key: 'x', sortValue: (v, cells) => { cells.x = 'changed'; return 1; } }; const r = mk([{ x: 'a' }, { x: 'b' }]); L.sortRows(r, [c], { key: 'x', dir: 'asc' }); return r[0].cells.x === 'a'; })());
    ok('sort: a sortValue that throws counts as blank', L.sortKeyOf({ cells: { x: 1 } }, { key: 'x', sortValue: () => { throw new Error('x'); } }).blank === true);

    // Text columns that show a figure (Avg cost, Difference, Value, Est. cost) sort on amountOf(shown text).
    ok('sort: amountOf reads the shown figure', L.amountOf('MWK -1,234.50') === -1234.5 && L.amountOf('+0.92 bottle') === 0.92
        && L.amountOf('−5') === -5 && L.amountOf('12') === 12 && L.amountOf(7) === 7 && L.amountOf('') === null && L.amountOf('–') === null && L.amountOf(null) === null);
    const AMT = { key: 'a', type: 'text', sortValue: (v) => L.amountOf(v) };
    const amts = mk([{ a: '-5' }, { a: '1,234.5' }, { a: '' }, { a: '12' }, { a: '-10' }]);
    ok('sort: shown amounts low to high: -10, -5, 12, 1,234.5, blank last', eq(by(amts, AMT, 'asc').map(r => r.cells.a), ['-10', '-5', '12', '1,234.5', '']));
    ok('sort: shown amounts high to low: 1,234.5, 12, -5, -10, blank last', eq(by(amts, AMT, 'desc').map(r => r.cells.a), ['1,234.5', '12', '-5', '-10', '']));
    ok('sort: without amountOf the same text column would sort as text (the fault fixed)', !eq(by(amts, { key: 'a', type: 'text' }, 'asc').map(r => r.cells.a), ['-10', '-5', '12', '1,234.5', '']));

    const edited = mk([{ name: 'Gin', qty: 3 }, { name: 'Rum', qty: 1 }, { name: 'Vodka', qty: 2 }]);
    edited[0].cells.qty = 8; edited[2].cells.qty = 0; // unsaved edits
    const before = L.diffChanges(edited, [NAMEC, QTY]);
    const sorted = L.sortRows(edited, [NAMEC, QTY], { key: 'qty', dir: 'asc' });
    ok('sort: uses the current (unsaved) values', eq(sorted.map(r => r.cells.name), ['Vodka', 'Rum', 'Gin']));
    ok('sort: the given rows are not reordered or changed', eq(ids(edited), [1, 2, 3]) && edited[0].cells.qty === 8);
    ok('sort: changes keyed by id + column are the same after sorting', eq(L.diffChanges(edited, [NAMEC, QTY]), before)
        && eq(L.diffChanges(sorted, [NAMEC, QTY]).map(c => c.id + ':' + c.key + ':' + c.new).sort(), before.map(c => c.id + ':' + c.key + ':' + c.new).sort()));

    const shown = L.sortRows(edited, [NAMEC, QTY], { key: 'qty', dir: 'desc' }); // Gin 8, Rum 1, Vodka 0
    const pp = L.planPaste({ readOnly: false, columns: [NAMEC, QTY], rows: shown }, { r: 0, c: 1 }, [['5'], ['6']]);
    ok('sort: paste lands in the rows as shown (Gin then Rum)', eq(pp.apply.map(a => a.id + '=' + a.new), ['1=5', '2=6']), pp);
    const ff = L.planFill({ readOnly: false, columns: [NAMEC, QTY], rows: shown }, { r1: 0, c1: 1, r2: 2, c2: 1 });
    ok('sort: fill down follows the shown order', eq(ff.apply.map(a => a.id + '=' + a.new), ['2=8', '3=8']), ff);
}

// ---- review list: 4-decimal costs (price flag + decimals)
{
    const c = { kind: 'number', price: true, decimals: 4, old: '0.0125', new: '0.0130' };
    ok('review: price:true counts as a price', R.summary([c, { kind: 'text' }]) === '2 changes, 1 price' && R.isPrice(c) && !R.isPrice({ kind: 'number' }));
    ok('review: price:true sorts first', eq(R.sortChanges([{ kind: 'text', item: 'a' }, { ...c, item: 'b' }]).map(x => x.item), ['b', 'a']));
    ok('review: price:true is checked like money', !R.flag(c) && R.flag({ ...c, new: '0.0200' }) && R.flag({ ...c, old: '0' }));
    ok('review: decimals 4 shows "0.0125 -> 0.0130"', R.formatValue(c.old, c.kind, 4) === '0.0125' && R.formatValue(c.new, c.kind, 4) === '0.0130');
    ok('review: decimals keep thousands commas', R.formatValue(12500.5, 'number', 4) === '12,500.5000' && R.formatValue(8500, 'money', 2) === '8,500.00');
    ok('review: decimals and blank', R.formatValue('', 'number', 4) === '(blank)');
    ok('review: no decimals = as before', R.formatValue(0.013, 'number') === '0.013');
}

// ---- LATER round (owner 2026-11-30): no 6-decimal cap, saved values at the column decimals, PHP rounding, amount checks
{
    const Q8 = { key: 'q', label: 'Qty', type: 'number', step: 0.00000001 };
    ok('copy: 8 decimals are not cut to 6', L.formatValue(0.00000012, Q8) === '0.00000012' && L.plainNumber(1.12345678) === '1.12345678');
    ok('copy: float noise is not shown (0.1 + 0.2)', L.plainNumber(0.1 + 0.2) === '0.3' && L.formatMoney(0.1 + 0.2) === '0.30');
    ok('copy: no exponent text for tiny or huge values', L.plainNumber(1e-7) === '0.0000001' && L.plainNumber(1.5e21) === '1500000000000000000000' && L.plainNumber(-2.5e-7) === '-0.00000025');
    ok('money keeps more than 6 decimals of an old value', L.formatMoney(0.00000125) === '0.00000125');
    const s8 = { readOnly: false, columns: [{ key: 'name', label: 'Item', type: 'text', readOnly: true }, Q8],
        rows: [{ id: 1, label: 'A', cells: { name: 'A', q: 0.12345678 } }, { id: 2, label: 'B', cells: { name: 'B', q: 1 } }] };
    const f8 = L.planFill(s8, { r1: 0, c1: 1, r2: 1, c2: 1 });
    ok('fill down: an 8-decimal value fills at 8 decimals (not refused, not cut)', f8.apply.length === 1 && f8.apply[0].new === 0.12345678 && !f8.skipped.length, f8);
    ok('review and grid still format money the same', [0, 0.5, 12.3, 8500, 1234567.89, 0.0125, 0.00000125, 0.1 + 0.2].every(v => R.formatValue(v, 'money') === L.formatMoney(v)));

    const P4 = { key: 'c', label: 'Cost', type: 'number', step: 0.0001 };
    const M = { key: 'p', label: 'Price', type: 'money' };
    ok('save value: number padded to the step ("0.0130")', L.saveValue(0.013, P4) === '0.0130' && L.saveValue('0.013', P4) === '0.0130');
    ok('save value: extra stored decimals kept, not rounded away', L.saveValue(0.01255, P4) === '0.01255');
    ok('save value: money at 2 decimals, no commas', L.saveValue(8500, M) === '8500.00' && L.saveValue('8,500.5', M) === '8500.50');
    ok('save value: no step = as typed, no padding', L.saveValue(12.5, { type: 'number' }) === '12.5');
    ok('save value: blank = null; text, select and yes/no as they are', L.saveValue('', P4) === null && L.saveValue(null, M) === null
        && L.saveValue(true, { type: 'bool' }) === true && L.saveValue('7', { type: 'select' }) === '7' && L.saveValue(' a ', { type: 'text' }) === ' a ');
    const sc = L.saveChanges([{ id: 3, key: 'c', old: '0.0125', new: 0.013, item: 'X', field: 'Cost', kind: 'number' },
        { id: 3, key: 'p', old: 8500, new: null, item: 'X', field: 'Price', kind: 'money' }], [P4, M]);
    ok('saveChanges: old and new both plain text at the column decimals; other keys kept',
        eq(sc, [{ id: 3, key: 'c', old: '0.0125', new: '0.0130', item: 'X', field: 'Cost', kind: 'number' },
            { id: 3, key: 'p', old: '8500.00', new: null, item: 'X', field: 'Price', kind: 'money' }]), sc);

    // PHP round() (8.x, pre-rounding): half away from zero; Math.round(x * 100) / 100 is wrong on these.
    const php = [[1.005, 2, 1.01], [2.675, 2, 2.68], [0.285, 2, 0.29], [-0.005, 2, -0.01], [1.00005, 4, 1.0001], [0.334665, 2, 0.33],
        [12.345, 2, 12.35], [25 / 6, 4, 4.1667], [0.125, 2, 0.13], [1.0049999999, 2, 1], [0, 2, 0], [-0, 2, 0]];
    const bad = php.filter(([v, d, w]) => L.phpRound(v, d) !== w).map(([v, d, w]) => [v, d, w, L.phpRound(v, d)]);
    ok('phpRound matches PHP round() on half-cents and odd values', bad.length === 0, bad);

    ok('review: check:true flags a big non-price move', R.flag({ kind: 'number', check: true, old: '1000.00', new: '1600.00' })
        && R.flag({ kind: 'number', check: true, old: '1000.00', new: '400.00' }) && !R.flag({ kind: 'number', check: true, old: '1000.00', new: '1400.00' }));
    ok('review: check:true from or to 0 is flagged; without check never', R.flag({ kind: 'number', check: true, old: '', new: '5.00' })
        && !R.flag({ kind: 'number', old: '1000', new: '9000' }));
    ok('review: a check:true change is not counted as a price', R.summary([{ kind: 'number', check: true }]) === '1 change' && !R.isPrice({ kind: 'number', check: true }));
    ok('review: flag words "Check this amount" vs "Check this price"', R.flagLabel({ kind: 'number', check: true }) === 'Check this amount' && R.flagLabel({ kind: 'money' }) === 'Check this price');
    ok('review: count line names prices and amounts', R.checkLine([{ kind: 'money', old: 1, new: 0 }, { kind: 'number', check: true, old: 10, new: 100 }, { kind: 'number', check: true, old: 10, new: 0 }]) === ' 1 price and 2 amounts to check.'
        && R.checkLine([{ kind: 'money', old: 1, new: 9 }]) === ' 1 price to check.' && R.checkLine([{ kind: 'text' }]) === '');
    ok('review: decimals pad and never round away', R.formatValue('0.013', 'number', 4) === '0.0130' && R.formatValue(0.01255, 'number', 4) === '0.01255' && R.formatValue('1,234.5', 'number', 2) === '1,234.50');
}

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
