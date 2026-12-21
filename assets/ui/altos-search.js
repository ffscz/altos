/**
 * ALTOS sidebar search (N14): finds pages, sections, settings and plugins by name and jumps there.
 * The index comes from data-altos-index of #altos-nav-q (includes/admin-ui/class-altos-ui-search.php).
 * Combobox pattern (ARIA 1.2): arrow keys move through the results, Enter opens one, Esc closes the list
 * and a second Esc clears the field. The core (altos-ui.js) keeps filtering the sidebar items and the "/" key.
 * A plugin result opens Rules > Admin screens with the plugin name in its search field (#altos-find=...).
 */
(function () {
    'use strict';

    var MAX = 8;
    var FIND = 'altos-find=';

    function norm(s) {
        return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }

    // ---- Target page: fill the search field named in the hash ----
    function applyFind() {
        var hash = window.location.hash || '';
        if (hash.indexOf('#' + FIND) !== 0) {
            return;
        }
        var value = '';
        try {
            value = decodeURIComponent(hash.slice(FIND.length + 1));
        } catch (e) {
            return;
        }
        var sep = value.indexOf(':');
        if (sep < 1) {
            return;
        }
        var field = document.getElementById(value.slice(0, sep));
        if (!field || field.tagName !== 'INPUT' || !field.closest('.altos-page')) {
            return;
        }
        field.value = value.slice(sep + 1);
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.focus();
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', applyFind);
    } else {
        applyFind();
    }

    var input = document.getElementById('altos-nav-q');
    var list = document.getElementById('altos-nav-results');
    if (!input || !list) {
        return;
    }
    var empty = document.getElementById('altos-nav-empty');
    var status = document.getElementById('altos-nav-results-status');
    var data = {};
    try {
        data = JSON.parse(input.getAttribute('data-altos-index') || '{}') || {};
    } catch (e) {
        data = {};
    }
    var text = data.text || {};
    var kinds = text.kinds || {};
    var items = (Array.isArray(data.items) ? data.items : []).filter(function (it) {
        return it && typeof it.t === 'string' && typeof it.u === 'string';
    }).map(function (it) {
        return {
            item: it,
            name: norm(it.t),
            all: norm(it.t + ' ' + (it.c || '') + ' ' + (it.w || '') + ' ' + (kinds[it.k] || ''))
        };
    });
    var shown = [];
    var active = -1;
    var order = { page: 0, section: 1, setting: 2, plugin: 3 };

    function score(entry, q, words) {
        if (entry.name === q) {
            return 0;
        }
        if (entry.name.indexOf(q) === 0) {
            return 1;
        }
        if ((' ' + entry.name).indexOf(' ' + q) !== -1) {
            return 2;
        }
        if (entry.name.indexOf(q) !== -1) {
            return 3;
        }
        for (var i = 0; i < words.length; i++) {
            if (entry.all.indexOf(words[i]) === -1) {
                return -1;
            }
        }
        return 4;
    }

    function search(raw) {
        var q = norm(raw).trim();
        if (!q) {
            return [];
        }
        var words = q.split(/\s+/);
        var hits = [];
        var kind = function (hit) {
            var rank = order[hit.entry.item.k];
            return rank === undefined ? 9 : rank;
        };
        items.forEach(function (entry, i) {
            var s = score(entry, q, words);
            if (s >= 0) {
                hits.push({ s: s, i: i, entry: entry });
            }
        });
        hits.sort(function (a, b) {
            return a.s - b.s || kind(a) - kind(b) || a.i - b.i;
        });
        return hits.slice(0, MAX).map(function (h) { return h.entry.item; });
    }

    function setActive(index) {
        var options = list.querySelectorAll('[role="option"]');
        active = options.length ? (index + options.length) % options.length : -1;
        Array.prototype.forEach.call(options, function (opt, i) {
            opt.setAttribute('aria-selected', i === active ? 'true' : 'false');
        });
        if (active >= 0) {
            input.setAttribute('aria-activedescendant', options[active].id);
            options[active].scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function close() {
        list.hidden = true;
        if (empty) {
            empty.hidden = true;
        }
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }

    function announce(count) {
        if (!status) {
            return;
        }
        status.textContent = count === 0 ? (text.none || 'No results')
            : count === 1 ? (text.one || '1 result')
                : String(text.many || '%d results').replace('%d', String(count));
    }

    function render() {
        var q = input.value.trim();
        shown = search(q);
        list.textContent = '';
        if (!q) {
            close();
            if (status) {
                status.textContent = '';
            }
            return;
        }
        shown.forEach(function (it, i) {
            var li = document.createElement('li');
            li.id = 'altos-nav-opt-' + i;
            li.className = 'altos-sres__opt';
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            li.setAttribute('data-altos-kind', it.k || '');
            var title = document.createElement('span');
            title.className = 'altos-sres__t';
            title.textContent = it.t;
            var meta = document.createElement('span');
            meta.className = 'altos-sres__c';
            meta.textContent = (kinds[it.k] || '') + (it.c && it.c !== kinds[it.k] ? ', ' + it.c : '');
            li.appendChild(title);
            li.appendChild(meta);
            li.addEventListener('mousedown', function (e) {
                e.preventDefault(); // keep the focus in the field
            });
            li.addEventListener('click', function () {
                go(it);
            });
            list.appendChild(li);
        });
        list.hidden = shown.length === 0;
        if (empty) {
            empty.hidden = shown.length !== 0;
        }
        input.setAttribute('aria-expanded', shown.length ? 'true' : 'false');
        setActive(shown.length ? 0 : -1);
        announce(shown.length);
    }

    function go(it) {
        var url = it.u;
        if (it.f) {
            url = it.u.split('#')[0] + '#' + FIND + encodeURIComponent(it.f + ':' + it.t);
        }
        close();
        var target = document.createElement('a');
        target.href = url;
        var here = window.location;
        if (target.pathname === here.pathname && target.search === here.search) {
            // Same page: no reload, only the anchor or the filter.
            if (target.hash) {
                window.location.hash = target.hash;
                applyFind();
                var anchor = document.getElementById(target.hash.slice(1));
                if (anchor) {
                    anchor.scrollIntoView({ block: 'start' });
                }
            }
            return;
        }
        window.location.assign(url);
    }

    input.addEventListener('input', render);
    input.addEventListener('focus', function () {
        if (input.value.trim()) {
            render();
        }
    });
    input.addEventListener('blur', function () {
        window.setTimeout(close, 120);
    });
    input.addEventListener('keydown', function (e) {
        var open = !list.hidden;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!open) {
                render();
                if (e.key === 'ArrowUp') {
                    setActive(shown.length - 1);
                }
                return;
            }
            setActive(active + (e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Enter') {
            if (open && shown.length) {
                e.preventDefault();
                go(shown[active >= 0 ? active : 0]);
            }
        } else if (e.key === 'Escape') {
            if (open || (empty && !empty.hidden)) {
                e.preventDefault();
                e.stopPropagation();
                close();
            } else if (input.value) {
                e.preventDefault();
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
        } else if ((e.key === 'Home' || e.key === 'End') && open && e.altKey) {
            e.preventDefault();
            setActive(e.key === 'Home' ? 0 : shown.length - 1);
        }
    });
}());
