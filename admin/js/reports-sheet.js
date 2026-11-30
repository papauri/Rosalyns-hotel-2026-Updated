/**
 * Reports read-only grid (owner FEATURE 2026-11-26, .claude/SHEET_VIEW_PLAN.md S11).
 * Each plain list table on admin/reports.php (table.acct-table / table.report-table) gets a small "Grid / Table" switch
 * on tablet and desktop. Table is the default: reports are read, not typed. In Grid mode the same rows are shown in the
 * shared RhSheetGrid, read-only: filter box, sort by clicking any column head (the grid's own sort, owner 2026-11-29),
 * select + copy to Excel, 10/25/50/All pager.
 *
 * Nothing here edits, saves or fetches. The rows are read from the table that is already in the page (textContent
 * only); that table stays in the page (hidden on screen while the grid shows, back in print) so Export CSV and
 * printing are unchanged. A table that is not a plain list is left alone, and so is every table if anything fails.
 *
 * Pure helpers (sort keys, sorting, table eligibility) are exported for scripts/tests/reports_sheet_test.mjs. The grid
 * sorts through each column's sortValue: the cell's first line (a money cell's amount before its "Booked at" note), as
 * a number when every filled cell of that column is one, else as text.
 */
(function () {
    'use strict';

    var STORE_KEY = 'rh.reports.sheetView';
    var MIN_ROWS = 3;

    /* ================================================================ logic (pure, no DOM) */
    var TOTAL_WORD = /^[=\s]*(grand\s+)?total\b/i;
    var STATEMENT_ROW = /memo|subtotal/i;
    var NUMBER = /^(?:(MWK|MK|K|USD|\$|£|€)\s*)?(-)?\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?\s*(%|d)?$/i;
    // A money cell with a second line ("Booked at ...", "company ... guest ...") sorts on the amount it starts with.
    var LEADING_MONEY = /^(?:MWK|MK|USD|\$|£|€)\s*(-)?\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?(?![\d,.])/i;

    function clean(s) {
        return String(s === null || s === undefined ? '' : s).replace(/\s+/g, ' ').trim();
    }

    /** One cell text -> {blank:true} | {num:Number} | {text:String}. Numbers: optional minus (or brackets), optional
        MWK / MK / K / $ in front, thousands commas, optional %. "Room 101" and "2026-11-03" stay text. */
    function sortKey(text) {
        var s = clean(text).replace(/−/g, '-');
        if (s === '' || /^[-–—]+$/.test(s)) return { blank: true };
        var neg = false;
        if (/^\(.*\)$/.test(s)) { neg = true; s = clean(s.slice(1, -1)); }
        if (s.charAt(0) === '-') { neg = true; s = clean(s.slice(1)); }
        var m = s.match(NUMBER);
        if (!m) {
            var lead = s.match(LEADING_MONEY);
            if (!lead) return { text: clean(text).toLowerCase() };
            var ln = Number(lead[2].replace(/,/g, '') + (lead[3] || ''));
            return { num: neg || lead[1] === '-' ? -ln : ln };
        }
        if (m[2] === '-') neg = true;
        var n = Number(m[3].replace(/,/g, '') + (m[4] || ''));
        if (!isFinite(n)) return { text: clean(text).toLowerCase() };
        return { num: neg ? -n : n };
    }

    /** What a cell sorts on: its first line (it.sorts[col], when the page gives one), else its shown text. */
    function sortText(it, col) {
        return it.sorts && it.sorts[col] !== undefined ? it.sorts[col] : it.texts[col];
    }

    /** items [{idx, texts:[...], sorts:[...] (optional)}], column index, dir 'asc' | 'desc' -> a new, sorted array. A column sorts as numbers when
        every filled cell in it is a number, otherwise as text (A to Z, case ignored). Blank cells go last either way;
        equal cells keep the table's own order. */
    function sortItems(items, col, dir) {
        var keys = items.map(function (it) { return { it: it, k: sortKey(sortText(it, col)) }; });
        var numeric = true, any = false;
        keys.forEach(function (x) {
            if (x.k.blank) return;
            any = true;
            if (x.k.num === undefined) numeric = false;
        });
        var sign = dir === 'desc' ? -1 : 1;
        keys.sort(function (a, b) {
            if (a.k.blank || b.k.blank) {
                if (a.k.blank && b.k.blank) return a.it.idx - b.it.idx;
                return a.k.blank ? 1 : -1;
            }
            var c = 0;
            if (numeric && any) c = a.k.num < b.k.num ? -1 : (a.k.num > b.k.num ? 1 : 0);
            else {
                var x = clean(sortText(a.it, col)).toLowerCase();
                var y = clean(sortText(b.it, col)).toLowerCase();
                c = x < y ? -1 : (x > y ? 1 : 0);
            }
            return c !== 0 ? c * sign : a.it.idx - b.it.idx;
        });
        return keys.map(function (x) { return x.it; });
    }

    /** Does this body row count as a total row (kept out of the sortable rows)? */
    function isTotalRow(row) {
        var first = row.cells && row.cells[0] ? row.cells[0].text : '';
        return TOTAL_WORD.test(first) || /total/i.test(row.cls || '');
    }

    /** desc = {nested, headerRows, headers:[{text, colspan}], body:[{cls, cells:[{text, colspan, rowspan, control}]}],
        foot:[{cells:[{text}]}]}. Returns {ok, reason, dataRows:[body index], totalRows:[body index]}.
        Left as a plain table: nested tables, no / several / spanning head rows, a body row with a spanning cell,
        a control (input, button, select, form) in a cell, a row with another cell count than the head, a table with
        memo / subtotal rows or several total rows (a statement, not a list), fewer than 3 data rows. */
    function assess(desc) {
        function no(why) { return { ok: false, reason: why, dataRows: [], totalRows: [] }; }
        if (!desc) return no('no table');
        if (desc.nested) return no('nested table');
        if (desc.headerRows !== 1 || !desc.headers || !desc.headers.length) return no('needs one head row');
        for (var h = 0; h < desc.headers.length; h++) {
            if (Number(desc.headers[h].colspan || 1) > 1) return no('spanning head cell');
        }
        var data = [], totals = [];
        var body = desc.body || [];
        for (var i = 0; i < body.length; i++) {
            var row = body[i], cells = row.cells || [];
            if (cells.length !== desc.headers.length) return no('row ' + (i + 1) + ' has another cell count');
            for (var c = 0; c < cells.length; c++) {
                if (Number(cells[c].colspan || 1) > 1 || Number(cells[c].rowspan || 1) > 1) return no('spanning cell');
                if (cells[c].control) return no('control in a cell');
            }
            if (STATEMENT_ROW.test(row.cls || '')) return no('memo or subtotal row');
            if (isTotalRow(row)) totals.push(i); else data.push(i);
        }
        if (totals.length > 1) return no('several total rows');
        if (data.length < MIN_ROWS) return no('fewer than ' + MIN_ROWS + ' rows');
        return { ok: true, reason: '', dataRows: data, totalRows: totals };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { clean: clean, sortKey: sortKey, sortItems: sortItems, isTotalRow: isTotalRow, assess: assess };
    }
    if (typeof window === 'undefined' || typeof document === 'undefined') return;

    /* ================================================================ page part */
    var CELL_CONTROLS = 'input, button, select, textarea, form, table';
    var HOST_SELECTOR = '.table-responsive, .table-wrapper, .table-container, .acct-table-wrap, .invoices-table, .report-table-wrap';
    var switches = [];
    var syncing = false;

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = text;
        return e;
    }

    function headLabel(th, n) {
        var c = th.cloneNode(true);
        Array.prototype.forEach.call(c.querySelectorAll('.help, i, svg, [data-tip], .admin-sort-icon'), function (x) {
            if (x.parentNode) x.parentNode.removeChild(x);
        });
        return clean(c.textContent) || ('Column ' + (n + 1));
    }

    function headHelp(th) {
        var d = th.querySelector('.help[data-tip], [data-help]');
        var t = th.getAttribute('title') || th.getAttribute('data-help') || (d && (d.getAttribute('data-tip') || d.getAttribute('data-help'))) || '';
        return clean(t);
    }

    function sectionTitle(table) {
        var panel = table.closest('.rh-panel, .acct-panel, .section-card');
        var t = panel && panel.querySelector('.rh-panel__title, h2, h3');
        if (t && clean(t.textContent)) return clean(t.textContent);
        for (var p = table; p && p !== document.body; p = p.parentElement) {
            for (var s = p.previousElementSibling; s; s = s.previousElementSibling) {
                var h = /^H[1-6]$/.test(s.tagName) ? s : s.querySelector && s.querySelector('h1, h2, h3, h4, .rh-panel__title');
                if (h && clean(h.textContent)) return clean(h.textContent);
            }
        }
        return 'Report';
    }

    // The cell's text up to its first line break (a <br> before a small note), for sorting only.
    function firstLine(cell) {
        var out = '';
        for (var n = cell.firstChild; n; n = n.nextSibling) {
            if (n.nodeType === 1 && n.tagName === 'BR') break;
            out += n.textContent;
        }
        return clean(out);
    }

    function bodyRows(table) {
        var rows = [];
        Array.prototype.forEach.call(table.tBodies, function (tb) {
            Array.prototype.forEach.call(tb.rows, function (r) { rows.push(r); });
        });
        return rows;
    }

    function cellsOf(tr) {
        return Array.prototype.filter.call(tr.children, function (c) { return c.tagName === 'TD' || c.tagName === 'TH'; });
    }

    /* A body row's cells, one per column. A cell the page marks data-rs-span (a message row spanning several columns,
       Stock Reports "Projected vs actual") counts as its text in the first column and blanks in the rest; any other
       spanning cell is left as it is, so assess() still refuses that table. null = one of those blanks. */
    function rowCells(tr) {
        var out = [];
        cellsOf(tr).forEach(function (c) {
            if (c.hasAttribute('data-rs-span') && c.colSpan > 1 && c.rowSpan === 1) {
                out.push(c);
                for (var k = 1; k < c.colSpan; k++) out.push(null);
            } else {
                out.push(c);
            }
        });
        return out;
    }

    // What a cell sorts on: the page's own data-sort-value when it gives one ("" = blank, sorts last), else its first line.
    function sortOf(c) {
        if (!c) return '';
        if (c.hasAttribute('data-sort-value')) return clean(c.getAttribute('data-sort-value'));
        return firstLine(c);
    }

    function describe(table) {
        var head = table.tHead;
        var headRows = head ? Array.prototype.slice.call(head.rows) : [];
        var headers = headRows.length === 1 ? cellsOf(headRows[0]) : [];
        return {
            nested: !!table.querySelector('table'),
            headerRows: headRows.length,
            headers: headers.map(function (th) { return { text: headLabel(th, 0), colspan: th.colSpan }; }),
            body: bodyRows(table).map(function (tr) {
                return {
                    cls: tr.className || '',
                    cells: rowCells(tr).map(function (c) {
                        if (!c) return { text: '', colspan: 1, rowspan: 1, control: false };
                        var spanned = c.hasAttribute('data-rs-span') && c.colSpan > 1 && c.rowSpan === 1;
                        return { text: clean(c.textContent), colspan: spanned ? 1 : c.colSpan, rowspan: c.rowSpan, control: !!c.querySelector(CELL_CONTROLS) };
                    })
                };
            }),
            foot: table.tFoot ? Array.prototype.map.call(table.tFoot.rows, function (tr) {
                return { cells: cellsOf(tr).map(function (c) { return { text: clean(c.textContent) }; }) };
            }) : []
        };
    }

    function syncOthers(self, mode) {
        if (syncing) return;
        syncing = true;
        try {
            switches.forEach(function (s) {
                if (s === self || s.key !== self.key || s.sw.mode() === mode || !document.body.contains(s.sw.el)) return;
                var b = s.sw.el.querySelector('[data-view="' + (mode === 'grid' ? 'grid' : 'list') + '"]');
                if (b) b.click();
            });
        } finally { syncing = false; }
    }

    function setup(table, storeKey) {
        storeKey = storeKey || STORE_KEY;
        var desc = describe(table);
        var verdict = assess(desc);
        if (!verdict.ok) return false;

        var headCells = cellsOf(table.tHead.rows[0]);
        var columns = headCells.map(function (th, i) { return { key: 'c' + i, label: headLabel(th, i), th: th }; });
        var section = sectionTitle(table);
        columns.forEach(function (c) {
            c.help = headHelp(c.th) || ('Column from the ' + section + ' table, same figures as the table view.');
        });

        // The element that hides while the grid shows: the table's own wrapper, or the table.
        var host = table.closest(HOST_SELECTOR);
        if (!host || host.querySelectorAll('table').length !== 1) host = table;
        if (!host.parentNode) return false;

        var wrap = el('div', 'rh-rs');
        var bar = el('div', 'rh-rs__bar');
        var gridBox = el('div', 'rh-rs__grid');
        gridBox.hidden = true;
        wrap.appendChild(bar);
        wrap.appendChild(gridBox);
        host.parentNode.insertBefore(wrap, host);

        var grid = null, totalsBox = null;
        var numericCol = []; // per column: every filled first line is a number (worked out again in paint)

        function readRows() {
            var trs = bodyRows(table);
            var items = [];
            var totals = [];
            trs.forEach(function (tr, i) {
                var cells = rowCells(tr);
                var texts = cells.map(function (c) { return c ? clean(c.textContent) : ''; });
                if (verdict.totalRows.indexOf(i) >= 0) totals.push(texts);
                else items.push({ idx: items.length, texts: texts, sorts: cells.map(sortOf) });
            });
            if (table.tFoot) {
                Array.prototype.forEach.call(table.tFoot.rows, function (tr) { totals.push(cellsOf(tr).map(function (c) { return clean(c.textContent); })); });
            }
            return { items: items, totals: totals };
        }

        /* What the grid sorts a cell on: null (blank, "-") goes last; a number when the whole column is numbers; else
           the first line as text (the grid compares text case-insensitive, natural order). */
        function firstLineKey(text, i) {
            var k = sortKey(text);
            if (k.blank) return null;
            if (numericCol[i] && k.num !== undefined) return k.num;
            return clean(text);
        }

        function paint() {
            var got = readRows();
            var items = got.items;
            numericCol = columns.map(function (c, i) {
                var any = false, all = true;
                items.forEach(function (it) {
                    var k = sortKey(it.sorts[i]);
                    if (k.blank) return;
                    any = true;
                    if (k.num === undefined) all = false;
                });
                return any && all;
            });
            // Rows in the table's own order; the grid applies the sort chosen on its column heads.
            grid.setRows(items.map(function (it) {
                var cells = {};
                it.texts.forEach(function (t, i) { cells['c' + i] = t; cells['_s' + i] = it.sorts[i]; });
                return { id: String(it.idx), cells: cells, readOnly: true };
            }));
            while (totalsBox.firstChild) totalsBox.removeChild(totalsBox.firstChild);
            got.totals.forEach(function (texts) {
                var line = el('p', 'rh-rs__total');
                texts.forEach(function (t) { line.appendChild(el('span', null, t)); });
                totalsBox.appendChild(line);
            });
            totalsBox.hidden = !got.totals.length;
        }

        function build() {
            grid = window.RhSheetGrid.create(gridBox, {
                columns: columns.map(function (c, i) {
                    return { key: c.key, label: c.label, help: c.help, type: 'text', sortValue: function (v, cells) { return firstLineKey(cells['_s' + i], i); } };
                }),
                rows: null,
                readOnly: true,
                label: section + ' table'
            });
            totalsBox = el('div', 'rh-rs__totals');
            totalsBox.hidden = true;
            gridBox.appendChild(totalsBox);
        }

        function showGrid() {
            try {
                if (!grid) build();
                paint();
                gridBox.hidden = false;
                wrap.classList.add('is-grid');
                host.classList.add('rh-rs-off');
            } catch (e) {
                // Anything wrong: the table stays exactly as it was.
                try { if (grid) grid.destroy(); } catch (e2) { /* nothing to undo */ }
                grid = null;
                gridBox.hidden = true;
                while (gridBox.firstChild) gridBox.removeChild(gridBox.firstChild);
                wrap.classList.remove('is-grid');
                host.classList.remove('rh-rs-off');
                if (window.console && console.warn) console.warn('Reports grid not shown:', e);
            }
        }
        function showTable() {
            gridBox.hidden = true;
            wrap.classList.remove('is-grid');
            host.classList.remove('rh-rs-off');
        }

        var entry = { key: storeKey };
        var sw = window.RhSheetGrid.viewSwitch(storeKey, {
            onGrid: function () { showGrid(); syncOthers(entry, 'grid'); },
            onList: function () { showTable(); syncOthers(entry, 'list'); }
        });
        entry.sw = sw;
        switches.push(entry);
        var listBtnText = sw.el.querySelector('[data-view="list"] span');
        if (listBtnText) listBtnText.textContent = 'Table view';
        var gridBtnText = sw.el.querySelector('[data-view="grid"] span');
        if (gridBtnText) gridBtnText.textContent = 'Grid view';
        bar.appendChild(sw.el);
        return true;
    }

    function scan() {
        if (!window.RhSheetGrid) return;
        if (document.querySelector('.reports-container')) {
            // Table is the default here (the engine's own default is Grid): seed the remembered choice once.
            try { if (window.localStorage.getItem(STORE_KEY) === null) window.localStorage.setItem(STORE_KEY, 'list'); } catch (e) { /* not kept */ }
            Array.prototype.forEach.call(document.querySelectorAll('.reports-container table.acct-table, .reports-container table.report-table'), function (table) {
                if (table.getAttribute('data-rs') !== null) return;
                table.setAttribute('data-rs', '');
                try { setup(table); } catch (e) { if (window.console && console.warn) console.warn('Reports grid skipped a table:', e); }
            });
        }
        /* Other pages opt in: <div data-rs-scope="rh.page.sheetView" data-rs-default="grid|list"> around their tables
           (Stock Reports, owner FEATURE 2026-11-30). The value is the remembered-choice key; Table is the default
           unless data-rs-default="grid". */
        Array.prototype.forEach.call(document.querySelectorAll('[data-rs-scope]'), function (scope) {
            var key = scope.getAttribute('data-rs-scope') || '';
            if (!/^rh\.[A-Za-z0-9_.-]+$/.test(key) || key === STORE_KEY) return;
            if (scope.getAttribute('data-rs-default') !== 'grid') {
                try { if (window.localStorage.getItem(key) === null) window.localStorage.setItem(key, 'list'); } catch (e) { /* not kept */ }
            }
            Array.prototype.forEach.call(scope.querySelectorAll('table'), function (table) {
                if (table.getAttribute('data-rs') !== null) return;
                table.setAttribute('data-rs', '');
                try { setup(table, key); } catch (e) { if (window.console && console.warn) console.warn('Reports grid skipped a table:', e); }
            });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
    else scan();
    document.addEventListener('rh:content-updated', function () { window.setTimeout(scan, 80); });
})();
