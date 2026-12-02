/**
 * Stock Budget sheet view (SHEET_VIEW_PLAN S6, owner FEATURE 2026-11-26). admin/stock-budget.php prints one row per
 * category for the month shown (whole stock first) in #sbudGridData; this file shows them in the shared grid
 * (js/sheet-grid.js) at 768px and wider, with a "Grid view / List view" switch kept per browser.
 *
 * Save shows the "check your changes" list (js/sheet-review.js); only its Save posts, and it posts through the page's
 * own Edit budgets form (action save_budgets): every budget line of the month, as that form sends them, so the same
 * checks, the same all-or-none save and the same "Recent changes" history apply. "Budget by: none" removes a line.
 * Past months, people who may not set budgets and view-only access get a grey read-only grid. Phones and List view keep
 * the page as it is. If anything here fails, the page and its Edit budgets form work as before.
 */
(function () {
    'use strict';

    var VIEW_KEY = 'rh-stock-budget-view';
    var MODE_LABEL = { '': 'No budget', fixed: 'Fixed amount', target_pct: '% of F&B sales' };
    var CONTROL_LABEL = { '': '-', warn: 'Warn if over', approval: 'Needs approval' };
    var state = null;

    function byId(id) { return document.getElementById(id); }

    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }

    /* Amounts (DECIMAL 14,2) and target % (DECIMAL 5,2) as the database keeps them: 2 decimals, '' when blank. */
    function v2(v) {
        if (blank(v)) return '';
        var x = Number(String(v).replace(/,/g, ''));
        return isFinite(x) ? x.toFixed(2) : String(v);
    }

    function str(v) { return v === null || v === undefined ? '' : String(v); }

    function readData() {
        var node = byId('sbudGridData');
        if (!node) return null;
        try { return JSON.parse(node.textContent || 'null'); } catch (e) { return null; }
    }

    function columns(d) {
        var cur = d.currency || '';
        return [
            { key: 'label', label: 'Category', type: 'text', readOnly: true, width: 200,
                help: 'The stock category the budget line covers. Whole stock is one limit across every category together.' },
            { key: 'mode', label: 'Budget by', type: 'select', width: 160,
                options: [{ value: '', label: MODE_LABEL[''] }, { value: 'fixed', label: MODE_LABEL.fixed }, { value: 'target_pct', label: MODE_LABEL.target_pct }],
                help: 'Fixed amount: a set sum for ' + (d.month || 'the month') + '. % of F&B sales: a share of the food and drink sales expected this month, before VAT. No budget: the category has no line (an existing line is removed when saved).' },
            { key: 'value', label: 'Amount or %', type: 'number', min: 0, max: 999999999, step: 0.01, width: 130,
                help: 'The fixed amount in ' + cur + ' (0 to 999,999,999), or the % of expected sales (above 0, at most 100), to 2 decimals, depending on Budget by.' },
            { key: 'control', label: 'When over', type: 'select', width: 150,
                options: [{ value: 'warn', label: CONTROL_LABEL.warn }, { value: 'approval', label: CONTROL_LABEL.approval }],
                help: 'Warn if over: the buyer must confirm before sending an order that goes over. Needs approval: only a budget manager can send it, with a reason.' },
            { key: 'budget', label: 'Budget (' + cur + ')', type: 'money', readOnly: true, width: 120,
                help: 'The saved budget for the month in money (a % line worked out on expected sales). Blank: no line yet, or no sales basis yet. Changes show after saving.' },
            { key: 'spent', label: 'Received (' + cur + ')', type: 'money', readOnly: true, width: 120,
                help: 'Goods booked in this month for the line, by delivery date, at cost. Blank for categories with no budget line.' },
            { key: 'committed', label: 'Already ordered (' + cur + ')', type: 'money', readOnly: true, width: 140,
                help: 'Sent or part-received purchase orders not yet in for the line: quantity still to arrive times order price. Current month only.' },
            { key: 'left', label: 'Left to spend (' + cur + ')', type: 'money', readOnly: true, width: 130,
                help: 'Budget minus Received minus Already ordered for the saved line. A minus figure means over budget.' }
        ];
    }

    function rowsFrom(d) {
        var meta = {};
        var rows = (d.rows || []).map(function (r, i) {
            var id = i + 1;
            meta[id] = r;
            return {
                id: id,
                cells: {
                    label: r.label, mode: str(r.mode), value: blank(r.value) ? null : Number(r.value), control: str(r.control) || (r.mode ? 'warn' : ''),
                    budget: r.budget, spent: r.spent, committed: r.committed, left: r.left
                }
            };
        });
        return { rows: rows, meta: meta };
    }

    function note(text) {
        if (!state || !state.note) return;
        state.note.textContent = text || '';
        state.note.hidden = !text;
    }

    function rowState(cells) {
        var mode = str(cells.mode);
        return { mode: mode, value: mode ? v2(cells.value) : '', control: mode ? (str(cells.control) === 'approval' ? 'approval' : 'warn') : '' };
    }

    function save(changes) {
        var d = state.data;
        // The rows as they stand now (changes applied), and as they were.
        var now = {};
        var was = {};
        Object.keys(state.meta).forEach(function (id) {
            var r = state.meta[id];
            was[id] = { mode: str(r.mode), value: r.mode ? v2(r.value) : '', control: r.mode ? (str(r.control) === 'approval' ? 'approval' : 'warn') : '' };
            now[id] = { mode: was[id].mode, value: was[id].value, control: was[id].control };
            now[id]._cells = { mode: was[id].mode, value: was[id].value, control: was[id].control };
        });
        changes.forEach(function (c) {
            if (now[c.id] && (c.key === 'mode' || c.key === 'value' || c.key === 'control')) now[c.id]._cells[c.key] = c.new;
        });
        var problems = [];
        var review = [];
        Object.keys(now).forEach(function (id) {
            var n = rowState(now[id]._cells);
            now[id] = n;
            var o = was[id];
            var name = state.meta[id].label;
            if (n.mode) {
                var x = Number(n.value);
                if (n.value === '') problems.push(name + ': give an amount or %.');
                else if (n.mode === 'target_pct' && (x <= 0 || x > 100)) problems.push(name + ': the % must be above 0 and at most 100.');
                else if (n.mode === 'fixed' && (x < 0 || x > 999999999)) problems.push(name + ': the amount must be between 0 and 999,999,999.');
            }
            if (o.mode !== n.mode) review.push({ item: name, field: 'Budget by', old: MODE_LABEL[o.mode] || o.mode, new: MODE_LABEL[n.mode] || n.mode, kind: 'text' });
            if (o.value !== n.value) {
                // 'number' to 2 decimals prints like money but is not a price. A move of more than half on the same kind of
                // line (amount to amount, % to %) is flagged "Check this amount", as a big price move is.
                review.push({ item: name, field: n.mode === 'target_pct' ? '% of sales' : (n.mode === 'fixed' ? 'Amount' : 'Amount or %'),
                    old: o.value, new: n.value, kind: 'number', decimals: 2,
                    check: o.mode !== '' && o.mode === n.mode && o.value !== '' && n.value !== '' });
            }
            if (o.control !== n.control) review.push({ item: name, field: 'When over', old: CONTROL_LABEL[o.control] || o.control, new: CONTROL_LABEL[n.control] || n.control, kind: 'text' });
        });
        if (problems.length) {
            note('Not saved: ' + problems.join(' '));
            return Promise.resolve(false);
        }
        note('');
        if (!review.length) return Promise.resolve(true); // values typed back to what they were
        var form = byId('sbudForm');
        if (!form) {
            note('Not saved: the budget form is not on this page. Reload the page and try again.');
            return Promise.resolve(false);
        }
        return new Promise(function (resolve) {
            window.RhSheetReview.open({
                title: 'Check your budget changes for ' + (d.month || 'this month'),
                changes: review,
                onConfirm: function () {
                    // Every line of the month, as the Edit budgets form sends them (the save replaces the month's lines).
                    var rowsEl = byId('sbudRows');
                    if (rowsEl) rowsEl.textContent = '';
                    form.querySelectorAll('input[data-sbud-grid]').forEach(function (el) { el.remove(); });
                    function hidden(name, value) {
                        var h = document.createElement('input');
                        h.type = 'hidden';
                        h.name = name;
                        h.value = value;
                        h.setAttribute('data-sbud-grid', '1');
                        form.appendChild(h);
                    }
                    Object.keys(now).forEach(function (id) {
                        var n = now[id];
                        if (!n.mode) return;
                        hidden('b_category[]', state.meta[id].category);
                        hidden('b_mode[]', n.mode);
                        hidden('b_value[]', n.value);
                        hidden('b_control[]', n.control);
                    });
                    var src = byId('sbudSource');
                    if (src) src.value = 'manual';
                    state.leaving = true;
                    resolve(true);
                    HTMLFormElement.prototype.submit.call(form);
                    return true;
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
            rowLabelKey: 'label',
            readOnly: !!d.readOnly,
            onSave: d.readOnly ? undefined : save,
            label: 'Budget lines'
        });
        state.grid = g;
        var hint = document.createElement('span');
        hint.className = 'sbud-grid-hint';
        hint.textContent = d.readOnly
            ? 'Read only. ' + (d.why || 'Nothing can be changed here.')
            : 'Pick how each category is budgeted, then Save. Press a line in List view to see the receipts and orders behind it.';
        g.toolbar.appendChild(hint);
        var n = document.createElement('span');
        n.className = 'sbud-grid-note';
        n.setAttribute('role', 'status');
        n.hidden = true;
        g.toolbar.appendChild(n);
        state.note = n;
    }

    /* "Also open right now" (js/edit-presence.js, api/presence.php?editing=stock-budget&id=YYYYMM): in the grid's toolbar
       while the grid shows, gone in List view. A warning only; it never blocks a save. */
    function presence(on) {
        var id = parseInt(state.data.presenceId, 10) || 0;
        if (on && state.grid && id > 0 && window.RhSheetGrid.presenceBox) {
            if (!state.presenceBox) state.presenceBox = window.RhSheetGrid.presenceBox('stock-budget', id);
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
        var page = state.host.closest('.content');
        if (page) {
            if (on) page.setAttribute('data-sbud-grid', '1');
            else page.removeAttribute('data-sbud-grid');
        }
    }

    function mode(on) {
        if (!state || !state.host.isConnected) {
            teardown();
            return;
        }
        state.want = !!on;
        if (state.want && !state.grid && !state.failed) {
            try {
                create();
            } catch (e) {
                state.failed = true;
                try { if (state.grid) state.grid.destroy(); } catch (e2) {}
                state.grid = null;
                state.host.textContent = '';
                if (state.bar) state.bar.hidden = true;
                if (window.console) console.error('Budget grid could not start:', e);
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
        var host = byId('sbudGridHost');
        var bar = byId('sbudViewBar');
        if (state && state.host === host) return;
        teardown();
        if (!host || !bar || !window.RhSheetGrid || !window.RhSheetReview) return;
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
            if (window.console) console.error('Budget grid switch could not start:', e);
            teardown();
        }
    }

    window.RhStockBudgetGrid = { boot: boot, _v2: v2 };
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('rh:content-updated', boot);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
})();
