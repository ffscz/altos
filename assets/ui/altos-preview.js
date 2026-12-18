/**
 * ALTOS: preview of unsaved rules (N4) on the app pages. A button [data-altos-preview="admin|frontend"] asks the
 * page script for its unsaved changes (event altos:preview-changes, the page fills e.detail.changes with the same
 * payload as its save; e.detail.button is the clicked button), sends them to altos_preview_create and opens the returned one-time URL in a new tab.
 * Address: data-altos-preview-url, or the value of the input named by data-altos-preview-input.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    var cfg = window.altosPreviewConfig || {};
    var T = cfg.text || {};
    if (!ui || !cfg.action) {
        return;
    }
    var busy = false;

    function addressOf(button) {
        var inputId = button.getAttribute('data-altos-preview-input');
        if (inputId) {
            var input = document.getElementById(inputId);
            return input ? String(input.value || '').trim() : '';
        }
        return button.getAttribute('data-altos-preview-url') || '';
    }

    function preview(button) {
        if (busy) {
            return;
        }
        var scope = button.getAttribute('data-altos-preview');
        var url = addressOf(button);
        if (button.hasAttribute('data-altos-preview-input') && !url) {
            ui.toast(T.noUrl || '', 'error');
            return;
        }
        var detail = { scope: scope, changes: scope === 'admin' ? [] : {}, button: button };
        document.dispatchEvent(new CustomEvent('altos:preview-changes', { detail: detail }));

        // Open the tab inside the click, so the browser does not block it; the address follows.
        var win = window.open('', '_blank');
        if (!win) {
            ui.toast(T.blocked || '', 'error');
            return;
        }
        try {
            win.opener = null;
        } catch (e) { /* ignore */ }
        busy = true;
        button.setAttribute('aria-busy', 'true');
        ui.toast(T.working || '...');
        ui.ajax(cfg.action, { scope: scope, format: 'page', url: url, changes: detail.changes }).then(function (r) {
            win.location.replace(r.url);
            ui.toast(T.opened || '');
        }, function (err) {
            win.close();
            ui.toast(ui.fmt(ui.text.error, (err && err.message) || ''), 'error');
        }).then(function () {
            busy = false;
            button.removeAttribute('aria-busy');
        });
    }

    document.addEventListener('click', function (e) {
        var button = e.target && e.target.closest ? e.target.closest('[data-altos-preview]') : null;
        if (button && !button.disabled) {
            e.preventDefault();
            preview(button);
        }
    });
}());
