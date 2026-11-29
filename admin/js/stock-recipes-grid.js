/**
 * Recipes sheet view (SHEET_VIEW_PLAN S8, owner FEATURE 2026-11-26). admin/stock-recipes.php prints every recipe line of
 * the dishes on the left in #rgGridData; this file shows them in the shared grid (js/sheet-grid.js) at 768px and wider,
 * one row per ingredient line, with a "Grid view / List view" switch kept per browser.
 *
 * Only "Qty per portion" and "Yield %" can be changed (not on a line typed as a drink measure: that one is changed in
 * List view). Costs are shown only. Save shows the review list (every change, and the cost of one sale of each dish
 * before and after); only its Save posts action=grid_save, which runs Save recipe's own checks and write for every
 * touched dish in one transaction: all or none. Changes affect future sales only. Everything is keyed by recipe line
 * id, never by row position. Phones and List view keep the dish list and editor. If anything here fails, the page
 * works as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-recipes-view';
    var Q_DEC = 6; // stock quantities are kept to 6 decimals
    var Y_DEC = 2;
    var state = null;

    function byId(id) { return document.getElementById(id); }
    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }

    /* A value as saved: fixed decimals, no trailing zeros; blank stays blank. 0.05 and "0.050000" are the same, so a
       value typed back to what it was is no change. */
    function norm(v, d) {
        if (blank(v)) return '';
        var x = Number(String(v).replace(/,/g, ''));
        if (!isFinite(x)) return String(v);
        return x.toFixed(d).replace(/0+$/, '').replace(/\.$/, '');
    }

    function readData() {
        var node = byId('rgGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    function money(x) {
        var n = Number(x);
        if (!isFinite(n)) return '';
        return n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    /* Raw stock taken per sale for one line, times its cost per unit (yield 0 / blank = 100 %, as every deduction). */
    function lineCost(q, y, cpu) {
        var qq = Number(q), yy = Number(y), c = Number(cpu);
        if (!isFinite(qq) || !isFinite(c)) return 0;
        var f = isFinite(yy) && yy > 0 ? yy / 100 : 1;
        return (qq / f) * c;
    }

    function columns(d) {
        var cur = d.currency || '';
        return [
            { key: 'dish', label: 'Dish', type: 'text', readOnly: true, width: 200, filter: true,
                help: 'The menu item this recipe line belongs to. Only dishes in active menu categories are listed.' },
            { key: 'type', label: 'Category', type: 'text', readOnly: true, width: 110, filter: true, help: 'The menu category the dish is sold under.' },
            { key: 'ingredient', label: 'Ingredient', type: 'text', readOnly: true, width: 190, help: 'The stock item this line takes off stock.' },
            { key: 'unit', label: 'Unit', type: 'text', readOnly: true, width: 70, filter: true, help: 'The stock unit the quantity is in.' },
            { key: 'q', label: 'Qty per portion', type: 'number', min: 0, max: 99999999, step: 0.000001, width: 130,
                help: 'How much of the ingredient goes into ONE portion sold, in its stock unit (up to 6 decimals). Above 0. A line typed as a drink measure is changed in List view.' },
            { key: 'measure', label: 'Typed as', type: 'text', readOnly: true, width: 110,
                help: 'The drink measure this line was typed in (e.g. 2 shots), if any. Such a line is changed in List view.' },
            { key: 'y', label: 'Yield %', type: 'number', min: 0.01, max: 100, step: 0.01, width: 90,
                help: 'How much of the raw item ends up on the plate (above 0, at most 100). Stock takes off qty / yield.' },
            { key: 'cpu', label: 'Cost per unit', type: 'text', readOnly: true, width: 120,
                help: 'The ingredient\'s current average cost per stock unit (' + cur + '). Shown only.' },
            { key: 'line_cost', label: 'Line cost', type: 'text', width: 110,
                help: 'Qty per portion / yield x cost per unit, in ' + cur + ', with the values typed here. Worked out here only.' },
            { key: 'sale_cost', label: 'Cost of one sale (saved)', type: 'text', readOnly: true, width: 150,
                help: 'What one sale of the dish costs in ingredients as saved now (' + cur + '), as on the dish list. Updates after saving.' }
        ];
    }

    function rowsFrom(d) {
        return (d.rows || []).map(function (r) {
            return {
                id: r.id,
                readOnly: r.measure ? ['q'] : false,
                cells: { dish: r.dish, type: r.type, ingredient: r.ingredient, unit: r.unit, q: Number(r.q), measure: r.measure,
                    y: Number(r.y), cpu: norm(r.cpu, 4), sale_cost: money(r.sale_cost), _cpu: Number(r.cpu) }
            };
        });
    }

    function computed(cells) {
        if (blank(cells.q) || !isFinite(Number(cells.q))) return { line_cost: '' };
        return { line_cost: money(lineCost(cells.q, cells.y, cells._cpu)) };
    }

    /* The changes worth sending (a value typed back to what it was is none): [{id, key, old, new, row}]. */
    function realChanges(changes) {
        var byLine = state.byLine;
        var out = [];
        changes.forEach(function (c) {
            if (c.key !== 'q' && c.key !== 'y') return;
            var r = byLine[String(c.id)];
            if (!r) return;
            var d = c.key === 'q' ? Q_DEC : Y_DEC;
            var o = norm(r[c.key], d), n = norm(c.new, d);
            if (o === n) return;
            out.push({ id: Number(c.id), key: c.key, old: o, new: n, row: r });
        });
        return out;
    }

    /* The review list: each change, then each touched dish's cost of one sale before -> after (worked out). */
    function reviewList(list) {
        var cur = {};
        list.forEach(function (c) { cur[c.id + ':' + c.key] = c.new; });
        var review = [];
        var dishes = {};
        list.forEach(function (c) {
            var r = c.row;
            review.push({
                item: r.dish + ': ' + r.ingredient,
                field: c.key === 'q' ? 'Qty per portion (' + r.unit + ')' : 'Yield %',
                old: c.old, new: c.new, kind: 'number', decimals: c.key === 'q' ? Q_DEC : Y_DEC
            });
            dishes[String(r.recipe)] = r.dish;
        });
        Object.keys(dishes).forEach(function (rid) {
            var before = 0, after = 0;
            (state.data.rows || []).forEach(function (r) {
                if (String(r.recipe) !== rid) return;
                before += lineCost(r.q, r.y, r.cpu);
                var q = cur[r.id + ':q'] !== undefined ? cur[r.id + ':q'] : r.q;
                var y = cur[r.id + ':y'] !== undefined ? cur[r.id + ':y'] : r.y;
                after += lineCost(q, y, r.cpu);
            });
            review.push({ item: dishes[rid], field: 'Cost of one sale (worked out)', old: before.toFixed(2), new: after.toFixed(2), kind: 'money' });
        });
        return review;
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    function save(changes) {
        var list = realChanges(changes);
        if (!list.length) return Promise.resolve(true);
        note('');
        var send = list.map(function (c) { return { id: c.id, key: c.key, old: c.old, new: c.new }; });
        var d = state.data;
        return new Promise(function (resolve) {
            window.RhSheetReview.open({
                title: 'Check the recipe changes before saving (future sales only)',
                changes: reviewList(list),
                onConfirm: function () {
                    var fd = new FormData();
                    fd.append('action', 'grid_save');
                    fd.append('rows_json', JSON.stringify(send));
                    fd.append('csrf_token', d.csrf || '');
                    return fetch(window.location.pathname, {
                        method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
                    }).then(function (r) {
                        return r.json().catch(function () {
                            return { ok: false, errors: ['The server did not answer clearly. Reload the page and check the recipes'] };
                        });
                    }, function () {
                        throw new Error('No connection to the server. Check the network and try again');
                    }).then(function (j) {
                        if (!j || !j.ok) {
                            var lines = (j && j.errors) || [];
                            note(lines.length ? 'Not saved: ' + lines.join(' ') : '');
                            throw new Error(lines.length ? 'nothing was saved. ' + lines.join(' ').replace(/\.\s*$/, '') : 'please try again');
                        }
                        if (state) state.leaving = true;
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
        var g = window.RhSheetGrid.create(state.host, {
            columns: columns(d),
            rows: rowsFrom(d),
            rowLabelKey: 'dish',
            readOnly: !!d.readOnly,
            computed: computed,
            onSave: d.readOnly ? undefined : save,
            label: 'Recipe lines'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'rg-grid-hint';
        hint.textContent = d.readOnly
            ? 'View only: recipes cannot be changed here.'
            : 'Change amounts and yields, then Save. Adding or removing ingredients, drink measures and portions are in List view.';
        g.toolbar.appendChild(hint);
    }

    function apply() {
        var page = state.host.closest ? state.host.closest('.stock-recipes-page') : null;
        var on = state.want && !!state.grid;
        state.host.hidden = !on;
        if (page) {
            if (on) page.setAttribute('data-rg-grid', '1');
            else page.removeAttribute('data-rg-grid');
        }
    }

    function mode(on) {
        if (!state || !state.host.isConnected) { teardown(); return; }
        state.want = !!on;
        note('');
        if (state.want && !state.grid && !state.failed) {
            try {
                create();
            } catch (e) {
                state.failed = true; // the list stays, the switch goes
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Recipes grid could not start:', e);
            }
        }
        if (state.failed) state.want = false;
        apply();
    }

    function teardown() {
        if (!state) return;
        var old = state;
        state = null;
        try { if (old.sw) old.sw.destroy(); } catch (e) {}
        try { if (old.grid) old.grid.destroy(); } catch (e) {}
    }

    /* Grid changes not saved yet are kept across Grid / List view; leaving the page (or saving a recipe in List view)
       asks first. */
    function onBeforeUnload(e) {
        if (!state || state.leaving || !state.grid || !state.host.isConnected) return;
        if (realChanges(state.grid.getChanges()).length) {
            e.preventDefault();
            e.returnValue = '';
        }
    }

    function boot() {
        var host = byId('rgGridHost');
        var bar = byId('rgViewBar');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !window.RhSheetGrid || !window.RhSheetReview) return;
        var d = readData();
        if (!d || !d.rows || !d.rows.length) return;
        var byLine = {};
        d.rows.forEach(function (r) { byLine[String(r.id)] = r; });
        state = { host: host, bar: bar, data: d, byLine: byLine, grid: null, want: false, failed: false, sw: null,
            leaving: false, note: byId('rgGridNote') };
        try {
            state.sw = window.RhSheetGrid.viewSwitch(VIEW_KEY, {
                onGrid: function () { mode(true); },
                onList: function () { mode(false); }
            });
            bar.appendChild(state.sw.el);
            bar.hidden = false;
        } catch (e) {
            if (window.console) console.error('Recipes grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockRecipesGrid = { boot: boot, _norm: norm, _realChanges: function (c) { return realChanges(c); },
        _reviewList: function (c) { return reviewList(realChanges(c)); }, _save: function (c) { return save(c); } };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
