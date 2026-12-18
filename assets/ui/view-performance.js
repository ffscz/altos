/**
 * ALTOS view: Performance. Read only: sorting of the per-plugin table, "Show all", and CSV export of the rows
 * from the view model (window.altosUIPage). Filters are plain GET forms; the script only submits the screen
 * select on change.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'performance') {
        return;
    }
    var data = ui.page.data() || {};
    var T = data.i18n || {};
    var LIMIT = 10;
    var body = document.getElementById('altos-perf-rows');
    var more = document.getElementById('altos-perf-more');
    var count = document.getElementById('altos-perf-count');
    var search = document.getElementById('altos-perf-search');
    var expanded = false;

    function rows() {
        return body ? Array.prototype.slice.call(body.querySelectorAll('[data-altos-perf-row]')) : [];
    }
    function searching() {
        return !!(search && search.value.trim());
    }
    function fill(text, a, b) {
        return String(text || '').replace('%1$d', String(a)).replace('%2$d', String(b));
    }

    // Visible rows: every match while searching, else the first LIMIT unless expanded.
    function applyLimit() {
        var all = rows();
        if (!searching()) {
            all.forEach(function (row, i) {
                row.hidden = !expanded && i >= LIMIT;
            });
        }
        var shown = all.filter(function (row) { return !row.hidden; }).length;
        if (count) {
            count.textContent = fill(T.count, shown, all.length);
        }
        if (more) {
            more.hidden = searching();
            more.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            more.textContent = expanded ? (T.showFewer || 'Show fewer') : (T.showAll || 'Show all');
        }
    }

    if (more) {
        more.addEventListener('click', function () {
            expanded = !expanded;
            applyLimit();
        });
    }
    document.addEventListener('altos:search', function (e) {
        if (e.detail && e.detail.input === search) {
            applyLimit();
        }
    });

    // ---- Filters: the screen select applies on change (Apply only inside noscript) ----
    var screenForm = document.querySelector('[data-altos-perf-autosubmit]');
    if (screenForm) {
        screenForm.addEventListener('change', function (e) {
            if (e.target && e.target.tagName === 'SELECT') {
                screenForm.submit();
            }
        });
    }

    // ---- Sorting -----------------------------------------------------------
    var table = body ? body.closest('[role="table"]') : null;
    if (table) {
        table.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-altos-sort]');
            if (!btn) {
                return;
            }
            var key = btn.getAttribute('data-altos-sort');
            var head = btn.parentElement;
            var current = head.getAttribute('aria-sort');
            var dir;
            if (current === 'descending') {
                dir = 'ascending';
            } else if (current === 'ascending') {
                dir = 'descending';
            } else {
                dir = key === 'name' ? 'ascending' : 'descending';
            }
            Array.prototype.forEach.call(table.querySelectorAll('[role="columnheader"][aria-sort]'), function (h) {
                h.setAttribute('aria-sort', h === head ? dir : 'none');
            });
            var sign = dir === 'ascending' ? 1 : -1;
            var sorted = rows().sort(function (a, b) {
                var va = a.getAttribute('data-' + key) || '';
                var vb = b.getAttribute('data-' + key) || '';
                var diff = key === 'name' ? va.localeCompare(vb) : (parseFloat(va) || 0) - (parseFloat(vb) || 0);
                if (diff === 0) {
                    diff = (a.getAttribute('data-name') || '').localeCompare(b.getAttribute('data-name') || '') * sign;
                }
                return diff * sign;
            });
            sorted.forEach(function (row) { body.appendChild(row); });
            applyLimit();
        });
    }

    // ---- CSV export --------------------------------------------------------
    // Cells starting with = + - @ (or a tab / carriage return) are prefixed with ' so spreadsheets do not run them.
    function cell(value) {
        var s = value === null || value === undefined ? '' : String(value);
        if (/^[=+\-@\t\r]/.test(s)) {
            s = "'" + s;
        }
        return /[",\r\n;]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    }
    var exportBtn = document.getElementById('altos-perf-export');
    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            var f = data.filters || {};
            var lines = [(T.csv || []).map(cell).join(',')];
            (data.plugins || []).forEach(function (p) {
                lines.push([
                    p.name, p.file, f.type, f.screen || '', f.days, p.samples, p.avg_ms, p.p95_ms, p.max_ms,
                    p.avg_queries, p.screens, p.share
                ].map(cell).join(','));
            });
            var blob = new Blob(['﻿' + lines.join('\r\n') + '\r\n'], { type: 'text/csv;charset=utf-8' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            var day = (data.daily && data.daily.length) ? data.daily[data.daily.length - 1].day : 'today';
            a.href = url;
            a.download = 'altos-performance-' + String(f.type || 'admin').replace(/[^a-z0-9-]/gi, '') + '-' + parseInt(f.days, 10) + 'd-' + String(day).replace(/[^0-9-]/g, '') + '.csv';
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
            if (T.exported) {
                ui.toast(T.exported);
            }
        });
    }

    applyLimit();
}());
