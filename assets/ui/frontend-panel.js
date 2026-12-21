/**
 * ALTOS frontend panel (screen 12). Loaded only for administrators on public pages.
 *
 * Config: window.altosFrontendPanelConfig (ajaxUrl, nonce, css, fonts, theme, adminBar, links, strings).
 * Page state: JSON in data-altos-panel of <altos-frontend-panel> (printed in wp_footer).
 * Nothing is built until the panel opens: then the styles load into a shadow root and the plugin list
 * comes from AJAX sapm_frontend_panel_data. Saving sends one batch to sapm_frontend_toggle_rule and reloads.
 *
 * Openers: document event "altos:open-panel" (detail.scope "frontend", from the admin bar item; the panel calls
 * preventDefault and returns focus to detail.trigger), links to #altos-frontend-panel,
 * window.altosFrontendPanel.open(), and a floating button when the admin bar is hidden.
 */
(function () {
    'use strict';

    var cfg = window.altosFrontendPanelConfig;
    if (!cfg || !document.addEventListener) {
        return;
    }
    var S = cfg.strings || {};
    var SVG_NS = 'http://www.w3.org/2000/svg';
    var ICONS = {
        x: 'M18 6 6 18M6 6l12 12',
        globe: 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM3 12h18M12 3c2.8 2.6 4 5.6 4 9s-1.2 6.4-4 9M12 3c-2.8 2.6-4 5.6-4 9s1.2 6.4 4 9',
        lock: 'M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3',
        bolt: 'M13 2 4 14h7l-1 8 9-12h-7z',
        eye: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12zM12 9a3 3 0 1 0 0 6a3 3 0 1 0 0-6z'
    };
    var FOCUSABLE = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';

    var host = null;
    var page = null;
    var root = null;
    var ui = {};
    var built = false;
    var isOpen = false;
    var returnTo = null;
    var openers = [];
    var data = null;
    var view = 'visitor';
    var changes = {};
    var busy = false;

    // -- Helpers ----------------------------------------------------------------------------------

    function t(key) {
        return Object.prototype.hasOwnProperty.call(S, key) ? String(S[key]) : key;
    }

    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(str).replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var idx = pos ? parseInt(pos, 10) - 1 : i++;
            var v = args[idx];
            if (typeof v === 'number' && isFinite(v)) {
                // Decimal separator of the site language (94,3 in Czech).
                try {
                    return v.toLocaleString(document.documentElement.lang || undefined, { maximumFractionDigits: 2 });
                } catch (e) {
                    return String(v);
                }
            }
            return v !== undefined ? String(v) : '';
        });
    }

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                var v = attrs[k];
                if (v === null || v === undefined || v === false) {
                    return;
                }
                if (k === 'text') {
                    node.textContent = String(v);
                } else {
                    node.setAttribute(k, v === true ? '' : String(v));
                }
            });
        }
        (children || []).forEach(function (c) {
            if (c) {
                node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
            }
        });
        return node;
    }

    function icon(name, size) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('width', String(size || 16));
        svg.setAttribute('height', String(size || 16));
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        var path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', ICONS[name] || '');
        svg.appendChild(path);
        return svg;
    }

    function post(params) {
        var body = new FormData();
        body.append('nonce', cfg.nonce);
        Object.keys(params).forEach(function (k) {
            body.append(k, params[k]);
        });
        return fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
            return r.json().catch(function () {
                return { success: false };
            });
        });
    }

    function readPage() {
        if (page) {
            return page;
        }
        host = document.querySelector('altos-frontend-panel'); // not by ID: content of the page can have the same one
        if (!host) {
            return null;
        }
        try {
            page = JSON.parse(host.getAttribute('data-altos-panel') || '{}');
        } catch (e) {
            page = {};
        }
        return page;
    }

    // -- Build (on first open) --------------------------------------------------------------------

    function injectFonts() {
        if (document.getElementById('altos-fp-fonts') || !cfg.fonts) {
            return;
        }
        // @font-face does not work inside a shadow root; these family names are unique to ALTOS.
        var base = String(cfg.fonts);
        var latin = 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD';
        var ext = 'U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C4, U+2113, U+2C60-2C7F, U+A720-A7FF';
        function face(family, file, range) {
            return '@font-face{font-family:\'' + family + '\';src:url(\'' + base + file + '\') format(\'woff2\');font-weight:100 900;font-style:normal;font-display:swap;unicode-range:' + range + ';}';
        }
        var css = face('ALTOS Geist', 'geist-latin.woff2', latin) + face('ALTOS Geist', 'geist-latin-ext.woff2', ext)
            + face('ALTOS Geist Mono', 'geist-mono-latin.woff2', latin) + face('ALTOS Geist Mono', 'geist-mono-latin-ext.woff2', ext);
        document.head.appendChild(el('style', { id: 'altos-fp-fonts', text: css }));
    }

    function build() {
        if (built) {
            return Promise.resolve();
        }
        built = true;
        readPage();
        if (!host) {
            host = el('altos-frontend-panel', { id: 'altos-frontend-panel', style: 'all:initial;position:fixed;top:0;left:0;width:0;height:0;z-index:2147483647' });
            document.body.appendChild(host);
        }
        root = host.shadowRoot || host.attachShadow({ mode: 'open' });
        injectFonts();

        var loads = (cfg.css || []).map(function (href) {
            return new Promise(function (resolve) {
                var link = el('link', { rel: 'stylesheet', href: href });
                link.onload = resolve;
                link.onerror = resolve;
                root.appendChild(link);
            });
        });

        var wrap = el('div', { class: 'altos-ui altos-fp', 'data-altos-theme': cfg.theme || 'auto', 'data-adminbar': cfg.adminBar ? '1' : null, hidden: true });
        var scrim = el('div', { class: 'altos-fp__scrim', 'aria-hidden': 'true' });
        scrim.addEventListener('click', close);

        ui.title = el('h2', { id: 'altos-fp-title', class: 'altos-fp__title', text: t('title') });
        ui.close = el('button', { type: 'button', class: 'altos-btn altos-btn--icon altos-btn--close', 'aria-label': t('close') }, [icon('x')]);
        ui.close.addEventListener('click', close);
        var head = el('div', { class: 'altos-fp__head' }, [
            el('img', { class: 'altos-fp__logo', src: cfg.icon || null, width: '28', height: '28', alt: '' }),
            el('span', { class: 'altos-fp__heading' }, [ui.title, el('span', { class: 'altos-fp__sub', text: t('subtitle') })]),
            ui.close
        ]);

        ui.summary = el('div', { class: 'altos-fp__summary' });
        ui.listHead = el('div', { class: 'altos-fp__listhead' });
        ui.list = el('ul', { class: 'altos-fp__list', 'aria-busy': 'true' });
        ui.status = el('p', { class: 'altos-fp__status', role: 'status', 'aria-live': 'polite' });
        ui.foot = el('div', { class: 'altos-fp__foot' });

        ui.dialog = el('section', { class: 'altos-fp__panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'altos-fp-title', tabindex: '-1' }, [
            head,
            ui.summary,
            el('div', { class: 'altos-fp__body' }, [ui.listHead, ui.list]),
            ui.foot
        ]);
        ui.dialog.addEventListener('keydown', onKey);
        ui.list.addEventListener('click', onRuleClick);

        wrap.appendChild(scrim);
        wrap.appendChild(ui.dialog);
        root.appendChild(wrap);
        ui.wrap = wrap;

        renderSummary();
        renderFoot();
        return Promise.all(loads);
    }

    // -- Rendering --------------------------------------------------------------------------------

    function renderSummary() {
        var p = page || {};
        var s = ui.summary;
        s.textContent = '';

        s.appendChild(el('div', { class: 'altos-fp__where' }, [
            el('span', { class: 'altos-fp__type' }, [icon('globe', 13), document.createTextNode(p.contextLabel || p.context || '')]),
            el('code', { class: 'altos-fp__path', title: p.path || '/', text: p.path || '/' })
        ]));

        var applies = el('p', { class: 'altos-fp__note' }, [
            document.createTextNode(fmt(t('appliesTo'), p.rulesWhere || p.rulesLabel || p.rulesContext || '') + ' '),
            el('a', { href: cfg.links && cfg.links.settings, text: t('frontendSettings') })
        ]);
        s.appendChild(applies);
        if (p.rulesContext && p.context && p.rulesContext !== p.context) {
            s.appendChild(el('p', { class: 'altos-fp__note', 'data-tone': 'warn', text: fmt(t('lateContext'), p.contextLabel, p.rulesLabel) }));
        }
        if (p.safeMode) {
            s.appendChild(el('p', { class: 'altos-fp__note', 'data-tone': 'warn', text: t('safeMode') }));
        } else if (p.enabled === false) {
            s.appendChild(el('p', { class: 'altos-fp__note', 'data-tone': 'warn', text: t('optimizerOff') }));
        }

        var seg = el('div', { class: 'altos-fp__views', role: 'radiogroup', 'aria-label': t('previewAs') });
        [['visitor', t('visitor')], ['mobile', t('visitorMobile')], ['you', t('you')]].forEach(function (pair) {
            if (pair[0] === 'mobile') {
                // Design 12 option; the preview cannot emulate a mobile visitor yet (N4), so it stays disabled.
                seg.appendChild(el('button', { type: 'button', role: 'radio', 'aria-checked': 'false', 'aria-disabled': 'true', tabindex: '-1', title: t('mobileUnavailable'), text: pair[1] }));
                return;
            }
            var b = el('button', { type: 'button', role: 'radio', 'aria-checked': view === pair[0] ? 'true' : 'false', tabindex: view === pair[0] ? '0' : '-1', 'data-view': pair[0], text: pair[1] });
            b.addEventListener('click', function () {
                setView(pair[0], true);
            });
            seg.appendChild(b);
        });
        seg.addEventListener('keydown', function (e) {
            if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].indexOf(e.key) === -1) {
                return;
            }
            e.preventDefault();
            setView(view === 'visitor' ? 'you' : 'visitor', true);
        });
        ui.views = seg;
        s.appendChild(seg);
        // What the selected view shows: the rule buttons are the same in both, they apply to everyone.
        ui.viewNote = el('p', { class: 'altos-fp__note altos-fp__viewnote' });
        s.appendChild(ui.viewNote);

        ui.stats = el('dl', { class: 'altos-fp__stats' });
        s.appendChild(ui.stats);
        renderStats();

        ui.overrides = el('div', { class: 'altos-fp__overrides', hidden: true });
        s.appendChild(ui.overrides);
    }

    function setView(next, focus) {
        view = next;
        Array.prototype.forEach.call(ui.views.querySelectorAll('[role="radio"]'), function (b) {
            var on = b.getAttribute('data-view') === view;
            b.setAttribute('aria-checked', on ? 'true' : 'false');
            b.setAttribute('tabindex', on ? '0' : '-1');
            if (on && focus) {
                b.focus();
            }
        });
        renderStats();
        renderList();
    }

    function renderViewNote() {
        if (!ui.viewNote) {
            return;
        }
        var p = page || {};
        if (view === 'you') {
            ui.viewNote.textContent = p.bypass && !p.safeMode && p.enabled !== false ? t('viewYouBypass') : t('viewYou');
        } else {
            ui.viewNote.textContent = t('viewVisitor');
        }
    }

    // Estimated time visitors save on this page: sampled times of the plugins they skip. With pending changes,
    // the plugins skipped once the changes are saved.
    function visitorSkips(pl, pending) {
        if (pl.protected) {
            return false;
        }
        var v = pl.visitor || { loads: true };
        if (!pending || !Object.prototype.hasOwnProperty.call(changes, pl.file)) {
            return !v.loads;
        }
        var next = changes[pl.file];
        return next === 'disabled' || (next === 'default' && pl.inherited === 'disabled');
    }
    function savings(pending) {
        if (!data) {
            return null;
        }
        var sum = 0;
        data.plugins.forEach(function (pl) {
            // Same time as the row shows: measured on this request (every plugin loads for you), else sampled.
            var ms = cost(pl);
            if (ms !== null && visitorSkips(pl, pending)) {
                sum += ms;
            }
        });
        return Math.round(sum * 10) / 10;
    }

    function stat(label, value, extra) {
        return el('div', null, [el('dt', { text: label }), el('dd', null, [document.createTextNode(value), extra || null])]);
    }

    function renderStats() {
        var p = page || {};
        ui.stats.textContent = '';
        ui.stats.appendChild(stat(t('serverTime'), p.time !== null && p.time !== undefined ? fmt(t('ms'), p.time) : '-'));
        ui.stats.appendChild(stat(t('queries'), String(p.queries || 0)));
        var counts = loadCounts();
        ui.stats.appendChild(stat(t('plugins'), counts ? fmt(t('pluginsOf'), counts[0], counts[1]) : '-'));
        var now = savings(false);
        var next = Object.keys(changes).length ? savings(true) : null;
        var label = now === null ? '-' : fmt(t('ms'), now);
        if (next !== null && next !== now) {
            label = fmt(t('savingsAfter'), label, fmt(t('ms'), next));
        }
        var box = stat(t('savings'), label);
        box.title = t('savingsHint');
        ui.stats.appendChild(box);
        renderViewNote();
    }

    function loadCounts() {
        if (!data) {
            return null;
        }
        var total = data.plugins.length;
        var loaded = data.plugins.filter(function (pl) {
            return effect(pl).loads;
        }).length;
        return [loaded, total];
    }

    /** Result for the current view: {loads, reason, ref, deferred}. */
    function effect(pl) {
        if (view === 'you') {
            var skipped = (page && page.skipped) || {};
            if (Object.prototype.hasOwnProperty.call(skipped, pl.file)) {
                return { loads: false, reason: 'raw', ref: String(skipped[pl.file]) };
            }
            var deferred = (page && page.deferred) || [];
            return { loads: true, reason: '', ref: '', deferred: deferred.indexOf(pl.file) !== -1 };
        }
        return pl.visitor || { loads: true, reason: '', ref: '' };
    }

    function nameOf(file) {
        var found = data && data.plugins.filter(function (pl) {
            return pl.file === file;
        })[0];
        return found ? found.name : file;
    }

    function reasonText(eff) {
        switch (eff.reason) {
            case 'self': return t('reasonSelf');
            case 'wc': return t('reasonWc');
            case 'protected': return t('reasonProtected');
            case 'off': return t('reasonOff');
            case 'all': return t('reasonAll');
            case 'ctx_block': return t('reasonCtxBlock');
            case 'ctx_enable': return t('reasonCtxEnable');
            case 'global_block': return t('reasonGlobalBlock');
            case 'global_enable': return t('reasonGlobalEnable');
            case 'not_allowed': return t('reasonNotAllowed');
            case 'default': return t('reasonDefault');
            case 'condition': return t('reasonCondition');
            case 'cascade': return fmt(t('reasonCascade'), eff.ref ? nameOf(eff.ref) : '?');
            case 'parent_kept': return t('reasonParentKept');
            case 'page_block': return t('reasonPageBlock');
            case 'page_enable': return t('reasonPageEnable');
            case 'raw':
                var r = eff.ref;
                if (r.indexOf('condition:') === 0) {
                    return t('reasonCondition');
                }
                if (r.indexOf('cascade:') === 0) {
                    return fmt(t('reasonCascade'), nameOf(r.slice(8)));
                }
                if (r === 'filter') {
                    return t('reasonFilter');
                }
                return t('reasonRule');
        }
        return '';
    }

    function stateLabel(state) {
        return state === 'enabled' ? t('enable') : (state === 'disabled' ? t('block') : t('default'));
    }

    function currentState(pl) {
        return Object.prototype.hasOwnProperty.call(changes, pl.file) ? changes[pl.file] : pl.state;
    }

    function cost(pl) {
        var c = page && page.costs && page.costs[pl.file];
        if (typeof c === 'number') {
            return c;
        }
        return typeof pl.ms === 'number' ? pl.ms : null;
    }

    function renderList() {
        var list = ui.list;
        list.textContent = '';
        ui.listHead.textContent = '';
        ui.listHead.appendChild(el('h3', { text: t('listTitle') }));
        if (page && page.costs && Object.keys(page.costs).length) {
            ui.listHead.appendChild(el('span', { text: t('timesHere') }));
        } else if (data && data.samples) {
            ui.listHead.appendChild(el('span', { text: fmt(t('samples'), data.samples) }));
        }
        if (!data) {
            return;
        }
        var rows = data.plugins.slice().sort(function (a, b) {
            var sa = a.protected === 'self' ? 1 : 0;
            var sb = b.protected === 'self' ? 1 : 0;
            if (sa !== sb) {
                return sa - sb;
            }
            var d = (cost(b) || 0) - (cost(a) || 0);
            return d !== 0 ? d : a.name.localeCompare(b.name);
        });
        rows.forEach(function (pl) {
            list.appendChild(row(pl));
        });
    }

    function row(pl) {
        var eff = effect(pl);
        var state = currentState(pl);
        var dirty = state !== pl.state;
        var parts = [];
        var ms = cost(pl);
        if (ms !== null) {
            parts.push(fmt(t('ms'), ms));
        }
        if (dirty) {
            parts.push(fmt(t('changedWas'), stateLabel(pl.state)));
        } else {
            parts.push(eff.loads ? (eff.deferred ? t('deferred') : t('loads')) : t('skipped'));
            var why = reasonText(eff);
            if (why) {
                parts.push(why);
            }
        }
        var meta = el('span', { class: 'altos-fp__meta', 'data-tone': dirty ? 'changed' : (eff.loads ? null : 'skipped'), text: parts.join(', ') });
        var li = el('li', { class: 'altos-fp__row', 'data-dirty': dirty ? '1' : null }, [
            el('span', { class: 'altos-fp__name' }, [
                el('span', { class: 'altos-fp__plugin', text: pl.name }),
                meta
            ])
        ]);
        if (pl.protected) {
            li.appendChild(el('span', { class: 'altos-fp__lock' }, [icon('lock', 11), document.createTextNode(pl.protected === 'self' ? t('alwaysOn') : t('protected'))]));
            return li;
        }
        var seg = el('div', {
            class: 'altos-seg altos-seg--dense',
            role: 'group',
            'data-altos-plugin': pl.file,
            'data-altos-state': state,
            'data-altos-default': state === 'default' ? '1' : null,
            'data-altos-inherited': state === 'default' ? pl.inherited : null,
            'aria-label': fmt(t('ruleFor'), pl.name),
            title: state === 'default' ? fmt(t('inheritedTitle'), stateLabel(pl.inherited)) : null
        });
        [['enabled', t('enable')], ['disabled', t('block')]].forEach(function (pair) {
            var pressed = state === pair[0];
            seg.appendChild(el('button', {
                type: 'button',
                'data-altos-value': pair[0],
                'data-label': pair[1],
                'aria-pressed': pressed ? 'true' : 'false',
                title: pressed ? t('pressAgain') : null,
                text: pair[1]
            }));
        });
        li.appendChild(seg);
        return li;
    }

    function onRuleClick(e) {
        var btn = e.target.closest ? e.target.closest('.altos-seg > button[data-altos-value]') : null;
        if (!btn || busy || !data) {
            return;
        }
        var file = btn.parentNode.getAttribute('data-altos-plugin');
        var pl = data.plugins.filter(function (p) {
            return p.file === file;
        })[0];
        if (!pl || pl.protected) {
            return;
        }
        var value = btn.getAttribute('data-altos-value');
        var next = currentState(pl) === value ? 'default' : value;
        if (next === pl.state) {
            delete changes[file];
        } else {
            changes[file] = next;
        }
        renderStats();
        var old = btn.parentNode.parentNode;
        var fresh = row(pl);
        old.parentNode.replaceChild(fresh, old);
        var again = fresh.querySelector('button[data-altos-value="' + value + '"]');
        if (again) {
            again.focus();
        }
        renderFoot();
    }

    // Rules / Assets filtered to the page type asset rules use here (detected after the query ran).
    function assetsHref() {
        var base = (cfg.links && cfg.links.assets) || '';
        var ctx = page && page.context ? String(page.context) : '';
        return base && ctx ? base + (base.indexOf('?') === -1 ? '?' : '&') + 'context=' + encodeURIComponent(ctx) : base;
    }

    function renderFoot() {
        var f = ui.foot;
        f.textContent = '';
        var n = Object.keys(changes).length;
        var label = (page && page.rulesLabel) || '';
        f.appendChild(el('p', { class: 'altos-fp__count', 'data-dirty': n ? '1' : null }, [
            el('span', { class: 'altos-fp__dot', 'aria-hidden': 'true' }),
            document.createTextNode(n ? fmt(n === 1 ? t('changesOne') : t('changesMany'), n, label) : t('noChanges'))
        ]));
        var discard = el('button', { type: 'button', class: 'altos-btn altos-btn--xl', disabled: !n || busy, text: t('discard') });
        discard.addEventListener('click', function () {
            changes = {};
            renderList();
            renderStats();
            renderFoot();
            ui.title.focus();
        });
        var save = el('button', { type: 'button', class: 'altos-btn altos-btn--xl altos-btn--primary', disabled: !n || busy, text: busy ? t('saving') : t('save') });
        save.addEventListener('click', saveChanges);
        // Design 12: Discard and Save & reload in one row; Preview (N4) is an icon button next to Discard.
        var preview = el('button', { type: 'button', class: 'altos-btn altos-btn--xl altos-btn--icon', disabled: !n || busy, 'aria-label': t('preview'), title: t('previewHint') }, [icon('eye', 16)]);
        preview.addEventListener('click', previewChanges);
        f.appendChild(el('div', { class: 'altos-fp__actions' }, [el('div', { class: 'altos-fp__pair' }, [discard, preview]), save]));
        f.appendChild(ui.status);
        f.appendChild(el('div', { class: 'altos-fp__links' }, [
            el('a', { href: cfg.links && cfg.links.rules, text: t('allRules') }),
            el('a', { href: assetsHref(), text: t('assetsLink') }),
            el('a', { href: cfg.links && cfg.links.tools, text: t('safeModeLink') })
        ]));
    }

    function renderOverrides() {
        var box = ui.overrides;
        box.textContent = '';
        var o = data && data.overrides;
        if (!o || !o.count) {
            box.hidden = true;
            return;
        }
        box.hidden = false;
        var reset = el('button', { type: 'button', class: 'altos-btn', text: t('resetOverrides') });
        reset.addEventListener('click', function () {
            reset.disabled = true;
            post({ action: 'sapm_frontend_reset_overrides', override_type: o.type, override_id: o.id, context: page.rulesContext || '' }).then(function (res) {
                if (res && res.success) {
                    ui.status.textContent = t('overridesReset');
                    data.overrides.count = 0;
                    renderOverrides();
                } else {
                    reset.disabled = false;
                    ui.status.textContent = (res && res.data && res.data.message) || t('saveError');
                }
            }, function () {
                reset.disabled = false;
                ui.status.textContent = t('saveError');
            });
        });
        box.appendChild(el('p', { text: fmt(o.applied ? t('overridesApplied') : t('overrides'), o.count) }));
        box.appendChild(reset);
    }

    // -- Data and saving --------------------------------------------------------------------------

    function load() {
        ui.list.setAttribute('aria-busy', 'true');
        ui.list.textContent = '';
        ui.list.appendChild(el('li', { class: 'altos-fp__row altos-fp__empty', text: t('loading') }));
        var p = page || {};
        // Conditions of a signed-out visitor are evaluated on the server.
        var params = { action: 'sapm_frontend_panel_data', context: p.rulesContext || 'other' };
        if (p.object) {
            params.object_type = p.object.type;
            params.object_id = p.object.id;
            params.uri = p.uri || '';
        }
        return post(params).then(function (res) {
            if (!res || !res.success || !res.data || !res.data.plugins) {
                throw new Error('load');
            }
            data = res.data;
            ui.list.removeAttribute('aria-busy');
            if (ui.savedBefore !== undefined && ui.viewNote && ui.viewNote.parentNode) {
                var after = savings(false);
                var text = ui.savedBefore === null || after === null ? t('savedNote') : fmt(t('savedCompare'), fmt(t('ms'), ui.savedBefore), fmt(t('ms'), after));
                ui.viewNote.parentNode.insertBefore(el('p', { class: 'altos-fp__note', 'data-tone': 'ok', role: 'status', text: text }), ui.viewNote.nextSibling);
                ui.savedBefore = undefined;
            }
            renderStats();
            renderList();
            renderOverrides();
        }).catch(function () {
            ui.list.removeAttribute('aria-busy');
            ui.list.textContent = '';
            var retry = el('button', { type: 'button', class: 'altos-btn', text: t('retry') });
            retry.addEventListener('click', load);
            ui.list.appendChild(el('li', { class: 'altos-fp__row altos-fp__empty', role: 'alert' }, [el('span', { text: t('loadError') }), retry]));
        });
    }

    function batchOf() {
        return Object.keys(changes).map(function (file) {
            var s = changes[file];
            return { plugin: file, rule_action: s === 'enabled' ? 'allow' : (s === 'disabled' ? 'block' : 'default') };
        });
    }

    // Preview of unsaved rules (N4): this page in a new tab with the changes applied for one page load.
    function previewChanges() {
        if (!Object.keys(changes).length || busy) {
            return;
        }
        var win = window.open('', '_blank');
        if (!win) {
            ui.status.textContent = t('previewBlocked');
            return;
        }
        try {
            win.opener = null;
        } catch (e) { /* ignore */ }
        ui.status.textContent = t('previewWorking');
        post({ action: 'altos_preview_create', scope: 'frontend', format: 'panel', context: page.rulesContext || 'other', url: window.location.href, changes: JSON.stringify(batchOf()) }).then(function (res) {
            if (res && res.success && res.data && res.data.url) {
                win.location.replace(res.data.url);
                ui.status.textContent = t('previewOpened');
                return;
            }
            win.close();
            ui.status.textContent = (res && res.data && res.data.message) || t('saveError');
        }, function () {
            win.close();
            ui.status.textContent = t('saveError');
        });
    }

    function saveChanges() {
        var files = Object.keys(changes);
        if (!files.length || busy) {
            return;
        }
        busy = true;
        ui.status.textContent = t('saving');
        renderFoot();
        var batch = batchOf();
        post({ action: 'sapm_frontend_toggle_rule', context: page.rulesContext || 'other', scope: 'context', changes: JSON.stringify(batch) }).then(function (res) {
            if (res && res.success) {
                // Open the panel again after the reload, with the estimate before the save for comparison.
                try {
                    window.sessionStorage.setItem('altos-fp-reopen', JSON.stringify({ before: savings(false), at: Date.now() }));
                } catch (e) { /* storage blocked: the panel stays closed */ }
                window.location.reload();
                return;
            }
            busy = false;
            renderFoot();
            ui.status.textContent = (res && res.data && res.data.message) || t('saveError');
        }, function () {
            busy = false;
            renderFoot();
            ui.status.textContent = t('saveError');
        });
    }

    // -- Open, close, focus -----------------------------------------------------------------------

    function setExpanded(value) {
        openers.forEach(function (node) {
            if (node && node.setAttribute) {
                node.setAttribute('aria-expanded', value ? 'true' : 'false');
            }
        });
    }

    function open(trigger) {
        if (isOpen) {
            return;
        }
        isOpen = true;
        returnTo = trigger || document.activeElement;
        if (trigger && openers.indexOf(trigger) === -1) {
            openers.push(trigger);
        }
        build().then(function () {
            if (!isOpen) {
                return;
            }
            // Last child of body: a theme element with the same maximum z-index (language switcher) loses by order.
            if (host && document.body && host.parentNode === document.body && host !== document.body.lastElementChild) {
                document.body.appendChild(host);
            }
            ui.wrap.hidden = false;
            if (ui.fab) {
                ui.fab.hidden = true;
            }
            setExpanded(true);
            ui.dialog.focus();
            if (!data) {
                load();
            }
        });
    }

    function close() {
        if (!isOpen) {
            return;
        }
        isOpen = false;
        if (ui.wrap) {
            ui.wrap.hidden = true;
        }
        if (ui.fab) {
            ui.fab.hidden = false;
        }
        setExpanded(false);
        var target = returnTo;
        returnTo = null;
        if (target && typeof target.focus === 'function' && document.contains(target)) {
            target.focus();
        }
    }

    function onKey(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            close();
            return;
        }
        if (e.key !== 'Tab') {
            return;
        }
        var items = Array.prototype.filter.call(ui.dialog.querySelectorAll(FOCUSABLE), function (n) {
            return n.offsetParent !== null || n === root.activeElement;
        });
        if (!items.length) {
            return;
        }
        var first = items[0];
        var last = items[items.length - 1];
        var active = root.activeElement;
        if (e.shiftKey && (active === first || active === ui.dialog)) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && active === last) {
            e.preventDefault();
            first.focus();
        }
    }

    function floatingButton() {
        // Only when there is no admin bar to open the panel from.
        var ready = build();
        ui.fab = el('button', { type: 'button', class: 'altos-fp__fab', 'aria-expanded': 'false', 'aria-label': t('open') }, [icon('bolt', 16), el('span', { text: 'ALTOS' })]);
        ui.fab.addEventListener('click', function () {
            open(ui.fab);
        });
        openers.push(ui.fab);
        var box = el('div', { class: 'altos-ui altos-fp', 'data-altos-theme': cfg.theme || 'auto', hidden: true }, [ui.fab]);
        root.appendChild(box);
        ready.then(function () {
            box.hidden = false;
        });
    }

    function init() {
        readPage();
        var reopen = null;
        try {
            reopen = JSON.parse(window.sessionStorage.getItem('altos-fp-reopen') || 'null');
            window.sessionStorage.removeItem('altos-fp-reopen');
        } catch (e) {
            reopen = null;
        }
        if (reopen && typeof reopen.at === 'number' && Date.now() - reopen.at < 60000) {
            ui.savedBefore = typeof reopen.before === 'number' ? reopen.before : null;
            window.setTimeout(function () { open(null); }, 0);
        }
        document.addEventListener('altos:open-panel', function (e) {
            var d = e.detail || {};
            if (d.scope && d.scope !== 'frontend') {
                return;
            }
            e.preventDefault();
            open(d.trigger || null);
        });
        document.addEventListener('click', function (e) {
            var a = e.target && e.target.closest ? e.target.closest('a[href="#altos-frontend-panel"]') : null;
            if (!a) {
                return;
            }
            e.preventDefault();
            if (isOpen) {
                close();
            } else {
                open(a);
            }
        });
        if (!cfg.adminBar) {
            floatingButton();
        }
        window.altosFrontendPanel = {
            open: function (trigger) {
                open(trigger || null);
            },
            close: close,
            isOpen: function () {
                return isOpen;
            }
        };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
