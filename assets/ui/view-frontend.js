/**
 * ALTOS view: Rules / Frontend. Matrix of plugins x page types (sapm_frontend_rules) and the frontend switches
 * (sapm_frontend_settings), each saved through its own ALTOS_UI_Store action from the change bar.
 *
 * Field keys: "fe|<context>|<plugin>" (enabled, disabled, default), "mode|<context>" (inherit, passthrough,
 * blacklist, whitelist), "fs_<setting>" (switches). A cell and a column name are menu buttons; the chosen value
 * goes into a hidden input with the field key, so the change bar tracks it like any other control. The effect
 * shown in a cell follows SAPM_Frontend::filter_frontend_plugins() and is recalculated from the unsaved state on
 * every change.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'frontend') {
        return;
    }
    var data = ui.page.data();
    var T = data.text || {};
    var table = document.getElementById('altos-fe-matrix');
    var SETTINGS = {
        fs_enabled: 'enabled',
        fs_admin_bypass: 'admin_bypass',
        fs_wc_protection: 'wc_protection',
        fs_sampling_enabled: 'sampling_enabled',
        fs_asset_audit: 'asset_audit'
    };
    var MODES = ['passthrough', 'blacklist', 'whitelist'];
    var LABELS = { 'default': T['default'] || 'Default', enabled: T.enable || 'Enable', disabled: T.block || 'Block' };
    var MODE_LABELS = { inherit: T.modeInherit, passthrough: T.modePassthrough, blacklist: T.modeBlacklist, whitelist: T.modeWhitelist };
    var uiRoot = document.querySelector('.altos-ui') || document.body;
    var saved = asObject(data.rules);
    var reloadAfterSave = false;
    var CONTEXT_WINS = !!data.frontendFixes;

    function clone(v) {
        return JSON.parse(JSON.stringify(v === undefined ? null : v));
    }
    // an empty PHP array arrives as [], the rules are keyed by context
    function asObject(v) {
        return v && typeof v === 'object' && !Array.isArray(v) ? clone(v) : {};
    }
    function $$(sel, ctx) {
        return Array.prototype.slice.call((ctx || document).querySelectorAll(sel));
    }
    // PHP lists can arrive as objects when their keys are not 0..n
    function list(v) {
        if (Array.isArray(v)) {
            return v.slice();
        }
        return v && typeof v === 'object' ? Object.keys(v).map(function (k) { return v[k]; }) : [];
    }
    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(str || '').replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
            return v === undefined ? '' : String(v);
        });
    }
    function entryOf(rules, ctx) {
        var e = rules[ctx];
        return e && typeof e === 'object' && !Array.isArray(e) ? e : null;
    }
    function modeOf(rules, ctx) {
        var e = entryOf(rules, ctx);
        var g = entryOf(rules, '_global');
        var m = e && e._mode !== undefined && e._mode !== null ? e._mode : (g && g._mode !== undefined && g._mode !== null ? g._mode : 'passthrough');
        return MODES.indexOf(m) === -1 ? 'passthrough' : m;
    }
    // Same precedence as SAPM_Frontend::resolve_rule_lists() and rule_skips(): with Frontend fixes on, Enable or
    // Block on a page type wins over the Default column; with them off both lists are summed.
    function effect(rules, ctx, plugin) {
        var mode = modeOf(rules, ctx);
        if (mode === 'passthrough') {
            return 'loads';
        }
        var e = entryOf(rules, ctx) || {};
        var g = entryOf(rules, '_global') || {};
        var off, on;
        if (CONTEXT_WINS) {
            var eOn = list(e.enabled_plugins);
            var eOff = list(e.disabled_plugins);
            off = list(g.disabled_plugins).filter(function (p) { return eOn.indexOf(p) === -1; }).concat(eOff);
            on = list(g.enabled_plugins).filter(function (p) { return eOff.indexOf(p) === -1; }).concat(eOn);
        } else {
            off = list(g.disabled_plugins).concat(list(e.disabled_plugins));
            on = list(g.enabled_plugins).concat(list(e.enabled_plugins));
        }
        if (mode === 'blacklist') {
            return off.indexOf(plugin) === -1 ? 'loads' : 'skipped';
        }
        if (CONTEXT_WINS && off.indexOf(plugin) !== -1) {
            return 'skipped';
        }
        return on.indexOf('*') !== -1 || on.indexOf(plugin) !== -1 ? 'loads' : 'skipped';
    }
    function ensure(rules, ctx, mode) {
        var e = entryOf(rules, ctx);
        if (!e) {
            e = rules[ctx] = { _mode: mode };
        }
        e._mode = MODES.indexOf(e._mode) === -1 ? mode : e._mode;
        e.disabled_plugins = list(e.disabled_plugins);
        e.enabled_plugins = list(e.enabled_plugins);
        return e;
    }
    function modeInput(ctx) {
        return table ? table.querySelector('input.altos-fe-mode[data-fe-ctx="' + CSS.escape(ctx) + '"]') : null;
    }
    function valueInput(button) {
        return button.parentNode.querySelector('input[data-altos-key]');
    }

    // Saved rules plus the unsaved changes: {rules, touched} where touched lists the changed context entries.
    function build(changes) {
        var rules = clone(saved);
        var touched = {};
        Object.keys(changes).forEach(function (key) {
            if (key.indexOf('mode|') !== 0 || MODES.indexOf(changes[key]) === -1) {
                return;
            }
            var ctx = key.slice(5);
            ensure(rules, ctx, changes[key])._mode = changes[key];
            touched[ctx] = true;
        });
        Object.keys(changes).forEach(function (key) {
            if (key.indexOf('fe|') !== 0) {
                return;
            }
            var rest = key.slice(3);
            var cut = rest.indexOf('|');
            var ctx = rest.slice(0, cut);
            var plugin = rest.slice(cut + 1);
            var value = changes[key];
            var inherited = modeOf(rules, '_global');
            var e = ensure(rules, ctx, inherited === 'passthrough' && value === 'disabled' ? 'blacklist' : inherited);
            e.disabled_plugins = e.disabled_plugins.filter(function (p) { return p !== plugin; });
            e.enabled_plugins = e.enabled_plugins.filter(function (p) { return p !== plugin; });
            if (value === 'disabled') {
                e.disabled_plugins.push(plugin);
            } else if (value === 'enabled') {
                e.enabled_plugins.push(plugin);
            }
            touched[ctx] = true;
        });
        return { rules: rules, touched: touched };
    }

    // [visible text, full text]: a Default cell shows the result of the Default column; a rule that does not
    // decide keeps its name and the full text names the result.
    function cellText(state, eff) {
        var result = eff === 'loads' ? LABELS.enabled : LABELS.disabled;
        if (state === 'default') {
            return [result, fmt(T.followsDefault, result)];
        }
        var natural = state === 'enabled' ? 'loads' : 'skipped';
        return [LABELS[state], natural === eff ? LABELS[state] : fmt(eff === 'loads' ? T.loads : T.skipped, LABELS[state])];
    }
    function setText(el, text) {
        if (el && el.textContent !== text) {
            el.textContent = text;
        }
    }

    // Effects, cell texts, the skipped count of every column and the status line from the current (unsaved) state.
    function render() {
        if (!table) {
            return;
        }
        var rules = build(ui.changes()).rules;
        var counts = {};
        $$('button.altos-fe-cell', table).forEach(function (btn) {
            var ctx = btn.getAttribute('data-fe-ctx');
            var plugin = btn.getAttribute('data-fe-plugin');
            var input = valueInput(btn);
            var state = input ? input.value : 'default';
            var global = ctx === '_global';
            var eff = global ? (state === 'disabled' ? 'skipped' : 'loads') : effect(rules, ctx, plugin);
            var cell = btn.parentNode;
            cell.setAttribute('data-effect', eff);
            cell.setAttribute('data-state', state);
            var t = cellText(state, eff);
            setText(btn.querySelector('.altos-fe-cell__text'), t[0]);
            var label = fmt(T.cellLabel, btn.getAttribute('data-fe-name'), btn.getAttribute('data-fe-col'), t[1]);
            if (btn.getAttribute('aria-label') !== label) {
                btn.setAttribute('aria-label', label);
                btn.setAttribute('title', label);
            }
            if (!global && eff === 'skipped') {
                counts[ctx] = (counts[ctx] || 0) + 1;
            }
        });
        var types = 0;
        var active = 0;
        var total = 0;
        $$('[role="columnheader"][data-fe-ctx]', table).forEach(function (th) {
            var ctx = th.getAttribute('data-fe-ctx');
            var name = th.querySelector('button.altos-fe-col__name');
            var input = modeInput(ctx);
            if (name && input) {
                var label = fmt(T.modeLabel, name.getAttribute('data-fe-col'), MODE_LABELS[input.value] || input.value);
                if (name.getAttribute('aria-label') !== label) {
                    name.setAttribute('aria-label', label);
                }
            }
            if (ctx === '_global') {
                return;
            }
            types++;
            total += counts[ctx] || 0;
            active += counts[ctx] ? 1 : 0;
            var guarded = th.getAttribute('data-fe-tone') === 'protected';
            setText(th.querySelector('[data-fe-count]'), counts[ctx] ? fmt(T.skippedCount, counts[ctx]) : (guarded ? T.protectedCol : T.noneSkipped));
        });
        var status = document.getElementById('altos-fe-status');
        var master = document.getElementById('altos-fe-enabled');
        if (status && master) {
            var text = T.statusOff;
            if (master.checked) {
                text = fmt(T.statusActive, active, types);
                var avg = types ? Math.round(total / types) : 0;
                if (avg > 0) {
                    text += ', ' + fmt(T.statusAvg, avg);
                }
            }
            setText(status, text);
        }
    }

    // -- Menus of the cells and the column names ------------------------------------------------------------
    // One floating menu (role menu, items menuitemradio) next to the button that opened it: arrows, Home and End
    // move, a letter jumps, Enter or Space chooses, Escape and Tab close (Escape gives the focus back).
    var menu = null;
    var menuFor = null;
    var menuPick = null;

    function menuItems() {
        return menu ? $$('button[role="menuitemradio"]', menu) : [];
    }
    function closeMenu(focusBack) {
        if (!menu || menu.hidden) {
            return;
        }
        menu.hidden = true;
        var owner = menuFor;
        menuFor = null;
        menuPick = null;
        if (owner) {
            owner.setAttribute('aria-expanded', 'false');
            if (focusBack) {
                owner.focus();
            }
        }
    }
    function place(owner) {
        var r = owner.getBoundingClientRect();
        var w = menu.offsetWidth;
        var h = menu.offsetHeight;
        var left = Math.min(Math.max(8, r.left + r.width / 2 - w / 2), window.innerWidth - w - 8);
        var top = r.bottom + 6;
        if (top + h > window.innerHeight - 8 && r.top - h - 6 > 8) {
            top = r.top - h - 6;
        }
        menu.style.left = Math.round(left) + 'px';
        menu.style.top = Math.round(top) + 'px';
    }
    function choose(item) {
        if (item.getAttribute('aria-disabled') === 'true') {
            return;
        }
        var pick = menuPick;
        var value = item.getAttribute('data-fe-value');
        closeMenu(true);
        if (pick) {
            pick(value);
        }
    }
    function menuKeys(e) {
        var items = menuItems();
        var i = items.indexOf(document.activeElement);
        var next = null;
        switch (e.key) {
            case 'ArrowDown':
                next = items[(i + 1) % items.length];
                break;
            case 'ArrowUp':
                next = items[(i - 1 + items.length) % items.length];
                break;
            case 'Home':
                next = items[0];
                break;
            case 'End':
                next = items[items.length - 1];
                break;
            case 'Escape':
                e.preventDefault();
                closeMenu(true);
                return;
            case 'Tab':
                closeMenu(false);
                return;
            case 'Enter':
            case ' ':
                e.preventDefault();
                if (i !== -1) {
                    choose(items[i]);
                }
                return;
            default:
                if (e.key.length === 1 && /\S/.test(e.key)) {
                    var k = e.key.toLowerCase();
                    var from = items.slice(i + 1).concat(items.slice(0, i + 1));
                    next = from.filter(function (b) { return b.textContent.trim().toLowerCase().indexOf(k) === 0; })[0] || null;
                }
        }
        if (next) {
            e.preventDefault();
            next.focus();
        }
    }
    // items: [{value, label, tone (undefined = no dot), checked, disabled, title}]; pick(value) runs for an enabled item
    function openMenu(owner, label, items, pick, focusLast) {
        if (!menu) {
            menu = document.createElement('div');
            menu.className = 'altos-fe-menu';
            menu.id = 'altos-fe-menu';
            menu.setAttribute('role', 'menu');
            menu.hidden = true;
            uiRoot.appendChild(menu);
            menu.addEventListener('click', function (e) {
                var item = e.target.closest('button[role="menuitemradio"]');
                if (item) {
                    choose(item);
                }
            });
            menu.addEventListener('keydown', menuKeys);
        }
        closeMenu(false);
        menu.textContent = '';
        menu.setAttribute('aria-label', label);
        items.forEach(function (it) {
            var b = document.createElement('button');
            b.type = 'button';
            b.setAttribute('role', 'menuitemradio');
            b.setAttribute('tabindex', '-1');
            b.setAttribute('aria-checked', it.checked ? 'true' : 'false');
            b.setAttribute('data-fe-value', it.value);
            if (it.disabled) {
                b.setAttribute('aria-disabled', 'true');
            }
            if (it.title) {
                b.title = it.title;
            }
            if (it.tone !== undefined) {
                var dot = document.createElement('span');
                dot.className = 'altos-fe-dot';
                dot.setAttribute('aria-hidden', 'true');
                if (it.tone) {
                    dot.setAttribute('data-tone', it.tone);
                }
                b.appendChild(dot);
            }
            b.appendChild(document.createTextNode(it.label));
            menu.appendChild(b);
        });
        menuFor = owner;
        menuPick = pick;
        owner.setAttribute('aria-controls', menu.id);
        owner.setAttribute('aria-expanded', 'true');
        menu.hidden = false;
        place(owner);
        var all = menuItems();
        var start = focusLast ? all[all.length - 1] : (all.filter(function (b) { return b.getAttribute('aria-checked') === 'true'; })[0] || all[0]);
        if (start) {
            start.focus();
        }
    }
    document.addEventListener('mousedown', function (e) {
        if (menu && !menu.hidden && !menu.contains(e.target) && !(menuFor && menuFor.contains(e.target))) {
            closeMenu(false);
        }
    });
    window.addEventListener('resize', function () { closeMenu(false); });
    document.addEventListener('scroll', function (e) {
        if (menu && !menu.hidden && !menu.contains(e.target)) {
            closeMenu(false);
        }
    }, true);

    function setCell(btn, value) {
        var input = valueInput(btn);
        if (!input || ['enabled', 'disabled', 'default'].indexOf(value) === -1 || input.value === value) {
            return;
        }
        input.value = value;
        // Block on a page type that loads everything switches it to a block list, as the frontend bar does.
        if (value === 'disabled') {
            var mode = modeInput(btn.getAttribute('data-fe-ctx'));
            if (mode) {
                var effective = mode.value === 'inherit' ? modeOf(build(ui.changes()).rules, '_global') : mode.value;
                if (effective === 'passthrough') {
                    mode.value = 'blacklist';
                }
            }
        }
        ui.refresh();
    }
    function cellMenu(btn, focusLast) {
        var input = valueInput(btn);
        if (!input) {
            return;
        }
        var state = input.value;
        openMenu(btn, btn.getAttribute('aria-label') || '', [
            { value: 'enabled', label: LABELS.enabled, tone: 'enabled', checked: state === 'enabled' },
            { value: 'defer', label: T.defer, tone: 'defer', checked: false, disabled: true, title: T.deferOff },
            { value: 'disabled', label: LABELS.disabled, tone: '', checked: state === 'disabled' },
            { value: 'default', label: LABELS['default'], checked: state === 'default' }
        ], function (value) {
            setCell(btn, value);
        }, focusLast);
    }
    function modeMenu(btn, focusLast) {
        var input = modeInput(btn.getAttribute('data-fe-mode-menu'));
        if (!input) {
            return;
        }
        var items = [];
        if (btn.getAttribute('data-fe-inherit') === '1') {
            items.push({ value: 'inherit', label: MODE_LABELS.inherit, checked: input.value === 'inherit' });
        }
        MODES.forEach(function (m) {
            items.push({ value: m, label: MODE_LABELS[m], checked: input.value === m });
        });
        openMenu(btn, btn.getAttribute('aria-label') || '', items, function (value) {
            if (value === input.value) {
                return;
            }
            if (value !== 'whitelist') {
                input.value = value;
                ui.refresh();
                return;
            }
            ui.confirm({ title: T.allowTitle, text: T.allowText, button: T.allowButton, danger: false }).then(function (yes) {
                if (yes) {
                    input.value = value;
                    ui.refresh();
                }
            });
        }, focusLast);
    }

    if (table) {
        table.addEventListener('click', function (e) {
            var btn = e.target.closest('button.altos-fe-cell, button[data-fe-mode-menu]');
            if (!btn) {
                return;
            }
            if (menuFor === btn) {
                closeMenu(true);
            } else if (btn.hasAttribute('data-fe-mode-menu')) {
                modeMenu(btn, false);
            } else {
                cellMenu(btn, false);
            }
        });
        table.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') {
                return;
            }
            var btn = e.target.closest ? e.target.closest('button.altos-fe-cell, button[data-fe-mode-menu]') : null;
            if (!btn) {
                return;
            }
            e.preventDefault();
            if (btn.hasAttribute('data-fe-mode-menu')) {
                modeMenu(btn, e.key === 'ArrowUp');
            } else {
                cellMenu(btn, e.key === 'ArrowUp');
            }
        });
    }

    // Plugin filter and "Show all": plugins without a measured cost and without own rules start hidden.
    var search = document.getElementById('altos-fe-q');
    var none = document.getElementById('altos-fe-none');
    var showAllBtn = document.getElementById('altos-fe-showall');
    var showAll = false;
    function filterRows() {
        if (!table) {
            return;
        }
        var q = search ? search.value.trim().toLowerCase() : '';
        var shown = 0;
        $$('[data-fe-row]', table).forEach(function (row) {
            var hit = !q || (row.getAttribute('data-fe-name') || '').indexOf(q) !== -1;
            var visible = hit && (showAll || !!q || !row.hasAttribute('data-fe-minor'));
            row.hidden = !visible;
            shown += visible ? 1 : 0;
        });
        if (none) {
            none.hidden = shown > 0;
        }
    }
    if (search) {
        search.addEventListener('input', filterRows);
    }
    if (showAllBtn) {
        showAllBtn.addEventListener('click', function () {
            showAll = !showAll;
            showAllBtn.setAttribute('aria-expanded', showAll ? 'true' : 'false');
            showAllBtn.textContent = showAll ? T.showLess : T.showAll;
            filterRows();
        });
    }

    // Page type groups: Default plus one group of columns at a time; the choice is remembered in this browser.
    var groupBtns = $$('.altos-fe-group');
    function showGroup(group) {
        if (!table || !groupBtns.length) {
            return;
        }
        if (!groupBtns.some(function (b) { return b.getAttribute('data-fe-show') === group; })) {
            group = groupBtns[0].getAttribute('data-fe-show');
        }
        var cols = 1;
        table.setAttribute('data-fe-shown', group);
        $$('.altos-fe-colhead[data-fe-group]', table).forEach(function (head) {
            cols += group === 'all' || head.getAttribute('data-fe-group') === group ? 1 : 0;
        });
        $$('[data-fe-group]', table).forEach(function (el) {
            el.toggleAttribute('data-fe-on', group === 'all' || el.getAttribute('data-fe-group') === group);
        });
        table.style.setProperty('--fe-cols', String(cols));
        groupBtns.forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-fe-show') === group ? 'true' : 'false');
        });
    }
    groupBtns.forEach(function (b) {
        b.addEventListener('click', function () {
            var group = b.getAttribute('data-fe-show');
            showGroup(group);
            try { window.localStorage.setItem('altos-fe-group', group); } catch (e) { /* storage blocked */ }
        });
    });
    try {
        var savedGroup = window.localStorage.getItem('altos-fe-group');
        if (savedGroup) {
            showGroup(savedGroup);
        }
    } catch (e) { /* storage blocked */ }

    document.addEventListener('altos:dirty', render);
    document.addEventListener('altos:discarded', render);

    // Unsaved rules for "Open with rules" (assets/ui/altos-preview.js), the same context entries as a save.
    // "Open without ALTOS" sends every page type as Loads all.
    document.addEventListener('altos:preview-changes', function (e) {
        var payload = {};
        if (e.detail.button && e.detail.button.hasAttribute('data-fe-preview')) {
            ['_global'].concat(Object.keys(asObject(data.contexts))).forEach(function (ctx) {
                payload[ctx] = { _mode: 'passthrough', disabled_plugins: [], enabled_plugins: [] };
            });
            e.detail.changes = payload;
            return;
        }
        var built = build(ui.changes());
        Object.keys(built.touched).forEach(function (ctx) {
            payload[ctx] = built.rules[ctx];
        });
        e.detail.changes = payload;
    });

    ui.page.onSave(function (changes) {
        var settings = {};
        var settingKeys = [];
        var ruleKeys = [];
        Object.keys(changes).forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(SETTINGS, key)) {
                settings[SETTINGS[key]] = !!changes[key];
                settingKeys.push(key);
            } else if (key.indexOf('fe|') === 0 || key.indexOf('mode|') === 0) {
                ruleKeys.push(key);
            }
        });
        var built = build(changes);
        var payload = {};
        Object.keys(built.touched).forEach(function (ctx) {
            payload[ctx] = built.rules[ctx];
        });
        var messages = [];
        var steps = Promise.resolve();
        if (Object.keys(payload).length) {
            steps = steps.then(function () {
                return ui.page.save(data.saveRules, payload, ui.page.version('sapm_frontend_rules')).then(function (r) {
                    saved = asObject(r && r.value ? r.value : built.rules);
                    messages.push(r && r.message);
                    ruleKeys.forEach(function (k) { ui.reset(k); });
                });
            });
        }
        if (settingKeys.length) {
            steps = steps.then(function () {
                return ui.page.save(data.saveSettings, settings, ui.page.version('sapm_frontend_settings')).then(function (r) {
                    messages.push(r && r.message);
                    settingKeys.forEach(function (k) { ui.reset(k); });
                    // Protected cells depend on WooCommerce protection: show them again from the server.
                    if (Object.prototype.hasOwnProperty.call(settings, 'wc_protection')) {
                        reloadAfterSave = true;
                    }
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

    document.addEventListener('altos:saved', function () {
        if (reloadAfterSave) {
            window.location.reload();
        }
    });

    // -- Test a URL ---------------------------------------------------------------------------------
    var testForm = document.getElementById('altos-fe-test-form');
    var testOut = document.getElementById('altos-fe-test-result');
    var testBusy = false;

    function node(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) {
            n.className = cls;
        }
        if (text !== undefined && text !== null) {
            n.textContent = String(text);
        }
        return n;
    }
    function tile(id, value) {
        setText(document.getElementById(id), value === undefined || value === null || value === '' ? '–' : String(value));
    }
    function showTest(r) {
        tile('altos-fe-t-detected', r.contextLabel || r.context);
        var wpTile = document.getElementById('altos-fe-t-wp-tile');
        var wpValue = r.wpContext && r.wpContext !== r.context ? (r.wpContextLabel || r.wpContext) : (!r.wpContext && r.source !== 'pattern' ? T.unknown : '');
        if (wpTile) {
            wpTile.hidden = !wpValue;
        }
        tile('altos-fe-t-wp', wpValue);
        tile('altos-fe-t-skipped', fmt(T.countOf, r.skippedCount, r.total));
        tile('altos-fe-t-deferred', T.none);
        var timeTile = document.getElementById('altos-fe-t-time-tile');
        var hasTime = r.savedMs !== null && r.savedMs !== undefined && r.skippedCount > 0;
        tile('altos-fe-t-time', hasTime ? fmt(T.msSaved, r.savedMs) : '');
        if (timeTile) {
            if (hasTime) {
                timeTile.setAttribute('data-tone', 'ok');
            } else {
                timeTile.removeAttribute('data-tone');
            }
        }
        testOut.textContent = '';
        var names = list(r.skipped);
        testOut.appendChild(node('p', '', names.length ? T.skippedHere + ' ' + names.join(', ') : T.noneHere));
        (r.notes || []).forEach(function (text) {
            testOut.appendChild(node('p', 'altos-fe-note', text));
        });
        testOut.hidden = false;
    }
    if (testForm && testOut && data.testUrl) {
        testForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var input = document.getElementById('altos-fe-test-url');
            var value = input ? input.value.trim() : '';
            if (!value || testBusy) {
                if (input) {
                    input.focus();
                }
                return;
            }
            testBusy = true;
            var btn = document.getElementById('altos-fe-test-go');
            if (btn) {
                btn.disabled = true;
            }
            testOut.hidden = false;
            testOut.textContent = '';
            testOut.appendChild(node('p', 'altos-fe-note', T.checking));
            ui.ajax(data.testUrl, { url: value }).then(showTest, function (err) {
                testOut.textContent = '';
                var note = node('p', 'altos-fe-note', (err && err.message) || T.testError);
                note.setAttribute('data-tone', 'warn');
                testOut.appendChild(note);
            }).then(function () {
                testBusy = false;
                if (btn) {
                    btn.disabled = false;
                }
            });
        });
    }

    render();
}());
