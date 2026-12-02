/**
 * Reorder / Buying sheet view (SHEET_VIEW_PLAN S5, owner FEATURE 2026-11-26). admin/stock-reorder.php prints the
 * suggested lines in #roGridData; this file shows them in the shared grid (js/sheet-grid.js) at 768px and wider, with a
 * "Grid view / List view" switch kept per browser.
 *
 * Only the order amount can be changed (whole packs for items bought in packs, otherwise the item's own unit; 0 = leave
 * the item off the order). The grid never posts: when a supplier's own "Create draft PO" button is pressed, that
 * supplier's packed lines (lines_json[]) are written again from the page's lines with the amounts from the grid, and
 * the existing form posts them to purchase-orders.php (create_from_reorder, its own checks). Nothing is stock until it
 * is received. Phones and List view keep the list. If anything here fails, the list and its buttons work as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-reorder-view';
    var Q_DECIMALS = 3; // the page suggests to 3 decimals
    var state = null;

    function byId(id) { return document.getElementById(id); }

    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }
    /* A shown amount ("1,234.50") as a number for sorting, via the grid's own parser. */
    function amountKey(v) { return window.RhSheetGrid && window.RhSheetGrid.amountOf ? window.RhSheetGrid.amountOf(v) : null; }

    /* An amount as the order takes it: 3 decimals, no trailing zeros; blank = 0 (left off the order). 2, "2.0" and
       "2.000" are the same, so an amount typed back to the suggestion is no change. */
    function qNorm(v) {
        if (blank(v)) return '0';
        var x = Number(String(v).replace(/,/g, ''));
        if (!isFinite(x)) return String(v);
        var s = x.toFixed(Q_DECIMALS);
        return s.replace(/0+$/, '').replace(/\.$/, '');
    }

    function money(v, cur) {
        var x = Number(v);
        if (!isFinite(x)) return '';
        return (cur ? cur + ' ' : '') + x.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function readData() {
        var node = byId('roGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    function columns(d) {
        var cur = d.currency || '';
        return [
            { key: 'supplier', label: 'Supplier', type: 'text', readOnly: true, filter: true, width: 170,
                help: 'The item\'s preferred supplier. Each supplier gets its own draft order from its "Create draft PO" button below the grid. Unassigned and inactive suppliers cannot be ordered from.' },
            { key: 'name', label: 'Item', type: 'text', readOnly: true, width: 200, help: 'The stock item at or below its reorder point.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 80, help: 'The unit stock is kept in.' },
            { key: 'on_hand', label: 'On hand', type: 'number', readOnly: true, width: 100, help: 'Stock in the store right now, in the item\'s own unit.' },
            { key: 'reorder', label: 'Reorder pt', type: 'number', readOnly: true, width: 100,
                help: 'The low-stock line: the item\'s reorder point if set, otherwise its minimum quantity.' },
            { key: 'par', label: 'Par', type: 'number', readOnly: true, width: 90, help: 'The target to top up to: the par level if set, otherwise twice the reorder point.' },
            { key: 'on_order', label: 'On order', type: 'number', readOnly: true, width: 100,
                help: 'Still to arrive on purchase orders that are sent or part-received. Draft orders are not counted.' },
            { key: 'q', label: 'Order', type: 'number', min: 0, max: 99999999, step: 0.001, width: 110,
                help: 'How much to put on the draft order, in the measure "Order in" shows. Starts at the suggestion (par minus on hand minus on order; whole packs for items bought in packs). 0 = leave the item off the order. The draft can still be changed on Purchase Orders.' },
            { key: 'in_label', label: 'Order in', type: 'text', readOnly: true, width: 150,
                help: 'Packs (with how many units each holds) for items bought in packs, otherwise the item\'s own unit.' },
            { key: 'est', label: 'Est. cost (' + cur + ')', type: 'text', width: 120, sortValue: function (v) { return amountKey(v); },
                help: 'Order amount times the current price of one pack or unit. The real invoice may differ.' }
        ];
    }

    function rowsFrom(d) {
        return (d.rows || []).map(function (r) {
            return {
                id: r.id,
                readOnly: r.locked ? true : undefined,
                cells: {
                    supplier: r.supplier, name: r.name + (r.never ? ' (not yet stocked)' : ''), unit: r.unit,
                    on_hand: r.on_hand, reorder: r.reorder, par: r.par, on_order: r.on_order,
                    q: Number(r.q), in_label: r.in_label, _c: r.c
                }
            };
        });
    }

    function computed(cells) {
        var d = state ? state.data : {};
        var q = blank(cells.q) ? 0 : Number(cells.q);
        var c = blank(cells._c) ? 0 : Number(cells._c);
        return { est: isFinite(q) && isFinite(c) ? money(Math.round(q * c * 100) / 100, '') : '' };
    }

    /* Amounts changed in the grid, by item id ("0" = left off). Values typed back to the suggestion are left out. */
    function changedAmounts() {
        var out = {};
        if (!state || !state.grid) return out;
        state.grid.getChanges().forEach(function (c) {
            if (c.key !== 'q') return;
            if (qNorm(c.old) === qNorm(c.new)) return;
            out[c.id] = qNorm(c.new);
        });
        return out;
    }

    function note() {
        if (!state || !state.note) return;
        var n = Object.keys(changedAmounts()).length;
        var listMode = !state.want || !state.grid;
        if (n && listMode) {
            state.note.textContent = n + (n === 1 ? ' amount' : ' amounts') + ' changed in Grid view will be used when you press Create draft PO.';
            state.note.hidden = false;
        } else {
            state.note.textContent = '';
            state.note.hidden = true;
        }
    }

    /* A supplier's "Create draft PO": that supplier's packed lines are written again with the grid's amounts (50 per
       field, as the page packs them). The form then posts as it always does. */
    function onSubmit(e) {
        var form = e.target;
        if (!state || !form || !form.getAttribute || !form.hasAttribute('data-ro-supplier')) return;
        if (state.grid && !state.grid.commit()) { // a cell still holds something that is not a clear amount
            e.preventDefault();
            e.stopImmediatePropagation();
            return;
        }
        var amounts = changedAmounts();
        state.leaving = true;
        if (!Object.keys(amounts).length) return; // nothing changed: the page's own lines go as they are
        var sid = Number(form.getAttribute('data-ro-supplier'));
        var lines = [];
        (state.data.rows || []).forEach(function (r) {
            if (Number(r.sid) !== sid) return;
            var q = Object.prototype.hasOwnProperty.call(amounts, r.id) ? amounts[r.id] : String(r.q);
            lines.push({ id: r.id, 'in': r['in'], q: q, c: String(r.c) });
        });
        form.querySelectorAll('input[name="lines_json[]"]').forEach(function (el) { el.remove(); });
        var btn = form.querySelector('button[type="submit"], button:not([type])');
        for (var i = 0; i < lines.length; i += 50) {
            var h = document.createElement('input');
            h.type = 'hidden';
            h.name = 'lines_json[]';
            h.value = JSON.stringify(lines.slice(i, i + 50));
            form.insertBefore(h, btn || null);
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
            label: 'Items to reorder'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'ro-grid-hint';
        hint.textContent = d.readOnly
            ? 'View only: the amounts cannot be changed here.'
            : 'Change the amounts, then press Create draft PO for the supplier below. 0 leaves an item off. Grey rows have no active supplier.';
        g.toolbar.appendChild(hint);
    }

    /* "Also open right now" (js/edit-presence.js, api/presence.php?editing=stock-reorder&id=1, the whole grid): in the
       grid's toolbar while the grid shows, gone in List view. A warning only. */
    function presence(on) {
        if (on && state.grid && window.RhSheetGrid.presenceBox) {
            if (!state.presenceBox) state.presenceBox = window.RhSheetGrid.presenceBox('stock-reorder', 1);
            if (!state.presenceBox.parentNode) state.grid.toolbar.appendChild(state.presenceBox);
        } else if (state.presenceBox && state.presenceBox.parentNode) {
            state.presenceBox.parentNode.removeChild(state.presenceBox);
        }
        if (window.RHEditPresence && typeof window.RHEditPresence.refresh === 'function') {
            try { window.RHEditPresence.refresh(); } catch (e) {}
        }
    }

    function apply() {
        var on = state.want && !!state.grid;
        presence(on);
        state.host.hidden = !on;
        if (state.groups) {
            if (on) state.groups.setAttribute('data-ro-grid', '1');
            else state.groups.removeAttribute('data-ro-grid');
        }
        note();
    }

    function mode(on) {
        if (!state || !state.host.isConnected) {
            teardown();
            return;
        }
        if (!on && state.grid) state.grid.commit();
        state.want = !!on;
        if (state.want && !state.grid && !state.failed) {
            try {
                create();
            } catch (e) {
                state.failed = true;
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.sw) state.sw.el.hidden = true;
                if (window.console) console.error('Reorder grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { document.removeEventListener('submit', onSubmit, true); } catch (e) {}
        try { if (old.presenceBox && old.presenceBox.parentNode) old.presenceBox.parentNode.removeChild(old.presenceBox); } catch (e) {}
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
    }

    function onBeforeUnload(e) {
        if (!state || state.leaving || !state.grid || !state.host.isConnected) return;
        if (Object.keys(changedAmounts()).length) {
            e.preventDefault();
            e.returnValue = '';
        }
    }

    function boot() {
        var host = byId('roGridHost');
        var bar = byId('roViewBar');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !window.RhSheetGrid) return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        state = { host: host, bar: bar, data: d, grid: null, want: false, failed: false, sw: null, leaving: false,
            groups: byId('roGroups'), note: byId('roGridNote'), presenceBox: null };
        document.addEventListener('submit', onSubmit, true);
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Reorder grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockReorderGrid = { boot: boot, _qNorm: qNorm };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
