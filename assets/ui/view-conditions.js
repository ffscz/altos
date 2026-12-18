/**
 * ALTOS view: Rules > Conditions. Every action (create, edit, switch, duplicate, delete) saves at once through
 * ALTOS_UI_Store with path operations on sapm_conditional_rules ([key] = rule, [key, "enabled"] = switch);
 * the server sends back the rendered list and its rows. A version conflict (409) offers a reload.
 * Then: Block (no "then" key) or Defer ("then": "defer", admin screens only); Enable is shown but not available.
 * When: a list of clauses (type, operator, value) mapped onto the stored fields: Device -> device, Login state and
 * Role -> role, User -> role "administrator" plus users. Each type is used once, Login state, Role and User
 * exclude each other (they share the role field), only the operator "is" is available.
 * Dates: created and paused_at are sent back for an edited rule, so the server keeps them.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'conditions') {
        return;
    }
    var OPTION = 'sapm_conditional_rules';
    var data = ui.page.data();
    var T = data.text || {};
    var rows = Array.isArray(data.rules) ? data.rules : [];
    var roles = data.roles || {};
    var devices = data.devices || {};
    var admins = data.admins || {};
    var plugins = {};
    (data.plugins || []).forEach(function (p) { plugins[p.file] = p; });

    var list = document.getElementById('altos-cond-list');
    var form = document.getElementById('altos-cond-form');
    if (!list || !form) {
        return;
    }
    var title = document.getElementById('altos-cond-form-title');
    var submit = document.getElementById('altos-cond-submit');
    var pluginEl = form.elements.plugin;
    var scopeEl = document.getElementById('altos-cond-scope');
    var detailEl = document.getElementById('altos-cond-scope-detail');
    var clauseBox = document.getElementById('altos-cond-clauses');
    var andBtn = document.getElementById('altos-cond-and');
    var errorEl = document.getElementById('altos-cond-plugin-error');
    var previewEl = document.getElementById('altos-cond-preview');
    var previewSub = document.getElementById('altos-cond-preview-sub');
    var thenSeg = document.getElementById('altos-cond-then');
    var then = 'block';
    var editing = null;
    var busy = false;
    var LOGIN = ['any', 'guest', 'logged_in'];
    var EXCLUSIVE = ['login', 'role', 'user'];
    var TYPES = ['device', 'login', 'role', 'user'];

    function $$(sel, ctx) {
        return Array.prototype.slice.call((ctx || document).querySelectorAll(sel));
    }
    function rowByKey(key) {
        key = Number(key);
        return rows.filter(function (r) { return r.key === key; })[0] || null;
    }
    function nextKey() {
        return rows.reduce(function (max, r) { return Math.max(max, r.key + 1); }, 0);
    }
    function asRule(r, dates) {
        var out = {
            plugin: r.plugin,
            scope: r.scope,
            device: r.device,
            role: r.role,
            users: r.role === 'administrator' ? (r.users || []).slice() : [],
            enabled: !!r.enabled
        };
        if (r.then === 'defer') {
            out.then = 'defer';
        }
        // an edited rule keeps its dates (0 = unknown); a new or duplicated rule gets them from the server
        if (dates) {
            out.created = dates.created || 0;
            if (!out.enabled) {
                out.paused_at = dates.pausedAt || 0;
            }
        }
        return out;
    }

    // ---- When: clause rows ------------------------------------------------
    function valueOptions(type, current) {
        var out = [];
        if (type === 'device') {
            Object.keys(devices).forEach(function (k) { out.push([k, devices[k]]); });
        } else if (type === 'login') {
            out.push(['any', T.loginAny], ['guest', T.loggedOut], ['logged_in', T.loggedInValue]);
        } else if (type === 'role') {
            Object.keys(roles).forEach(function (k) {
                if (LOGIN.indexOf(k) === -1) {
                    out.push([k, roles[k]]);
                }
            });
        } else if (type === 'user') {
            Object.keys(admins).forEach(function (k) { out.push([k, admins[k]]); });
            // a rule stored with several accounts keeps them as one value
            if (current && current.indexOf(',') !== -1) {
                out.push([current, current.split(',').join(', ')]);
            }
        }
        return out;
    }
    function clauses() {
        return $$('[data-altos-clause]', clauseBox);
    }
    function field(row, name) {
        return row.querySelector('select[name="' + name + '"]');
    }
    function fillValue(row, type, value) {
        var sel = field(row, 'clause_value');
        sel.textContent = '';
        var opts = valueOptions(type, value);
        opts.forEach(function (o) {
            var opt = document.createElement('option');
            opt.value = o[0];
            opt.textContent = o[1];
            sel.appendChild(opt);
        });
        if (!opts.length) {
            var none = document.createElement('option');
            none.value = '';
            none.textContent = T.noAdmins;
            sel.appendChild(none);
        }
        if (value !== undefined && opts.some(function (o) { return o[0] === value; })) {
            sel.value = value;
        }
    }
    function makeClause() {
        var first = clauses()[0];
        var row = first.cloneNode(true);
        $$('.altos-cond-remove', row).forEach(function (b) { b.remove(); });
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'altos-cond-remove';
        rm.setAttribute('aria-label', T.removeClause);
        rm.title = T.removeClause;
        rm.innerHTML = '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"></path></svg>';
        row.appendChild(rm);
        clauseBox.appendChild(row);
        return row;
    }
    function setClauses(items) {
        clauses().slice(1).forEach(function (r) { r.remove(); });
        items.forEach(function (it, i) {
            var row = i === 0 ? clauses()[0] : makeClause();
            field(row, 'clause_type').value = it.type;
            field(row, 'clause_op').value = 'is';
            fillValue(row, it.type, it.value);
        });
        syncClauses();
    }
    function usedTypes(except) {
        return clauses().filter(function (r) { return r !== except; }).map(function (r) { return field(r, 'clause_type').value; });
    }
    function blocked(type, used) {
        return used.indexOf(type) !== -1 || (EXCLUSIVE.indexOf(type) !== -1 && used.some(function (u) { return EXCLUSIVE.indexOf(u) !== -1; }));
    }
    // each type once, Login state / Role / User only one of them, User only with administrator accounts
    function syncClauses() {
        clauses().forEach(function (row) {
            var used = usedTypes(row);
            $$('option', field(row, 'clause_type')).forEach(function (o) {
                o.disabled = blocked(o.value, used) || (o.value === 'user' && !Object.keys(admins).length);
            });
        });
        var all = usedTypes(null);
        andBtn.disabled = !TYPES.some(function (t) { return !blocked(t, all) && (t !== 'user' || Object.keys(admins).length); });
    }
    function readClauses() {
        var out = { device: 'any', role: 'any', users: [] };
        clauses().forEach(function (row) {
            var type = field(row, 'clause_type').value;
            var value = field(row, 'clause_value').value;
            if (type === 'device') {
                out.device = value || 'any';
            } else if (type === 'login' || type === 'role') {
                out.role = value || 'any';
            } else if (type === 'user' && value) {
                out.role = 'administrator';
                out.users = value.split(',').filter(Boolean);
            }
        });
        return out;
    }
    function clausesOf(rule) {
        var out = [];
        if (rule.device && rule.device !== 'any') {
            out.push({ type: 'device', value: rule.device });
        }
        var role = Object.prototype.hasOwnProperty.call(roles, rule.role) ? rule.role : 'any';
        if (role === 'guest' || role === 'logged_in') {
            out.push({ type: 'login', value: role });
        } else if (role === 'administrator' && (rule.users || []).length) {
            out.push({ type: 'user', value: rule.users.join(',') });
        } else if (role !== 'any') {
            out.push({ type: 'role', value: role });
        }
        if (!out.length) {
            out.push({ type: 'device', value: rule.plugin ? 'any' : 'mobile' });
        }
        return out;
    }
    clauseBox.addEventListener('change', function (e) {
        var row = e.target.closest('[data-altos-clause]');
        if (row && e.target.name === 'clause_type') {
            fillValue(row, e.target.value);
            syncClauses();
        }
    });
    clauseBox.addEventListener('click', function (e) {
        var rm = e.target.closest('.altos-cond-remove');
        if (rm) {
            rm.closest('[data-altos-clause]').remove();
            syncClauses();
            sync();
            andBtn.focus();
        }
    });
    andBtn.addEventListener('click', function () {
        var all = usedTypes(null);
        var type = TYPES.filter(function (t) { return !blocked(t, all) && (t !== 'user' || Object.keys(admins).length); })[0];
        if (!type) {
            return;
        }
        var row = makeClause();
        field(row, 'clause_type').value = type;
        fillValue(row, type);
        syncClauses();
        sync();
        field(row, 'clause_type').focus();
    });

    // ---- Then: radio group (arrows move and choose, unavailable options are skipped) ----
    function thenButtons() {
        return thenSeg ? $$('button[role="radio"]', thenSeg) : [];
    }
    function available(b) {
        return b.getAttribute('aria-disabled') !== 'true';
    }
    function setThen(value) {
        then = value === 'defer' ? 'defer' : 'block';
        thenButtons().forEach(function (b) {
            var on = b.getAttribute('data-altos-value') === then;
            b.setAttribute('aria-checked', on ? 'true' : 'false');
            b.setAttribute('tabindex', on ? '0' : '-1');
        });
    }
    if (thenSeg) {
        thenSeg.addEventListener('click', function (e) {
            var b = e.target.closest('button[role="radio"]');
            if (b && available(b)) {
                setThen(b.getAttribute('data-altos-value'));
                sync();
            }
        });
        thenSeg.addEventListener('keydown', function (e) {
            var keys = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };
            if (!keys[e.key]) {
                return;
            }
            e.preventDefault();
            var items = thenButtons().filter(available);
            var i = items.indexOf(document.activeElement);
            var next = items[(i + keys[e.key] + items.length) % items.length];
            if (next) {
                setThen(next.getAttribute('data-altos-value'));
                sync();
                next.focus();
            }
        });
    }
    // Defer: admin screens only (Where is fixed to Admin), not for a plugin others depend on
    var deferBtn = thenSeg ? thenSeg.querySelector('[data-altos-value="defer"]') : null;
    var deferTitle = deferBtn ? deferBtn.title : '';
    function syncThen() {
        var p = plugins[pluginEl.value];
        var unsafe = !!(p && p.deferOk === false);
        var ok = !!data.deferAvailable && !unsafe;
        if (deferBtn) {
            if (ok) {
                deferBtn.removeAttribute('aria-disabled');
            } else {
                deferBtn.setAttribute('aria-disabled', 'true');
            }
            deferBtn.title = data.deferAvailable && unsafe ? T.deferUnsafe : deferTitle;
        }
        if (then === 'defer' && !ok) {
            setThen('block');
        }
        if (then === 'defer') {
            scopeEl.value = 'admin';
        }
        scopeEl.disabled = then === 'defer';
    }

    // ---- Form ------------------------------------------------------------
    function syncDetail() {
        var text = { frontend: T.scopeFrontend, admin: T.scopeAdmin, both: T.scopeBoth }[scopeEl.value] || T.scopeBoth;
        if (detailEl.options[0].textContent !== text) {
            detailEl.options[0].textContent = text;
        }
    }
    function readForm() {
        var c = readClauses();
        return { then: then, plugin: pluginEl.value, scope: scopeEl.value, device: c.device, role: c.role, users: c.users };
    }
    function fill(rule) {
        setThen(rule.then === 'defer' ? 'defer' : 'block');
        pluginEl.value = rule.plugin || '';
        scopeEl.value = rule.scope || 'frontend';
        setClauses(clausesOf(rule));
        showError('');
        sync();
    }
    function setMode(key) {
        editing = key;
        title.textContent = key === null ? T.newTitle : T.editTitle;
        submit.textContent = key === null ? T.create : T.update;
    }
    function startNew() {
        setMode(null);
        fill({});
    }
    function showError(text) {
        errorEl.textContent = text;
        errorEl.hidden = !text;
        if (text) {
            pluginEl.setAttribute('aria-invalid', 'true');
        } else {
            pluginEl.removeAttribute('aria-invalid');
        }
    }
    function sync() {
        syncThen();
        syncDetail();
        preview();
    }

    // "Reads as": the sentence of the rule in the form, built from translated fragments (%1$s plugin, %2$s where,
    // %3$s conditions); the plugin name is bold, everything goes in as text nodes
    function conditionTexts(rule) {
        var out = [];
        if (rule.device === 'mobile') {
            out.push(T.mobile);
        } else if (rule.device === 'desktop') {
            out.push(T.desktop);
        }
        if (rule.role === 'guest') {
            out.push(T.guest);
        } else if (rule.role === 'logged_in') {
            out.push(T.loggedIn);
        } else if (rule.role && rule.role !== 'any') {
            out.push(ui.fmt(T.role, roles[rule.role] || rule.role));
            if (rule.users.length) {
                out.push(ui.fmt(T.users, rule.users.join(', ')));
            }
        }
        return out;
    }
    function preview() {
        var rule = readForm();
        var where = { both: T.whereBoth, admin: T.whereAdmin, frontend: T.whereFrontend }[rule.scope] || rule.scope;
        var conds = conditionTexts(rule);
        var name = rule.plugin ? (plugins[rule.plugin] ? plugins[rule.plugin].name : rule.plugin) : T.choosePlugin;
        var parts = [name, where, conds.join(' ' + T.and + ' ')];
        var tpl = rule.then === 'defer' ? (conds.length ? T.deferWhen : T.deferAlways) : (conds.length ? T.when : T.always);
        previewEl.textContent = '';
        String(tpl || '').split(/(%\d\$s)/).forEach(function (piece) {
            var m = /^%(\d)\$s$/.exec(piece);
            if (!m) {
                previewEl.appendChild(document.createTextNode(piece));
                return;
            }
            var value = parts[Number(m[1]) - 1] || '';
            if (m[1] === '1') {
                var b = document.createElement('strong');
                b.textContent = value;
                previewEl.appendChild(b);
            } else {
                previewEl.appendChild(document.createTextNode(value));
            }
        });
        // matches of the edited rule (sampled requests of the counter window)
        var current = editing === null ? null : rowByKey(editing);
        var matched = current && current.enabled && current.matches !== null && current.matches !== undefined;
        previewSub.hidden = !matched;
        previewSub.textContent = matched ? ui.fmt(T.matched, Number(current.matches).toLocaleString(), data.matchDays) : '';
    }

    // ---- Saving ----------------------------------------------------------
    // ops: path operations for ALTOS_UI_Store; focus: selector focused in the new list after the save
    function send(ops, focus) {
        if (busy) {
            return Promise.reject(new Error('busy'));
        }
        busy = true;
        list.setAttribute('aria-busy', 'true');
        submit.disabled = true;
        function done() {
            busy = false;
            list.removeAttribute('aria-busy');
            submit.disabled = false;
        }
        return ui.page.save(data.saveAction, ops, ui.page.version(OPTION)).then(function (r) {
            done();
            rows = Array.isArray(r.rules) ? r.rules : rows;
            if (typeof r.html === 'string') {
                list.innerHTML = r.html;
            }
            ui.toast(r.message || ui.text.saved);
            var target = focus ? list.querySelector(focus) : null;
            if (target) {
                target.focus();
            }
            return r;
        }, function (err) {
            done();
            if (err && err.conflict) {
                ui.confirm({ title: T.conflictTitle, text: err.message, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        window.location.reload();
                    }
                });
            } else {
                ui.toast(ui.fmt(ui.text.failed, err && err.message), 'error');
            }
            throw err;
        });
    }

    form.addEventListener('change', sync);
    form.addEventListener('input', function (e) {
        if (e.target === pluginEl && pluginEl.value) {
            showError('');
        }
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var rule = readForm();
        if (!rule.plugin) {
            showError(T.pluginRequired);
            pluginEl.focus();
            return;
        }
        var current = editing === null ? null : rowByKey(editing);
        rule.enabled = current ? current.enabled : true;
        var key = current ? current.key : nextKey();
        send([{ path: [key], value: asRule(rule, current) }], '[data-altos-cond-edit="' + key + '"]').then(startNew, function () {});
    });
    document.getElementById('altos-cond-cancel').addEventListener('click', function () {
        var back = editing;
        startNew();
        var edit = back === null ? null : list.querySelector('[data-altos-cond-edit="' + back + '"]');
        if (edit) {
            edit.focus();
        }
    });
    var newBtn = document.getElementById('altos-cond-new');
    if (newBtn) {
        newBtn.addEventListener('click', function () {
            startNew();
            form.parentElement.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            pluginEl.focus({ preventScroll: true });
        });
    }

    // ---- List: switch, edit, menu ------------------------------------------
    function closeMenus(except) {
        $$('[data-altos-cond-more][aria-expanded="true"]', list).forEach(function (btn) {
            if (btn === except) {
                return;
            }
            btn.setAttribute('aria-expanded', 'false');
            var pop = document.getElementById(btn.getAttribute('aria-controls'));
            if (pop) {
                pop.hidden = true;
            }
        });
    }

    list.addEventListener('change', function (e) {
        var sw = e.target.closest('[data-altos-cond-toggle]');
        if (!sw) {
            return;
        }
        var key = Number(sw.getAttribute('data-altos-cond-toggle'));
        var on = sw.checked;
        send([{ path: [key, 'enabled'], value: on }], '[data-altos-cond-toggle="' + key + '"]').catch(function () {
            sw.checked = !on;
        });
    });

    list.addEventListener('click', function (e) {
        var btn = e.target.closest('button');
        if (!btn || btn.disabled) {
            return;
        }
        if (btn.hasAttribute('data-altos-cond-more')) {
            var open = btn.getAttribute('aria-expanded') !== 'true';
            closeMenus(btn);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            var pop = document.getElementById(btn.getAttribute('aria-controls'));
            if (pop) {
                pop.hidden = !open;
                var first = open ? pop.querySelector('button') : null;
                if (first) {
                    first.focus();
                }
            }
            return;
        }
        var row;
        if (btn.hasAttribute('data-altos-cond-edit')) {
            row = rowByKey(btn.getAttribute('data-altos-cond-edit'));
            if (row) {
                setMode(row.key);
                fill(row);
                form.parentElement.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                title.focus({ preventScroll: true });
            }
            return;
        }
        if (btn.hasAttribute('data-altos-cond-duplicate')) {
            closeMenus();
            row = rowByKey(btn.getAttribute('data-altos-cond-duplicate'));
            if (row) {
                var key = nextKey();
                send([{ path: [key], value: asRule(row, null) }], '[data-altos-cond-edit="' + key + '"]').catch(function () {});
            }
            return;
        }
        if (btn.hasAttribute('data-altos-cond-delete')) {
            closeMenus();
            row = rowByKey(btn.getAttribute('data-altos-cond-delete'));
            if (!row) {
                return;
            }
            ui.confirm({ title: T.deleteTitle, text: T.deleteText, button: T.deleteButton }).then(function (yes) {
                if (!yes) {
                    return;
                }
                send([{ path: [row.key], delete: true }], '#altos-cond-list-title').then(function () {
                    if (editing === row.key) {
                        startNew();
                    } else if (editing !== null && editing > row.key) {
                        setMode(editing - 1); // the server renumbers the list after a delete
                    }
                }, function () {});
            });
        }
    });

    // menu of a row: arrows move between its items
    list.addEventListener('keydown', function (e) {
        var pop = e.target.closest ? e.target.closest('.altos-cond-menu') : null;
        if (!pop || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) {
            return;
        }
        e.preventDefault();
        var items = $$('button', pop);
        var i = items.indexOf(e.target);
        items[(i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('.altos-cond-actions .altos-anchor')) {
            closeMenus();
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        var open = list.querySelector('[data-altos-cond-more][aria-expanded="true"]');
        if (open) {
            closeMenus();
            open.focus();
        }
    });

    startNew();
}());
