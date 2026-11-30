/**
 * Fix crate prices, grid view (owner FEATURE 2026-11-30). admin/stock-cost-fix.php prints the read-only facts of every
 * item in #scf-grid-data; this file shows the items the page's filters list in the shared grid (js/sheet-grid.js) at
 * 768px and wider, with a "Grid view / List view" switch kept per browser. Phones keep the list.
 *
 * The grid never posts and never saves. "Units in one crate/case" and "Pack name" are written straight into the list's
 * own boxes (found by item id, never by row position) after every edit, paste, fill or undo, so the counters, Preview
 * and the Assistant's suggestions all work on the same boxes. Preview and Confirm stay the page's existing save:
 * every item or none, logged old -> new per item by the save itself.
 * Before Confirm (768px and wider, from either view) the review list shows each item's price of one, now -> after
 * (the figure the preview worked out, batch ticks included), marking "Check this price" on big moves; only its Save
 * sends the confirm form. If anything here fails, the list works as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-cost-fix-view';
    var PACK_MAX = 30; // rh_scf_clean_pack
    var state = null;
    var confirmBypass = false;

    function byId(id) { return document.getElementById(id); }
    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }
    function fmt4(v) {
        var x = Number(v);
        if (!isFinite(x)) return '';
        return x.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
    }
    function amount(v) { return window.RhSheetGrid && window.RhSheetGrid.amountOf ? window.RhSheetGrid.amountOf(v) : null; }
    function nValid(s) {
        s = String(s).trim();
        if (!/^\d{1,5}$/.test(s)) return false;
        var v = parseInt(s, 10);
        return v >= 2 && v <= 99999;
    }
    function charCount(s) { return Array.from ? Array.from(String(s)).length : String(s).length; }

    function readData() {
        var node = byId('scf-grid-data');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    /* The list's row for one item, found by its id. */
    function listRow(id) {
        return document.querySelector('#scf-table tr[data-scf-row][data-id="' + String(parseInt(id, 10)) + '"]');
    }

    function columns(cur) {
        return [
            { key: 'name', label: 'Item', type: 'text', readOnly: true, width: 220,
                help: 'The stock item. Only items with a price are listed, as in List view.' },
            { key: 'category', label: 'Category', type: 'text', readOnly: true, width: 140, filter: true,
                help: 'The item\'s stock category.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 90, filter: true,
                help: 'The unit the item is counted and priced in (one bottle, one can...).' },
            { key: 'qty', label: 'In stock', type: 'number', readOnly: true, width: 100,
                help: 'How many are in stock now, in the item\'s unit. Quantities do not change here.' },
            { key: 'reason', label: 'Why it may be a case price', type: 'text', readOnly: true, width: 240,
                help: 'Why this hotel\'s own records suggest the price is for a whole crate (the same note as "May be a case price" in List view). Blank = nothing points that way.' },
            { key: 'n', label: 'Units in one crate/case', type: 'number', min: 2, max: 99999, step: 1, width: 130,
                help: 'How many bottles or cans are in one crate (a whole number, 2 or more). Leave blank if the price is already for one. Nothing is saved until Preview and Confirm.' },
            { key: 'pack', label: 'Pack name', type: 'text', width: 120,
                help: 'What the pack is called, saved on the item (up to 30 characters); blank means crate.' },
            { key: 'now', label: 'Price of one now', type: 'text', readOnly: true, width: 130,
                sortValue: function (v) { return amount(v); },
                help: 'The price stored for one bottle or can (one of the item\'s unit) today, in ' + cur + '.' },
            { key: 'value', label: 'Value now', type: 'money', readOnly: true, width: 130,
                help: 'In stock times the price of one now, in ' + cur + '.' },
            { key: 'after', label: 'Price of one after (about)', type: 'text', width: 150,
                sortValue: function (v) { return amount(v); },
                help: 'The price now divided by the crate size, in ' + cur + ', worked out here only. Preview shows the exact figure: when some batches keep their price it is the average over the stock held.' }
        ];
    }

    /* One grid row per item the page's filters list now, in the list's order, from the facts and what its boxes hold. */
    function rowsFrom() {
        var rows = [];
        state.orig = {};
        Array.prototype.forEach.call(document.querySelectorAll('#scf-table tbody tr[data-scf-row]'), function (tr) {
            if (tr.getAttribute('data-filter-hidden') === '1') return;
            var id = String(parseInt(tr.getAttribute('data-id'), 10));
            var f = state.facts[id];
            var nEl = tr.querySelector('.scf-n'), pEl = tr.querySelector('.scf-pack');
            if (!f || !nEl || !pEl) return;
            var nv = nEl.value.trim();
            state.orig[id] = { n: nv, src: nEl.getAttribute('data-src') };
            rows.push({ id: Number(id), cells: {
                name: f.name, category: f.category, unit: f.unit, qty: Number(f.qty), reason: f.reason || '',
                n: nValid(nv) ? parseInt(nv, 10) : null, pack: pEl.value, now: fmt4(f.cost), value: Number(f.value),
                _id: id, _cost: Number(f.cost)
            } });
        });
        return rows;
    }

    /* Puts one row's crate size and pack name into the list's boxes. A size typed back to what the box held keeps the
       box's mark (a suggestion or the CSV); any other size is the person's own. */
    function sync(id, n, pack) {
        var tr = listRow(id);
        if (!tr) return;
        var nEl = tr.querySelector('.scf-n'), pEl = tr.querySelector('.scf-pack');
        if (!nEl) return;
        var nv = blank(n) ? '' : String(n).trim();
        var pv = pack === null || pack === undefined ? '' : String(pack);
        state.syncing = true;
        try {
            if (pEl && pEl.value !== pv) pEl.value = pv;
            if (nEl.value.trim() !== nv) {
                nEl.value = nv;
                var o = state.orig[id];
                if (o && o.src && nv === o.n) nEl.setAttribute('data-src', o.src);
                else nEl.removeAttribute('data-src');
                nEl.dispatchEvent(new Event('input', { bubbles: true })); // the page's counters and Preview button
            }
        } finally {
            state.syncing = false;
        }
    }

    /* After each edit the grid works this out again: the rough new price of one, and the list's boxes are kept in step. */
    function computed(cells) {
        var after = '';
        var n = Number(cells.n);
        if (!blank(cells.n) && isFinite(n) && n >= 2 && isFinite(cells._cost)) after = fmt4(Math.round(cells._cost / n * 10000) / 10000);
        if (state && !state.loading && cells._id) sync(cells._id, cells.n, cells.pack);
        return { after: after };
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    function toList() {
        var b = state && state.sw && state.sw.el.querySelector ? state.sw.el.querySelector('[data-view="list"]') : null;
        if (b) b.click();
    }

    function load() {
        state.loading = true;
        try { state.grid.setRows(rowsFrom()); } finally { state.loading = false; }
    }

    function create() {
        state.loading = true;
        try {
            state.grid = window.RhSheetGrid.create(state.host, {
                columns: columns(state.data.currency || ''),
                rows: rowsFrom(),
                rowLabelKey: 'name',
                computed: computed,
                label: 'Crate sizes'
            });
        } finally {
            state.loading = false;
        }
        var hint = document.createElement('span');
        hint.className = 'scf-grid-hint';
        hint.textContent = 'Type the units in one crate where the price is for a whole crate, then press Preview below. The page filters above choose the rows.';
        state.grid.toolbar.appendChild(hint);
        // Enter in the grid's own search box must not send the form.
        state.host.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target && e.target.tagName === 'INPUT') e.preventDefault();
        });
    }

    function apply() {
        var on = state.want && !!state.grid;
        state.host.hidden = !on;
        if (on) state.form.setAttribute('data-scf-grid', '1');
        else state.form.removeAttribute('data-scf-grid');
    }

    function mode(on) {
        if (!state || !state.host.isConnected) { teardown(); return; }
        note('');
        if (!on && state.grid && state.want) state.grid.commit(); // its values are already in the boxes
        state.want = !!on;
        if (state.want && !state.failed) {
            try {
                if (!state.grid) create();
                else load(); // list -> grid: what the boxes hold now
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Crate price grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    /* The page's filters, the Assistant's "Use" buttons or a CSV fill changed the list: show the same in the grid. */
    function refreshSoon() {
        if (!state || !state.grid || !state.want || state.syncing || state.pending) return;
        state.pending = true;
        setTimeout(function () {
            if (!state) return;
            state.pending = false;
            if (!state.grid || !state.want) return;
            state.grid.commit();
            load();
        }, 0);
    }
    function onListInput(e) {
        if (!state || state.syncing) return;
        if (e.target && e.target.classList && (e.target.classList.contains('scf-n') || e.target.classList.contains('scf-pack'))) refreshSoon();
    }

    /* Preview / Fill from list in Grid view: close the open cell first; a box the grid cannot show goes to List view. */
    function onFormSubmit(e) {
        if (!state || e.target !== state.form || !state.want || !state.grid) return;
        if (!state.grid.commit()) { e.preventDefault(); e.stopImmediatePropagation(); return; }
        var longOne = null, badN = false;
        Array.prototype.forEach.call(state.form.querySelectorAll('#scf-table tr[data-scf-row]'), function (tr) {
            var nEl = tr.querySelector('.scf-n'), pEl = tr.querySelector('.scf-pack');
            if (nEl && nEl.value.trim() !== '' && !nValid(nEl.value)) badN = true;
            if (!longOne && pEl && nEl && nEl.value.trim() !== '' && charCount(pEl.value.trim()) > PACK_MAX) {
                longOne = state.facts[String(parseInt(tr.getAttribute('data-id'), 10))];
            }
        });
        if (longOne) {
            e.preventDefault();
            e.stopImmediatePropagation();
            note('"' + (longOne.name || 'An item') + '": the pack name can be at most ' + PACK_MAX + ' characters.');
            return;
        }
        if (badN) toList(); // the page's own check then shows the box to fix
    }

    /* The review list before Confirm: every item's price of one, now -> after, from the preview the page shows. */
    function reviewChanges() {
        var out = [];
        Array.prototype.forEach.call(document.querySelectorAll('#scf-preview-table tr[data-scf-pv]'), function (tr) {
            var o = tr.getAttribute('data-old-cost'), n = tr.getAttribute('data-new-cost');
            if (blank(o) || blank(n)) return;
            var unit = tr.getAttribute('data-unit') || 'unit';
            var pack = tr.getAttribute('data-pack') || 'crate';
            out.push({ item: tr.getAttribute('data-name') || '', field: 'Price of one ' + unit + ' (' + pack + ' of ' + tr.getAttribute('data-n') + ')',
                old: o, new: n, kind: 'number', price: true, decimals: 4 });
        });
        return out;
    }

    function onConfirmSubmit(e) {
        var form = e.target;
        if (!form || form.id !== 'scf-confirm-form') return;
        if (confirmBypass) { confirmBypass = false; return; }
        if (!window.RhSheetReview || !window.RhSheetGrid || !window.RhSheetGrid.wanted()) return; // phones: as before
        var list = reviewChanges();
        if (!list.length) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        var btn = e.submitter && e.submitter.form === form ? e.submitter : byId('scf-confirm');
        window.RhSheetReview.open({
            title: 'Check the new prices before correcting them',
            changes: list,
            onConfirm: function () {
                setTimeout(function () {
                    if (!form.isConnected) return;
                    confirmBypass = true;
                    if (typeof form.requestSubmit === 'function') form.requestSubmit(btn && btn.form === form ? btn : undefined);
                    else form.submit();
                }, 0);
                return true;
            }
        });
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.form) old.form.removeAttribute('data-scf-grid'); } catch (e) {}
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
        try { if (old.table) old.table.removeEventListener('input', onListInput); } catch (e) {}
        (old.filters || []).forEach(function (f) {
            try { f.removeEventListener('input', refreshSoon); f.removeEventListener('change', refreshSoon); } catch (e) {}
        });
    }

    function boot() {
        var host = byId('scf-grid-host');
        var bar = byId('scf-view-bar');
        var form = byId('scf-form');
        var table = byId('scf-table');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !form || !table || !window.RhSheetGrid) return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        var facts = {};
        d.rows.forEach(function (r) { facts[String(parseInt(r.id, 10))] = r; });
        state = { host: host, bar: bar, form: form, table: table, data: d, facts: facts, grid: null, want: false,
            failed: false, sw: null, orig: {}, loading: false, syncing: false, pending: false, note: byId('scf-grid-note'),
            filters: ['scf-search', 'scf-cat', 'scf-unit', 'scf-flag-only'].map(byId).filter(Boolean) };
        table.addEventListener('input', onListInput);
        state.filters.forEach(function (f) { f.addEventListener('input', refreshSoon); f.addEventListener('change', refreshSoon); });
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Crate price grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockCostFixGrid = { boot: boot, _review: reviewChanges };
    document.addEventListener('submit', onFormSubmit, true);
    document.addEventListener('submit', onConfirmSubmit, true);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
