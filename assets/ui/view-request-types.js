/**
 * ALTOS view: Rules > Request types. Every card (ajax, rest, cron, cli) has three fields for the change bar:
 * the mode (segmented rt_mode:<type>), the blacklist (rt_block:<type>) and the whitelist (rt_allow:<type>),
 * plus the detection switch (rt_detect:<type>) for AJAX and REST. Saving sends path operations to
 * altos_request_types_save (ALTOS_UI_Store, optimistic lock). An empty whitelist is never sent, and turning a
 * whitelist on asks first. Chips added automatically (dependencies of whitelisted plugins, add-ons of
 * blacklisted ones) follow the same rules as the core filter.
 * Exceptions of AJAX and REST (N15) are one more field per card (rt_known:<type>): a list of
 * {pattern, plugins} edited in an inline form and sent whole as [type, known_actions | known_namespaces].
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'request-types') {
        return;
    }
    var data = ui.page.data();
    var T = data.text || {};
    var OPTION = data.option || 'sapm_request_type_rules';
    var TYPES = ['ajax', 'rest', 'cron', 'cli'];
    var KINDS = { block: 'disabled_plugins', allow: 'default_plugins' };
    var DETECT = { ajax: '_detect_by_action', rest: '_detect_by_namespace' };
    var KNOWN_RE = { ajax: /^[a-z0-9_\-*]{1,100}$/, rest: /^[A-Za-z0-9_\-.*\/]{1,100}$/ };
    var KNOWN_MAX = 50;
    var SVG = 'http://www.w3.org/2000/svg';

    function obj(v) { return v && typeof v === 'object' && !Array.isArray(v) ? v : {}; }
    function $(sel, ctx) { return (ctx || document).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }

    var plugins = obj(data.plugins);
    var inactive = obj(data.inactive);
    var deps = obj(data.deps);
    var parents = Array.isArray(data.parents) ? data.parents : [];
    var self = String(data.self || '');
    var usable = !!data.depsUsable;
    var cascade = !!data.cascade;
    var types = obj(data.types);
    var typeText = obj(T.types);
    var active = {};
    Object.keys(plugins).forEach(function (f) { active[f] = true; });
    if (self) {
        active[self] = true;
    }

    var knownKeys = obj(data.knownKeys);
    var cards = {};
    var lists = {};
    var known = {};
    TYPES.forEach(function (type) {
        var card = $('.altos-rt[data-rt-type="' + type + '"]');
        if (!card) {
            return;
        }
        var t = obj(types[type]);
        cards[type] = card;
        lists[type] = {
            block: Array.isArray(t.block) ? t.block.slice() : [],
            allow: Array.isArray(t.allow) ? t.allow.slice() : []
        };
        if (knownKeys[type]) {
            known[type] = copyKnown(t.known);
        }
    });

    function copyKnown(list) {
        return (Array.isArray(list) ? list : []).map(function (k) {
            return { pattern: String(k.pattern), plugins: Array.isArray(k.plugins) ? k.plugins.slice() : [] };
        });
    }

    function label(type) { return (typeText[type] && typeText[type].label) || type; }
    function nameOf(file) {
        if (file === '*') {
            return T.all || '*';
        }
        return plugins[file] || inactive[file] || file;
    }
    function modeOf(type) {
        var b = $('.altos-seg[data-altos-name="rt_mode:' + type + '"] > [aria-pressed="true"]', cards[type]);
        return b ? b.getAttribute('data-altos-value') : 'passthrough';
    }
    function icon(name) {
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var use = document.createElementNS(SVG, 'use');
        use.setAttribute('href', '#altos-i-' + name);
        svg.appendChild(use);
        return svg;
    }
    // Dependency branch drawn as in the design (ALTOS_Page_Request_Types::svg('branch', 13, 2)).
    function branch() {
        var svg = document.createElementNS(SVG, 'svg');
        [['aria-hidden', 'true'], ['focusable', 'false'], ['width', '13'], ['height', '13'], ['viewBox', '0 0 24 24'], ['fill', 'none'],
            ['stroke', 'currentColor'], ['stroke-width', '2'], ['stroke-linecap', 'round'], ['stroke-linejoin', 'round']].forEach(function (a) {
            svg.setAttribute(a[0], a[1]);
        });
        var path = document.createElementNS(SVG, 'path');
        path.setAttribute('d', 'M6 3v12M18 3a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM6 15a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM18 9a9 9 0 0 1-9 9');
        svg.appendChild(path);
        return svg;
    }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) {
            n.className = cls;
        }
        if (text !== undefined) {
            n.textContent = text;
        }
        return n;
    }

    // Plugins the core keeps besides a whitelist: active parents of the listed plugins (transitively), or
    // every active well-known parent while no dependency map exists (SAPM_Core::get_request_type_whitelist_keep).
    function autoAllow(allow) {
        var keep = {};
        var added = [];
        allow.forEach(function (f) { if (active[f]) { keep[f] = true; } });
        keep[self] = true;
        if (!usable) {
            parents.forEach(function (p) {
                if (!keep[p] && active[p]) {
                    keep[p] = true;
                    added.push(p);
                }
            });
        }
        var queue = Object.keys(keep);
        while (queue.length) {
            (deps[queue.pop()] || []).forEach(function (p) {
                if (!keep[p] && active[p]) {
                    keep[p] = true;
                    added.push(p);
                    queue.push(p);
                }
            });
        }
        return added.filter(function (f) { return f !== self; });
    }
    // Add-ons the cascade blocks with a blacklist: an active plugin goes when any of its parents is blocked.
    function autoBlock(block) {
        if (!cascade || !usable) {
            return [];
        }
        var blocked = {};
        var added = [];
        var more = true;
        block.forEach(function (f) { blocked[f] = true; });
        while (more) {
            more = false;
            Object.keys(deps).forEach(function (child) {
                if (blocked[child] || child === self) {
                    return;
                }
                if ((deps[child] || []).some(function (p) { return blocked[p]; })) {
                    blocked[child] = true;
                    added.push(child);
                    more = true;
                }
            });
        }
        return added;
    }

    // Same markup as ALTOS_Page_Request_Types::chip_items().
    function chipItems(kind, files, auto) {
        var frag = document.createDocumentFragment();
        files.forEach(function (file) {
            var li = el('li', 'altos-rt-chip');
            li.setAttribute('data-rt-kind', kind);
            li.setAttribute('data-rt-file', file);
            li.appendChild(el('span', 'altos-trunc', nameOf(file)));
            if (!active[file] && file !== '*') {
                li.appendChild(el('span', 'altos-rt-chip__tag', T.inactive || ''));
            }
            var x = el('button', 'altos-rt-chip__x');
            x.type = 'button';
            x.setAttribute('data-rt-remove', file);
            x.setAttribute('aria-label', ui.fmt(T.remove || '%s', nameOf(file)));
            x.appendChild(icon('x'));
            li.appendChild(x);
            frag.appendChild(li);
        });
        auto.forEach(function (file) {
            var li = el('li', 'altos-rt-chip altos-rt-chip--auto');
            li.setAttribute('data-rt-kind', kind);
            li.title = kind === 'allow' ? (T.dependencyTitle || '') : (T.addonTitle || '');
            li.appendChild(branch());
            li.appendChild(el('span', 'altos-trunc', nameOf(file)));
            li.appendChild(el('span', 'altos-rt-chip__tag', kind === 'allow' ? (T.dependency || '') : (T.addon || '')));
            frag.appendChild(li);
        });
        return frag;
    }

    function render(type) {
        var card = cards[type];
        if (!card) {
            return;
        }
        Object.keys(KINDS).forEach(function (kind) {
            var ul = $('[data-rt-chips="' + kind + '"]', card);
            if (!ul) {
                return;
            }
            var files = lists[type][kind];
            ul.textContent = '';
            ul.appendChild(chipItems(kind, files, kind === 'allow' ? autoAllow(files) : autoBlock(files)));
            var pick = $('[data-rt-pick="' + kind + '"]', card);
            if (pick && !pick.hidden) {
                fillPicker(type, kind);
            }
        });
        var empty = $('[data-rt-empty]', card);
        if (empty) {
            empty.hidden = lists[type].allow.filter(function (f) { return f !== self; }).length > 0;
        }
        var nomap = $('[data-rt-nomap]', card);
        if (nomap) {
            nomap.hidden = usable || !lists[type].block.some(function (f) { return parents.indexOf(f) !== -1; });
        }
    }

    function showMode(type) {
        var card = cards[type];
        if (!card) {
            return;
        }
        var mode = modeOf(type);
        $$('[data-rt-show]', card).forEach(function (n) {
            n.hidden = n.getAttribute('data-rt-show') !== mode;
        });
        var desc = $('[data-rt-desc]', card);
        if (desc && typeText[type] && typeText[type][mode]) {
            desc.textContent = typeText[type][mode];
        }
        $$('[data-rt-pick]', card).forEach(function (p) {
            if (p.closest('[data-rt-show]').hidden) {
                closePicker(type, p.getAttribute('data-rt-pick'), false);
            }
        });
    }

    // ---- Plugin picker ---------------------------------------------------
    function fillPicker(type, kind) {
        var card = cards[type];
        var pick = $('[data-rt-pick="' + kind + '"]', card);
        var listEl = $('[data-rt-options]', pick);
        var filter = $('[data-rt-filter]', pick);
        var q = filter ? filter.value.trim().toLowerCase() : '';
        var taken = {};
        lists[type][kind].forEach(function (f) { taken[f] = true; });
        var left = Object.keys(plugins).filter(function (f) { return !taken[f]; });
        var shown = left.filter(function (f) {
            return !q || plugins[f].toLowerCase().indexOf(q) !== -1 || f.toLowerCase().indexOf(q) !== -1;
        });
        listEl.textContent = '';
        shown.forEach(function (f) {
            var li = el('li');
            var b = el('button', '', plugins[f]);
            b.type = 'button';
            b.setAttribute('data-rt-pick-file', f);
            li.appendChild(b);
            listEl.appendChild(li);
        });
        if (!shown.length) {
            listEl.appendChild(el('li', '', left.length ? (T.noMatch || '') : (T.none || '')));
        }
    }
    function openPicker(type, kind) {
        var card = cards[type];
        var pick = $('[data-rt-pick="' + kind + '"]', card);
        var btn = $('[data-rt-add="' + kind + '"]', card);
        var filter = $('[data-rt-filter]', pick);
        if (filter) {
            filter.value = '';
        }
        fillPicker(type, kind);
        pick.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        if (filter) {
            filter.focus();
        }
    }
    function closePicker(type, kind, focusButton) {
        var card = cards[type];
        var pick = $('[data-rt-pick="' + kind + '"]', card);
        var btn = $('[data-rt-add="' + kind + '"]', card);
        if (!pick || pick.hidden) {
            return;
        }
        pick.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        if (focusButton) {
            btn.focus();
        }
    }

    function cardOf(node) {
        var card = node.closest ? node.closest('.altos-rt[data-rt-type]') : null;
        return card ? card.getAttribute('data-rt-type') : null;
    }

    document.addEventListener('click', function (e) {
        var type = cardOf(e.target);
        if (!type || !lists[type]) {
            return;
        }
        var add = e.target.closest('[data-rt-add]');
        if (add) {
            var kind = add.getAttribute('data-rt-add');
            if (add.getAttribute('aria-expanded') === 'true') {
                closePicker(type, kind, false);
            } else {
                openPicker(type, kind);
            }
            return;
        }
        var option = e.target.closest('[data-rt-pick-file]');
        if (option) {
            var pickKind = option.closest('[data-rt-pick]').getAttribute('data-rt-pick');
            lists[type][pickKind].push(option.getAttribute('data-rt-pick-file'));
            render(type);
            closePicker(type, pickKind, true);
            ui.refresh();
            return;
        }
        var remove = e.target.closest('[data-rt-remove]');
        if (remove) {
            var chips = remove.closest('[data-rt-chips]');
            var removeKind = chips.getAttribute('data-rt-chips');
            var file = remove.getAttribute('data-rt-remove');
            var index = lists[type][removeKind].indexOf(file);
            if (index !== -1) {
                lists[type][removeKind].splice(index, 1);
            }
            render(type);
            ui.refresh();
            // focus stays in the list: the chip that took the place, else the previous one, else Add plugin
            var rest = $$('[data-rt-remove]', chips);
            var next = rest[Math.min(index, rest.length - 1)] || $('[data-rt-add="' + removeKind + '"]', cards[type]);
            if (next) {
                next.focus();
            }
        }
    });
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('[data-rt-filter]')) {
            var type = cardOf(e.target);
            if (type) {
                fillPicker(type, e.target.closest('[data-rt-pick]').getAttribute('data-rt-pick'));
            }
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !e.target.closest) {
            return;
        }
        var pick = e.target.closest('[data-rt-pick]');
        var type = pick ? cardOf(pick) : null;
        if (type) {
            e.stopPropagation();
            closePicker(type, pick.getAttribute('data-rt-pick'), true);
        }
    }, true);

    // ---- Exceptions (known actions / namespaces) --------------------------------
    // Same markup as ALTOS_Page_Request_Types::known_items().
    function knownItems(type) {
        var frag = document.createDocumentFragment();
        var items = known[type] || [];
        if (!items.length) {
            var none = el('li', 'altos-rt-known__none', T.noneKnown || '');
            none.setAttribute('data-rt-known-none', '');
            frag.appendChild(none);
            return frag;
        }
        items.forEach(function (k, i) {
            var li = el('li', 'altos-rt-known__item');
            li.setAttribute('data-rt-known-index', String(i));
            li.appendChild(el('code', '', k.pattern));
            var end = el('span', 'altos-rt-known__end');
            var effect = k.plugins.indexOf('*') !== -1 ? (T.loadAll || '') : ui.fmt(T.adds || '%s', k.plugins.map(nameOf).join(', '));
            end.appendChild(el('span', 'altos-rt-known__effect', effect));
            var actions = el('span', 'altos-rt-known__acts');
            [['edit', T.edit, T.editLabel, 'pencil'], ['remove', T.removeKnown, T.removeLabel, 'trash']].forEach(function (a) {
                var b = el('button', 'altos-rt-known__btn');
                b.type = 'button';
                b.setAttribute('data-rt-known-' + a[0], String(i));
                b.setAttribute('aria-label', ui.fmt(a[2] || '%s', k.pattern));
                b.title = a[1] || '';
                b.appendChild(icon(a[3]));
                actions.appendChild(b);
            });
            end.appendChild(actions);
            li.appendChild(end);
            frag.appendChild(li);
        });
        return frag;
    }
    function renderKnown(type) {
        var ul = cards[type] ? $('[data-rt-known]', cards[type]) : null;
        if (ul) {
            ul.textContent = '';
            ul.appendChild(knownItems(type));
        }
    }

    var knownEditing = {};
    function knownForm(type) { return $('[data-rt-known-form]', cards[type]); }
    function knownError(type, text) {
        var form = knownForm(type);
        var err = $('[data-rt-known-error]', form);
        err.textContent = text || '';
        err.hidden = !text;
        var input = form.elements.pattern;
        if (text) {
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.removeAttribute('aria-invalid');
        }
    }
    function syncEffect(type) {
        var form = knownForm(type);
        var box = $('[data-rt-known-plugins]', form);
        var checked = $('input[name="effect"]:checked', form);
        box.hidden = !checked || checked.value !== 'plugins';
    }
    function openKnown(type, index) {
        var form = knownForm(type);
        var add = $('[data-rt-known-add]', cards[type]);
        var item = index === null ? { pattern: '', plugins: ['*'] } : known[type][index];
        knownEditing[type] = index;
        form.elements.pattern.value = item.pattern;
        var all = item.plugins.indexOf('*') !== -1;
        $$('input[name="effect"]', form).forEach(function (r) { r.checked = r.value === (all ? 'all' : 'plugins'); });
        $$('input[name="plugins"]', form).forEach(function (c) { c.checked = !all && item.plugins.indexOf(c.value) !== -1; });
        var title = index === null ? T.addTitle : T.editTitle;
        $('[data-rt-known-form-title]', form).textContent = title || '';
        $('[data-rt-known-submit]', form).textContent = (index === null ? T.addTitle : T.editTitle) || '';
        knownError(type, '');
        syncEffect(type);
        form.hidden = false;
        add.setAttribute('aria-expanded', 'true');
        form.elements.pattern.focus();
    }
    function closeKnown(type, focusEl) {
        var form = knownForm(type);
        if (!form || form.hidden) {
            return;
        }
        form.hidden = true;
        $('[data-rt-known-add]', cards[type]).setAttribute('aria-expanded', 'false');
        knownEditing[type] = null;
        if (focusEl) {
            focusEl.focus();
        }
    }
    function submitKnown(type) {
        var form = knownForm(type);
        var index = knownEditing[type];
        var pattern = form.elements.pattern.value.trim();
        if (type === 'rest') {
            pattern = pattern.replace(/^\/+|\/+$/g, '');
        }
        var effect = $('input[name="effect"]:checked', form);
        var files = effect && effect.value === 'plugins'
            ? $$('input[name="plugins"]:checked', form).map(function (c) { return c.value; })
            : ['*'];
        var error = '';
        if (!pattern) {
            error = T.patternRequired;
        } else if (!KNOWN_RE[type].test(pattern)) {
            error = T.patternInvalid;
        } else if (known[type].some(function (k, i) { return k.pattern === pattern && i !== index; })) {
            error = T.patternTaken;
        } else if (!files.length) {
            error = T.pluginsRequired;
        } else if (index === null && known[type].length >= KNOWN_MAX) {
            error = ui.fmt(T.tooMany || '%s', KNOWN_MAX);
        }
        if (error) {
            knownError(type, error);
            form.elements.pattern.focus();
            return;
        }
        var item = { pattern: pattern, plugins: files };
        if (index === null) {
            known[type].push(item);
            index = known[type].length - 1;
        } else {
            known[type][index] = item;
        }
        renderKnown(type);
        ui.refresh();
        closeKnown(type, $('[data-rt-known-edit="' + index + '"]', cards[type]));
    }

    Object.keys(known).forEach(function (type) {
        var card = cards[type];
        var form = knownForm(type);
        if (!form) {
            return;
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            submitKnown(type);
        });
        form.addEventListener('change', function (e) {
            if (e.target.name === 'effect') {
                syncEffect(type);
            }
        });
        form.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                closeKnown(type, $('[data-rt-known-add]', card));
            }
        });
        card.addEventListener('click', function (e) {
            var t = e.target.closest ? e.target.closest('button') : null;
            if (!t) {
                return;
            }
            if (t.hasAttribute('data-rt-known-add')) {
                if (t.getAttribute('aria-expanded') === 'true') {
                    closeKnown(type, null);
                } else {
                    openKnown(type, null);
                }
            } else if (t.hasAttribute('data-rt-known-cancel')) {
                closeKnown(type, $('[data-rt-known-add]', card));
            } else if (t.hasAttribute('data-rt-known-edit')) {
                openKnown(type, Number(t.getAttribute('data-rt-known-edit')));
            } else if (t.hasAttribute('data-rt-known-remove')) {
                var i = Number(t.getAttribute('data-rt-known-remove'));
                known[type].splice(i, 1);
                closeKnown(type, null);
                renderKnown(type);
                ui.refresh();
                var rest = $$('[data-rt-known-remove]', card);
                var next = rest[Math.min(i, rest.length - 1)] || $('[data-rt-known-add]', card);
                if (next) {
                    next.focus();
                }
            }
        });
        ui.field('rt_known:' + type, {
            get: function () { return copyKnown(known[type]); },
            set: function (value) {
                known[type] = copyKnown(value);
                closeKnown(type, null);
                renderKnown(type);
            },
            rows: function () {
                var ul = $('[data-rt-known]', card);
                return ul ? [ul] : [];
            }
        });
    });

    // ---- Fields of the change bar --------------------------------------------
    Object.keys(cards).forEach(function (type) {
        Object.keys(KINDS).forEach(function (kind) {
            ui.field('rt_' + kind + ':' + type, {
                get: function () { return lists[type][kind].slice(); },
                set: function (value) {
                    lists[type][kind] = Array.isArray(value) ? value.slice() : [];
                    render(type);
                },
                rows: function () {
                    var ul = $('[data-rt-chips="' + kind + '"]', cards[type]);
                    var row = ul ? ul.closest('[data-altos-row]') : null;
                    return row ? [row] : [];
                }
            });
        });
    });

    document.addEventListener('altos:segment', function (e) {
        var name = e.detail && e.detail.name ? String(e.detail.name) : '';
        if (name.indexOf('rt_mode:') === 0) {
            showMode(name.slice(8));
        }
    });
    document.addEventListener('altos:discarded', function () {
        Object.keys(cards).forEach(showMode);
    });

    // ---- Save -------------------------------------------------------------
    var confirmed = false;
    function changedTypes(changes) {
        var out = [];
        Object.keys(changes).forEach(function (key) {
            var type = key.split(':')[1];
            if (cards[type] && out.indexOf(type) === -1) {
                out.push(type);
            }
        });
        return out;
    }
    document.addEventListener('altos:before-save', function (e) {
        var changes = (e.detail && e.detail.changes) || {};
        var touched = changedTypes(changes);
        // An empty whitelist would load nothing but ALTOS: never send it (the server refuses it too).
        var empty = touched.filter(function (type) {
            return modeOf(type) === 'whitelist' && !lists[type].allow.filter(function (f) { return f !== self; }).length;
        });
        if (empty.length) {
            e.preventDefault();
            ui.toast(ui.fmt(T.emptyWhitelist || '%s', label(empty[0])), 'error');
            var add = $('[data-rt-add="allow"]', cards[empty[0]]);
            if (add) {
                add.focus();
            }
            return;
        }
        var switched = touched.filter(function (type) { return changes['rt_mode:' + type] === 'whitelist'; });
        // Blocks stored while the type loaded everything take effect all at once with the blacklist: list them.
        var armed = touched.filter(function (type) {
            return changes['rt_mode:' + type] === 'blacklist' && lists[type].block.some(function (f) { return f !== self; });
        });
        if ((switched.length || armed.length) && !confirmed) {
            e.preventDefault();
            var parts = [];
            if (switched.length) {
                parts.push(ui.fmt(T.confirmText || '%s', switched.map(label).join(', ')));
            }
            armed.forEach(function (type) {
                var names = lists[type].block.filter(function (f) { return f !== self; }).map(nameOf);
                parts.push(ui.fmt(T.armText || '%1$s %2$s', label(type), names.join(', ')));
            });
            ui.confirm({
                title: switched.length ? T.confirmTitle : T.armTitle,
                text: parts.join(' '),
                button: switched.length ? T.confirmButton : T.armButton,
                danger: false
            }).then(function (yes) {
                if (!yes) {
                    return;
                }
                confirmed = true;
                var done = function () { confirmed = false; };
                ui.save().then(done, done);
            });
        }
    });

    ui.page.onSave(function (changes) {
        var ops = [];
        Object.keys(changes).forEach(function (key) {
            var m = /^rt_(mode|block|allow|detect|known):([a-z]+)$/.exec(key);
            if (!m || !cards[m[2]]) {
                return;
            }
            var type = m[2];
            var value = changes[key];
            if (m[1] === 'mode') {
                ops.push({ path: [type, '_mode'], value: value });
            } else if (m[1] === 'known') {
                if (knownKeys[type]) {
                    ops.push({ path: [type, knownKeys[type]], value: value });
                }
            } else if (m[1] === 'detect') {
                if (DETECT[type]) {
                    ops.push({ path: [type, DETECT[type]], value: !!value });
                }
            } else {
                ops.push({ path: [type, KINDS[m[1]]], value: value });
            }
        });
        return ui.page.save(data.saveAction, ops, ui.page.version(OPTION)).catch(function (err) {
            if (err && err.conflict) {
                ui.confirm({ title: T.conflictTitle, text: err.message, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        ui.discard();
                        window.location.reload();
                    }
                });
            }
            throw err;
        });
    });
}());
