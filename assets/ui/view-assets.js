/**
 * ALTOS view: Rules / Assets. Table of the scripts and styles of one page type (asset audit) with a rule per
 * asset, saved into sapm_frontend_asset_rules through the ALTOS_UI_Store action of the page.
 *
 * Every edited asset is a composite field "as|<context>|<s or c>|<handle>" (default, dequeue, defer, async), so
 * the change bar counts and discards single assets. The asset audit switch is the field "audit" and is saved
 * through the frontend settings action. Safeguards mirror SAPM_Asset_Guard: protected assets get no rule, and a
 * new Dequeue or Defer of an asset other assets need asks to give them the same rule (Async is refused).
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'assets') {
        return;
    }
    var data = ui.page.data();
    if (!data || !data.available) {
        return;
    }
    var T = data.text || {};
    var LISTS = { dequeue_scripts: 's', dequeue_styles: 'c', defer_scripts: 's', async_scripts: 's' };
    var LABEL = { 'default': T['default'], dequeue: T.dequeue, defer: T.defer, async: T.async };
    var assets = obj(data.assets);
    var byContext = obj(data.byContext);
    var contexts = Array.isArray(data.contexts) ? data.contexts : [];
    var wcContexts = Array.isArray(data.wcContexts) ? data.wcContexts : [];
    var saved = clean(obj(data.rules));
    var cur = clone(saved);

    var ctxSel = document.getElementById('altos-as-ctx');
    var typeBar = document.getElementById('altos-as-type');
    var search = document.getElementById('altos-as-q');
    var rowsEl = document.getElementById('altos-as-rows');
    var meta = document.getElementById('altos-as-meta');
    var none = document.getElementById('altos-as-none');
    var table = document.getElementById('altos-as-table');
    var typeFilter = 'all';
    var rowByKey = {};
    // Groups by source (plugin, theme, WordPress): open ones show their assets; the choice lasts per page type.
    var openGroups = {};

    function obj(v) {
        return v && typeof v === 'object' && !Array.isArray(v) ? v : {};
    }
    function clone(v) {
        return JSON.parse(JSON.stringify(v === undefined ? null : v));
    }
    function list(v) {
        if (Array.isArray(v)) {
            return v.slice();
        }
        return v && typeof v === 'object' ? Object.keys(v).map(function (k) { return v[k]; }) : [];
    }
    function clean(rules) {
        var out = {};
        Object.keys(rules).forEach(function (ctx) {
            var e = obj(rules[ctx]);
            out[ctx] = {};
            Object.keys(LISTS).forEach(function (l) { out[ctx][l] = list(e[l]); });
        });
        return out;
    }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) {
            n.className = cls;
        }
        if (text !== undefined && text !== null) {
            n.textContent = String(text);
        }
        return n;
    }
    function ctxLabel(id) {
        if (id === '_global') {
            return T.allTypes;
        }
        for (var i = 0; i < contexts.length; i++) {
            if (contexts[i].id === id) {
                return contexts[i].label;
            }
        }
        return id;
    }
    function names(handles) {
        var shown = handles.slice(0, 4).join(', ');
        return handles.length > 4 ? shown + ', ...' : shown;
    }

    // -- Rules ------------------------------------------------------------------------------------

    function entry(rules, ctx) {
        if (!rules[ctx]) {
            rules[ctx] = {};
            Object.keys(LISTS).forEach(function (l) { rules[ctx][l] = []; });
        }
        return rules[ctx];
    }
    function stateOf(rules, ctx, t, h) {
        var e = rules[ctx];
        if (!e) {
            return 'default';
        }
        if (t === 's') {
            if (e.dequeue_scripts.indexOf(h) !== -1) { return 'dequeue'; }
            if (e.defer_scripts.indexOf(h) !== -1) { return 'defer'; }
            if (e.async_scripts.indexOf(h) !== -1) { return 'async'; }
            return 'default';
        }
        return e.dequeue_styles.indexOf(h) !== -1 ? 'dequeue' : 'default';
    }
    function setState(rules, ctx, t, h, value) {
        var e = entry(rules, ctx);
        var lists = t === 's' ? ['dequeue_scripts', 'defer_scripts', 'async_scripts'] : ['dequeue_styles'];
        lists.forEach(function (l) { e[l] = e[l].filter(function (x) { return x !== h; }); });
        if (value !== 'default') {
            var target = value + (t === 's' ? '_scripts' : '_styles');
            if (e[target]) {
                e[target].push(h);
            }
        }
    }
    // State on a page type: its own rule, else the rule of all page types.
    function effective(rules, ctx, t, h) {
        var own = ctx === '_global' ? 'default' : stateOf(rules, ctx, t, h);
        return own !== 'default' ? own : stateOf(rules, '_global', t, h);
    }

    // -- Assets of a page type --------------------------------------------------------------------

    function keysOf(ctx) {
        if (ctx !== '_global') {
            return Object.keys(obj(byContext[ctx]));
        }
        var seen = {};
        Object.keys(byContext).forEach(function (c) {
            Object.keys(obj(byContext[c])).forEach(function (k) { seen[k] = true; });
        });
        Object.keys(assets).forEach(function (k) {
            var a = assets[k];
            if (stateOf(cur, '_global', a.t, a.h) !== 'default' || stateOf(saved, '_global', a.t, a.h) !== 'default') {
                seen[k] = true;
            }
        });
        return Object.keys(seen);
    }
    function buildGraph(t) {
        var g = {};
        Object.keys(assets).forEach(function (k) {
            if (assets[k].t === t) {
                g[assets[k].h] = list(assets[k].deps);
            }
        });
        return g;
    }
    function needs(g, root) {
        var seen = {};
        var stack = [root];
        while (stack.length) {
            var h = stack.pop();
            if (seen[h]) {
                continue;
            }
            seen[h] = true;
            (g[h] || []).forEach(function (d) { if (!seen[d]) { stack.push(d); } });
        }
        return seen;
    }
    var GRAPH = { s: buildGraph('s'), c: buildGraph('c') };

    // Handles of a page type (same type) that need h, directly or through others.
    function dependents(ctx, t, h) {
        var g = GRAPH[t];
        var out = [];
        keysOf(ctx).forEach(function (k) {
            var a = assets[k];
            if (a && a.t === t && a.h !== h && needs(g, a.h)[h]) {
                out.push(a.h);
            }
        });
        return out;
    }
    function protectedWhy(ctx, a) {
        if (a.why) {
            return a.why;
        }
        return a.wc && wcContexts.indexOf(ctx) !== -1 ? 'wc' : '';
    }

    // Assets that would break when h gets value on ctx: {list, locked}. For All page types every recorded page
    // type is checked with its own rules.
    function blocking(ctx, t, h, value, rules) {
        var targets = ctx === '_global' ? Object.keys(byContext) : [ctx];
        var found = {};
        var locked = [];
        targets.forEach(function (c) {
            if (keysOf(c).indexOf(t + ':' + h) === -1) {
                return;
            }
            dependents(c, t, h).forEach(function (user) {
                var st = effective(rules, c, t, user);
                if (st === 'dequeue' || (value === 'defer' && st === 'defer')) {
                    return;
                }
                if (!found[user]) {
                    found[user] = true;
                    var a = assets[t + ':' + user];
                    if (a && protectedWhy(c, a)) {
                        locked.push(user);
                    }
                }
            });
        });
        return { list: Object.keys(found), locked: locked };
    }

    // -- Change bar fields ------------------------------------------------------------------------

    var fields = {};
    function fieldKey(ctx, t, h) {
        return 'as|' + ctx + '|' + t + '|' + h;
    }
    function track(ctx, t, h) {
        var key = fieldKey(ctx, t, h);
        if (fields[key]) {
            return;
        }
        fields[key] = true;
        ui.field(key, {
            initial: stateOf(saved, ctx, t, h),
            get: function () { return stateOf(cur, ctx, t, h); },
            set: function (v) {
                setState(cur, ctx, t, h, v);
                render();
            },
            rows: function () {
                var row = ctxSel && ctxSel.value === ctx ? rowByKey[t + ':' + h] : null;
                return row ? [row] : [];
            }
        });
    }
    function apply(ctx, t, handles, value) {
        handles.forEach(function (h) {
            setState(cur, ctx, t, h, value);
            track(ctx, t, h);
        });
        render();
        ui.refresh();
    }

    function onRule(sel) {
        var ctx = sel.getAttribute('data-as-ctx');
        var t = sel.getAttribute('data-as-t');
        var h = sel.getAttribute('data-as-h');
        var value = sel.value;
        var prev = stateOf(cur, ctx, t, h);
        var revert = function () {
            sel.value = prev;
        };
        if (value === 'default') {
            apply(ctx, t, [h], value);
            return;
        }
        var probe = clone(cur);
        setState(probe, ctx, t, h, value);
        var b = blocking(ctx, t, h, value, probe);
        if (!b.list.length) {
            apply(ctx, t, [h], value);
            return;
        }
        if (value === 'async') {
            revert();
            ui.toast(ui.fmt(T.asyncRefused, h, names(b.list)), 'error');
            return;
        }
        if (b.locked.length) {
            revert();
            ui.toast(ui.fmt(T.cascadeProtected, h, names(b.locked)), 'error');
            return;
        }
        ui.confirm({
            title: ui.fmt(T.cascadeTitle, h),
            text: ui.fmt(T.cascadeText, LABEL[value], names(b.list)),
            button: ui.fmt(T.cascadeButton, LABEL[value]),
            danger: value === 'dequeue'
        }).then(function (yes) {
            if (!yes) {
                revert();
                return;
            }
            // Dependents need the same rule; a dependent of a dependent is covered by the same list.
            apply(ctx, t, [h].concat(b.list), value);
        });
    }

    // -- Rendering --------------------------------------------------------------------------------

    function ago(ts) {
        var s = Math.max(0, (data.now || 0) - ts);
        if (s < 90) {
            return T.justNow;
        }
        if (s < 5400) {
            return ui.fmt(T.minutesAgo, Math.round(s / 60));
        }
        if (s < 172800) {
            return ui.fmt(T.hoursAgo, Math.round(s / 3600));
        }
        return ui.fmt(T.daysAgo, Math.round(s / 86400));
    }

    function ruleControl(ctx, a, why) {
        if (why) {
            var badge = el('span', 'altos-badge');
            badge.setAttribute('data-altos-source', 'protected');
            badge.textContent = T.protected + ': ' + (T['why_' + why] || T.why_filter);
            return badge;
        }
        var sel = el('select', 'altos-as-rule');
        sel.setAttribute('data-as-ctx', ctx);
        sel.setAttribute('data-as-t', a.t);
        sel.setAttribute('data-as-h', a.h);
        sel.setAttribute('aria-label', ui.fmt(T.ruleFor, a.h));
        var state = stateOf(cur, ctx, a.t, a.h);
        var inherited = ctx === '_global' ? 'default' : stateOf(cur, '_global', a.t, a.h);
        var opts = a.t === 's' ? ['default', 'dequeue', 'defer', 'async'] : ['default', 'dequeue'];
        opts.forEach(function (v) {
            var o = el('option', '', v === 'default' && inherited !== 'default' ? ui.fmt(T.defaultFrom, LABEL[inherited]) : LABEL[v]);
            o.value = v;
            o.selected = v === state;
            sel.appendChild(o);
        });
        return sel;
    }

    function row(ctx, key, flags) {
        var a = assets[key];
        var why = protectedWhy(ctx, a);
        var eff = effective(cur, ctx, a.t, a.h);
        var r = el('div', 'altos-tr');
        r.setAttribute('role', 'row');
        r.setAttribute('data-altos-row', '');
        r.setAttribute('data-as-row', '');
        r.setAttribute('data-as-t', a.t);
        r.setAttribute('data-as-name', (a.h + ' ' + a.src + ' ' + a.source).toLowerCase());
        r.setAttribute('data-effect', eff);
        r.setAttribute('data-as-group', a.source || '');

        var name = el('div', 'altos-as-asset');
        name.setAttribute('role', 'cell');
        var title = el('span', 'altos-as-handle');
        title.appendChild(el('span', 'altos-strong altos-mono', a.h));
        title.appendChild(el('span', 'altos-badge', a.t === 's' ? T.script : T.style));
        if (flags && !flags.q) {
            title.appendChild(el('span', 'altos-badge', T.dependency));
        }
        name.appendChild(title);
        if (a.src) {
            var src = el('span', 'altos-as-src altos-mono altos-muted', a.src);
            src.title = a.src;
            name.appendChild(src);
        }
        r.appendChild(name);

        var cells = el('div', 'altos-cells');
        cells.appendChild(el('div', 'altos-as-from', a.source)).setAttribute('role', 'cell');
        var depCell = el('div', 'altos-as-deps altos-small');
        depCell.setAttribute('role', 'cell');
        var users = ctx === '_global' ? [] : dependents(ctx, a.t, a.h);
        var notes = [];
        if (users.length) {
            notes.push(ui.fmt(T.neededBy, names(users)));
        }
        if (list(a.deps).length) {
            notes.push(ui.fmt(T.needs, names(list(a.deps))));
        }
        if (eff === 'dequeue' && ctx !== '_global') {
            var keep = users.filter(function (u) { return effective(cur, ctx, a.t, u) !== 'dequeue'; });
            if (keep.length) {
                notes.push(ui.fmt(T.kept, names(keep)));
            }
        }
        if (flags && flags.d) {
            notes.push(T.dequeuedNow);
        }
        if (!flags && ctx !== '_global') {
            notes.push(T.notRecorded);
        }
        notes.forEach(function (n) { depCell.appendChild(el('span', 'altos-muted', n)); });
        cells.appendChild(depCell);
        r.appendChild(cells);

        var rule = el('div', 'altos-as-rulecell');
        rule.setAttribute('role', 'cell');
        rule.appendChild(ruleControl(ctx, a, why));
        r.appendChild(rule);
        return r;
    }

    function groupRow(g) {
        var r = el('div', 'altos-tr altos-as-group');
        r.setAttribute('role', 'row');
        r.setAttribute('data-as-head', g);
        var cell = el('div', 'altos-as-group__cell');
        cell.setAttribute('role', 'cell');
        var btn = el('button', 'altos-as-group__btn');
        btn.type = 'button';
        btn.setAttribute('aria-expanded', openGroups[g] ? 'true' : 'false');
        btn.appendChild(el('span', 'altos-as-group__chev'));
        btn.appendChild(el('span', 'altos-as-group__name', g || T.other || ''));
        btn.appendChild(el('span', 'altos-as-group__n altos-muted', ''));
        btn.appendChild(el('span', 'altos-as-group__ruled', ''));
        btn.addEventListener('click', function () {
            openGroups[g] = !openGroups[g];
            btn.setAttribute('aria-expanded', openGroups[g] ? 'true' : 'false');
            filter();
        });
        cell.appendChild(btn);
        r.appendChild(cell);
        return r;
    }

    function render() {
        if (!rowsEl || !ctxSel) {
            return;
        }
        var ctx = ctxSel.value;
        var map = obj(byContext[ctx]);
        // A page type also offers the assets recorded on other page types ("not recorded here"): the audit may
        // have run while a plugin was blocked on this type.
        var keys = (ctx === '_global' ? keysOf(ctx) : keysOf('_global').concat(keysOf(ctx))).filter(function (k, i, all) {
            return assets[k] && all.indexOf(k) === i;
        });
        keys.sort(function (x, y) {
            var a = assets[x];
            var b = assets[y];
            if ((a.source || '') !== (b.source || '')) {
                return (a.source || '').localeCompare(b.source || '');
            }
            if (a.t !== b.t) {
                return a.t === 's' ? -1 : 1;
            }
            var qa = map[x] ? map[x].q : 1;
            var qb = map[y] ? map[y].q : 1;
            if (qa !== qb) {
                return qb - qa;
            }
            return a.h.localeCompare(b.h);
        });
        rowsEl.textContent = '';
        rowByKey = {};
        var counts = { s: 0, c: 0 };
        var ruled = {};
        keys.forEach(function (k) {
            if (effective(cur, ctx, assets[k].t, assets[k].h) !== 'default') {
                ruled[assets[k].source || ''] = true;
            }
        });
        if (openGroups._ctx !== ctx) {
            openGroups = { _ctx: ctx };
            Object.keys(ruled).forEach(function (g) { openGroups[g] = true; });
        }
        var lastGroup = null;
        keys.forEach(function (k) {
            var g = assets[k].source || '';
            if (g !== lastGroup) {
                rowsEl.appendChild(groupRow(g));
                lastGroup = g;
            }
            var r = row(ctx, k, ctx === '_global' ? { q: 1, d: 0 } : map[k]);
            rowByKey[k] = r;
            rowsEl.appendChild(r);
            counts[assets[k].t]++;
        });
        if (meta) {
            var parts = [ui.fmt(T.scriptsCount, counts.s), ui.fmt(T.stylesCount, counts.c)];
            contexts.forEach(function (c) {
                if (c.id === ctx && c.checked) {
                    parts.push(ui.fmt(T.recorded, ago(c.checked), c.url || '/'));
                }
            });
            meta.textContent = ctx !== '_global' && !keys.length ? T.noData : parts.join(', ');
        }
        filter();
        ui.refresh();
    }

    function filter() {
        var q = search ? search.value.trim().toLowerCase() : '';
        var shown = 0;
        var hits = {};
        var rules = {};
        Array.prototype.forEach.call(rowsEl.querySelectorAll('[data-as-row]'), function (r) {
            var g = r.getAttribute('data-as-group') || '';
            var hit = (typeFilter === 'all' || r.getAttribute('data-as-t') === typeFilter) && (!q || (r.getAttribute('data-as-name') || '').indexOf(q) !== -1);
            // a search opens every group with a match
            r.hidden = !hit || (!q && !openGroups[g]);
            hits[g] = (hits[g] || 0) + (hit ? 1 : 0);
            rules[g] = (rules[g] || 0) + (hit && r.getAttribute('data-effect') !== 'default' ? 1 : 0);
            shown += hit ? 1 : 0;
        });
        Array.prototype.forEach.call(rowsEl.querySelectorAll('[data-as-head]'), function (h) {
            var g = h.getAttribute('data-as-head') || '';
            h.hidden = !hits[g];
            var btn = h.querySelector('button');
            btn.setAttribute('aria-expanded', q || openGroups[g] ? 'true' : 'false');
            btn.querySelector('.altos-as-group__n').textContent = String(hits[g] || 0);
            btn.querySelector('.altos-as-group__ruled').textContent = rules[g] ? ui.fmt(T.groupRules, rules[g]) : '';
        });
        if (table) {
            table.hidden = shown === 0;
        }
        if (none) {
            none.textContent = T.noMatch;
            none.hidden = !(rowsEl.children.length > 0 && shown === 0);
        }
    }

    // -- Events -----------------------------------------------------------------------------------

    if (rowsEl) {
        rowsEl.addEventListener('change', function (e) {
            if (e.target.matches && e.target.matches('select.altos-as-rule')) {
                e.stopPropagation();
                onRule(e.target);
            }
        });
    }
    if (ctxSel) {
        ctxSel.addEventListener('change', function () {
            render();
            try {
                var url = new URL(window.location.href);
                url.searchParams.set('context', ctxSel.value);
                window.history.replaceState(null, '', url.toString());
            } catch (err) { /* old browser: the address keeps the first page type */ }
        });
    }
    if (typeBar) {
        typeBar.addEventListener('click', function (e) {
            var b = e.target.closest('button[data-as-type]');
            if (!b) {
                return;
            }
            typeFilter = b.getAttribute('data-as-type');
            Array.prototype.forEach.call(typeBar.querySelectorAll('button[data-as-type]'), function (x) {
                x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
            });
            filter();
        });
    }
    if (search) {
        search.addEventListener('input', filter);
    }

    ui.page.onSave(function (changes) {
        var touched = {};
        var auditKey = Object.prototype.hasOwnProperty.call(changes, 'audit');
        Object.keys(changes).forEach(function (key) {
            if (key.indexOf('as|') === 0) {
                touched[key.split('|')[1]] = true;
            }
        });
        var payload = {};
        Object.keys(touched).forEach(function (ctx) {
            var e = cur[ctx];
            var empty = !e || Object.keys(LISTS).every(function (l) { return !e[l].length; });
            payload[ctx] = empty ? null : e;
        });
        var messages = [];
        var steps = Promise.resolve();
        if (Object.keys(payload).length) {
            steps = steps.then(function () {
                return ui.page.save(data.save, payload, ui.page.version('sapm_frontend_asset_rules')).then(function (r) {
                    saved = clean(obj(r && r.value ? r.value : cur));
                    messages.push(r && r.message);
                });
            });
        }
        if (auditKey && data.saveSettings) {
            steps = steps.then(function () {
                return ui.page.save(data.saveSettings, { asset_audit: !!changes.audit }, ui.page.version('sapm_frontend_settings')).then(function (r) {
                    messages.push(r && r.message);
                });
            });
        }
        return steps.then(function () {
            return messages.length === 1 ? { message: messages[0] } : {};
        }, function (err) {
            if (err && err.conflict) {
                ui.confirm({ title: T.conflictTitle, text: err.message, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        window.location.reload();
                    }
                });
            }
            throw err;
        });
    });

    render();
}());
