/**
 * Receive sheet view (SHEET_VIEW_PLAN S9, owner FEATURE 2026-11-26). admin/purchase-orders.php prints the read-only facts
 * of each order line in #rcGridData; this file shows the lines in the shared grid (js/sheet-grid.js) at 768px and wider,
 * with a "Grid view / List view" switch kept per browser.
 *
 * The grid never posts. Its "Receive now", "Price on invoice", "Over-delivery note" and "Expiry" cells are written into
 * the page's own receive inputs (found by order line id, never by row position), and "Receive stock" sends the form to
 * the existing receive (same checks, one transaction: every line or none). At 768px and wider, in Grid view and in List
 * view, "Receive stock" first shows the review list: every quantity being received (with its expiry date and
 * over-delivery note) and every invoice price the save will log as different from the order (the save's own rounding);
 * only its Save sends the form. Phones keep the old "Receive the entered quantities?" question.
 * Ordered, received, outstanding and the order price are shown only. If anything here fails, the form works as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-po-receive-view';
    var Q_DEC = 3; // receive_qty takes step 0.001
    var C_DEC = 4; // receive_cost takes step 0.0001
    var state = null;

    function byId(id) { return document.getElementById(id); }
    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }

    /* A number as the inputs take it: fixed decimals, no trailing zeros; blank stays blank. "2", "2.0" and "2.000" are
       the same, so a value typed back to what it was is no change. */
    function norm(v, d) {
        if (blank(v)) return '';
        var x = Number(String(v).replace(/,/g, ''));
        if (!isFinite(x)) return String(v);
        return x.toFixed(d).replace(/0+$/, '').replace(/\.$/, '');
    }
    function num(v) { return blank(v) ? null : Number(String(v).replace(/,/g, '')); }
    function round(x, d) { var f = Math.pow(10, d); return Math.round(x * f) / f; }
    /* PHP's round() (half away from zero, as the save rounds), from the shared engine; plain rounding if it is missing. */
    function phpRound(x, d) {
        var L = window.RhSheetGrid && window.RhSheetGrid.logic;
        return L && typeof L.phpRound === 'function' ? L.phpRound(x, d) : round(x, d);
    }
    /* True when the save will log this invoice price as different from the order: the same rule as the save
       (purchase-orders.php): per unit = round(price / pack size, 4) for a pack price, round(price, 4) otherwise, then
       both written at 4 decimals the way PHP's number_format does. */
    function priceDiffers(c, cp, unitCost) {
        var perUnit = phpRound(cp > 0 ? c / cp : c, C_DEC);
        return phpRound(perUnit, C_DEC).toFixed(C_DEC) !== phpRound(Number(unitCost), C_DEC).toFixed(C_DEC);
    }

    function readData() {
        var node = byId('rcGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    /* The page's inputs for one order line, found by its id. */
    function lineInputs(id) {
        var form = state && state.form;
        if (!form) return null;
        var idEl = form.querySelector('input[name="line_id[]"][value="' + String(parseInt(id, 10)) + '"]');
        var tr = idEl && idEl.closest ? idEl.closest('tr') : null;
        if (!tr) return null;
        var get = function (n) { return tr.querySelector('[name="' + n + '[]"]'); };
        return { q: get('receive_qty'), qi: get('receive_qty_in'), c: get('receive_cost'), ci: get('receive_cost_in'),
            e: get('expiry_date'), n: get('over_note') };
    }

    function packOf(r, inEl) { return r.pack > 0 && inEl && inEl.value === 'pack' ? Number(r.pack) : 0; }
    function measure(r, pack) { return pack > 0 ? (r.pack_name || 'pack') + 's' : (r.unit || 'unit'); }
    function measureOne(r, pack) { return pack > 0 ? (r.pack_name || 'pack') : (r.unit || 'unit'); }

    function columns(d) {
        var cur = d.currency || '';
        return [
            { key: 'name', label: 'Item', type: 'text', readOnly: true, width: 220, help: 'The item on this order line, with its unit.' },
            { key: 'ordered', label: 'Ordered', type: 'text', readOnly: true, width: 130,
                help: 'How much was asked of the supplier on this line. Lines bought in packs show the packs and the units.' },
            { key: 'received', label: 'Received so far', type: 'number', readOnly: true, width: 120,
                help: 'How much of this line was booked in before this delivery, in the item\'s own unit.' },
            { key: 'out', label: 'Outstanding', type: 'text', readOnly: true, width: 150,
                help: 'Ordered minus received so far, in the item\'s own unit: what is still due.' },
            { key: 'q', label: 'Receive now', type: 'number', min: 0, max: 99999999, step: 0.001, width: 110,
                help: 'How much arrived in this delivery, in the measure shown next to it (packs or units, up to 3 decimals). Saving adds it to stock. More than outstanding needs an over-delivery note.' },
            { key: 'q_in', label: 'In', type: 'text', readOnly: true, width: 90,
                help: 'The measure "Receive now" is typed in. Pack lines can be switched to units in List view.' },
            { key: 'c', label: 'Price on invoice', type: 'number', min: 0, max: 999999999, step: 0.0001, width: 130,
                help: 'The price on the supplier\'s invoice (' + cur + ', up to 4 decimals) per the measure shown next to it. It sets the cost of the stock received; the order is not changed. A price different from the order is listed for checking and logged.' },
            { key: 'c_in', label: 'Per', type: 'text', readOnly: true, width: 90,
                help: 'What the invoice price is for: one pack or one unit. Pack lines can be switched in List view.' },
            { key: 'order_price', label: 'Order price', type: 'text', readOnly: true, width: 130,
                help: 'The price agreed on the order, in the same measure as "Per". Shown only.' },
            { key: 'n', label: 'Over-delivery note', type: 'text', width: 200,
                help: 'Only when more than outstanding arrived: why (at least 5 characters). Kept with the line.' },
            { key: 'e', label: 'Expiry', type: 'text', width: 120,
                help: 'Use-by date of this delivery as YYYY-MM-DD, or blank if it has none.' },
            { key: 'value', label: 'Value', type: 'text', width: 120,
                help: 'Receive now times the invoice price, in ' + cur + ': the cost this delivery adds to stock. Worked out here only.' }
        ];
    }

    /* One grid row per order line, from the facts printed by the page and what its inputs hold now. */
    function rowsFrom(d) {
        var base = {};
        var rows = [];
        (d.rows || []).forEach(function (r) {
            var f = lineInputs(r.id);
            if (!f || !f.q) return;
            var qp = packOf(r, f.qi), cp = packOf(r, f.ci);
            var outIn = qp > 0 ? Number(r.out) / qp : Number(r.out);
            var orderIn = cp > 0 ? Number(r.unit_cost) * cp : Number(r.unit_cost);
            var cells = {
                name: r.name, ordered: r.ordered, received: Number(r.received),
                out: Number(r.out) > 0.0001 ? norm(r.out, Q_DEC) + ' ' + (r.unit || '') + (qp > 0 ? ' (' + norm(outIn, Q_DEC) + ' ' + measure(r, qp) + ')' : '') : 'fully received',
                q: num(f.q.value), q_in: measure(r, qp),
                c: f.c ? num(f.c.value) : null, c_in: 'per ' + measureOne(r, cp),
                order_price: norm(orderIn, C_DEC),
                n: f.n ? f.n.value : '', e: f.e ? f.e.value : '',
                qpack: qp, cpack: cp
            };
            base[String(r.id)] = { q: norm(f.q.value, Q_DEC), c: f.c ? norm(f.c.value, C_DEC) : '', n: cells.n, e: cells.e };
            rows.push({ id: r.id, cells: cells, readOnly: f.c ? false : ['c'] });
        });
        state.base = base;
        return rows;
    }

    function computed(cells) {
        var q = num(cells.q), c = num(cells.c);
        if (q === null || c === null || !isFinite(q) || !isFinite(c) || q <= 0) return { value: '' };
        var units = cells.qpack > 0 ? q * cells.qpack : q;
        var perUnit = cells.cpack > 0 ? c / cells.cpack : c;
        return { value: round(units * perUnit, 2).toFixed(2) };
    }

    /* What the grid holds now, by line id: the values it was started with, then every change on top. */
    function current() {
        var cur = {};
        Object.keys(state.base).forEach(function (id) {
            var b = state.base[id];
            cur[id] = { q: b.q, c: b.c, n: b.n, e: b.e };
        });
        if (state.grid) {
            state.grid.getChanges().forEach(function (ch) {
                var id = String(ch.id);
                if (!cur[id] || !/^(q|c|n|e)$/.test(ch.key)) return;
                if (ch.key === 'q') cur[id].q = norm(ch.new, Q_DEC);
                else if (ch.key === 'c') cur[id].c = norm(ch.new, C_DEC);
                else cur[id][ch.key] = blank(ch.new) ? '' : String(ch.new).trim();
            });
        }
        return cur;
    }

    function validDate(s) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return false;
        var t = new Date(s + 'T00:00:00Z');
        return !isNaN(t.getTime()) && t.toISOString().slice(0, 10) === s;
    }

    /* Write what the grid holds into the page's inputs (by line id). Throws with a message the user can act on. */
    function flush() {
        var cur = current();
        (state.data.rows || []).forEach(function (r) {
            var v = cur[String(r.id)];
            if (!v) return;
            var f = lineInputs(r.id);
            if (!f || !f.q) throw new Error('The line "' + r.name + '" is not in the form.');
            if (v.e !== '' && !validDate(v.e)) throw new Error('"' + r.name + '": the expiry date must be written as YYYY-MM-DD.');
            if (norm(f.q.value, Q_DEC) !== v.q) f.q.value = v.q;
            if (f.c && norm(f.c.value, C_DEC) !== v.c) f.c.value = v.c;
            if (f.n && f.n.value !== v.n) f.n.value = v.n.slice(0, 200);
            if (f.e && f.e.value !== v.e) f.e.value = v.e;
            if (norm(f.q.value, Q_DEC) !== v.q || (f.c && norm(f.c.value, C_DEC) !== v.c) || (f.e && f.e.value !== v.e)) {
                throw new Error('"' + r.name + '": a value could not be put into the form.');
            }
        });
    }

    /* The review list from the page's inputs: every quantity being received, then every invoice price that differs
       from the order (per unit, 4 decimals, the same test the save logs). [] = no line has a quantity. */
    function reviewChanges() {
        var out = [];
        (state.data.rows || []).forEach(function (r) {
            var f = lineInputs(r.id);
            if (!f || !f.q) return;
            var q = num(f.q.value);
            if (q === null || !isFinite(q) || q <= 0) return;
            var qp = packOf(r, f.qi), cp = packOf(r, f.ci);
            var outIn = qp > 0 ? Number(r.out) / qp : Number(r.out);
            var units = qp > 0 ? q * qp : q;
            var over = units > Number(r.out) + 0.0001;
            var extra = [];
            var ev = f.e ? String(f.e.value || '').trim() : '';
            var nv = f.n ? String(f.n.value || '').trim() : '';
            if (ev !== '') extra.push('Expiry ' + ev);
            if (nv !== '') extra.push('Over-delivery note: ' + nv);
            out.push({ item: r.name, field: 'Receive now (' + measure(r, qp) + ')' + (over ? ', more than outstanding' : ''),
                old: norm(outIn, Q_DEC) || '0', new: norm(q, Q_DEC), kind: 'number', decimals: Q_DEC, note: extra.join('; ') });
            var c = f.c ? num(f.c.value) : null;
            if (c === null || !isFinite(c)) return;
            if (!priceDiffers(c, cp, r.unit_cost)) return;
            var orderIn = cp > 0 ? Number(r.unit_cost) * cp : Number(r.unit_cost);
            out.push({ item: r.name, field: 'Price per ' + measureOne(r, cp) + ' on invoice',
                old: norm(orderIn, C_DEC), new: norm(c, C_DEC), kind: 'number', price: true, decimals: C_DEC });
        });
        return out;
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    /* List view for now (to show the browser's own message on an input): never stored as this device's choice. */
    function toList() {
        if (state && state.sw && typeof state.sw.show === 'function') { state.sw.show('list'); return; }
        var b = state && state.sw && state.sw.el.querySelector ? state.sw.el.querySelector('[data-view="list"]') : null;
        if (b) b.click();
    }

    function send(btn) {
        var form = state.form;
        if (form.checkValidity && !form.checkValidity()) { // the browser's own check needs the inputs in view
            if (state.want) toList();
            if (form.reportValidity) form.reportValidity();
            return;
        }
        state.leaving = true;
        setTimeout(function () { if (state) state.leaving = false; }, 3000); // the form did not leave
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(btn); // runs the page's onsubmit (rcPackLines); no second question
        } else {
            state.bypass = true;
            btn.click();
        }
    }

    /* "Receive stock" (also Enter in a receive box) at 768px and wider: the grid's values go into the inputs, the
       review list shows the quantities and changed prices, and only its Save sends the form. */
    function onReceiveClick(e) {
        if (!state || state.data.readOnly || state.failed || !window.RhSheetGrid.wanted()) return;
        var btn = e.target && e.target.closest ? e.target.closest('#rcReceiveBtn') : null;
        if (!btn) return;
        if (state.bypass) { state.bypass = false; return; }
        if (state.want && state.grid) {
            if (!state.grid.commit()) { e.preventDefault(); e.stopPropagation(); return; }
            try {
                flush();
            } catch (err) {
                e.preventDefault();
                e.stopPropagation();
                note(err && err.message ? err.message : 'The grid could not fill the form. Use List view.');
                return;
            }
        }
        var list = reviewChanges();
        if (!list.length) return; // nothing to receive: the page's own question and the save's message, as before
        e.preventDefault();
        e.stopPropagation(); // the button's own confirm() does not run: the review list replaces it
        note('');
        window.RhSheetReview.open({
            title: 'Check this delivery before receiving it',
            changes: list,
            onConfirm: function () {
                setTimeout(function () { if (state && btn.isConnected) send(btn); }, 0);
                return true;
            }
        });
    }

    function create() {
        var d = state.data;
        var g = window.RhSheetGrid.create(state.host, {
            columns: columns(d),
            rows: rowsFrom(d),
            rowLabelKey: 'name',
            readOnly: !!d.readOnly,
            computed: computed,
            label: 'Receive against ' + (d.reference || 'this order')
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'rc-grid-hint';
        hint.textContent = d.readOnly
            ? 'View only: stock cannot be received here.'
            : 'Type what arrived and the invoice price on each line, then press Receive stock below.';
        g.toolbar.appendChild(hint);
    }

    function apply() {
        var on = state.want && !!state.grid;
        state.host.hidden = !on;
        if (on) state.form.setAttribute('data-rc-grid', '1');
        else state.form.removeAttribute('data-rc-grid');
    }

    function mode(on) {
        if (!state || !state.host.isConnected) { teardown(); return; }
        note('');
        if (!on && state.grid && state.want) { // grid -> list: its values go into the inputs
            state.grid.commit();
            try {
                flush();
                state.grid.clearChanges();
            } catch (err) {
                note(err && err.message ? err.message : 'Some grid values could not be put into the form.');
            }
        }
        state.want = !!on;
        if (state.want && !state.failed) {
            try {
                if (!state.grid) create();
                else state.grid.setRows(rowsFrom(state.data)); // list -> grid: what the inputs hold now
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Receive grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.form) old.form.removeEventListener('click', onReceiveClick, true); } catch (e) {}
        try { if (old.form) old.form.removeAttribute('data-rc-grid'); } catch (e) {}
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
    }

    function onBeforeUnload(e) {
        if (!state || state.leaving || !state.grid || !state.want || !state.host.isConnected) return;
        if (state.grid.getChanges().length) {
            e.preventDefault();
            e.returnValue = '';
        }
    }

    function boot() {
        var host = byId('rcGridHost');
        var bar = byId('rcViewBar');
        var form = byId('receiveForm');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !form || !window.RhSheetGrid || !window.RhSheetReview) return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        state = { host: host, bar: bar, form: form, data: d, grid: null, want: false, failed: false, sw: null, base: {},
            bypass: false, leaving: false, note: byId('rcGridNote') };
        form.addEventListener('click', onReceiveClick, true);
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Receive grid switch could not start:', e);
            teardown();
        }
    }

    window.RhPoReceiveGrid = { boot: boot, _norm: norm };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
