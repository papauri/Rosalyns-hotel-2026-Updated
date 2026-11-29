/**
 * Stock count sheet view (SHEET_VIEW_PLAN S2, owner FEATURE 2026-11-26). admin/stock-count.php prints the count lines in
 * #scGridData; this file shows them in the shared grid (js/sheet-grid.js) at 768px and wider, with a "Grid view / List
 * view" switch kept per browser.
 *
 * The grid is only a faster way to type into the list's OWN inputs: it never posts. Its values are written into the
 * list inputs (the same events as typing there, so "touched", the difference preview and the filters follow) when the
 * person switches to List view and when they press any button of the count's action bar (Save readings, Submit), so
 * the existing 50-line packer sends every changed line, on every page. On an opening count, changed unit costs are
 * shown in the "check your changes" list first. A blind count never shows start / should-be-there / difference here.
 * A line typed in "big + small" (2 bottles + 5 shots) opens its own two-box editor (F2, double-click or typing).
 * Phones and List view keep the list. If anything here fails, the list stays as it is.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-count-view';
    var REASON_LABELS = {
        spillage: 'Spillage', expired: 'Expired', staff_meal: 'Staff meal', sampling: 'Sampling', prep_waste: 'Prep waste',
        theft_suspected: 'Theft suspected', correction: 'Correction', other: 'Other'
    };
    var state = null;

    function byId(id) { return document.getElementById(id); }

    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }
    /* A shown figure ("+0.92 bottle", "MWK -1,234.50") as a number for sorting, via the grid's own parser. */
    function amountKey(v) { return window.RhSheetGrid && window.RhSheetGrid.amountOf ? window.RhSheetGrid.amountOf(v) : null; }

    /* Fixed decimals as the database keeps them (readings 6, unit costs 4), '' when blank: "12.5", "12.50" and
       "12.500000" are the same value, and a value typed back to what it was is no change. */
    function fixed(v, d) {
        if (blank(v)) return '';
        var x = Number(String(v).replace(/,/g, ''));
        return isFinite(x) ? x.toFixed(d) : String(v);
    }

    function trimZeros(s) {
        return s.indexOf('.') >= 0 ? s.replace(/0+$/, '').replace(/\.$/, '') : s;
    }

    function plain(v, d) { return blank(v) ? '' : trimZeros(fixed(v, d)); }

    function money(v, cur) {
        var x = Number(v);
        if (!isFinite(x)) return '';
        return (cur ? cur + ' ' : '') + x.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function readData() {
        var node = byId('scGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    /* The list inputs of one line (null when the list shows text only: not a draft). */
    function inputsFor(form, id) {
        if (!form) return null;
        var q = function (k) { return form.querySelector('[name="line[' + id + '][' + k + ']"]'); };
        var actual = q('actual');
        if (!actual) return null;
        return { actual: actual, big: q('big'), small: q('small'), mode: q('mode'), cost: q('cost'), reason: q('reason'), notes: q('notes') };
    }

    function measureMode(inp, r) {
        if (inp && inp.mode) return inp.mode.value || 'stock';
        return r.mode || 'stock';
    }

    /* "2 bottles + 5 shots" -> total in the item's own unit, 6 dp (as the server works it out). */
    function bothTotal(m, b, s) {
        if (blank(b) && blank(s)) return null;
        var bb = Number(b) || 0, ss = Number(s) || 0;
        var n = Number(m.n) || 1;
        var t = m.side === 'big' ? bb + ss / n : bb * n + ss;
        return Math.round(t * 1e6) / 1e6;
    }

    /* The reading in the item's own unit, for the difference preview. */
    function stockQty(cells) {
        var v = cells.counted;
        if (blank(v)) return null;
        var x = Number(v);
        var m = cells._m;
        if (!m || cells._mode === 'stock' || cells._mode === 'both') return x;
        var n = Number(m.n) || 1;
        if (m.side === 'big') return cells._mode === 'small' ? x / n : x;
        return cells._mode === 'big' ? x * n : x;
    }

    function partsKey(v) { return fixed(v, 6); }

    function rememberParts(id, total, b, s) {
        var p = state.parts[id] || (state.parts[id] = {});
        p[partsKey(total)] = { big: blank(b) ? '' : trimZeros(String(b).trim()), small: blank(s) ? '' : trimZeros(String(s).trim()) };
    }

    /* The "big + small" boxes behind a total (from what was typed; an undone value finds its own boxes again). */
    function partsFor(id, total, m) {
        var p = state.parts[id] || {};
        var k = partsKey(total);
        if (p[k]) return p[k];
        if (blank(total)) return { big: '', small: '' };
        var t = Number(total), n = Number(m.n) || 1;
        var smalls = m.side === 'big' ? t * n : t;
        var big = Math.floor(smalls / n + 1e-9);
        return { big: String(big), small: trimZeros((Math.round((smalls - big * n) * 1e6) / 1e6).toFixed(6)) };
    }

    /* The page sends the measure names in the plural (rh_stock_measure_plural: +"es" after s/x/z/ch/sh, else +"s").
       Back to one: the line's unit when it is that word, else the matching stem ("glasses" -> glass, "cases" -> case). */
    function pluralOf(w) { return /(s|x|z|ch|sh)$/i.test(w) ? w + 'es' : w + 's'; }
    function oneOf(word, unit) {
        var w = String(word);
        if (!blank(unit) && pluralOf(String(unit)) === w) return String(unit);
        var es = w.slice(0, -2);
        if (/es$/i.test(w) && /(ss|x|z|ch|sh)$/i.test(es) && pluralOf(es) === w) return es;
        var s = w.slice(0, -1);
        return /s$/i.test(w) && pluralOf(s) === w ? s : w;
    }

    /* "shot, 25 per bottle" from the line's count measure (display only), or "–" when it has none. */
    function smallUnitText(m, unit) {
        if (!m || blank(m.small) || blank(m.big) || blank(m.n)) return '–';
        return oneOf(m.small, unit) + ', ' + plain(m.n, 6) + ' per ' + oneOf(m.big, unit);
    }

    function rowsFrom(d) {
        var form = byId('countForm');
        state.parts = {};
        return (d.rows || []).map(function (r) {
            var inp = d.readOnly ? null : inputsFor(form, r.id);
            var mode = measureMode(inp, r);
            var cells = {
                name: r.name, category: r.category, unit: r.unit, small_unit: smallUnitText(r.m, r.unit),
                _id: r.id, _m: r.m || null, _mode: mode, _unit: r.unit, _typed: r.typed || '', _cost: r.cost,
                _sys: r.sys === undefined ? null : r.sys, _var: r['var'], _varc: r.var_cost
            };
            if (!d.blind) {
                cells.start = r.start;
                cells.expected = r.expected;
            }
            if (inp) {
                if (mode === 'stock' || !r.m) {
                    cells.counted = blank(inp.actual.value) ? null : Number(inp.actual.value);
                } else if (mode === 'both') {
                    cells.counted = bothTotal(r.m, inp.big ? inp.big.value : '', inp.small ? inp.small.value : '');
                    rememberParts(r.id, cells.counted, inp.big ? inp.big.value : '', inp.small ? inp.small.value : '');
                } else {
                    var el = mode === 'big' ? inp.big : inp.small;
                    cells.counted = el && !blank(el.value) ? Number(el.value) : null;
                }
                if (d.opening) cells.cost = inp.cost && !blank(inp.cost.value) ? Number(inp.cost.value) : null;
                cells.reason = inp.reason ? inp.reason.value : '';
                cells.notes = inp.notes ? inp.notes.value : '';
            } else {
                cells.counted = blank(r.counted) ? null : Number(r.counted);
                cells._mode = 'stock'; // the saved reading in the item's own unit; "Counted in" says how it was typed
                if (d.opening) cells.cost = Number(r.cost);
                cells.reason = r.reason || '';
                cells.notes = r.notes || '';
            }
            return { id: r.id, cells: cells };
        });
    }

    function computed(cells) {
        var d = state ? state.data : {};
        var out = {};
        var m = cells._m;
        if (!m || cells._mode === 'stock') {
            out.counted_in = cells._typed && d.readOnly ? 'as ' + cells._typed : (m ? m.stock : cells._unit);
        } else if (cells._mode === 'both') {
            var p = partsFor(cells._id, cells.counted, m);
            out.counted_in = m.big + ' + ' + m.small + (blank(cells.counted) ? '' : ': ' + (p.big || '0') + ' + ' + (p.small || '0'));
        } else {
            out.counted_in = cells._mode === 'big' ? m.big : m.small;
        }
        if (!d.blind) {
            if (d.readOnly || !d.editable) {
                out.diff = blank(cells._var) ? '' : signed(cells._var) + ' ' + cells._unit;
                out.value = blank(cells._varc) ? '' : money(cells._varc, d.currency);
            } else {
                var q = stockQty(cells);
                if (q === null || blank(cells._sys)) {
                    out.diff = '';
                    out.value = '';
                } else {
                    var dv = Math.round((q - Number(cells._sys)) * 1e6) / 1e6;
                    var cost = d.opening ? Number(cells.cost) || 0 : Number(cells._cost) || 0;
                    out.diff = signed(dv) + ' ' + cells._unit;
                    out.value = money(dv * cost, d.currency);
                }
            }
        }
        return out;
    }

    function signed(v) {
        var x = Math.round(Number(v) * 1000) / 1000;
        if (Math.abs(x) < 0.0005) x = 0;
        return (x > 0 ? '+' : '') + trimZeros(x.toFixed(3));
    }

    /* The two-box editor of a "big + small" line. */
    function bothEditor(cells, id) {
        if (cells._mode !== 'both' || !cells._m) return null;
        var m = cells._m;
        return function (td, value, done, info) {
            var p = partsFor(id, value, m);
            var wrap = document.createElement('span');
            wrap.className = 'sc-grid-both';
            function box(v, name) {
                var lab = document.createElement('label');
                lab.className = 'sc-grid-both__part';
                var i = document.createElement('input');
                i.type = 'text';
                i.inputMode = 'decimal';
                i.value = v;
                i.setAttribute('aria-label', (info && info.label ? info.label + ', ' : '') + name);
                var t = document.createElement('span');
                t.textContent = name;
                lab.appendChild(i);
                lab.appendChild(t);
                wrap.appendChild(lab);
                return i;
            }
            var bi = box(p.big, m.big);
            var si = box(p.small, m.small);
            td.appendChild(wrap);
            function ok(v) { return blank(v) || /^\d+(\.\d+)?$/.test(String(v).trim()); }
            return function current() {
                var b = bi.value.trim(), s = si.value.trim();
                if (!ok(b) || !ok(s)) return undefined; // not a clear number: the reading stays as it was
                var t = bothTotal(m, b, s);
                if (t !== null && t > 99999999) return undefined;
                rememberParts(id, t, b, s);
                return t;
            };
        };
    }

    function columns(d) {
        var cur = d.currency || '';
        var cols = [
            { key: 'name', label: 'Ingredient', type: 'text', readOnly: true, width: 200, help: 'The stock item on this count.' },
            { key: 'category', label: 'Category', type: 'text', readOnly: true, width: 120, filter: true, help: 'The item\'s category, from Stock Items.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 80, help: 'The unit stock is kept in.' },
            { key: 'small_unit', label: 'Small unit', type: 'text', readOnly: true, width: 140,
                sortValue: function (v, cells) { return cells._m ? v : null; },
                help: 'The item\'s smaller count measure and how many of it make one of the bigger unit (for example shot, 25 per bottle), from its count measure on Stock Items. – = no count measure.' }
        ];
        if (!d.blind) {
            cols.push({ key: 'start', label: 'In stock at start', type: 'number', readOnly: true, width: 110,
                help: 'What the system showed on hand for this item when the count was started.' });
            cols.push({ key: 'expected', label: 'Should be there', type: 'number', readOnly: true, width: 110,
                help: 'The start figure plus sales, deliveries and wastage recorded since the count started. Blank until the item is counted.' });
        }
        cols.push({ key: 'counted', label: 'Counted', type: 'number', min: 0, max: 99999999, step: 0.000001, width: 120, editor: bothEditor,
            help: 'What you physically counted, in the measure "Counted in" shows. Blank = not counted (left out when the count is submitted); 0 = none there. A "big + small" line opens two boxes (F2 or double-click). The measure is changed in List view.' });
        cols.push({ key: 'counted_in', label: 'Counted in', type: 'text', width: 150,
            help: 'The measure the reading is typed in: the item\'s own unit, its other count measure, or both (for example bottles + shots).' });
        if (d.opening) {
            cols.push({ key: 'cost', label: 'Unit cost (' + cur + ')', type: 'number', min: 0, max: 99999999, step: 0.0001, width: 120,
                help: 'What one unit of this item cost you, to 4 decimals. Needed for every item on an opening count so the stock can be valued. Changed costs are listed for checking before they are saved, and each change is kept old -> new in System Logs.' });
        }
        if (!d.blind) {
            cols.push({ key: 'diff', label: 'Difference', type: 'text', width: 120, sortValue: function (v) { return amountKey(v); },
                help: 'Counted (in the item\'s own unit) minus what should be there. A minus figure means stock is missing. A preview: the server works it out again when the readings are saved.' });
            cols.push({ key: 'value', label: 'Value (' + cur + ')', type: 'text', width: 110, sortValue: function (v) { return amountKey(v); },
                help: 'The difference times the unit cost, in money.' });
        }
        cols.push({ key: 'reason', label: 'Reason', type: 'select', width: 140, filter: true,
            options: [{ value: '', label: '-' }].concat((d.reasons || []).map(function (r) { return { value: r, label: REASON_LABELS[r] || r }; })),
            help: 'Why the count is different from what should be there (for example Spillage or Expired). Optional.' });
        cols.push({ key: 'notes', label: 'Notes', type: 'text', maxLength: 500, width: 200,
            help: 'A short note on this line, 500 characters at most.' });
        return cols;
    }

    function setVal(el, v, events) {
        if (!el || el.value === v) return false;
        el.value = v;
        events.forEach(function (t) { el.dispatchEvent(new Event(t, { bubbles: true })); });
        return true;
    }

    /* Write the grid's changes into the list inputs (as if typed there). Returns how many inputs changed. */
    function flush() {
        if (!state || !state.grid || state.data.readOnly) return 0;
        state.grid.commit();
        var form = byId('countForm');
        var rowsById = {};
        (state.data.rows || []).forEach(function (r) { rowsById[r.id] = r; });
        var n = 0;
        state.grid.getChanges().forEach(function (c) {
            var r = rowsById[c.id];
            var inp = inputsFor(form, c.id);
            if (!r || !inp) return;
            var mode = measureMode(inp, r);
            if (c.key === 'counted') {
                if (mode === 'stock' || !r.m) {
                    if (fixed(inp.actual.value, 6) !== fixed(c.new, 6)) n += setVal(inp.actual, fixed(c.new, 6), ['input', 'change']) ? 1 : 0;
                } else if (mode === 'both') {
                    var p = partsFor(c.id, c.new, r.m);
                    n += setVal(inp.big, p.big, ['input']) ? 1 : 0;
                    n += setVal(inp.small, p.small, ['input', 'change']) ? 1 : 0;
                } else {
                    var el = mode === 'big' ? inp.big : inp.small;
                    if (el && plain(el.value, 6) !== plain(c.new, 6)) n += setVal(el, plain(c.new, 6), ['input', 'change']) ? 1 : 0;
                }
            } else if (c.key === 'cost' && inp.cost) {
                state.costIds[c.id] = c.item || r.name; // remembered past clearChanges / setRows: checked at every save
                if (fixed(inp.cost.value, 4) !== fixed(c.new, 4)) n += setVal(inp.cost, fixed(c.new, 4), ['input', 'change']) ? 1 : 0;
            } else if (c.key === 'reason' && inp.reason) {
                n += setVal(inp.reason, c.new === null || c.new === undefined ? '' : String(c.new), ['change']) ? 1 : 0;
            } else if (c.key === 'notes' && inp.notes) {
                n += setVal(inp.notes, c.new === null || c.new === undefined ? '' : String(c.new), ['input', 'change']) ? 1 : 0;
            }
        });
        if (typeof window.applyStockLineFilters === 'function') {
            try { window.applyStockLineFilters(); } catch (e) {}
        }
        return n;
    }

    /* Opening count: the lines whose unit cost was changed in the grid (now or before a switch to List view) and whose
       cost input still differs from the saved cost (defaultValue), for the "check your changes" list. Costs typed only
       in the list are not in it (the list works as before). */
    function costChanges() {
        if (!state || !state.data.opening) return [];
        var form = byId('countForm');
        var out = [];
        Object.keys(state.costIds).forEach(function (id) {
            var inp = inputsFor(form, id);
            if (!inp || !inp.cost) return;
            var was = blank(inp.cost.defaultValue) ? '' : fixed(inp.cost.defaultValue, 4);
            var now = blank(inp.cost.value) ? '' : fixed(inp.cost.value, 4);
            if (was === now) return;
            out.push({ item: state.costIds[id], field: 'Unit cost', old: was, new: now, kind: 'number', price: true, decimals: 4 });
        });
        return out;
    }

    /* Action bar (Save readings, Submit...), in Grid or List view: the grid's values go into the list first, then any
       unit cost changed in the grid is checked in the review list; the form is sent only from its Save. */
    function onActionClick(e) {
        if (!state || state.data.readOnly) return;
        var btn = e.target && e.target.closest ? e.target.closest('button') : null;
        if (!btn) return;
        if (state.bypass === btn) { // the review list's Save pressed it again: already written
            state.bypass = null;
            return;
        }
        if (state.want && state.grid) {
            if (!state.grid.commit()) { // a cell still holds something that is not a clear value
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
            flush();
        }
        var costs = costChanges();
        if (!costs.length) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        window.RhSheetReview.open({
            title: 'Check the unit costs',
            changes: costs,
            onConfirm: function () {
                setTimeout(function () {
                    if (!state || !btn.isConnected) return;
                    state.bypass = btn;
                    btn.click();
                }, 0);
                return true;
            }
        });
    }

    function presence(on) {
        var box = state.presence;
        if (!box) return;
        if (on && state.grid) {
            if (!state.presenceMark) {
                state.presenceMark = document.createComment('presence');
                box.parentNode.insertBefore(state.presenceMark, box);
            }
            state.grid.toolbar.appendChild(box);
        } else if (state.presenceMark && state.presenceMark.parentNode) {
            state.presenceMark.parentNode.insertBefore(box, state.presenceMark);
        }
        if (window.RHEditPresence && typeof window.RHEditPresence.refresh === 'function') {
            try { window.RHEditPresence.refresh(); } catch (e) {}
        }
    }

    function create() {
        var d = state.data;
        var g = window.RhSheetGrid.create(state.host, {
            columns: columns(d),
            rows: rowsFrom(d),
            rowLabelKey: 'name',
            readOnly: !!d.readOnly,
            computed: computed,
            label: 'Count lines'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'sc-grid-hint';
        hint.textContent = d.readOnly
            ? 'Read only: this count cannot be changed here.'
            : 'Type or paste the readings, then use Save readings or Submit below. The measure of a line is changed in List view.';
        g.toolbar.appendChild(hint);
    }

    function apply() {
        var on = state.want && !!state.grid;
        state.host.hidden = !on;
        var form = byId('countForm');
        if (form) {
            if (on) form.setAttribute('data-sc-grid', '1');
            else form.removeAttribute('data-sc-grid');
        }
        presence(on);
    }

    function mode(on) {
        if (!state || !state.host.isConnected) {
            teardown();
            return;
        }
        if (!on && state.grid && state.want) { // grid -> list: its values go into the list inputs
            flush();
            state.grid.clearChanges();
        }
        state.want = !!on;
        if (state.want && !state.failed) {
            try {
                if (!state.grid) create();
                else state.grid.setRows(rowsFrom(state.data)); // list -> grid: what the list holds now, unsaved values included
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Count grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.action) old.action.removeEventListener('click', onActionClick, true); } catch (e) {}
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
    }

    function boot() {
        var host = byId('scGridHost');
        var bar = byId('scViewBar');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !window.RhSheetGrid || !window.RhSheetReview) return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        var form = byId('countForm');
        state = {
            host: host, bar: bar, data: d, grid: null, want: false, failed: false, sw: null, parts: {}, bypass: null, costIds: {},
            action: form ? form.querySelector('.sc-actionbar') : null,
            presence: document.querySelector('.cb-presence[data-key="stock-count"]'), presenceMark: null
        };
        if (state.action) state.action.addEventListener('click', onActionClick, true);
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Count grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockCountGrid = { boot: boot, _fixed: fixed, _bothTotal: bothTotal, _stockQty: stockQty };
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
