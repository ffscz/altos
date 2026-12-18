/**
 * ALTOS admin UI core. Based on the ZiziCache admin core (1.4.0), renamed and trimmed for ALTOS.
 *
 * One global: window.altosUI. Needs a root element .altos-ui. Optional config in window.altosUIConfig:
 *   ajaxUrl (default window.ajaxurl), nonce (sent as sapm_nonce), saveAction (default altos_ui_save),
 *   themeAction (default altos_ui_theme), text (overrides of the English texts below).
 *
 * Markup hooks (see includes/admin-ui/class-altos-ui-components.php):
 *   #altos-status (role=status), #altos-toast, #altos-bar, #altos-bar-text, #altos-save, #altos-discard,
 *   (counter and buttons of the change bar, in the top bar), .altos-top .altos-menu (Actions menu and menu actions),
 *   #altos-theme, .altos-seg (data-altos-name, or data-altos-plugin + data-altos-state), [data-altos-key] controls,
 *   [data-altos-search] input. No polling, events are CustomEvents on document named altos:*.
 */
(function () {
    'use strict';

    var root = document.querySelector('.altos-ui');
    if (!root || window.altosUI) {
        return;
    }
    var cfg = window.altosUIConfig || {};
    var T = Object.assign({
        unsaved: 'Unsaved',
        dirtyOne: '1 unsaved change',
        dirtyMany: '%d unsaved changes',
        saved: 'Changes saved.',
        saving: 'Saving...',
        failed: 'Saving failed: %s',
        error: 'Error: %s',
        confirm: 'OK',
        cancel: 'Cancel',
        light: 'Switch to light theme',
        dark: 'Switch to dark theme',
        timeout: 'The request timed out.'
    }, cfg.text || {});

    // ---- Page view model (JSON in data-altos-page-data of .altos-view, printed by the router) ----
    var pageEl = document.querySelector('.altos-ui [data-altos-page]');
    var pageInfo = { id: '', view: '', section: '', data: {}, versions: {} };
    if (pageEl) {
        var pageJson = {};
        try {
            pageJson = JSON.parse(pageEl.getAttribute('data-altos-page-data') || '{}') || {};
        } catch (e) {
            pageJson = {};
        }
        pageInfo = {
            id: pageEl.getAttribute('data-altos-page') || '',
            view: pageEl.getAttribute('data-altos-view') || '',
            section: pageEl.getAttribute('data-altos-section') || '',
            data: pageJson,
            versions: Object.assign({}, pageJson.versions || {})
        };
    }
    window.altosUIPage = pageInfo;

    function $(sel, ctx) { return (ctx || document).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
    function emit(name, detail) {
        document.dispatchEvent(new CustomEvent('altos:' + name, { detail: detail || {} }));
    }
    // %s and %d take the values in order, %1$s and %2$d by position; %% is a percent sign.
    // A placeholder without a value stays as it is.
    function fmt(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return String(text || '').replace(/%%|%(\d+\$)?[sd]/g, function (m, pos) {
            if (m === '%%') {
                return '%';
            }
            var i = pos ? parseInt(pos, 10) - 1 : next++;
            return i < args.length ? String(args[i]) : m;
        });
    }
    function norm(s) {
        return String(s).normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\u00a0/g, ' ').toLowerCase();
    }

    // ---- Ajax (admin-ajax.php, nonce in sapm_nonce) ----------------------
    function ajax(action, data) {
        var body = new FormData();
        body.append('action', action);
        body.append('sapm_nonce', cfg.nonce || '');
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (v === undefined || v === null) {
                return;
            }
            body.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
        });
        var ctl = window.AbortController ? new AbortController() : null;
        var timer = ctl ? setTimeout(function () { ctl.abort(); }, 20000) : null;
        var opts = { method: 'POST', credentials: 'same-origin', body: body };
        if (ctl) {
            opts.signal = ctl.signal;
        }
        return fetch(cfg.ajaxUrl || window.ajaxurl || '/wp-admin/admin-ajax.php', opts).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (json) {
                if (!res.ok || !json || json.success === false) {
                    var payload = json && json.data;
                    var err = new Error((payload && (payload.message || (typeof payload === 'string' ? payload : ''))) || ('HTTP ' + res.status));
                    err.status = res.status;
                    err.data = payload;
                    throw err;
                }
                return json.data === undefined ? {} : json.data;
            });
        }).then(function (r) {
            clearTimeout(timer);
            return r;
        }, function (err) {
            clearTimeout(timer);
            if (err && err.name === 'AbortError') {
                err = new Error(T.timeout);
                err.status = 0;
            }
            throw err;
        });
    }

    // ---- Toast (role=status text + visual float, errors stay) ------------
    var toastEl = $('#altos-toast');
    var statusEl = $('#altos-status');
    var toastTimer = null;
    var toastQueue = [];
    var toastShown = null;
    // a message ending in an ellipsis only says that something runs, the next message replaces it at once
    function toast(message, type) {
        message = String(message === undefined || message === null ? '' : message);
        toastQueue.push({ message: message, type: type, progress: type !== 'warning' && type !== 'error' && /(\.\.\.|…)$/.test(message.trim()) });
        if (!toastShown || toastShown.progress) {
            nextToast();
        }
    }
    function nextToast() {
        var t = toastQueue.shift();
        while (t && t.progress && toastQueue.length) {
            t = toastQueue.shift();
        }
        clearTimeout(toastTimer);
        toastShown = t || null;
        if (!t) {
            if (toastEl) {
                toastEl.hidden = true;
            }
            return;
        }
        if (statusEl && statusEl.textContent !== t.message) {
            statusEl.textContent = '';
            requestAnimationFrame(function () { statusEl.textContent = t.message; });
        }
        if (toastEl) {
            toastEl.setAttribute('role', t.type === 'error' ? 'alert' : 'status');
        }
        if (toastEl) {
            var bad = t.type === 'error' || t.type === 'warning';
            var use = $('use', toastEl);
            if (toastEl.lastElementChild) {
                toastEl.lastElementChild.textContent = t.message;
            }
            if (use) {
                use.setAttribute('href', bad ? '#altos-i-warn' : '#altos-i-check');
            }
            toastEl.hidden = true;
            void toastEl.offsetWidth; // restart the entry animation
            toastEl.hidden = false;
        }
        toastTimer = setTimeout(function () {
            if (toastQueue.length) {
                nextToast();
                return;
            }
            toastShown = null;
            if (t.type !== 'error' && toastEl) {
                toastTimer = setTimeout(function () { toastEl.hidden = true; }, 2000);
            }
        }, Math.max(2000, Math.min(8000, t.message.length * 50)));
    }
    if (toastEl) {
        toastEl.addEventListener('click', nextToast);
    }

    // ---- Confirmation dialog (native modal: focus trap, Esc) -------------
    var dlg = null;
    function buildDialog() {
        dlg = document.createElement('dialog');
        dlg.className = 'altos-dialog';
        dlg.setAttribute('aria-labelledby', 'altos-dlg-t');
        dlg.setAttribute('aria-describedby', 'altos-dlg-d');
        dlg.innerHTML = '<h2 id="altos-dlg-t"></h2><p id="altos-dlg-d"></p>' +
            '<div class="altos-cluster"><button type="button" class="altos-btn altos-btn--xl" id="altos-dlg-cancel"></button>' +
            '<button type="button" class="altos-btn altos-btn--xl" id="altos-dlg-ok"></button></div>';
        root.appendChild(dlg);
        // keep Tab inside even where showModal does not (inert fallbacks)
        dlg.addEventListener('keydown', function (e) {
            if (e.key !== 'Tab') {
                return;
            }
            var items = $$('button:not(:disabled)', dlg);
            if (!items.length) {
                return;
            }
            var first = items[0];
            var last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                last.focus();
                e.preventDefault();
            } else if (!e.shiftKey && document.activeElement === last) {
                first.focus();
                e.preventDefault();
            }
        });
    }
    // options: title, text, button, danger (default true: the confirm button is the danger one)
    function confirmDialog(o) {
        o = o || {};
        if (!dlg) {
            buildDialog();
        }
        if (dlg.open) {
            dlg.close('cancel');
        }
        return new Promise(function (resolve) {
            var opener = document.activeElement;
            var ok = $('#altos-dlg-ok', dlg);
            var cancel = $('#altos-dlg-cancel', dlg);
            $('#altos-dlg-t', dlg).textContent = o.title || o.button || T.confirm;
            $('#altos-dlg-d', dlg).textContent = o.text || '';
            ok.textContent = o.button || T.confirm;
            cancel.textContent = o.cancel || T.cancel;
            ok.className = 'altos-btn altos-btn--xl ' + (o.danger === false ? 'altos-btn--primary' : 'altos-btn--danger');
            function onClose() {
                dlg.removeEventListener('close', onClose);
                if (opener && opener.focus) {
                    opener.focus();
                }
                resolve(dlg.returnValue === 'ok');
            }
            dlg.returnValue = '';
            if (typeof dlg.showModal !== 'function') {
                resolve(window.confirm(o.text || o.title || ''));
                return;
            }
            dlg.addEventListener('close', onClose);
            ok.onclick = function () { dlg.close('ok'); };
            cancel.onclick = function () { dlg.close('cancel'); };
            dlg.showModal();
            cancel.focus();
        });
    }

    // ---- Theme (data-altos-theme on the root, saved in user meta altos_ui_theme) ----
    var themeBtn = $('#altos-theme');
    var themeMq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    // the real look: light or dark, auto resolves through the system preference
    function currentTheme() {
        var t = root.getAttribute('data-altos-theme');
        if (t === 'dark' || t === 'light') {
            return t;
        }
        return themeMq && themeMq.matches ? 'dark' : 'light';
    }
    function syncThemeButton() {
        var dark = currentTheme() === 'dark';
        if (themeBtn) {
            var icons = $$('svg', themeBtn);
            if (icons.length > 1) {
                icons[0].toggleAttribute('hidden', !dark);
                icons[1].toggleAttribute('hidden', dark);
            }
            var label = dark ? T.light : T.dark;
            themeBtn.setAttribute('aria-label', label);
            themeBtn.title = label;
        }
    }
    // theme: light, dark or auto (follow the system)
    function setTheme(theme, persist) {
        theme = theme === 'dark' || theme === 'auto' ? theme : 'light';
        root.classList.add('altos-no-motion');
        root.setAttribute('data-altos-theme', theme);
        syncThemeButton();
        requestAnimationFrame(function () {
            requestAnimationFrame(function () { root.classList.remove('altos-no-motion'); });
        });
        emit('theme', { theme: theme, effective: currentTheme() });
        if (persist) {
            ajax(cfg.themeAction || 'altos_ui_theme', { theme: theme }).catch(function () {});
        }
    }
    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            setTheme(currentTheme() === 'dark' ? 'light' : 'dark', true);
        });
    }
    if (themeMq && themeMq.addEventListener) {
        themeMq.addEventListener('change', function () {
            if (root.getAttribute('data-altos-theme') === 'auto') {
                syncThemeButton();
            }
        });
    }

    // ---- Search: the "/" key focuses it, [data-altos-search="selector of items"] filters ----
    function searchInput() {
        return $('[data-altos-search]', root) || $('.altos-search > input', root);
    }
    function applySearch(input) {
        var sel = input.getAttribute('data-altos-search');
        var q = norm(input.value.trim());
        var shown = 0;
        if (sel) {
            var items = [];
            try {
                items = $$(sel, root);
            } catch (err) { /* invalid selector: nothing to filter */ }
            items.forEach(function (item) {
                var hit = !q || norm(item.textContent).indexOf(q) !== -1;
                item.hidden = !hit;
                shown += hit ? 1 : 0;
            });
        }
        emit('search', { query: input.value.trim(), shown: shown, input: input });
    }
    root.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('[data-altos-search]')) {
            applySearch(e.target);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) {
            return;
        }
        var a = document.activeElement;
        if (a && (/^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) || a.isContentEditable)) {
            return;
        }
        if (dlg && dlg.open) {
            return;
        }
        var input = searchInput();
        if (input) {
            e.preventDefault();
            input.focus();
            input.select();
        }
    });

    // ---- Help toggles ----------------------------------------------------
    root.addEventListener('click', function (e) {
        var help = e.target.closest('.altos-help');
        if (!help) {
            return;
        }
        var open = help.getAttribute('aria-expanded') !== 'true';
        help.setAttribute('aria-expanded', open ? 'true' : 'false');
        var note = document.getElementById(help.getAttribute('aria-controls'));
        if (note) {
            note.hidden = !open;
        }
    });

    // ---- Segmented control and rule_state --------------------------------
    // A plain .altos-seg keeps one pressed button. A rule group (data-altos-plugin) mirrors the pressed value in
    // data-altos-state and pressing the pressed button again returns to "default" (nothing pressed).
    function segKey(seg) {
        if (seg.hasAttribute('data-altos-plugin')) {
            return 'rule:' + seg.getAttribute('data-altos-plugin');
        }
        return seg.getAttribute('data-altos-name') || null;
    }
    function segValue(seg) {
        var b = $('button[aria-pressed="true"]', seg);
        return b ? b.getAttribute('data-altos-value') : (seg.hasAttribute('data-altos-plugin') ? 'default' : '');
    }
    function segSet(seg, value) {
        var rule = seg.hasAttribute('data-altos-plugin');
        $$('button[data-altos-value]', seg).forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-altos-value') === String(value) ? 'true' : 'false');
        });
        if (rule) {
            var known = value === 'enabled' || value === 'defer' || value === 'disabled';
            seg.setAttribute('data-altos-state', known ? value : 'default');
            if (known) {
                seg.removeAttribute('data-altos-default');
            } else {
                seg.setAttribute('data-altos-default', '1');
            }
        }
    }
    root.addEventListener('click', function (e) {
        var b = e.target.closest('.altos-seg > button[data-altos-value]');
        if (!b || b.disabled) {
            return;
        }
        var seg = b.parentElement;
        var rule = seg.hasAttribute('data-altos-plugin');
        var pressed = b.getAttribute('aria-pressed') === 'true';
        if (pressed && !rule) {
            return;
        }
        var value = pressed ? 'default' : b.getAttribute('data-altos-value');
        segSet(seg, value);
        emit('segment', {
            group: seg,
            name: seg.getAttribute('data-altos-name'),
            plugin: seg.getAttribute('data-altos-plugin'),
            value: value,
            state: rule ? seg.getAttribute('data-altos-state') : undefined
        });
        refresh();
    });
    // a keyboard user moves inside the group with the arrow keys
    root.addEventListener('keydown', function (e) {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') {
            return;
        }
        var b = e.target.closest ? e.target.closest('.altos-seg > button') : null;
        if (!b) {
            return;
        }
        var items = $$('button:not(:disabled)', b.parentElement);
        var step = (e.key === 'ArrowRight' ? 1 : -1) * (getComputedStyle(root).direction === 'rtl' ? -1 : 1);
        var i = items.indexOf(b) + step;
        items[(i + items.length) % items.length].focus();
        e.preventDefault();
    });

    // ---- Change bar ------------------------------------------------------
    // Fields: controls with data-altos-key (switch, radio group, select, input, textarea, checkbox set), segmented
    // groups (data-altos-name, or rule:<plugin> for rule_state) and composite fields of page scripts
    // (altosUI.field(key, {get, set, rows})).
    var composites = {};
    var initial = {};
    var bar = $('#altos-bar');
    var barText = $('#altos-bar-text');
    var saveBtn = $('#altos-save');
    var discardBtn = $('#altos-discard');

    // one DOM pass per refresh: map key -> {controls, seg}; read/write use it (or build a fresh one when called alone)
    var map = null;
    function buildMap() {
        var m = {};
        $$('[data-altos-key]', root).forEach(function (el) {
            var k = el.getAttribute('data-altos-key');
            (m[k] = m[k] || { controls: [], seg: null }).controls.push(el);
        });
        $$('.altos-seg', root).forEach(function (g) {
            var k = segKey(g);
            if (k) {
                (m[k] = m[k] || { controls: [], seg: null }).seg = g;
            }
        });
        return m;
    }
    function entry(key) {
        return (map || buildMap())[key] || { controls: [], seg: null };
    }
    function keys() {
        var seen = {};
        Object.keys(map || buildMap()).forEach(function (k) { seen[k] = true; });
        Object.keys(composites).forEach(function (k) { seen[k] = true; });
        return Object.keys(seen);
    }
    function read(key) {
        if (composites[key]) {
            return composites[key].get();
        }
        var en = entry(key);
        if (en.seg) {
            return segValue(en.seg);
        }
        var els = en.controls;
        var el = els[0];
        if (!el) {
            return '';
        }
        var type = el.getAttribute('data-altos-type') || '';
        if (el.type === 'radio') {
            var c = els.filter(function (r) { return r.checked; })[0];
            return c ? c.value : '';
        }
        if (type === 'set') {
            return els.filter(function (b) { return b.checked && !b.disabled; }).map(function (b) { return b.value; });
        }
        if (el.type === 'checkbox') {
            return el.hasAttribute('data-altos-invert') ? !el.checked : el.checked;
        }
        if (type === 'list') {
            return el.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
        }
        if (type === 'integer') {
            var n = parseInt(el.value, 10);
            return isNaN(n) ? el.value : n;
        }
        return el.value;
    }
    function write(key, value) {
        if (composites[key]) {
            composites[key].set(value);
            return;
        }
        var en = entry(key);
        if (en.seg) {
            segSet(en.seg, value);
            return;
        }
        var els = en.controls;
        var el = els[0];
        if (!el) {
            return;
        }
        var type = el.getAttribute('data-altos-type') || '';
        if (el.type === 'radio') {
            els.forEach(function (r) { r.checked = String(r.value) === String(value); });
        } else if (type === 'set') {
            els.forEach(function (b) { if (!b.disabled) { b.checked = (value || []).indexOf(b.value) !== -1; } });
        } else if (el.type === 'checkbox') {
            el.checked = el.hasAttribute('data-altos-invert') ? !value : !!value;
        } else if (type === 'list') {
            el.value = (Array.isArray(value) ? value : []).join('\n');
        } else {
            el.value = value === null || value === undefined ? '' : value;
        }
    }
    function same(a, b) { return JSON.stringify(a) === JSON.stringify(b); }
    function rowsOf(key) {
        if (composites[key] && composites[key].rows) {
            return composites[key].rows();
        }
        var en = entry(key);
        var els = en.seg ? [en.seg] : en.controls;
        var rows = [];
        els.forEach(function (el) {
            var row = el.closest('.altos-set,[data-altos-row]');
            if (row && rows.indexOf(row) === -1) {
                rows.push(row);
            }
        });
        return rows;
    }
    function changes() {
        var own = !map;
        if (own) {
            map = buildMap();
        }
        try {
            var out = {};
            keys().forEach(function (k) {
                var v = read(k);
                if (!same(v, initial[k])) {
                    out[k] = v;
                }
            });
            return out;
        } finally {
            if (own) {
                map = null;
            }
        }
    }
    var lastDirty = null;
    var dirtyCount = 0;
    function refresh() {
        var diff;
        map = buildMap();
        try {
            diff = changes();
            var dirtyRows = [];
            Object.keys(diff).forEach(function (k) { dirtyRows = dirtyRows.concat(rowsOf(k)); });
            $$('[data-dirty]', root).forEach(function (row) {
                if (dirtyRows.indexOf(row) === -1) {
                    row.removeAttribute('data-dirty');
                    $$('[data-altos-unsaved]', row).forEach(function (b) { b.remove(); });
                }
            });
            dirtyRows.forEach(function (row) {
                if (!row.hasAttribute('data-dirty')) {
                    row.setAttribute('data-dirty', '');
                    var label = $('.altos-set__label', row);
                    if (label) {
                        var badge = document.createElement('span');
                        badge.className = 'altos-badge altos-badge--solid';
                        badge.setAttribute('data-altos-unsaved', '');
                        badge.textContent = T.unsaved;
                        label.appendChild(badge);
                    }
                }
            });
        } finally {
            map = null;
        }
        var n = Object.keys(diff).length;
        dirtyCount = n;
        if (bar) {
            bar.hidden = n === 0;
        }
        // top bar: Discard and Save changes show only with changes, unless the page keeps them (data-altos-always)
        [discardBtn, saveBtn].forEach(function (btn) {
            if (!btn) {
                return;
            }
            if (btn.hasAttribute('data-altos-always')) {
                btn.disabled = saving || n === 0;
            } else {
                btn.hidden = n === 0;
            }
        });
        if (barText) {
            var next = n === 0 ? '' : (n === 1 ? T.dirtyOne : fmt(T.dirtyMany, n));
            if (barText.textContent !== next) {
                barText.textContent = next;
            }
        }
        var sig = JSON.stringify(diff);
        if (sig !== lastDirty) {
            lastDirty = sig;
            emit('dirty', { count: n, changes: diff });
        }
        return diff;
    }
    function snapshotInitial() {
        initial = {};
        keys().forEach(function (k) { initial[k] = read(k); });
    }

    var saving = false;
    var pageSaver = null;
    function setSaving(on) {
        saving = on;
        if (saveBtn) {
            saveBtn.disabled = on;
            if (on) {
                saveBtn.setAttribute('aria-busy', 'true');
            } else {
                saveBtn.removeAttribute('aria-busy');
            }
        }
        if (discardBtn) {
            discardBtn.disabled = on;
        }
    }
    // Sends only the changed keys to admin-ajax.php (action cfg.saveAction, field "changes" as JSON), or hands them
    // to the saver of the page (altosUI.page.onSave). A listener of
    // altos:before-save may call preventDefault() to take the save over (then it calls altosUI.reset() itself).
    // The returned promise rejects when saving fails (altos:save-failed is emitted too).
    function save() {
        var diff = changes();
        if (saving || !Object.keys(diff).length) {
            return Promise.resolve();
        }
        var ev = new CustomEvent('altos:before-save', { detail: { changes: diff }, cancelable: true });
        if (!document.dispatchEvent(ev)) {
            return Promise.resolve();
        }
        setSaving(true);
        toast(T.saving);
        var run = pageSaver ? Promise.resolve().then(function () { return pageSaver(diff); }) : ajax(cfg.saveAction || 'altos_ui_save', { changes: diff });
        return run.then(function (r) {
            // only what was sent becomes the saved state, edits made while the request ran stay changed
            Object.keys(diff).forEach(function (k) { initial[k] = diff[k]; });
            setSaving(false);
            refresh();
            toast((r && r.message) || T.saved);
            emit('saved', r);
            return r;
        }, function (err) {
            setSaving(false);
            toast(fmt(T.failed, err && err.message), 'error');
            emit('save-failed', { error: err });
            throw err;
        });
    }
    function discard() {
        if (saving) {
            return;
        }
        map = buildMap();
        try {
            Object.keys(initial).forEach(function (k) { write(k, initial[k]); });
        } finally {
            map = null;
        }
        refresh();
        emit('discarded');
    }

    // Switch with data-altos-confirm="on|off": dialog before it takes that state (cancel puts it back)
    root.addEventListener('change', function (e) {
        var el = e.target;
        if (el.matches && el.matches('.altos-switch[data-altos-confirm]') && (el.checked ? 'on' : 'off') === el.getAttribute('data-altos-confirm')) {
            confirmDialog({
                title: el.getAttribute('data-altos-confirm-title'),
                text: el.getAttribute('data-altos-confirm-text'),
                button: el.getAttribute('data-altos-confirm-button')
            }).then(function (yes) {
                if (!yes) {
                    el.checked = !el.checked;
                }
                refresh();
            }).catch(function () {
                el.checked = !el.checked;
                refresh();
            });
        }
        refresh();
    });
    root.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('[data-altos-key]:not([type=checkbox]):not([type=radio])')) {
            refresh();
        }
    });
    if (saveBtn) {
        saveBtn.addEventListener('click', function () { save().catch(function () {}); });
    }
    if (discardBtn) {
        discardBtn.addEventListener('click', discard);
    }
    // also on pages with a change bar of their own (no counter in the top bar)
    window.addEventListener('beforeunload', function (e) {
        if (dirtyCount > 0) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // ---- Values still loading (.altos-skel) ------------------------------
    function unskel(scope) {
        $$('.altos-skel', scope || root).forEach(function (el) { el.classList.remove('altos-skel'); });
    }

    // ---- Scrollbar width: the top bar ends where the page content ends ----
    var scroller = $('.altos-scroll', root);
    if (scroller && window.ResizeObserver) {
        new ResizeObserver(function () {
            root.style.setProperty('--altos-sb', (scroller.offsetWidth - scroller.clientWidth) + 'px');
        }).observe(scroller);
    }

    // ---- Mobile navigation drawer (data-nav="open" on .altos-app, scrim, focus back to the opener) ----
    var appEl = $('.altos-app', root);
    var navBtn = $('#altos-nav-open', root);
    var scrim = $('#altos-scrim', root);
    function navOpen() { return !!appEl && appEl.getAttribute('data-nav') === 'open'; }
    function setNav(open, restoreFocus) {
        if (!appEl) {
            return;
        }
        if (open) {
            appEl.setAttribute('data-nav', 'open');
        } else {
            appEl.removeAttribute('data-nav');
        }
        if (navBtn) {
            navBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (scrim) {
            scrim.hidden = !open;
        }
        var side = $('.altos-side', root);
        if (open && side) {
            var first = $('a[href], button:not(:disabled)', side);
            if (first) {
                setTimeout(function () { first.focus(); }, 0);
            }
        } else if (!open && restoreFocus && navBtn) {
            navBtn.focus();
        }
    }
    if (navBtn) {
        navBtn.addEventListener('click', function () { setNav(!navOpen(), true); });
    }
    if (scrim) {
        scrim.addEventListener('click', function () { setNav(false, true); });
    }
    if (appEl) {
        appEl.addEventListener('click', function (e) {
            if (navOpen() && e.target.closest && e.target.closest('.altos-side a[href]')) {
                setNav(false, false);
            }
        });
    }
    if (window.matchMedia) {
        var navMq = window.matchMedia('(min-width: 860px)');
        if (navMq.addEventListener) {
            navMq.addEventListener('change', function () {
                if (navMq.matches && navOpen()) {
                    setNav(false, false);
                }
            });
        }
    }

    // ---- Menus of the top bar: the Actions menu and menu actions of the page (ALTOS_UI_Components::menu()) ----
    // Menu button pattern: arrows, Home, End, Escape and a chosen item give focus back to the button; Tab and a
    // click outside close. One menu is open at a time.
    $$('.altos-top .altos-menu', root).forEach(function (wrap) {
        var menuBtn = $('.altos-menu__btn', wrap);
        var menuList = $('.altos-menu__list', wrap);
        if (!menuBtn || !menuList) {
            return;
        }
        function menuItems() { return $$('[role="menuitem"]:not(:disabled)', menuList); }
        function menuOpen() { return !menuList.hidden; }
        function setMenu(open, focusItem) {
            if (open) {
                $$('.altos-top .altos-menu__list', root).forEach(function (other) {
                    if (other !== menuList && !other.hidden) {
                        other.hidden = true;
                        var ob = other.id ? $('[aria-controls="' + other.id + '"]', root) : null;
                        if (ob) {
                            ob.setAttribute('aria-expanded', 'false');
                        }
                    }
                });
            }
            menuList.hidden = !open;
            menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) {
                // the popup hangs from the end of its button; on a narrow screen it moves back into the viewport
                menuList.style.insetInlineEnd = '';
                var r = menuList.getBoundingClientRect();
                var vw = document.documentElement.clientWidth;
                var dx = r.left < 12 ? 12 - r.left : (r.right > vw - 12 ? vw - 12 - r.right : 0);
                if (dx) {
                    menuList.style.insetInlineEnd = (getComputedStyle(menuList).direction === 'rtl' ? dx : -dx) + 'px';
                }
            }
            if (open && focusItem) {
                var items = menuItems();
                var target = focusItem === 'last' ? items[items.length - 1] : items[0];
                if (target) {
                    target.focus();
                }
            }
        }
        menuBtn.addEventListener('click', function () { setMenu(!menuOpen(), menuOpen() ? null : 'first'); });
        menuBtn.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                setMenu(true, e.key === 'ArrowUp' ? 'last' : 'first');
            } else if (e.key === 'Escape' && menuOpen()) {
                e.preventDefault();
                e.stopPropagation();
                setMenu(false);
            }
        });
        menuList.addEventListener('keydown', function (e) {
            var items = menuItems();
            if (!items.length) {
                return;
            }
            var i = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var step = e.key === 'ArrowDown' ? 1 : -1;
                items[(i + step + items.length) % items.length].focus();
            } else if (e.key === 'Home' || e.key === 'End') {
                e.preventDefault();
                items[e.key === 'Home' ? 0 : items.length - 1].focus();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                setMenu(false);
                menuBtn.focus();
            } else if (e.key === 'Tab') {
                setMenu(false);
            }
        });
        menuList.addEventListener('click', function (e) {
            if (e.target.closest('[role="menuitem"]')) {
                setMenu(false);
                menuBtn.focus();
            }
        });
        document.addEventListener('click', function (e) {
            if (menuOpen() && !wrap.contains(e.target)) {
                setMenu(false);
            }
        });
    });

    // ---- Esc closes the drawer, then the toast (the dialog handles Esc natively) ----------
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || (dlg && dlg.open)) {
            return;
        }
        if (navOpen()) {
            setNav(false, true);
        } else if (toastEl && !toastEl.hidden) {
            nextToast();
        }
    });

    // Save through a page AJAX action that uses ALTOS_UI_Store: sends {changes, version}. On success the new
    // version of the option replaces the old one in altosUIPage.versions. A conflict rejects with err.status 409
    // and err.conflict = true (the option was changed elsewhere, the page has to be reloaded).
    function pageSave(action, changes, version) {
        return ajax(action, { changes: changes, version: version || '' }).then(function (r) {
            if (r && r.option && r.version) {
                pageInfo.versions[r.option] = r.version;
            }
            return r;
        }, function (err) {
            if (err && err.status === 409) {
                err.conflict = true;
            }
            throw err;
        });
    }

    // ---- Whole sentences: in a text of several sentences each sentence is an inline block, so a sentence that does
    // not fit at the end of a line starts on the next one instead of being split in the middle.
    var ABBR = /(?:^|\s)(?:např|napr|tzv|tj|tzn|resp|apod|atd|mj|cca|vs|etc|e\.g|i\.e|np|ok|bzw|ca|z\.B|usw|ggf|p\.ex|ej|aprox)\.$/i;
    function keepSentences(scope) {
        $$('p, .altos-sub', scope).forEach(function (p) {
            if (p.hasAttribute('data-altos-sentences') || p.children.length || p.closest('[contenteditable], pre, code')) {
                return;
            }
            // A sentence ends with . ! or ? followed by a space and a capital letter; a no-break space (after a
            // one-letter word in Czech, Slovak and Polish) never splits, and an abbreviation stays with the next word.
            var bits = p.textContent.trim().split(/([.!?])[^\S\u00a0]+(?=["„(]?\p{Lu})/u);
            var parts = [];
            for (var k = 0; k < bits.length; k += 2) {
                var piece = bits[k] + (bits[k + 1] || '');
                if (parts.length && ABBR.test(parts[parts.length - 1])) {
                    parts[parts.length - 1] += ' ' + piece;
                } else {
                    parts.push(piece);
                }
            }
            if (parts.length < 2) {
                return;
            }
            p.setAttribute('data-altos-sentences', '');
            p.textContent = '';
            parts.forEach(function (s, i) {
                var span = document.createElement('span');
                span.className = 'altos-sentence';
                span.textContent = s;
                if (i) {
                    p.appendChild(document.createTextNode(' '));
                }
                p.appendChild(span);
            });
        });
    }
    keepSentences(root);

    window.altosUI = {
        config: cfg,
        page: {
            info: pageInfo,
            data: function () { return pageInfo.data; },
            version: function (option) { return pageInfo.versions[option] || ''; },
            save: pageSave,
            // handler(changes) -> Promise: replaces the default save of the change bar on this page. Resolve with
            // {message} to show it; reject to keep the changes unsaved (the error message is shown).
            onSave: function (handler) { pageSaver = typeof handler === 'function' ? handler : null; }
        },
        text: T,
        ajax: ajax,
        toast: toast,
        confirm: confirmDialog,
        fmt: fmt,
        // theme() returns the effective look (light or dark); theme('auto') follows the system again
        theme: function (theme) {
            if (theme === undefined) {
                return currentTheme();
            }
            setTheme(theme, true);
            return currentTheme();
        },
        themeSetting: function () { return root.getAttribute('data-altos-theme') || 'light'; },
        refresh: refresh,
        unskel: unskel,
        // composite field of a page script: get() -> value, set(value), rows() -> rows to mark dirty,
        // optional initial = the stored value when the form shows another one (the field starts as changed)
        field: function (key, def) {
            if (!def) {
                delete composites[key];
                delete initial[key];
                refresh();
                return;
            }
            composites[key] = def;
            initial[key] = Object.prototype.hasOwnProperty.call(def, 'initial') ? def.initial : def.get();
            refresh();
        },
        // after a page script changed a field value programmatically: the current value becomes the saved state
        reset: function (key) {
            if (key === undefined) {
                snapshotInitial();
            } else {
                initial[key] = read(key);
            }
            refresh();
        },
        changes: changes,
        save: save,
        discard: discard,
        // rule_state helpers: value of a group by plugin id, and setting it from a script
        rule: function (plugin, state) {
            var g = entry('rule:' + plugin).seg;
            if (!g) {
                return null;
            }
            if (state !== undefined) {
                segSet(g, state);
                refresh();
            }
            return segValue(g);
        }
    };

    snapshotInitial();
    refresh();
    syncThemeButton();
}());
