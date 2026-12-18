/**
 * ALTOS quick panel loader (every admin page of an administrator). Loads the panel CSS and JS on the first
 * open; triggers: links to #altos-admin-drawer, [data-altos-drawer-open], the events
 * "altos:open-panel" (detail.scope "admin", focus returns to detail.trigger) and "altos:drawer-open" on document,
 * or window.altosDrawerOpen().
 */
(function () {
    'use strict';
    var root = document.getElementById('altos-admin-drawer');
    if (!root || !window.Promise) {
        return;
    }
    var cfg;
    try {
        cfg = JSON.parse(root.getAttribute('data-altos-drawer') || '{}');
    } catch (e) {
        return;
    }
    var TRIGGERS = 'a[href$="#altos-admin-drawer"], [data-altos-drawer-open]';
    var loading = null;

    function addCss(href) {
        return new Promise(function (resolve) {
            // The ALTOS app page already has altos-ui.css.
            if (/altos-ui\.(min\.)?css/.test(href) && document.getElementById('altos-ui-css')) {
                resolve();
                return;
            }
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            link.onload = link.onerror = function () { resolve(); };
            document.head.appendChild(link);
        });
    }

    function addScript(src) {
        return new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = src;
            script.onload = function () { resolve(); };
            script.onerror = function () { reject(new Error('load')); };
            document.body.appendChild(script);
        });
    }

    function load() {
        if (!loading) {
            loading = Promise.all((cfg.css || []).map(addCss).concat([addScript(cfg.js)])).then(function () {
                if (!window.altosDrawer) {
                    throw new Error('load');
                }
                window.altosDrawer.init(root, cfg, TRIGGERS);
            });
            loading.catch(function () { loading = null; });
        }
        return loading;
    }

    function open(opener) {
        return load().then(function () {
            window.altosDrawer.open(opener || document.activeElement);
        });
    }

    [].forEach.call(document.querySelectorAll(TRIGGERS), function (el) {
        el.setAttribute('aria-haspopup', 'dialog');
        el.setAttribute('aria-controls', root.id);
        el.setAttribute('aria-expanded', 'false');
    });

    document.addEventListener('click', function (e) {
        var trigger = e.target && e.target.closest ? e.target.closest(TRIGGERS) : null;
        if (!trigger || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
            return;
        }
        e.preventDefault();
        open(trigger).catch(function () {});
    });
    // Warm up on intent, so the panel opens without a visible wait.
    ['pointerover', 'focusin'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            if (e.target && e.target.closest && e.target.closest(TRIGGERS)) {
                load().catch(function () {});
            }
        }, { passive: true });
    });
    document.addEventListener('altos:drawer-open', function (e) {
        open(e.detail && e.detail.opener).catch(function () {});
    });
    // Admin bar contract: "Manage plugins" dispatches altos:open-panel (cancelable); preventDefault() tells it the
    // panel opens here, else the link of the item is followed.
    document.addEventListener('altos:open-panel', function (e) {
        var d = e.detail || {};
        if (d.scope && d.scope !== 'admin') {
            return;
        }
        e.preventDefault();
        open(d.trigger).catch(function () {});
    });
    window.altosDrawerOpen = open;
}());
