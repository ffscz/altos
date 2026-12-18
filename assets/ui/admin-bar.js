/**
 * ALTOS toolbar node: the "Manage plugins" item opens the quick panel.
 *
 * Contract for panels: document receives
 *   CustomEvent('altos:open-panel', { cancelable: true, detail: { scope: 'admin'|'frontend', source: 'admin-bar', trigger: HTMLElement } })
 * The panel that opens calls event.preventDefault() and may return focus to detail.trigger when it closes.
 * Unhandled (no panel on the page): the link (rules page) is followed.
 */
(function () {
    'use strict';

    var reload = document.querySelector('#wp-admin-bar-altos-reload > .ab-item');
    if (reload) {
        reload.setAttribute('aria-disabled', 'true');
    }

    var item = document.querySelector('#wp-admin-bar-altos-panel > a');
    if (!item) {
        return;
    }
    var scope = document.body && document.body.classList.contains('wp-admin') ? 'admin' : 'frontend';
    item.setAttribute('aria-haspopup', 'dialog');

    function closeMenu() {
        var top = document.getElementById('wp-admin-bar-altos');
        if (top) {
            top.classList.remove('hover');
            var link = top.querySelector('.ab-item');
            if (link && link.getAttribute('aria-expanded') === 'true') {
                link.setAttribute('aria-expanded', 'false');
            }
        }
    }

    item.addEventListener('click', function (e) {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
            return;
        }
        var ev = new CustomEvent('altos:open-panel', {
            cancelable: true,
            detail: { scope: scope, source: 'admin-bar', trigger: item }
        });
        if (!document.dispatchEvent(ev)) {
            e.preventDefault();
            closeMenu();
        }
    });
})();
