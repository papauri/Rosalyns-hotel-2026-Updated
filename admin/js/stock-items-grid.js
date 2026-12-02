/**
 * Stock Items sheet view (SHEET_VIEW_PLAN S4, owner FEATURE 2026-11-26). admin/stock-ingredients.php prints the rows in
 * #siGridData; this file shows them in the shared grid (js/sheet-grid.js) at 768px and wider, with a "Grid view / List
 * view" switch kept per browser. The grid only collects changes to name, category, preferred supplier, reorder point and
 * par level: Save shows the "check your changes" list (js/sheet-review.js) and only its Save posts action=grid_save (the
 * Edit form's own checks, one transaction, all or none). Quantity, unit, average cost and batches are read-only here.
 * Phones and List view keep the list. If anything here fails, the list stays as it is.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-items-view';
    var QTY_DECIMALS = 6; // stock_ingredients.reorder_point / par_level are DECIMAL(16,6)
    var FIELD = { name: 'name', category: 'category', supplier: 'preferred_supplier_id', reorder_point: 'reorder_point', par_level: 'par_level' };
    var state = null;

    function byId(id) { return document.getElementById(id); }

    /* A quantity as the database keeps it ("12.500000"; blank = 0, as the Edit form saves a blank box), so 12.5, "12.50"
       and "12.500000" compare equal and a value typed back to what it was is no change. */
    function qtyNorm(v) {
        if (v === null || v === undefined || String(v).trim() === '') return (0).toFixed(QTY_DECIMALS);
        var x = Number(String(v).replace(/,/g, ''));
        return isFinite(x) ? x.toFixed(QTY_DECIMALS) : String(v);
    }

    /* The same quantity without trailing zeros, for the cells and the review list ("12.5"). */
    function qtyShow(v) {
        var s = qtyNorm(v);
        return s.indexOf('.') >= 0 ? s.replace(/0+$/, '').replace(/\.$/, '') : s;
    }

    /* A sort key: the number, or null (blank, sorts last) when there is none. */
    /* A shown figure as a number for sorting ("1,234.5" after "12"), via the grid's own parser. */
    function amountKey(v) { return window.RhSheetGrid && window.RhSheetGrid.amountOf ? window.RhSheetGrid.amountOf(v) : null; }

    function numOrNull(v) {
        if (v === null || v === undefined || String(v).trim() === '') return null;
        var x = Number(String(v).replace(/,/g, ''));
        return isFinite(x) ? x : null;
    }

    function norm(key, v) {
        if (key === 'reorder_point' || key === 'par_level') return qtyNorm(v);
        return v === null || v === undefined ? '' : String(v).trim();
    }

    function readData() {
        var node = byId('siGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    function columns(d) {
        var sup = [{ value: '', label: 'None' }].concat((d.suppliers || []).map(function (s) { return { value: String(s.value), label: String(s.label) }; }));
        var noun = d.noun || 'stock item';
        return [
            { key: 'name', label: 'Name', type: 'text', width: 220, maxLength: 100,
                help: 'The ' + noun + ' name used everywhere: recipes, stock-in, wastage and reports. Two items cannot share a name. 100 characters at most.' },
            { key: 'category', label: 'Category', type: 'text', width: 150, maxLength: 50,
                help: 'Free-text group (for example Dairy, Spirits, Pantry). Blank is saved as General. 50 characters at most.' },
            { key: 'supplier', label: 'Preferred supplier', type: 'select', options: sup, filter: true, width: 180,
                help: 'Who you usually buy it from. The reorder list groups items by this supplier for draft purchase orders. None = no preferred supplier.' },
            { key: 'reorder_point', label: 'Reorder point', type: 'number', min: 0, max: 99999999, step: 0.000001, width: 120,
                help: 'In the item\'s own unit. At or below this the item shows as Low and goes on the reorder list. 0 = use the minimum quantity instead.' },
            { key: 'par_level', label: 'Par level', type: 'number', min: 0, max: 99999999, step: 0.000001, width: 110,
                help: 'In the item\'s own unit: the amount to have on hand after a delivery. The reorder list suggests ordering up to this.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 90,
                help: 'The unit stock is kept in. Read-only here: it is changed in the Edit form (List view) or with Change main unit.' },
            { key: 'qty', label: 'Current', type: 'text', readOnly: true, width: 110,
                sortValue: function (v, cells) { return numOrNull(cells._qty); },
                help: 'How much is on hand now, in the unit, from all active batches. An item with a count measure shows whole bottles plus the rest in shots (or its own measures). Read-only: it changes only through Stock In, Adjust, counts, sales and wastage.' },
            { key: 'per_big', label: 'Shots per bottle', type: 'text', readOnly: true, width: 130,
                sortValue: function (v, cells) { return numOrNull(cells._per_big_n); },
                help: 'How many of the smaller measure (shot, glass...) one of the item\'s bigger unit holds, from the item\'s count measure: set on the item, with Set count measure or with Fill from bottle sizes. – = no count measure. Shown on this screen only, not in the Excel export.' },
            { key: 'cost', label: 'Avg cost / unit (' + (d.currency || '') + ')', type: 'text', readOnly: true, width: 140,
                sortValue: function (v) { return amountKey(v); },
                help: 'Weighted-average cost of one unit across the batches received, to 4 decimals. Read-only: it is worked out from Stock In prices.' },
            { key: 'batches', label: 'Batches', type: 'text', readOnly: true, width: 90,
                help: 'How many batches the Batches window lists for the item (active, recent or with an expiry date near). Open Batches from List view.' }
        ];
    }

    function rowsFrom(d) {
        var meta = {};
        var rows = (d.rows || []).map(function (r) {
            meta[r.id] = { hash: String(r.hash || ''), name: String(r.name || '') };
            return {
                id: r.id,
                readOnly: r.archived ? true : undefined,
                cells: {
                    name: r.name, category: r.category, supplier: r.supplier === null || r.supplier === undefined ? '' : String(r.supplier),
                    reorder_point: qtyShow(r.reorder_point), par_level: qtyShow(r.par_level),
                    unit: r.unit, qty: r.qty, cost: r.cost, batches: String(r.batches || 0) + (r.archived ? ' (archived)' : ''),
                    per_big: r.per_big ? String(r.per_big) : '–',
                    // Sort keys only (not columns): the real quantity behind "2 bottles + 7 shots", the shots per bottle.
                    _qty: r.qty_raw === undefined ? r.qty : r.qty_raw, _per_big_n: r.per_big_n
                }
            };
        });
        return { rows: rows, meta: meta };
    }

    function supplierLabel(d, v) {
        if (v === '' || v === null || v === undefined) return 'None';
        var list = d.suppliers || [];
        for (var i = 0; i < list.length; i++) if (String(list[i].value) === String(v)) return String(list[i].label);
        return String(v);
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    /* Grid Save: the review list first; only its Save posts grid_save. On success the page reloads (the list, the
       grid and the hashes all come back from the server, with the "saved" message). */
    function save(changes) {
        var d = state.data;
        var rows = {};
        var review = [];
        changes.forEach(function (c) {
            var o = norm(c.key, c.old);
            var n = norm(c.key, c.new);
            if (o === n || !FIELD[c.key]) return; // 12.5 -> "12.500000" is not a change
            if (!rows[c.id]) rows[c.id] = { id: Number(c.id), _row_hash: state.meta[c.id] ? state.meta[c.id].hash : '' };
            rows[c.id][FIELD[c.key]] = n;
            var isQty = c.key === 'reorder_point' || c.key === 'par_level';
            review.push({
                item: c.item, field: c.field,
                old: c.key === 'supplier' ? supplierLabel(d, o) : (isQty ? qtyShow(o) : o),
                new: c.key === 'supplier' ? supplierLabel(d, n) : (isQty ? qtyShow(n) : n),
                kind: isQty ? 'number' : 'text'
            });
        });
        var list = Object.keys(rows).map(function (k) { return rows[k]; });
        if (!list.length) return Promise.resolve(true);
        note('');
        return new Promise(function (resolve) {
            window.RhSheetReview.open({
                title: 'Check your stock item changes',
                changes: review,
                onConfirm: function () {
                    var fd = new FormData();
                    fd.append('action', 'grid_save');
                    fd.append('rows_json', JSON.stringify(list));
                    fd.append('csrf_token', d.csrf || '');
                    return fetch(window.location.pathname, {
                        method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
                    }).then(function (r) {
                        return r.json().catch(function () {
                            return { ok: false, errors: ['The server did not answer clearly. Reload the page and check the items'] };
                        });
                    }, function () {
                        throw new Error('No connection to the server. Check the network and try again');
                    }).then(function (j) {
                        if (!j || !j.ok) {
                            var lines = [].concat((j && j.refused) || [], (j && j.errors) || []);
                            var msg = lines.length ? 'nothing was saved. ' + lines.join(' ') : 'please try again';
                            note(lines.length ? 'Not saved: ' + lines.join(' ') : '');
                            throw new Error(msg.replace(/\.\s*$/, ''));
                        }
                        state.leaving = true;
                        resolve(true);
                        window.location.reload();
                        return true;
                    });
                },
                onCancel: function () { resolve(false); }
            });
        });
    }

    function create() {
        var d = state.data;
        var r = rowsFrom(d);
        state.meta = r.meta;
        var g = window.RhSheetGrid.create(state.host, {
            columns: columns(d),
            rows: r.rows,
            rowLabelKey: 'name',
            readOnly: !!d.readOnly,
            onSave: d.readOnly ? undefined : save,
            label: 'Stock items'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'si-grid-hint';
        hint.textContent = d.readOnly
            ? 'View only: nothing can be changed here.'
            : 'Stock In, Adjust, Batches and the full Edit form are in List view. Archived items are grey.';
        g.toolbar.appendChild(hint);
        var n = document.createElement('span');
        n.className = 'si-grid-note';
        n.setAttribute('role', 'status');
        n.hidden = true;
        g.toolbar.appendChild(n);
        state.note = n;
    }

    /* "Also open right now" (js/edit-presence.js, api/presence.php?editing=stock-items-grid&id=1, the whole grid): in the
       grid's toolbar while the grid shows, gone in List view. js/edit-presence.js follows one box only, so the Edit form's
       own box (key stock-ingredients, one item) is unmarked while the grid shows and marked again in List view. */
    function presence(on) {
        var formBox = document.querySelector('.cb-presence[data-key="stock-ingredients"]');
        if (on && state.grid && window.RhSheetGrid.presenceBox) {
            if (!state.presenceBox) state.presenceBox = window.RhSheetGrid.presenceBox('stock-items-grid', 1);
            if (formBox) formBox.removeAttribute('data-edit-presence');
            if (!state.presenceBox.parentNode) state.grid.toolbar.appendChild(state.presenceBox);
        } else {
            if (state.presenceBox && state.presenceBox.parentNode) state.presenceBox.parentNode.removeChild(state.presenceBox);
            if (formBox) formBox.setAttribute('data-edit-presence', '');
        }
        if (window.RHEditPresence && typeof window.RHEditPresence.refresh === 'function') {
            try { window.RHEditPresence.refresh(); } catch (e) {}
        }
    }

    function apply() {
        var page = state.host.closest('.stock-ingredients-page');
        var on = state.want && !!state.grid;
        presence(on);
        state.host.hidden = !on;
        if (page) {
            if (on) page.setAttribute('data-si-grid', '1');
            else page.removeAttribute('data-si-grid');
        }
    }

    function mode(on) {
        if (!state || !state.host.isConnected) { // the page was left (in-app navigation): this switch is an old one
            teardown();
            return;
        }
        state.want = !!on;
        if (state.want && !state.grid && !state.failed) {
            try {
                create();
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Stock items grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.presenceBox && old.presenceBox.parentNode) old.presenceBox.parentNode.removeChild(old.presenceBox); } catch (e) {}
        try { var fb = document.querySelector('.cb-presence[data-key="stock-ingredients"]'); if (fb) fb.setAttribute('data-edit-presence', ''); } catch (e) {}
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
    }

    function onBeforeUnload(e) {
        if (!state || state.leaving || !state.grid || !state.host.isConnected) return;
        if (state.grid.getChanges().length) {
            e.preventDefault();
            e.returnValue = '';
        }
    }

    function boot() {
        var host = byId('siGridHost');
        var bar = byId('siViewBar');
        if (state && state.host === host) return; // already running on this page
        teardown();
        if (!host || !bar || !window.RhSheetGrid || !window.RhSheetReview) return; // no grid: the list as before
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        state = { host: host, bar: bar, data: d, grid: null, meta: {}, want: false, failed: false, sw: null, note: null, leaving: false, presenceBox: null };
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Stock items grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockItemsGrid = { boot: boot, _norm: norm, _qtyShow: qtyShow };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
