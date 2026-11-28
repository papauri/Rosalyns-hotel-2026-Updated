// Pure helpers of admin/js/reports-sheet.js (SHEET_VIEW_PLAN S11): sort keys, sorting, table eligibility. No DOM, no DB.
// Run: node scripts/tests/reports_sheet_test.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import vm from 'node:vm';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'admin', 'js', 'reports-sheet.js'), 'utf8');
const sandbox = { module: { exports: {} } };
vm.runInNewContext(src, sandbox);
const L = sandbox.module.exports;

let pass = 0, fail = 0;
function ok(label, cond, detail) {
    if (cond) { pass++; console.log('[PASS] ' + label); }
    else { fail++; console.log('[FAIL] ' + label + (detail !== undefined ? ' :: ' + JSON.stringify(detail) : '')); }
}
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const col = (texts, dir) => L.sortItems(texts.map((t, i) => ({ idx: i, texts: [t] })), 0, dir).map(x => x.texts[0]);

// sort keys
ok('MK 1,234.50 is the number 1234.5', L.sortKey('MK 1,234.50').num === 1234.5);
ok('plain 999 is 999', L.sortKey('999').num === 999);
ok('MWK / $ / K prefixes', L.sortKey('MWK 2,000').num === 2000 && L.sortKey('$5.5').num === 5.5 && L.sortKey('K 10').num === 10);
ok('-1,000.00 is -1000', L.sortKey('-1,000.00').num === -1000);
ok('(1,000.00) is -1000', L.sortKey('(1,000.00)').num === -1000);
ok('MK -1,000 and -MK 1,000 are negative', L.sortKey('MK -1,000').num === -1000 && L.sortKey('-MK 1,000').num === -1000);
ok('percent', L.sortKey('12.5%').num === 12.5);
ok('blank, dash and spaces are blank', L.sortKey('').blank && L.sortKey('  ').blank && L.sortKey('-').blank && L.sortKey('—').blank && L.sortKey(null).blank);
ok('Room 101 stays text', L.sortKey('Room 101').text === 'room 101');
ok('date 2026-11-03 stays text', L.sortKey('2026-11-03').text === '2026-11-03');
ok('a bad comma group stays text', L.sortKey('1,23').num === undefined);

// sorting
ok('MK 1,234.50 sorts above 999 (low to high)', eq(col(['MK 1,234.50', '999', 'MK 20'], 'asc'), ['MK 20', '999', 'MK 1,234.50']));
ok('high to low', eq(col(['MK 1,234.50', '999', 'MK 20'], 'desc'), ['MK 1,234.50', '999', 'MK 20']));
ok('negatives sort below 0 (both forms)', eq(col(['5', '0', '-1,000.00', '(1,000.00)', '-2'], 'asc'), ['-1,000.00', '(1,000.00)', '-2', '0', '5']));
ok('blanks last, low to high', eq(col(['3', '', '1', '-'], 'asc'), ['1', '3', '', '-']));
ok('blanks last, high to low', eq(col(['3', '', '1', '-'], 'desc'), ['3', '1', '', '-']));
ok('dates sort as text', eq(col(['2026-11-03', '2026-02-15', '2026-11-01'], 'asc'), ['2026-02-15', '2026-11-01', '2026-11-03']));
ok('text A to Z, case ignored', eq(col(['pear', 'Apple', 'banana'], 'asc'), ['Apple', 'banana', 'pear']));
ok('a mixed column sorts as text, nothing lost', eq(col(['10', 'abc', '9'], 'asc'), ['10', '9', 'abc']));
ok('equal cells keep the table order', eq(L.sortItems([{ idx: 0, texts: ['a', 'x'] }, { idx: 1, texts: ['a', 'y'] }, { idx: 2, texts: ['a', 'z'] }], 0, 'desc').map(x => x.texts[1]), ['x', 'y', 'z']));
ok('sorting does not change the list it was given', (() => { const a = [{ idx: 0, texts: ['2'] }, { idx: 1, texts: ['1'] }]; L.sortItems(a, 0, 'asc'); return a[0].texts[0] === '2'; })());

// money cells with a second line (reports.php Bookings "Amount" ~2589, Aging "Amount" ~2406)
const bk = ['MWK 9,000.00', 'MWK 120,000.00 Booked at MWK 60,000.00 x 2 nights', 'MWK 50,000.00 Booked at MWK 25,000.00 x 2 nights'];
const ag = ['MWK 9,000.00', 'MWK 120,000.00company MWK 70,000.00 · guest MWK 50,000.00', 'MWK 50,000.00company MWK 30,000.00 · guest MWK 20,000.00'];
ok('Bookings amount with a "Booked at" line is a number (shown text only)', L.sortKey(bk[1]).num === 120000);
ok('Aging amount with a company / guest line is a number (shown text only)', L.sortKey(ag[1]).num === 120000);
ok('Bookings amount sorts high to low: 120,000 > 50,000 > 9,000', eq(col(bk, 'desc').map(x => L.sortKey(x).num), [120000, 50000, 9000]));
ok('Aging amount sorts high to low: 120,000 > 50,000 > 9,000', eq(col(ag, 'desc').map(x => L.sortKey(x).num), [120000, 50000, 9000]));
ok('with the first line given, the shown text is untouched and the order is right', (() => {
    const items = bk.map((t, i) => ({ idx: i, texts: [t], sorts: [t.split(' Booked')[0]] }));
    const r = L.sortItems(items, 0, 'asc');
    return r[2].texts[0] === bk[1] && r[0].texts[0] === bk[0];
})());
ok('a date is not read as a money number', L.sortKey('23 Oct 2026').num === undefined && L.sortKey('MWK').num === undefined);
ok('12d is 12 days; 5d below 12d below 90d', L.sortKey('12d').num === 12 && eq(col(['90d', '12d', '5d'], 'asc'), ['5d', '12d', '90d']));
ok('Room 101 and 3rd floor stay text', L.sortKey('Room 101').num === undefined && L.sortKey('3rd floor').num === undefined);

// eligibility
const cell = (text, extra) => Object.assign({ text, colspan: 1, rowspan: 1, control: false }, extra || {});
const row = (texts, cls) => ({ cls: cls || '', cells: texts.map(t => cell(t)) });
const good = () => ({
    nested: false, headerRows: 1,
    headers: [{ text: 'Item', colspan: 1 }, { text: 'Amount', colspan: 1 }],
    body: [row(['A', '1']), row(['B', '2']), row(['C', '3'])],
    foot: []
});
ok('a plain list of 3 rows is eligible', L.assess(good()).ok && eq(L.assess(good()).dataRows, [0, 1, 2]));
{ const d = good(); d.body.pop(); ok('2 data rows: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body[1].cells[0].colspan = 2; ok('colspan in a body row: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body[1].cells[1].rowspan = 2; ok('rowspan in a body row: not eligible', !L.assess(d).ok); }
{ const d = good(); d.nested = true; ok('nested table: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body[0].cells[1].control = true; ok('input / button / form in a cell: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body[2].cells.pop(); ok('row with another cell count: not eligible', !L.assess(d).ok); }
{ const d = good(); d.headerRows = 2; ok('two head rows: not eligible', !L.assess(d).ok); }
{ const d = good(); d.headerRows = 0; d.headers = []; ok('no head row: not eligible', !L.assess(d).ok); }
{ const d = good(); d.headers[0].colspan = 2; ok('spanning head cell: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body[1] = row(['Memo', '5'], 'acct-memo-row'); ok('memo row: not eligible (a statement)', !L.assess(d).ok); }
{ const d = good(); d.body.push(row(['Total', '6'])); const v = L.assess(d);
  ok('one body Total row is kept out of the sortable rows', v.ok && eq(v.dataRows, [0, 1, 2]) && eq(v.totalRows, [3])); }
{ const d = good(); d.body.push(row(['= Total Gross Revenue', '6'])); ok('"= Total ..." counts as a total row', eq(L.assess(d).totalRows, [3])); }
{ const d = good(); d.body.push(row(['x', '1'], 'acct-total-row')); ok('a total class marks a total row', eq(L.assess(d).totalRows, [3])); }
{ const d = good(); d.body.push(row(['Total', '6']), row(['Grand total', '7'])); ok('several total rows: not eligible', !L.assess(d).ok); }
{ const d = good(); d.body = [row(['A', '1']), row(['B', '2']), row(['Total', '3'])]; ok('2 data rows plus a Total: not eligible', !L.assess(d).ok); }
{ const d = good(); d.foot = [{ cells: [cell('Total', { colspan: 2 })] }]; ok('a tfoot with colspan does not block', L.assess(d).ok); }
ok('Totally is not Total', !L.isTotalRow(row(['Totally new', '1'])));
ok('"Total" first cell is a total row, "Subtotal item" is not matched by the word rule', L.isTotalRow(row(['Total', '1'])) && !L.isTotalRow(row(['Item total', '1'])));

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
