/**
 * ALTOS Simple mode (F5): script of the Simple Overview (screen 20) and the Simple Admin screens (screen 21).
 * Overview: the three switches save at once through the actions of their own pages (Settings, Frontend, Update
 * Optimizer, all ALTOS_UI_Store with the version lock), Apply all through the Suggestions action, Download settings
 * through the export of Tools. Admin screens: the footer of the plugin card (Discard, Save changes) sends
 * {screen, plugins: {file: on}} to altos_admin_screens_simple_save. Data only from window.altosUIPage.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page) {
        return;
    }
    var root = document.querySelector('[data-altos-simple]');
    if (!root) {
        return;
    }
    var data = ui.page.data() || {};
    var simple = data.simple || {};
    var kind = root.getAttribute('data-altos-simple');
    var T = simple.text || {};

    function errText(err) {
        return err && err.message ? err.message : String(err);
    }
    function showState(sw) {
        var el = sw && sw.id ? root.querySelector('[data-altos-state-of="' + sw.id + '"]') : null;
        if (el) {
            el.textContent = sw.checked ? (T.on || 'On') : (T.off || 'Off');
            el.setAttribute('data-tone', sw.checked ? 'ok' : (kind === 'overview' ? 'warn' : 'off'));
        }
        var row = sw.closest('[data-altos-row]');
        var cost = row ? row.querySelector('[data-altos-saves]') : null;
        if (cost) {
            cost.textContent = cost.getAttribute(sw.checked ? 'data-altos-adds' : 'data-altos-saves');
        }
        var note = row ? row.querySelector('[data-altos-note-on]') : null;
        if (note) {
            note.textContent = note.getAttribute(sw.checked ? 'data-altos-note-on' : 'data-altos-note-off');
        }
    }

    // ---- Overview ------------------------------------------------------------------------------
    if (kind === 'overview') {
        var actions = simple.actions || {};
        var SAVE = {
            admin: function (on) { return ui.page.save(actions.admin, { value: on }, ui.page.version('sapm_admin_filtering')); },
            website: function (on) { return ui.page.save(actions.website, { enabled: on }, ui.page.version('sapm_frontend_settings')); },
            updates: function (on) { return ui.page.save(actions.updates, { enabled: on }, ui.page.version('sapm_update_optimizer_config')); }
        };
        var saveFeature = function (sw) {
            var feature = sw.getAttribute('data-altos-feature');
            var on = sw.checked;
            sw.disabled = true;
            SAVE[feature](on).then(function (r) {
                sw.disabled = false;
                showState(sw);
                ui.toast((r && r.message) || ui.text.saved);
            }, function (err) {
                sw.disabled = false;
                sw.checked = !on;
                showState(sw);
                ui.toast(errText(err), 'error');
            });
        };
        root.addEventListener('change', function (e) {
            var sw = e.target;
            if (!sw.matches || !sw.matches('[data-altos-feature]') || !SAVE[sw.getAttribute('data-altos-feature')]) {
                return;
            }
            showState(sw);
            if (!sw.checked && sw.hasAttribute('data-altos-confirm-title')) {
                ui.confirm({
                    title: sw.getAttribute('data-altos-confirm-title'),
                    text: sw.getAttribute('data-altos-confirm-text'),
                    button: sw.getAttribute('data-altos-confirm-button')
                }).then(function (yes) {
                    if (yes) {
                        saveFeature(sw);
                    } else {
                        sw.checked = true;
                        showState(sw);
                    }
                }, function () {
                    sw.checked = true;
                    showState(sw);
                });
                return;
            }
            saveFeature(sw);
        });

        var apply = document.getElementById('altos-sm-apply');
        if (apply && actions.apply) {
            apply.addEventListener('click', function () {
                var ids;
                try {
                    ids = JSON.parse(apply.getAttribute('data-altos-ids') || '[]');
                } catch (err) {
                    ids = [];
                }
                if (!ids.length) {
                    return;
                }
                apply.disabled = true;
                ui.page.save(actions.apply, { apply: ids }, ui.page.version('rules')).then(function (r) {
                    ui.toast((r && r.message) || ui.text.saved);
                    window.setTimeout(function () { window.location.reload(); }, 800);
                }, function (err) {
                    apply.disabled = false;
                    ui.toast(errText(err), 'error');
                });
            });
        }

        var download = document.getElementById('altos-sm-download');
        if (download && actions.export) {
            download.addEventListener('click', function () {
                download.disabled = true;
                ui.ajax(actions.export, { groups: simple.exportGroups || [] }).then(function (r) {
                    download.disabled = false;
                    var blob = new Blob([(r && r.json) || ''], { type: 'application/json' });
                    var a = document.createElement('a');
                    a.href = URL.createObjectURL(blob);
                    a.download = (r && r.filename) || 'altos-rules.json';
                    document.body.appendChild(a);
                    a.click();
                    window.setTimeout(function () {
                        URL.revokeObjectURL(a.href);
                        a.remove();
                    }, 1000);
                    ui.toast((r && r.message) || ui.text.saved);
                }, function (err) {
                    download.disabled = false;
                    ui.toast(errText(err), 'error');
                });
            });
        }
        return;
    }

    // ---- Admin screens -------------------------------------------------------------------------
    if (kind !== 'admin-screens') {
        return;
    }
    root.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('.altos-sm-switch')) {
            showState(e.target);
        }
    });
    document.addEventListener('altos:discarded', function () {
        root.querySelectorAll('.altos-sm-switch').forEach(showState);
    });

    var select = document.getElementById('altos-sm-screen');
    if (select) {
        select.addEventListener('change', function () {
            if (select.value) {
                window.location.assign(select.value);
            }
        });
    }

    var find = document.getElementById('altos-sm-find');
    var none = document.getElementById('altos-sm-none');
    if (find) {
        find.addEventListener('input', function () {
            var q = find.value.trim().toLowerCase();
            var shown = 0;
            root.querySelectorAll('[data-altos-find]').forEach(function (row) {
                var hit = q === '' || row.getAttribute('data-altos-find').indexOf(q) !== -1;
                row.hidden = !hit;
                shown += hit ? 1 : 0;
            });
            if (none) {
                none.hidden = shown > 0;
            }
        });
    }

    root.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-altos-tip]') : null;
        if (!btn) {
            return;
        }
        var want = 'load:' + btn.getAttribute('data-altos-tip');
        var sw = null;
        root.querySelectorAll('[data-altos-key]').forEach(function (el) {
            if (el.getAttribute('data-altos-key') === want) {
                sw = el;
            }
        });
        if (sw && sw.checked) {
            sw.checked = false;
            showState(sw);
            ui.refresh();
            sw.focus();
        }
        var tip = btn.closest('.altos-sm-tip');
        if (tip) {
            tip.hidden = true;
        }
    });

    // Footer of the plugin card: shown while there are unsaved switches, like the change bar of the kit.
    var bar = document.getElementById('altos-sm-bar');
    var barText = document.getElementById('altos-sm-bar-text');
    document.addEventListener('altos:dirty', function (e) {
        var n = (e.detail && e.detail.count) || 0;
        if (bar) {
            bar.hidden = n === 0;
        }
        if (barText) {
            barText.textContent = n === 0 ? '' : (n === 1 ? (T.dirtyOne || '') : ui.fmt(T.dirtyMany || '%d', n));
        }
    });
    var saveBtn = document.getElementById('altos-sm-save');
    var discardBtn = document.getElementById('altos-sm-discard');
    if (saveBtn) {
        saveBtn.addEventListener('click', function () {
            saveBtn.disabled = true;
            ui.save().then(function () { saveBtn.disabled = false; }, function () { saveBtn.disabled = false; });
        });
    }
    if (discardBtn) {
        discardBtn.addEventListener('click', function () { ui.discard(); });
    }

    var reloadAfterSave = false;
    ui.page.onSave(function (changes) {
        var plugins = {};
        var n = 0;
        Object.keys(changes).forEach(function (key) {
            if (key.indexOf('load:') === 0) {
                plugins[key.slice(5)] = !!changes[key];
                n++;
            }
        });
        if (!n) {
            return Promise.resolve({});
        }
        return ui.page.save(simple.saveAction, { screen: simple.key, plugins: plugins }, ui.page.version(data.option)).then(function (r) {
            reloadAfterSave = !!(r && r.changed);
            return r;
        });
    });
    // Counts, notes and add-ons turned off with a plugin are computed on the server: show them fresh.
    document.addEventListener('altos:saved', function () {
        if (reloadAfterSave) {
            reloadAfterSave = false;
            window.setTimeout(function () { window.location.reload(); }, 900);
        }
    });
    ui.refresh();
}());
