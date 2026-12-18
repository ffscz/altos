/**
 * ALTOS view: Tools. Loader install / reinstall / remove, export and import of the rules, the Developer switches
 * (saved from the change bar), the rule cache, the emergency link copy, the change log filter and the two danger
 * zone resets. Loader and rule reset go through altosUI.page.save with the version of the view model
 * (409 when the state changed elsewhere); the measurement reset has nothing versioned and posts a confirm field
 * only. Export downloads the file the server builds; import reads the file in the browser, shows the preview of
 * the server and imports with the hash of that preview (409 when the plan changed since).
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'tools') {
        return;
    }
    var data = ui.page.data();
    var T = data.text || {};
    var A = data.actions || {};
    var view = document.querySelector('.altos-ui [data-altos-page="tools"]');
    if (!view) {
        return;
    }
    var busy = false;

    function run(button, task) {
        if (busy) {
            return;
        }
        busy = true;
        button.setAttribute('aria-busy', 'true');
        button.disabled = true;
        ui.toast(T.working || '...');
        task().then(function (r) {
            ui.toast((r && r.message) || ui.text.saved);
        }, function (err) {
            var msg = (err && err.message) || '';
            if (err && err.conflict && T.conflict) {
                msg += ' ' + T.conflict;
            }
            ui.toast(ui.fmt(ui.text.error, msg), 'error');
        }).then(function () {
            busy = false;
            if (button.isConnected) {
                button.removeAttribute('aria-busy');
                button.disabled = false;
            }
        });
    }

    function loader(button) {
        var op = button.getAttribute('data-altos-loader-op');
        var ask = op === 'remove'
            ? ui.confirm({ title: T.removeTitle, text: T.removeText, button: T.removeButton })
            : Promise.resolve(true);
        ask.then(function (ok) {
            if (!ok) {
                return;
            }
            run(button, function () {
                return ui.page.save(A.loader, { op: op }, ui.page.version('sapm_mu_consent')).then(function (r) {
                    var card = document.getElementById('altos-tools-loader');
                    if (card && r && typeof r.html === 'string' && r.html !== '') {
                        card.outerHTML = r.html;
                        var next = document.querySelector('#altos-tools-loader [data-altos-loader-op]');
                        if (next) {
                            next.focus();
                        }
                    }
                    return r;
                });
            });
        });
    }

    function resetRules(button) {
        ui.confirm({ title: T.rulesTitle, text: T.rulesText, button: T.rulesButton }).then(function (ok) {
            if (ok) {
                run(button, function () {
                    return ui.page.save(A.resetRules, { reset: 'rules' }, ui.page.version('altos_tools_rules')).then(function (r) {
                        // The change log card lists the reset entries (with Undo) after the reload.
                        if (r && r.reload) {
                            setTimeout(function () { window.location.reload(); }, 900);
                        }
                        return r;
                    });
                });
            }
        });
    }

    function resetData(button) {
        ui.confirm({ title: T.dataTitle, text: T.dataText, button: T.dataButton }).then(function (ok) {
            if (ok) {
                run(button, function () {
                    return ui.ajax(A.resetData, { confirm: 'data' }).then(function (r) {
                        var count = view.querySelector('[data-altos-samples]');
                        if (count && T.samples) {
                            count.title = ui.fmt(T.samples, 0);
                        }
                        return r;
                    });
                });
            }
        });
    }

    // ---- Export -----------------------------------------------------------------
    function download(name, text) {
        var blob = new Blob([text], { type: 'application/json' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.hidden = true;
        document.body.appendChild(a);
        a.click();
        setTimeout(function () {
            URL.revokeObjectURL(url);
            a.remove();
        }, 1000);
    }

    function exportRules(button) {
        var groups = Array.prototype.map.call(view.querySelectorAll('[data-altos-export-group]:checked'), function (box) {
            return box.value;
        });
        if (!groups.length) {
            ui.toast(T.noGroups, 'warning');
            return;
        }
        run(button, function () {
            return ui.ajax(A.export, { groups: groups }).then(function (r) {
                download(r.filename || 'altos-rules.json', r.json || '');
                return r;
            });
        });
    }

    function updateCounts(list) {
        (list || []).forEach(function (g) {
            var el = view.querySelector('[data-altos-export-count="' + g.id + '"]');
            if (el && g.id !== 'settings') {
                el.textContent = g.countText !== undefined ? String(g.countText) : String(g.count);
            }
        });
    }

    // ---- Import -----------------------------------------------------------------
    var file = { text: '', hash: '' };
    var preview = document.getElementById('altos-tools-preview');
    var drop = document.getElementById('altos-tools-drop');
    var input = document.getElementById('altos-tools-file');
    var skip = document.getElementById('altos-tools-skip-unknown');

    function chosenGroups() {
        if (!preview || !preview.querySelector('[data-altos-import-group]')) {
            return null;
        }
        return Array.prototype.map.call(preview.querySelectorAll('[data-altos-import-group]:checked'), function (box) {
            return box.value;
        });
    }

    function fields(groups) {
        var f = { file: file.text, unknown: skip && !skip.checked ? 'keep' : 'drop' };
        if (groups) {
            f.groups = groups;
        }
        return f;
    }

    function clearPreview() {
        file.hash = '';
        if (preview) {
            preview.innerHTML = '';
        }
    }

    function showPreview(groups, focus) {
        if (!file.text || busy) {
            return;
        }
        busy = true;
        ui.toast(T.reading || '...');
        ui.ajax(A.preview, fields(groups)).then(function (r) {
            file.hash = r.hash || '';
            if (preview) {
                preview.innerHTML = r.html || '';
                var head = document.getElementById('altos-tools-preview-h');
                if (focus && head) {
                    head.focus();
                }
            }
        }, function (err) {
            clearPreview();
            ui.toast(ui.fmt(ui.text.error, (err && err.message) || ''), 'error');
        }).then(function () {
            busy = false;
        });
    }

    function readFile(f) {
        if (!f) {
            return;
        }
        if (!/\.json$/i.test(f.name || '') && f.type !== 'application/json') {
            ui.toast(T.notJson, 'error');
            return;
        }
        if (data.maxBytes && f.size > data.maxBytes) {
            ui.toast(T.tooLarge, 'error');
            return;
        }
        var reader = new FileReader();
        reader.onload = function () {
            file.text = String(reader.result || '');
            showPreview(null, true);
        };
        reader.onerror = function () {
            ui.toast(T.notJson, 'error');
        };
        reader.readAsText(f);
    }

    function importRules(button) {
        var box = preview ? preview.querySelector('[data-altos-import-count]') : null;
        var count = box ? parseInt(box.getAttribute('data-altos-import-count'), 10) || 0 : 0;
        ui.confirm({ title: ui.fmt(T.importTitle, count), text: T.importText, button: T.importButton, danger: false }).then(function (ok) {
            if (!ok) {
                return;
            }
            var f = fields(chosenGroups());
            f.hash = file.hash;
            run(button, function () {
                return ui.ajax(A.import, f).then(function (r) {
                    clearPreview();
                    file.text = '';
                    if (input) {
                        input.value = '';
                    }
                    var backup = view.querySelector('[data-altos-backup]');
                    if (backup && typeof r.backupHtml === 'string') {
                        backup.outerHTML = r.backupHtml;
                    }
                    updateCounts(r.export);
                    return r;
                }, function (err) {
                    if (err && err.status === 409) {
                        setTimeout(function () {
                            showPreview(chosenGroups(), true);
                        }, 0);
                    }
                    throw err;
                });
            });
        });
    }

    function restore(button) {
        var box = view.querySelector('[data-altos-backup]');
        var time = box ? box.getAttribute('data-altos-backup') : '';
        var what = box ? box.getAttribute('data-altos-backup-what') || '' : '';
        var text = what && T.restoreWhat ? T.restoreText + ' ' + T.restoreWhat.replace('%s', what) : T.restoreText;
        ui.confirm({ title: T.restoreTitle, text: text, button: T.restoreButton }).then(function (ok) {
            if (!ok) {
                return;
            }
            run(button, function () {
                return ui.ajax(A.restore, { time: time }).then(function (r) {
                    if (box) {
                        box.hidden = true;
                        box.innerHTML = '';
                    }
                    updateCounts(r.export);
                    return r;
                });
            });
        });
    }

    if (input) {
        input.addEventListener('change', function () {
            readFile(input.files && input.files[0]);
        });
    }
    if (drop) {
        ['dragenter', 'dragover'].forEach(function (type) {
            drop.addEventListener(type, function (e) {
                e.preventDefault();
                drop.classList.add('is-over');
            });
        });
        ['dragleave', 'drop'].forEach(function (type) {
            drop.addEventListener(type, function () {
                drop.classList.remove('is-over');
            });
        });
        drop.addEventListener('drop', function (e) {
            e.preventDefault();
            var files = e.dataTransfer && e.dataTransfer.files;
            readFile(files && files[0]);
        });
    }
    if (skip) {
        skip.addEventListener('change', function () {
            showPreview(chosenGroups(), false);
        });
    }
    if (preview) {
        preview.addEventListener('change', function (e) {
            if (e.target && e.target.hasAttribute('data-altos-import-group')) {
                showPreview(chosenGroups(), false);
            }
        });
    }

    // ---- Developer switches: saved from the change bar, the toolbar and the quick panel follow on reload ----
    var FEATURES = { feature_quick_panel: 'quick_panel', feature_admin_bar_menu: 'admin_bar_menu', feature_ai_abilities: 'ai_abilities' };
    var reloadAfterSave = false;
    ui.page.onSave(function (changes) {
        var features = {};
        Object.keys(FEATURES).forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(changes, key)) {
                features[FEATURES[key]] = !!changes[key];
            }
        });
        if (!Object.keys(features).length || !A.features) {
            return Promise.resolve({});
        }
        return ui.page.save(A.features, features, ui.page.version('altos_ui_features')).then(function (r) {
            reloadAfterSave = true;
            return r;
        });
    });
    document.addEventListener('altos:saved', function () {
        if (reloadAfterSave) {
            window.location.reload();
        }
    });

    // ---- Change log filter: opens the Change log page with the chosen source ----
    var logFilter = view.querySelector('[data-altos-log-filter]');
    if (logFilter) {
        logFilter.addEventListener('change', function () {
            if (logFilter.value) {
                window.location.href = logFilter.value;
            }
        });
    }

    function copyLink(button) {
        var field = document.getElementById(button.getAttribute('data-altos-copy') || '');
        if (!field) {
            return;
        }
        var done = function () { ui.toast(T.copied || ''); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(field.value).then(done, function () {
                field.select();
            });
        } else {
            field.select();
        }
    }

    view.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('button') : null;
        if (!button || button.disabled) {
            return;
        }
        if (button.hasAttribute('data-altos-copy')) {
            copyLink(button);
        } else if (button.id === 'altos-tools-cache') {
            run(button, function () {
                return ui.ajax(A.cache, {});
            });
        } else if (button.hasAttribute('data-altos-loader-op')) {
            loader(button);
        } else if (button.id === 'altos-tools-reset-rules') {
            resetRules(button);
        } else if (button.id === 'altos-tools-reset-data') {
            resetData(button);
        } else if (button.id === 'altos-tools-export-btn') {
            exportRules(button);
        } else if (button.hasAttribute('data-altos-import-apply')) {
            importRules(button);
        } else if (button.hasAttribute('data-altos-import-cancel')) {
            clearPreview();
            file.text = '';
            if (input) {
                input.value = '';
                input.focus();
            }
        } else if (button.hasAttribute('data-altos-import-restore')) {
            restore(button);
        }
    });
}());
