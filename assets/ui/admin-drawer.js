/**
 * ALTOS quick panel (design 11-quick-panel), loaded by admin-drawer-loader.js on the first open.
 * Plugins of the current admin screen by what happened in this request (Loaded / Deferred / Blocked), the rule of
 * each for this screen, its group or Global (Enable / Defer / Block, pressing the pressed one returns to Default),
 * changes kept locally and saved in one batch, then the page reloads.
 * Every text from the server is set with textContent, never parsed as HTML.
 */
(function () {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg';
    var STATES = ['enabled', 'defer', 'disabled'];
    var root, cfg, triggers, panel, body, statusEl, saveBtn, discardBtn, scopeWrap;
    var data = null;
    var scope = '';
    var tab = 'loaded';
    var changes = {};
    var opener = null;
    var busy = false;
    var built = false;

    function t(key) {
        var text = (data && data.text) || {};
        return text[key] !== undefined ? text[key] : ((cfg.text || {})[key] || key);
    }

    function fmt(str) {
        var args = [].slice.call(arguments, 1);
        var i = 0;
        return String(str).replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
            return v === undefined ? '' : String(v);
        });
    }

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) {
                return;
            }
            if (k === 'text') {
                node.textContent = v;
            } else if (k === 'class') {
                node.className = v;
            } else {
                node.setAttribute(k, v === true ? '' : String(v));
            }
        });
        (children || []).forEach(function (c) {
            if (c !== null && c !== undefined) {
                node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
            }
        });
        return node;
    }

    function icon(d) {
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var path = document.createElementNS(SVG, 'path');
        path.setAttribute('d', d);
        svg.appendChild(path);
        return svg;
    }

    // ---- Shell ------------------------------------------------------------------------------------

    function build() {
        if (built) {
            return;
        }
        built = true;
        var scrim = el('div', { class: 'altos-drawer__scrim', 'data-close': '1' });
        var close = el('button', { type: 'button', class: 'altos-btn altos-btn--icon altos-btn--close', 'aria-label': t('close'), 'data-close': '1' }, [icon('M18 6 6 18M6 6l12 12')]);
        body = el('div', { class: 'altos-drawer__body' });
        statusEl = el('p', { class: 'altos-drawer__status', role: 'status', 'aria-live': 'polite' });
        discardBtn = el('button', { type: 'button', class: 'altos-btn altos-btn--xl', text: t('discard') });
        saveBtn = el('button', { type: 'button', class: 'altos-btn altos-btn--xl altos-btn--primary', text: t('save') });
        panel = el('section', { class: 'altos-drawer__panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'altos-drawer-title', 'aria-describedby': 'altos-drawer-sub', tabindex: '-1' }, [
            el('header', { class: 'altos-drawer__head' }, [
                el('img', { class: 'altos-drawer__mark', src: cfg.icon || null, width: '28', height: '28', alt: '' }),
                el('span', { class: 'altos-drawer__titles' }, [
                    el('h2', { id: 'altos-drawer-title', text: t('title') }),
                    el('span', { id: 'altos-drawer-sub', class: 'altos-muted altos-small', text: t('subtitle') })
                ]),
                close
            ]),
            body,
            el('footer', { class: 'altos-drawer__foot', hidden: true }, [
                statusEl,
                el('div', { class: 'altos-drawer__actions' }, [discardBtn, saveBtn]),
                el('div', { class: 'altos-drawer__links' }, [
                    el('a', { 'data-link': 'settings', class: 'altos-strong' }),
                    el('a', { 'data-link': 'tools' })
                ])
            ])
        ]);
        root.appendChild(scrim);
        root.appendChild(panel);

        root.addEventListener('click', function (e) {
            if (e.target.closest('[data-close]')) {
                close_();
            }
        });
        panel.addEventListener('keydown', onKey);
        discardBtn.addEventListener('click', function () {
            changes = {};
            statusEl.removeAttribute('data-tone');
            render();
        });
        saveBtn.addEventListener('click', save);
    }

    function loadingState() {
        body.textContent = '';
        body.appendChild(el('p', { class: 'altos-drawer__msg altos-muted', role: 'status', text: t('loading') }));
    }

    function failedState(message) {
        body.textContent = '';
        var retry = el('button', { type: 'button', class: 'altos-btn', text: t('retry') });
        retry.addEventListener('click', fetchData);
        body.appendChild(el('div', { class: 'altos-drawer__msg', role: 'alert' }, [
            el('p', { text: message || t('failed') }),
            retry
        ]));
        retry.focus();
    }

    // ---- Data -------------------------------------------------------------------------------------

    function post(params) {
        var form = new URLSearchParams();
        Object.keys(params).forEach(function (k) { form.append(k, params[k]); });
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: form }).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (json) {
                if (json && json.success) {
                    return json.data || {};
                }
                var err = new Error((json && json.data && json.data.message) || t('failed'));
                err.status = res.status;
                err.code = json && json.data && json.data.code;
                throw err;
            });
        });
    }

    function fetchData() {
        loadingState();
        return post({
            action: cfg.dataAction,
            nonce: cfg.nonce,
            screen: cfg.screen || '',
            blocked: JSON.stringify(cfg.blocked || []),
            deferred: JSON.stringify(cfg.deferred || [])
        }).then(function (d) {
            data = d;
            var ids = (data.scopes || []).map(function (s) { return s.id; });
            if (ids.indexOf(scope) === -1) {
                scope = ids[0] || 'global';
            }
            render();
        }).catch(function (err) {
            failedState(err.message);
        });
    }

    function scopeInfo(id) {
        var found = null;
        (data.scopes || []).forEach(function (s) {
            if (s.id === id) {
                found = s;
            }
        });
        return found;
    }

    function changeKey(scopeId, file) {
        return scopeId + '\n' + file;
    }

    function ownNow(row, scopeId) {
        var k = changeKey(scopeId, row.file);
        if (Object.prototype.hasOwnProperty.call(changes, k)) {
            return changes[k];
        }
        return row.own[scopeId] || 'default';
    }

    // Value a scope inherits when its own rule is Default: screen from group then Global, group from Global; under
    // them the network rules of a multisite (row.network, per scope).
    function inherited(row, scopeId) {
        var order = scopeId === 'screen' ? ['group', 'global'] : (scopeId === 'group' ? ['global'] : []);
        for (var i = 0; i < order.length; i++) {
            var info = scopeInfo(order[i]);
            if (!info) {
                continue;
            }
            var v = ownNow(row, order[i]);
            if (v !== 'default') {
                return { state: v, label: order[i] === 'global' ? t('global') : (data.screen.groupLabel || info.label) };
            }
        }
        if (row.network && row.network[scopeId]) {
            return { state: row.network[scopeId], label: t('network') };
        }
        return { state: null, label: '' };
    }

    function stateLabel(state) {
        return { enabled: t('enable'), defer: t('defer'), disabled: t('block') }[state] || t('default');
    }

    function changeCount() {
        return Object.keys(changes).length;
    }

    function rowChanged(row) {
        return Object.keys(changes).some(function (k) {
            return k.slice(k.indexOf('\n') + 1) === row.file;
        });
    }

    // ---- Render -----------------------------------------------------------------------------------

    function stat(label, value, tone) {
        return el('div', { class: 'altos-drawer__stat' }, [
            el('dt', { text: label }),
            el('dd', { 'data-tone': tone || null, text: value })
        ]);
    }

    function render() {
        if (!data) {
            return;
        }
        var top = body.scrollTop;
        body.textContent = '';
        var load = cfg.load || {};
        var info = scopeInfo(scope);

        body.appendChild(el('div', { class: 'altos-drawer__summary' }, [
            el('div', { class: 'altos-drawer__screen' }, [
                el('span', { class: 'altos-drawer__label', text: data.screen.label }),
                data.screen.key ? el('code', { text: data.screen.key }) : null
            ]),
            el('dl', { class: 'altos-drawer__stats' }, [
                stat(t('load'), load.ms !== null && load.ms !== undefined ? fmt(t('ms'), load.ms) : '-', 'ok'),
                stat(t('plugins'), fmt(t('ofTotal'), load.loaded, load.total)),
                stat(t('queries'), load.queries !== null && load.queries !== undefined ? String(load.queries) : '-')
            ])
        ]));

        // Scope: where a change goes.
        scopeWrap = el('div', { class: 'altos-drawer__scope' }, [
            el('span', { id: 'altos-drawer-scope', class: 'altos-small altos-muted', text: t('scope') })
        ]);
        var seg = el('div', { class: 'altos-seg altos-seg--dense', role: 'group', 'aria-labelledby': 'altos-drawer-scope' });
        (data.scopes || []).forEach(function (s) {
            var b = el('button', { type: 'button', 'data-scope': s.id, 'data-label': s.label, 'aria-pressed': s.id === scope ? 'true' : 'false', text: s.label });
            b.addEventListener('click', function () {
                scope = s.id;
                render();
                var again = body.querySelector('[data-scope="' + s.id + '"]');
                if (again) {
                    again.focus();
                }
            });
            seg.appendChild(b);
        });
        scopeWrap.appendChild(seg);
        body.appendChild(scopeWrap);
        if (!scopeInfo('screen')) {
            body.appendChild(el('p', { class: 'altos-note altos-small', text: t('noScreen') }));
        } else if (info && info.locked) {
            body.appendChild(el('p', { class: 'altos-note altos-small', 'data-tone': 'warn', text: t('alwaysAll') }));
        }

        // Tabs by what happened in this request.
        var lists = { loaded: [], deferred: [], blocked: [] };
        (data.plugins || []).forEach(function (row) {
            (lists[row.now] || lists.loaded).push(row);
        });
        var tablist = el('div', { class: 'altos-drawer__tabs', role: 'tablist', 'aria-label': t('tabs') });
        ['loaded', 'deferred', 'blocked'].forEach(function (id) {
            var b = el('button', {
                type: 'button', role: 'tab', id: 'altos-drawer-tab-' + id, 'aria-controls': 'altos-drawer-list',
                'aria-selected': id === tab ? 'true' : 'false', tabindex: id === tab ? '0' : '-1', 'data-tab': id
            }, [t(id) + ' ', el('span', { class: 'altos-muted', text: String(lists[id].length) })]);
            b.addEventListener('click', function () { selectTab(id); });
            tablist.appendChild(b);
        });
        tablist.addEventListener('keydown', function (e) {
            var ids = ['loaded', 'deferred', 'blocked'];
            var i = ids.indexOf(tab);
            var next = e.key === 'ArrowRight' ? ids[(i + 1) % 3] : e.key === 'ArrowLeft' ? ids[(i + 2) % 3] : e.key === 'Home' ? ids[0] : e.key === 'End' ? ids[2] : null;
            if (next) {
                e.preventDefault();
                selectTab(next);
            }
        });
        body.appendChild(tablist);

        var list = el('ul', { class: 'altos-drawer__list', id: 'altos-drawer-list', role: 'tabpanel', 'aria-labelledby': 'altos-drawer-tab-' + tab, tabindex: '0' });
        if (!lists[tab].length) {
            list.appendChild(el('li', { class: 'altos-drawer__msg altos-muted', text: t('empty') }));
        }
        lists[tab].forEach(function (row) {
            list.appendChild(renderRow(row, info));
        });
        body.appendChild(list);
        body.scrollTop = top;

        renderFoot();
    }

    function selectTab(id) {
        tab = id;
        render();
        var b = body.querySelector('[data-tab="' + id + '"]');
        if (b) {
            b.focus();
        }
    }

    function metaText(row) {
        var parts = [];
        if (row.cost !== null && row.cost !== undefined) {
            parts.push(fmt(t('ms'), Math.round(row.cost)));
        }
        var key = changeKey(scope, row.file);
        var own = row.own[scope] || 'default';
        if (row.protected) {
            parts.push(t('alwaysLoads'));
        } else if (row.locked && row.locked[scope]) {
            parts.push(t('networkLocked'));
            if (own !== 'default') {
                parts.push(fmt(t('ownIdle'), stateLabel(own)));
            }
        } else if (Object.prototype.hasOwnProperty.call(changes, key)) {
            parts.push(fmt(t('changed'), stateLabel(row.own[scope] || 'default')));
        } else if (row.cascade) {
            parts.push(fmt(t('cascade'), row.cascade));
        } else if (row.now === 'blocked' && row.effective.state !== 'disabled' && row.conditions) {
            parts.push(row.conditionText ? fmt(t('conditionOf'), row.conditionText) : t('condition'));
        } else if (row.effective.enforced) {
            parts.push(t('networkLocked'));
        } else if (row.effective.source === 'screen') {
            parts.push(t('ruleScreen'));
        } else if (row.effective.source === 'group') {
            parts.push(fmt(t('fromGroup'), data.screen.groupLabel));
        } else if (row.effective.source === 'global') {
            parts.push(t('fromGlobal'));
        } else if (row.effective.source === 'network') {
            parts.push(t('fromNetwork'));
        } else {
            parts.push(t('noRule'));
        }
        return parts.join(', ');
    }

    function renderRow(row, info) {
        var changed = rowChanged(row);
        var li = el('li', { class: 'altos-drawer__row', 'data-changed': changed ? '1' : null }, [
            el('span', { class: 'altos-drawer__name' }, [
                el('span', { class: 'altos-trunc altos-strong', title: row.name, text: row.name }),
                el('span', { class: 'altos-small', 'data-tone': changed ? 'warn' : null, text: metaText(row) })
            ])
        ]);
        if (row.protected) {
            li.appendChild(el('span', { class: 'altos-badge', 'data-altos-source': 'protected' }, [
                icon('M7 11V7a5 5 0 0 1 10 0v4M5 11h14v11H5z'), t('protected')
            ]));
            return li;
        }
        // A rule the network locked on this scope (F9) shows its state, the buttons cannot change it.
        var netLock = row.locked && row.locked[scope] ? row.locked[scope] : '';
        var state = netLock || ownNow(row, scope);
        var inh = inherited(row, scope);
        var seg = el('div', {
            class: 'altos-seg altos-seg--dense', role: 'group', 'data-altos-plugin': row.file, 'data-altos-state': state,
            'data-altos-default': state === 'default' ? '1' : null,
            'data-altos-inherited': state === 'default' ? (inh.state || 'enabled') : null,
            'data-altos-network-locked': netLock ? '1' : null,
            title: netLock ? t('networkLockedTitle') : (state === 'default' && inh.state ? fmt(t('inherited'), inh.label) : null),
            'aria-label': fmt(t('ruleFor'), row.name)
        });
        var locked = !!(info && info.locked) || netLock !== '';
        STATES.forEach(function (value) {
            var label = stateLabel(value);
            var noDefer = value === 'defer' && !row.deferOk;
            var b = el('button', {
                type: 'button', 'data-altos-value': value, 'data-label': label,
                'aria-pressed': state === value ? 'true' : 'false',
                disabled: locked || noDefer,
                title: netLock ? t('networkLockedTitle') : (noDefer ? t('deferNo') : null),
                text: label
            });
            b.addEventListener('click', function () { setRule(row, value); });
            seg.appendChild(b);
        });
        li.appendChild(seg);
        return li;
    }

    function setRule(row, value) {
        var current = ownNow(row, scope);
        var next = current === value ? 'default' : value;
        var key = changeKey(scope, row.file);
        if (next === (row.own[scope] || 'default')) {
            delete changes[key];
        } else {
            changes[key] = next;
        }
        statusEl.removeAttribute('data-tone');
        render();
        var again = body.querySelector('.altos-seg[data-altos-plugin="' + cssEscape(row.file) + '"] [data-altos-value="' + value + '"]');
        if (again) {
            again.focus();
        }
    }

    function cssEscape(s) {
        return window.CSS && CSS.escape ? CSS.escape(s) : String(s).replace(/["\\]/g, '\\$&');
    }

    function renderFoot() {
        var foot = panel.querySelector('.altos-drawer__foot');
        foot.hidden = false;
        var n = changeCount();
        if (statusEl.getAttribute('data-tone') !== 'danger') {
            var here = Object.keys(changes).every(function (k) { return k.indexOf('screen\n') === 0; });
            statusEl.textContent = n === 0 ? t('noChanges') : (n === 1 ? t(here ? 'oneChange' : 'oneChangeAny') : fmt(t(here ? 'manyChanges' : 'manyChangesAny'), n));
            statusEl.setAttribute('data-dirty', n ? '1' : '0');
        }
        discardBtn.disabled = busy || n === 0;
        saveBtn.disabled = busy || n === 0;
        saveBtn.textContent = busy ? t('saving') : t('save');
        var links = data.links || {};
        [['settings', t('settings')], ['tools', t('tools')]].forEach(function (pair) {
            var a = foot.querySelector('[data-link="' + pair[0] + '"]');
            a.textContent = pair[1];
            if (links[pair[0]]) {
                a.href = links[pair[0]];
            }
        });
    }

    // ---- Save -------------------------------------------------------------------------------------

    function ops() {
        return Object.keys(changes).map(function (k) {
            var cut = k.indexOf('\n');
            var info = scopeInfo(k.slice(0, cut));
            var path = [info ? info.key : '', k.slice(cut + 1)];
            return changes[k] === 'default' ? { path: path, delete: true } : { path: path, value: changes[k] };
        }).filter(function (op) { return op.path[0] !== ''; });
    }

    function save() {
        if (busy || !changeCount()) {
            return;
        }
        busy = true;
        renderFoot();
        post({
            action: cfg.saveAction,
            nonce: cfg.nonce,
            changes: JSON.stringify(ops()),
            version: data.version || ''
        }).then(function () {
            window.location.reload();
        }).catch(function (err) {
            busy = false;
            if (err.status === 409 && err.code === 'conflict') {
                // Show the current rules; the pending changes stay on top of them.
                fetchData().then(function () {
                    statusEl.textContent = t('conflict');
                    statusEl.setAttribute('data-tone', 'danger');
                });
                return;
            }
            statusEl.textContent = fmt(t('failed'), err.message);
            statusEl.setAttribute('data-tone', 'danger');
            renderFoot();
        });
    }

    // ---- Open, close, focus -----------------------------------------------------------------------

    function focusables() {
        return [].filter.call(panel.querySelectorAll('button, a[href], [tabindex="0"]'), function (n) {
            return !n.disabled && n.offsetParent !== null;
        });
    }

    function onKey(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            close_();
            return;
        }
        if (e.key !== 'Tab') {
            return;
        }
        var items = focusables();
        if (!items.length) {
            e.preventDefault();
            return;
        }
        var first = items[0];
        var last = items[items.length - 1];
        if (e.shiftKey && (document.activeElement === first || document.activeElement === panel)) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
        }
    }

    function setExpanded(open) {
        [].forEach.call(document.querySelectorAll(triggers), function (n) {
            n.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    function open(from) {
        build();
        opener = from && from.focus ? from : null;
        root.hidden = false;
        document.documentElement.classList.add('altos-drawer-open');
        setExpanded(true);
        // Next frame: the transition starts from the closed position.
        window.requestAnimationFrame(function () {
            root.setAttribute('data-open', '1');
        });
        panel.focus();
        if (!data) {
            fetchData();
        }
    }

    function close_() {
        if (root.hidden) {
            return;
        }
        root.removeAttribute('data-open');
        root.hidden = true;
        document.documentElement.classList.remove('altos-drawer-open');
        setExpanded(false);
        if (opener && document.contains(opener)) {
            opener.focus();
        }
        opener = null;
    }

    window.altosDrawer = {
        init: function (rootEl, config, triggerSelector) {
            root = rootEl;
            cfg = config || {};
            triggers = triggerSelector || '[data-altos-drawer-open]';
        },
        open: open,
        close: close_
    };
}());
