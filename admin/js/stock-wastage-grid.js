/**
 * Wastage sheet view (SHEET_VIEW_PLAN S7, owner FEATURE 2026-11-26). admin/stock-wastage.php prints every stock item in
 * #wsGridData; this file shows them in the shared grid (js/sheet-grid.js) at 768px and wider, one row per item, with a
 * "Grid view / List view" switch kept per browser.
 *
 * Only "Wasted" and "Reason" can be changed; "In stock" and "Left after" are shown, never saved. The grid never posts:
 * when "Save wastage" is pressed, the items with an amount are written into the page's own form as one line each (the
 * same fields "Add row" makes), the review list shows them, and its Save sends the form to the existing save (same
 * checks, one transaction: all lines or none). Everything is keyed by item id, never by row position. Phones and List
 * view keep the typed rows. If anything here fails, the form works as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-wastage-view';
    var Q_DECIMALS = 3; // the form's quantity box takes step 0.001
    var state = null;

    function byId(id) { return document.getElementById(id); }

    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }

    /* An amount as the form takes it: 3 decimals, no trailing zeros; blank stays blank. 2, "2.0" and "2.000" are the
       same, so an amount typed back to what it was is no change. */
    function qNorm(v) {
        if (blank(v)) return '';
        var x = Number(String(v).replace(/,/g, ''));
        if (!isFinite(x)) return String(v);
        return x.toFixed(Q_DECIMALS).replace(/0+$/, '').replace(/\.$/, '');
    }

    function positive(q) { return !blank(q) && isFinite(Number(q)) && Number(q) > 0; }

    function readData() {
        var node = byId('wsGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    function defaultReason() { return (state && state.data.reasons && state.data.reasons[0]) || ''; }

    function columns(d) {
        return [
            { key: 'name', label: 'Item', type: 'text', readOnly: true, width: 220, help: 'The stock item. Archived items are not listed.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 80, filter: true, help: 'The unit stock is kept in. Type the amount wasted in this unit.' },
            { key: 'on_hand', label: 'In stock', type: 'number', readOnly: true, width: 110,
                help: 'Stock in the store right now, in the item\'s own unit. Shown only: it changes when the wastage is saved.' },
            { key: 'q', label: 'Wasted', type: 'number', min: 0, max: 99999999, step: 0.001, width: 110,
                help: 'How much was thrown away, in the item\'s own unit (up to 3 decimals). Leave blank for items with no wastage. It cannot be more than is in stock.' },
            { key: 'reason', label: 'Reason', type: 'select', width: 170, filter: true,
                options: (d.reasons || []).map(function (r) { return { value: r, label: r }; }),
                help: 'Why it was wasted. The same reasons as the form below.' },
            { key: 'left', label: 'Left after', type: 'text', width: 140,
                help: 'In stock minus the amount wasted: what the store will hold once this is saved. Worked out here only.' }
        ];
    }

    /* The lines typed in the form now, by item id: {map, dup}. dup = the same item on two filled lines (List view only). */
    function listLines() {
        var map = {}, dup = false;
        var rows = byId('rows');
        if (!rows) return { map: map, dup: dup };
        Array.prototype.forEach.call(rows.querySelectorAll('.form-row'), function (r) {
            var s = r.querySelector('select[name="ingredient_id[]"]');
            var q = r.querySelector('input[name="quantity[]"]');
            var rs = r.querySelector('select[name="reason[]"]');
            var id = s ? String(s.value || '') : '';
            var qv = q ? q.value : '';
            if (id === '' || !positive(qv)) return;
            if (Object.prototype.hasOwnProperty.call(map, id)) dup = true;
            map[id] = { q: qNorm(qv), reason: rs ? String(rs.value || '') : '' };
        });
        return { map: map, dup: dup };
    }

    function rowsFrom(d, map) {
        var reasons = d.reasons || [];
        return (d.rows || []).map(function (r) {
            var imp = map[String(r.id)] || null;
            var reason = imp && reasons.indexOf(imp.reason) >= 0 ? imp.reason : (reasons[0] || '');
            return {
                id: r.id,
                cells: { name: r.name, unit: r.unit, on_hand: r.on_hand, q: imp ? Number(imp.q) : null, reason: reason }
            };
        });
    }

    function computed(cells) {
        var on = Number(cells.on_hand);
        if (!positive(cells.q) || !isFinite(on)) return { left: '' };
        var left = Math.round((on - Number(cells.q)) * 1000) / 1000;
        return { left: left < -0.0001 ? left.toFixed(3) + ' (more than in stock)' : left.toFixed(3) };
    }

    /* What the grid holds now, by item id: the lines it was started with, then every change on top. */
    function current() {
        var cur = {};
        Object.keys(state.base).forEach(function (id) { cur[id] = { q: state.base[id].q, reason: state.base[id].reason }; });
        if (state.grid) {
            state.grid.getChanges().forEach(function (c) {
                if (c.key !== 'q' && c.key !== 'reason') return;
                var id = String(c.id);
                if (!cur[id]) cur[id] = { q: '', reason: defaultReason() };
                cur[id][c.key] = c.key === 'q' ? qNorm(c.new) : (blank(c.new) ? defaultReason() : String(c.new));
            });
        }
        return cur;
    }

    /* The lines to save, in the page's item order: [{id, name, q, reason, cpu}] for every item with an amount above 0. */
    function lines() {
        var cur = current();
        var out = [];
        (state.data.rows || []).forEach(function (r) {
            var v = cur[String(r.id)];
            if (!v || !positive(v.q)) return;
            out.push({ id: r.id, name: r.name, q: qNorm(v.q), reason: v.reason || defaultReason(), cpu: r.cpu });
        });
        return out;
    }

    /* Estimated cost of each line: amount x the item's current cost per unit (the figure the save first records, before
       the stock batches' own cost replaces it), at 2 decimals rounded as PHP rounds (half away from zero, so a half
       cent goes the same way as the save's figures); total = the sum of the lines as shown. Estimate only. */
    function phpRound(x, d) {
        var L = window.RhSheetGrid && window.RhSheetGrid.logic;
        if (L && typeof L.phpRound === 'function') return L.phpRound(x, d);
        var f = Math.pow(10, d);
        return Math.round(x * f) / f;
    }
    function estimate(list) {
        var cents = 0;
        var per = list.map(function (l) {
            var c = Number(l.cpu), q = Number(l.q);
            var e = isFinite(c) && isFinite(q) ? Math.round(phpRound(q * c, 2) * 100) : 0;
            cents += e;
            return e / 100;
        });
        return { per: per, total: cents / 100 };
    }

    /* "MWK 1,234.50": the hotel currency, 2 decimals, thousands separators. */
    function money(v) {
        var x = Number(v);
        var p = Math.abs(x).toFixed(2).split('.');
        var s = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + p[1];
        var cur = state && state.data && state.data.currency ? String(state.data.currency) + ' ' : '';
        return (x < 0 && s !== '0.00' ? '-' : '') + cur + s;
    }

    /* Adds each line's estimated cost and the total under the shared review list. The list keeps the lines in this
       order (none is a price); if its shape is not as expected nothing is added and the review works as before. */
    function addEstimates(handle, list) {
        var box = handle && handle.el;
        if (!box || !box.querySelectorAll || !box.querySelector) return;
        var items = box.querySelectorAll('.rh-review__item');
        var ul = box.querySelector('.rh-review__list');
        if (!ul || !ul.parentNode || items.length !== list.length) return;
        // Each line must be the same item (by its name in the list) before its estimate is added; otherwise add none.
        for (var k = 0; k < items.length; k++) {
            var nm = items[k].querySelector ? items[k].querySelector('.rh-review__name') : null;
            if (!nm || String(nm.textContent).trim() !== String(list[k].name).trim()) return;
        }
        var est = estimate(list);
        for (var i = 0; i < items.length; i++) {
            var s = document.createElement('span');
            s.className = 'ws-review-est';
            s.textContent = 'Estimated cost ' + money(est.per[i]);
            items[i].appendChild(s);
        }
        var tot = document.createElement('p');
        tot.className = 'ws-review-total';
        tot.textContent = 'Estimated total ' + money(est.total);
        var why = document.createElement('p');
        why.className = 'ws-review-why';
        why.textContent = 'Estimated from each item\'s current cost per unit. The cost saved is worked out from the stock batches used, oldest first, so it can differ.';
        ul.parentNode.insertBefore(tot, ul.nextSibling);
        ul.parentNode.insertBefore(why, tot.nextSibling);
    }

    /* Write the lines into the form as the page's own rows ("Add row"); no lines = one empty row, as the page starts. */
    function writeRows(list) {
        var rows = byId('rows');
        if (!rows || typeof window.addRow !== 'function') throw new Error('the wastage form is not on the page');
        while (rows.firstChild) rows.removeChild(rows.firstChild);
        if (!list.length) { window.addRow(); return; }
        list.forEach(function (l) {
            window.addRow();
            var r = rows.lastElementChild;
            var s = r.querySelector('select[name="ingredient_id[]"]');
            var q = r.querySelector('input[name="quantity[]"]');
            var rs = r.querySelector('select[name="reason[]"]');
            s.value = String(l.id);
            q.value = l.q;
            rs.value = l.reason;
            if (String(s.value) !== String(l.id) || rs.value !== l.reason) throw new Error('an item or reason is not in the form');
        });
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    /* The browser's own check of every row in the form (and the date) before anything is sent, as the receive grid
       does. A row it refuses is hidden behind the grid, so List view is shown for now (this device's stored choice is
       kept) and the browser points at the box. */
    function formValid() {
        var form = state && state.form;
        if (!form || typeof form.checkValidity !== 'function' || form.checkValidity()) return true;
        toList();
        if (typeof form.reportValidity === 'function') form.reportValidity();
        return false;
    }

    /* "Save wastage" (also Enter in the date box) in Grid view: the grid's lines go into the form, the review list shows
       them, and only its Save sends the form. List view and phones post the typed rows as before. */
    function onSaveClick(e) {
        if (!state || state.data.readOnly || !state.want || !state.grid) return;
        var btn = e.target && e.target.closest ? e.target.closest('#wastageSaveBtn') : null;
        if (!btn) return;
        if (state.bypass) { // the review list's Save pressed it again: the form already holds the lines
            state.bypass = false;
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        if (!state.grid.commit()) return; // a cell still holds something that is not a clear value
        var list = lines();
        if (!list.length) {
            note('Type the amount wasted on at least one item.');
            return;
        }
        note('');
        try {
            writeRows(list);
        } catch (err) {
            note('The lines could not be put into the form. Switch to List view and add them there.');
            if (window.console) console.error('Wastage grid:', err);
            return;
        }
        if (!formValid()) return; // every written row (and the date) is checked first: hidden rows are never sent unchecked
        var dateEl = byId('wastage-recorded-date');
        var dateVal = dateEl ? String(dateEl.value || '').trim() : '';
        var handle = window.RhSheetReview.open({
            title: 'Check the wastage before saving',
            lines: dateVal !== '' ? ['Wastage date: ' + dateVal] : [],
            changes: list.map(function (l) {
                return { item: l.name, field: 'Wasted (' + l.reason + ')', old: '', new: l.q, kind: 'number', decimals: Q_DECIMALS };
            }),
            onConfirm: function () {
                setTimeout(function () {
                    if (!state || !btn.isConnected) return;
                    if (!formValid()) return;
                    state.bypass = true;
                    state.leaving = true;
                    btn.click();
                    setTimeout(function () { if (state) state.leaving = false; }, 3000); // the form did not leave (browser check)
                }, 0);
                return true;
            }
        });
        try {
            addEstimates(handle, list);
        } catch (err) {
            if (window.console) console.error('Wastage grid estimate:', err);
        }
    }

    function create(map) {
        var d = state.data;
        var g = window.RhSheetGrid.create(state.host, {
            columns: columns(d),
            rows: rowsFrom(d, map),
            rowLabelKey: 'name',
            readOnly: !!d.readOnly,
            computed: computed,
            label: 'Wastage by item'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'ws-grid-hint';
        hint.textContent = d.readOnly
            ? 'View only: wastage cannot be recorded here.'
            : 'Type the amount wasted next to each item, pick the reason, then press Save wastage below.';
        g.toolbar.appendChild(hint);
    }

    function apply() {
        var on = state.want && !!state.grid;
        state.host.hidden = !on;
        if (state.form) {
            if (on) state.form.setAttribute('data-ws-grid', '1');
            else state.form.removeAttribute('data-ws-grid');
        }
    }

    /* List view for now (a duplicate item, or a box the browser refuses): never stored as this device's choice. */
    function toList() {
        if (state && state.sw && typeof state.sw.show === 'function') { state.sw.show('list'); return; }
        var b = state && state.sw && state.sw.el.querySelector ? state.sw.el.querySelector('[data-view="list"]') : null;
        if (b) b.click();
    }

    function mode(on) {
        if (!state || !state.host.isConnected) {
            teardown();
            return;
        }
        if (!on && state.grid && state.want) { // grid -> list: its lines become the form's rows
            state.grid.commit();
            try {
                writeRows(lines());
                state.grid.clearChanges();
                state.base = {};
            } catch (err) {
                if (window.console) console.error('Wastage grid:', err);
            }
        }
        state.want = !!on;
        note('');
        if (state.want && !state.failed) {
            var imp = listLines();
            if (imp.dup) { // one row per item in the grid: two lines for the same item stay in the list
                state.want = false;
                apply();
                toList();
                note('The same item is on two lines below, so the list stays. Combine them to use Grid view.');
                return;
            }
            try {
                state.base = imp.map;
                if (!state.grid) create(imp.map);
                else state.grid.setRows(rowsFrom(state.data, imp.map)); // list -> grid: what the form holds now
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Wastage grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.form) old.form.removeEventListener('click', onSaveClick, true); } catch (e) {}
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
        var host = byId('wsGridHost');
        var bar = byId('wsViewBar');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !window.RhSheetGrid || !window.RhSheetReview || typeof window.addRow !== 'function') return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        state = { host: host, bar: bar, data: d, grid: null, want: false, failed: false, sw: null, base: {}, bypass: false,
            leaving: false, form: byId('wastageForm'), note: byId('wsGridNote') };
        if (state.form) state.form.addEventListener('click', onSaveClick, true);
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Wastage grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockWastageGrid = { boot: boot, _qNorm: qNorm, _estimate: estimate };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
