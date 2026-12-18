/**
 * ALTOS view: Tools > Change log, also loaded by the Overview and the Tools page for their Undo buttons. Difference panels and Undo
 * through altos_changelog_undo. When the setting changed after the entry (409 with "newer"), the newer change is
 * offered to be undone first. After an Undo the page reloads, so the list shows the new entry.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page) {
        return;
    }
    var id = ui.page.info.id;
    if (id !== 'change-log' && id !== 'overview' && id !== 'tools') {
        return;
    }
    var view = document.querySelector('.altos-view[data-altos-page="' + id + '"]');
    var cfg = (ui.page.data() || {}).undo;
    if (!view || !cfg || !cfg.action) {
        return;
    }

    // ---- Difference panels ---------------------------------------------------
    view.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-cl-toggle]');
        if (!btn) {
            return;
        }
        var panel = document.getElementById(btn.getAttribute('aria-controls'));
        var open = btn.getAttribute('aria-expanded') !== 'true';
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (panel) {
            panel.hidden = !open;
        }
    });

    // ---- Undo ------------------------------------------------------------------
    var busy = false;

    function send(entry, trigger) {
        busy = true;
        if (trigger) {
            trigger.setAttribute('aria-busy', 'true');
            trigger.disabled = true;
        }
        return ui.ajax(cfg.action, { id: entry }).then(function (r) {
            ui.toast(r && r.message ? r.message : ui.text.saved, 'success');
            window.setTimeout(function () { window.location.reload(); }, 700);
        }, function (err) {
            var data = (err && err.data) || {};
            if (err && err.status === 409 && data.code === 'newer' && data.newer && data.newer.id) {
                return ui.confirm({
                    title: cfg.newerTitle,
                    text: String(cfg.newerText || '')
                        .replace('%1$s', function () { return String(data.newer.label || ''); })
                        .replace('%2$s', function () { return String(data.newer.when || ''); }),
                    button: cfg.newerButton,
                    danger: false
                }).then(function (yes) {
                    if (yes) {
                        return send(String(data.newer.id), null);
                    }
                });
            }
            ui.toast(ui.fmt(ui.text.failed, (err && err.message) || ''), 'error');
        }).then(function () {
            busy = false;
            if (trigger) {
                trigger.removeAttribute('aria-busy');
                trigger.disabled = false;
            }
        });
    }

    view.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-altos-undo]');
        if (!btn || busy) {
            return;
        }
        var entry = btn.getAttribute('data-altos-undo');
        if (!/^[0-9]+$/.test(entry || '')) {
            return;
        }
        ui.confirm({ title: cfg.confirmTitle, text: cfg.confirmText, button: cfg.confirmButton, danger: false }).then(function (yes) {
            if (yes) {
                send(entry, btn);
            }
        });
    });
}());
