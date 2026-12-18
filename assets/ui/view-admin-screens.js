/**
 * ALTOS view: Rules / Admin screens. Keeps the source, cascade and counts of the rule table in step with the
 * Enable / Defer / Block / Default choices, filters the table and the screen list, and saves only the changed
 * rules of this target through ALTOS_UI_Store (version check, a 409 conflict asks to reload).
 * Stored values stay enabled / defer / disabled, Default removes the entry.
 * Rows selected with their checkbox take the rule picked in one of them. A suggested rule (Suggestions engine)
 * is set with its Source pill and stays unsaved until Save. Sorted by cost, the costliest rows show first and
 * "Show all" reveals the rest.
 * Copy rules to... (N6) copies the saved rules of this target to chosen screens or groups in one save
 * (altos_admin_screens_copy, same version lock).
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'admin-screens') {
        return;
    }
    var data = ui.page.data() || {};
    if (data.simple) {
        return;
    }
    var target = data.target || {};
    var T = data.text || {};
    var LABELS = data.stateLabels || {};
    var deps = data.deps || { enabled: false, usable: true, map: {}, parents: [] };
    var root = document.querySelector('.altos-ui');
    var info = {};
    var names = {};
    (data.plugins || []).forEach(function (p) {
        info[p.file] = p;
        names[p.file] = p.name;
    });

    function $(sel, ctx) { return (ctx || document).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
    function norm(s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\u00a0/g, ' ').toLowerCase(); }
    function fmt2(text, a, b) { return String(text || '').replace('%1$s', a).replace('%2$s', b); }

    var rows = $$('#as-rows > [data-as-plugin]').map(function (el, i) {
        return {
            el: el,
            index: i,
            file: el.getAttribute('data-as-plugin'),
            seg: $('.altos-seg[data-altos-plugin]', el),
            src: $('[data-as-source]', el),
            reset: $('[data-as-reset]', el),
            select: $('[data-as-select]', el),
            cascade: $('[data-as-cascade]', el),
            kept: $('[data-as-kept]', el),
            deferIgnored: $('[data-as-deferignored]', el),
            deferBlock: $('[data-as-deferblock]', el),
            text: norm(el.textContent)
        };
    });
    function rowOf(el) {
        return rows.filter(function (r) { return r.el.contains(el); })[0] || null;
    }

    function current(row) {
        return row.seg ? (row.seg.getAttribute('data-altos-state') || 'default') : 'enabled';
    }
    function inherited(file) {
        var p = info[file];
        return p && p.inherited ? p.inherited : { state: null, source: null, label: '' };
    }
    function effective(row) {
        var cur = current(row);
        if (cur !== 'default') {
            return cur;
        }
        return inherited(row.file).state || 'enabled';
    }
    // Same as rule_state() in altos-ui.js: one pressed button, Default = none pressed.
    function setRule(seg, value) {
        var known = value === 'enabled' || value === 'defer' || value === 'disabled';
        $$('button[data-altos-value]', seg).forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-altos-value') === value ? 'true' : 'false');
        });
        seg.setAttribute('data-altos-state', known ? value : 'default');
        if (known) {
            seg.removeAttribute('data-altos-default');
        } else {
            seg.setAttribute('data-altos-default', '1');
        }
    }
    function canSet(seg, value) {
        if (value === 'default') {
            return true;
        }
        var b = $('button[data-altos-value="' + value + '"]', seg);
        return !!b && !b.disabled;
    }

    // Port of ALTOS_Page_Admin_Screens::summarize() (SAPM_Core::apply_cascade): blocked parents take their add-ons along.
    function summarize(states) {
        var blocked = {};
        var cascade = {};
        var kept = {};
        Object.keys(states).forEach(function (f) {
            // Admin fixes off: Defer acts as Block (SAPM_Core::defer_plugin()).
            var off = states[f] === 'disabled' || (!data.deferLoads && states[f] === 'defer' && info[f] && info[f].deferOk);
            if (off && f !== data.self) {
                blocked[f] = true;
            }
        });
        if (Object.keys(blocked).length && deps.enabled) {
            if (!deps.usable) {
                (deps.parents || []).forEach(function (p) {
                    if (blocked[p]) {
                        delete blocked[p];
                        kept[p] = true;
                    }
                });
            } else {
                var added;
                do {
                    added = false;
                    Object.keys(deps.map || {}).forEach(function (child) {
                        if (blocked[child] || child === data.self || !states.hasOwnProperty(child)) {
                            return;
                        }
                        var parents = deps.map[child] || [];
                        for (var i = 0; i < parents.length; i++) {
                            if (blocked[parents[i]]) {
                                cascade[child] = parents[i];
                                blocked[child] = true;
                                added = true;
                                break;
                            }
                        }
                    });
                } while (added);
            }
        }
        var deferred = 0;
        Object.keys(states).forEach(function (f) {
            if (states[f] === 'defer' && !blocked[f] && info[f] && info[f].deferOk) {
                deferred++;
            }
        });
        return {
            total: Object.keys(states).length,
            loaded: Object.keys(states).length - Object.keys(blocked).length,
            deferred: deferred,
            cascade: cascade,
            kept: kept,
            blocked: blocked
        };
    }

    // Icons of ALTOS_Page_Admin_Screens::svg() (paths of the design).
    var PATHS = {
        override: 'M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8z',
        inherited: 'M12 19V5M6 11l6-6 6 6',
        suggested: 'M9 18h6M10 21h4M12 3a6 6 0 0 0-3.6 10.8c.7.5 1.1 1.3 1.1 2.2h5c0-.9.4-1.7 1.1-2.2A6 6 0 0 0 12 3z',
        unsaved: 'M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4',
        condition: 'M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1M15 4v4M9 10v4M17 16v4',
        cascade: 'M6 3v10a4 4 0 0 0 4 4h9M15 13l4 4-4 4'
    };
    function svg(kind, size) {
        var ns = 'http://www.w3.org/2000/svg';
        var s = document.createElementNS(ns, 'svg');
        s.setAttribute('aria-hidden', 'true');
        s.setAttribute('focusable', 'false');
        s.setAttribute('width', String(size || 12));
        s.setAttribute('height', String(size || 12));
        s.setAttribute('viewBox', '0 0 24 24');
        s.setAttribute('fill', 'none');
        s.setAttribute('stroke', 'currentColor');
        s.setAttribute('stroke-width', size ? '2' : '2.2');
        s.setAttribute('stroke-linecap', 'round');
        s.setAttribute('stroke-linejoin', 'round');
        var p = document.createElementNS(ns, 'path');
        p.setAttribute('d', PATHS[kind] || PATHS.inherited);
        s.appendChild(p);
        return s;
    }
    function pill(kind, label, opts) {
        opts = opts || {};
        var el = document.createElement(opts.suggest ? 'button' : 'span');
        el.className = 'as-src';
        if (opts.suggest) {
            el.type = 'button';
            el.setAttribute('data-as-suggest', opts.suggest);
        }
        el.setAttribute('data-as-kind', kind);
        el.setAttribute('data-altos-source', kind);
        if (opts.title) {
            el.title = opts.title;
        }
        el.appendChild(svg(kind));
        el.appendChild(document.createTextNode(label));
        return el;
    }
    function setLine(el, text) {
        if (!el) {
            return;
        }
        el.textContent = '';
        if (text) {
            el.appendChild(svg('cascade', 13));
            el.appendChild(document.createTextNode(text));
        }
        el.hidden = !text;
    }

    var dirty = {};
    // Reset all to Default has nothing to do while every rule of this target is Default.
    function syncResetAll() {
        var btn = $('#as-reset-all', root);
        if (btn) {
            btn.disabled = !rows.some(function (r) {
                return r.seg && r.seg.getAttribute('data-altos-state') !== 'default';
            });
        }
    }
    function recalc() {
        syncResetAll();
        var states = {};
        rows.forEach(function (r) {
            var p = info[r.file] || {};
            // Protected rows always load, a rule the network locked applies with its state (server-rendered row).
            states[r.file] = r.file === data.self || p.protected ? 'enabled' : (p.locked ? p.locked.state : effective(r));
        });
        var sum = summarize(states);
        var children = {};
        Object.keys(sum.cascade).forEach(function (child) {
            (children[sum.cascade[child]] = children[sum.cascade[child]] || []).push(names[child] || child);
        });
        var counts = { all: rows.length, enabled: 0, defer: 0, disabled: 0, override: 0 };

        rows.forEach(function (r) {
            var p = info[r.file] || {};
            var cur = current(r);
            var inh = inherited(r.file);
            var eff = states[r.file];
            var shown = eff;
            if (sum.blocked[r.file]) {
                shown = 'disabled';
            } else if (eff === 'disabled' || (eff === 'defer' && !p.deferOk)) {
                shown = 'enabled';
            }
            var fixed = p.protected || !!p.locked;
            counts[shown]++;
            if (cur !== 'default' && !fixed) {
                counts.override++;
            }
            r.state = shown;
            r.override = cur !== 'default' && !fixed;

            if (!fixed && r.src) {
                var changed = !!dirty['rule:' + r.file];
                var inhTitle = inh.label ? ui.fmt(T.inherited, inh.label) : T.notSet;
                var b;
                if (sum.cascade[r.file]) {
                    b = pill('cascade', ui.fmt(T.cascadeChild, names[sum.cascade[r.file]] || sum.cascade[r.file]));
                } else if (cur !== 'default' && changed) {
                    b = p.suggested && p.suggested === cur ? pill('suggested', T.suggestedUnsaved) : pill('unsaved', T.overrideUnsaved);
                } else if (cur !== 'default') {
                    b = pill('override', T.override);
                } else if (p.suggested) {
                    b = pill('suggested', ui.fmt(T.suggested, LABELS[p.suggested] || p.suggested), { suggest: p.suggested, title: T.suggestedTitle });
                } else if (p.conditions) {
                    b = pill('condition', p.conditions === 1 ? T.conditionOne : ui.fmt(T.condition, p.conditions), { title: inhTitle });
                } else if (inh.label) {
                    b = pill('inherited', ui.fmt(T.inheritedFrom, inh.label), { title: inhTitle });
                } else {
                    b = pill('inherited', T.notSet);
                }
                r.src.textContent = '';
                r.src.appendChild(b);
            }
            if (r.reset) {
                r.reset.hidden = cur === 'default';
            }
            setLine(r.cascade, children[r.file] ? ui.fmt(T.cascadeParent, children[r.file].join(', ')) : '');
            if (r.kept) {
                r.kept.hidden = !sum.kept[r.file];
            }
            if (r.deferIgnored) {
                r.deferIgnored.hidden = fixed || p.deferOk || eff !== 'defer';
            }
            if (r.deferBlock) {
                r.deferBlock.hidden = fixed || !p.deferOk || eff !== 'defer' || !!data.deferLoads;
            }
        });

        Object.keys(counts).forEach(function (k) {
            var n = $('[data-as-n="' + k + '"]', root);
            if (n) {
                n.textContent = String(counts[k]);
            }
        });
        var loaded = $('[data-as-loaded]', root);
        if (loaded) {
            loaded.textContent = String(sum.loaded);
        }
        var deferredEl = $('[data-as-deferred]', root);
        if (deferredEl) {
            deferredEl.textContent = ', ' + ui.fmt(T.deferred, sum.deferred);
            deferredEl.hidden = sum.deferred === 0;
        }
        applyFilter();
    }

    // ---- Table filter: state buttons, search, the costliest rows first ------
    var filterGroup = $('.as-filter', root);
    var search = $('#as-q', root);
    var showAllBtn = $('#as-show-all', root);
    var limit = parseInt(data.showLimit, 10) || 0;
    var showAll = false;
    function filterValue() {
        var b = filterGroup ? $('button[aria-pressed="true"]', filterGroup) : null;
        return b ? b.getAttribute('data-as-filter') : 'all';
    }
    function applyFilter() {
        var f = filterValue();
        var q = search ? norm(search.value.trim()) : '';
        var limited = limit > 0 && !showAll && f === 'all' && !q;
        var shown = 0;
        var hits = 0;
        rows.forEach(function (r) {
            var hit = (f === 'all' || (f === 'override' ? r.override : r.state === f)) && (!q || r.text.indexOf(q) !== -1);
            if (hit) {
                hits++;
            }
            var visible = hit && (!limited || hits <= limit || !!dirty['rule:' + r.file] || (r.select && r.select.checked));
            r.el.hidden = !visible;
            shown += visible ? 1 : 0;
        });
        var none = $('#as-none', root);
        if (none) {
            none.hidden = shown !== 0 || rows.length === 0;
        }
        var out = $('[data-as-shown]', root);
        if (out) {
            out.textContent = fmt2(limit > 0 ? T.shownCost : T.shownName, shown, rows.length);
        }
        if (showAllBtn) {
            showAllBtn.hidden = !limited || shown >= hits;
        }
    }
    if (filterGroup) {
        filterGroup.addEventListener('click', function (e) {
            var b = e.target.closest('button[data-as-filter]');
            if (!b) {
                return;
            }
            $$('button[data-as-filter]', filterGroup).forEach(function (x) {
                x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
            });
            applyFilter();
        });
    }
    if (search) {
        search.addEventListener('input', applyFilter);
    }
    if (showAllBtn) {
        showAllBtn.addEventListener('click', function () {
            showAll = true;
            applyFilter();
            var next = rows.filter(function (r) { return !r.el.hidden; })[limit];
            var focus = next ? $('.altos-seg > button:not(:disabled)', next.el) : null;
            if (focus) {
                focus.focus();
            }
        });
    }

    // ---- Selection: a rule picked in a selected row goes to every selected row ----
    var selectAll = $('#as-select-all', root);
    function selectedRows() {
        return rows.filter(function (r) { return r.select && r.select.checked && !r.select.disabled && r.seg; });
    }
    function syncSelectAll() {
        if (!selectAll) {
            return;
        }
        var visible = rows.filter(function (r) { return r.select && !r.select.disabled && !r.el.hidden; });
        var checked = visible.filter(function (r) { return r.select.checked; });
        selectAll.checked = visible.length > 0 && checked.length === visible.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < visible.length;
    }
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            rows.forEach(function (r) {
                if (r.select && !r.select.disabled && !r.el.hidden) {
                    r.select.checked = selectAll.checked;
                }
            });
            syncSelectAll();
        });
    }
    root.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('[data-as-select]')) {
            syncSelectAll();
        }
    });

    // ---- Screen list: filter and collapsible groups -------------------------
    var treeQ = $('#as-tree-q', root);
    if (treeQ) {
        treeQ.addEventListener('input', function () {
            var q = norm(treeQ.value.trim());
            var any = false;
            $$('.as-tree__item--top, .as-tree__item--screen', root).forEach(function (a) {
                var hit = !q || norm(a.textContent).indexOf(q) !== -1;
                a.hidden = !hit;
                any = any || hit;
            });
            $$('[data-as-group]', root).forEach(function (g) {
                var head = $('.as-tree__item--group', g);
                var items = $('.as-tree__items', g);
                var headHit = !q || (head && norm(head.textContent).indexOf(q) !== -1);
                if (q && headHit) {
                    $$('.as-tree__item--screen', g).forEach(function (a) { a.hidden = false; });
                }
                var some = $$('.as-tree__item--screen', g).some(function (a) { return !a.hidden; });
                g.hidden = !(some || headHit);
                any = any || !g.hidden;
                if (q && items) {
                    items.hidden = false;
                    var chev = $('[data-as-collapse]', g);
                    if (chev) {
                        chev.setAttribute('aria-expanded', 'true');
                    }
                }
            });
            var none = $('#as-tree-none', root);
            if (none) {
                none.hidden = any;
            }
        });
    }
    root.addEventListener('click', function (e) {
        var chev = e.target.closest ? e.target.closest('[data-as-collapse]') : null;
        if (!chev) {
            return;
        }
        var list = document.getElementById(chev.getAttribute('aria-controls'));
        var open = chev.getAttribute('aria-expanded') !== 'true';
        chev.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (list) {
            list.hidden = !open;
        }
    });

    // ---- Changes ----------------------------------------------------------
    document.addEventListener('altos:segment', function (e) {
        var d = e.detail || {};
        if (!d.plugin) {
            return;
        }
        var row = d.group ? rowOf(d.group) : null;
        if (row && row.select && row.select.checked) {
            selectedRows().forEach(function (r) {
                if (r !== row && canSet(r.seg, d.value)) {
                    setRule(r.seg, d.value);
                }
            });
        }
        recalc();
    });
    document.addEventListener('altos:dirty', function (e) {
        dirty = (e.detail && e.detail.changes) || {};
        recalc();
    });
    document.addEventListener('altos:discarded', recalc);
    root.addEventListener('click', function (e) {
        var sug = e.target.closest ? e.target.closest('[data-as-suggest]') : null;
        if (sug) {
            var srow = rowOf(sug);
            var value = sug.getAttribute('data-as-suggest');
            if (srow && srow.seg && canSet(srow.seg, value)) {
                setRule(srow.seg, value);
                ui.refresh();
                recalc();
                var pressed = $('.altos-seg > button[aria-pressed="true"]', srow.el);
                if (pressed) {
                    pressed.focus();
                }
            }
            return;
        }
        var btn = e.target.closest ? e.target.closest('[data-as-reset]') : null;
        if (btn) {
            var row = rowOf(btn);
            if (row && row.seg) {
                setRule(row.seg, 'default');
                ui.refresh();
                recalc();
                var focus = $('.altos-seg > button:not(:disabled)', row.el);
                if (focus) {
                    focus.focus();
                }
            }
            return;
        }
        if (e.target.closest && e.target.closest('#as-reset-all')) {
            rows.forEach(function (r) {
                if (r.seg) {
                    setRule(r.seg, 'default');
                }
            });
            ui.refresh();
            recalc();
        }
    });

    // ---- Save: only the changed rules of this target, with the version of the option ----
    function updateTree(tree) {
        Object.keys(tree || {}).forEach(function (key) {
            var item = $('[data-as-key="' + key + '"]', root);
            var t = tree[key];
            var count = item ? $('[data-as-count] [aria-hidden]', item) : null;
            if (count) {
                count.textContent = t.loaded + '/' + t.total;
            }
        });
    }
    function ops(changes) {
        var out = [];
        Object.keys(changes).forEach(function (k) {
            if (k.indexOf('rule:') !== 0) {
                return;
            }
            var plugin = k.slice(5);
            var v = changes[k];
            out.push(v === 'enabled' || v === 'defer' || v === 'disabled' ? { path: [target.key, plugin], value: v } : { path: [target.key, plugin], delete: true });
        });
        return out;
    }
    // Unsaved changes for "Preview unsaved rules" (assets/ui/altos-preview.js), the same operations as a save.
    document.addEventListener('altos:preview-changes', function (e) {
        e.detail.changes = ops(ui.changes());
    });

    ui.page.onSave(function (changes) {
        var list = ops(changes);
        if (!list.length) {
            return Promise.resolve({});
        }
        return ui.page.save(data.saveAction, list, ui.page.version(data.option)).then(function (r) {
            updateTree(r && r.tree);
            return r;
        }, function (err) {
            if (err && err.conflict) {
                ui.confirm({ title: T.conflictTitle, text: T.conflictText, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        ui.discard();
                        window.location.reload();
                    }
                });
            }
            throw err;
        });
    });
    document.addEventListener('altos:saved', function () {
        // A saved suggestion is a plain override now.
        rows.forEach(function (r) {
            if (info[r.file] && current(r) !== 'default') {
                info[r.file].suggested = null;
            }
        });
        recalc();
    });

    // ---- Copy rules to... ------------------------------------------------
    var copyBtn = $('#as-copy', root);
    var copyDlg = $('#as-copy-dlg', root);
    if (copyBtn && copyDlg && typeof copyDlg.showModal === 'function') {
        var copyForm = $('#as-copy-form', copyDlg);
        var copyErr = $('#as-copy-error', copyDlg);
        var copyOk = $('#as-copy-ok', copyDlg);
        var copyQ = $('#as-copy-q', copyDlg);
        var copyItems = $$('.as-copy__item', copyDlg);
        var copyBusy = false;
        var showCopyError = function (text) {
            copyErr.textContent = text || '';
            copyErr.hidden = !text;
        };
        copyBtn.addEventListener('click', function () {
            if (Object.keys(ui.changes() || {}).length) {
                ui.toast(T.copyDirty, 'error');
                return;
            }
            copyForm.reset();
            copyItems.forEach(function (i) { i.hidden = false; });
            $('#as-copy-none', copyDlg).hidden = true;
            showCopyError('');
            copyDlg.showModal();
            if (copyQ) {
                copyQ.focus();
            }
        });
        copyDlg.addEventListener('close', function () {
            copyBtn.focus();
        });
        $('#as-copy-cancel', copyDlg).addEventListener('click', function () {
            copyDlg.close();
        });
        if (copyQ) {
            copyQ.addEventListener('input', function () {
                var q = norm(copyQ.value.trim());
                var any = false;
                copyItems.forEach(function (i) {
                    var hit = !q || norm(i.textContent).indexOf(q) !== -1;
                    i.hidden = !hit;
                    any = any || hit;
                });
                $('#as-copy-none', copyDlg).hidden = any;
            });
        }
        copyForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (copyBusy) {
                return;
            }
            var targets = $$('input[name="targets"]:checked', copyForm).map(function (c) { return c.value; });
            if (!targets.length) {
                showCopyError(T.copyNone);
                return;
            }
            var mode = $('input[name="mode"]:checked', copyForm);
            copyBusy = true;
            copyOk.disabled = true;
            showCopyError('');
            ui.page.save(data.copyAction, { source: target.key, targets: targets, mode: mode ? mode.value : 'replace' }, ui.page.version(data.option)).then(function (r) {
                copyBusy = false;
                copyOk.disabled = false;
                updateTree(r && r.tree);
                copyDlg.close();
                ui.toast((r && r.message) || ui.text.saved);
            }, function (err) {
                copyBusy = false;
                copyOk.disabled = false;
                if (err && err.conflict) {
                    copyDlg.close();
                    ui.confirm({ title: T.conflictTitle, text: T.conflictText, button: T.reload, danger: false }).then(function (yes) {
                        if (yes) {
                            window.location.reload();
                        }
                    });
                    return;
                }
                showCopyError((err && err.message) || '');
            });
        });
    }

    recalc();
}());
