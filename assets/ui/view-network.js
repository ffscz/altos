/**
 * ALTOS Network Admin page. Sites: install, reinstall or remove the MU loader of the network (the AJAX action of
 * Tools on the main site, with the version of the consent), Refresh of the cached sites table.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'network') {
        return;
    }
    var data = ui.page.data();
    var T = data.text || {};
    var A = data.actions || {};
    var view = document.querySelector('.altos-ui [data-altos-page="network"]');
    if (!view) {
        return;
    }
    var busy = false;

    function run(button, task) {
        if (busy) {
            return Promise.resolve();
        }
        busy = true;
        button.setAttribute('aria-busy', 'true');
        button.disabled = true;
        ui.toast(T.working || '...');
        return task().then(function (r) {
            ui.toast((r && r.message) || ui.text.saved);
            return r;
        }, function (err) {
            var msg = (err && err.message) || '';
            if (err && err.conflict && T.conflict) {
                msg += ' ' + T.conflict;
            }
            ui.toast(ui.fmt(ui.text.error, msg), 'error');
        }).then(function (r) {
            busy = false;
            if (button.isConnected) {
                button.removeAttribute('aria-busy');
                button.disabled = false;
            }
            return r;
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

    function refresh(button) {
        run(button, function () {
            return ui.ajax(A.refresh, {}).then(function (r) {
                window.location.reload();
                return r;
            });
        });
    }

    // Network rules: the change bar sends the changed rule:<plugin> groups of the shown target as operations of
    // ALTOS_UI_Store ([target, plugin] => state, Default deletes the entry) and the changed lock:<plugin> switches
    // as lock operations ([target, plugin] => true, or delete), with the versions of both options in one request.
    var R = data.rules;
    if (R && R.key) {
        var versions = ui.page.info.versions || {};
        ui.page.onSave(function (diff) {
            var ops = [];
            var locks = [];
            Object.keys(diff).forEach(function (k) {
                var path;
                if (k.indexOf('rule:') === 0) {
                    path = [R.key, k.slice(5)];
                    ops.push(diff[k] === 'default' ? { path: path, delete: true } : { path: path, value: diff[k] });
                } else if (k.indexOf('lock:') === 0) {
                    path = [R.key, k.slice(5)];
                    locks.push(diff[k] ? { path: path, value: true } : { path: path, delete: true });
                }
            });
            if (!ops.length && !locks.length) {
                return Promise.resolve({});
            }
            return ui.ajax(A.save, {
                changes: ops,
                version: versions.altos_network_rules || '',
                locks: locks,
                locks_version: versions.altos_network_enforced || ''
            }).then(function (r) {
                if (r && r.version) {
                    versions.altos_network_rules = r.version;
                }
                if (r && r.locksVersion) {
                    versions.altos_network_enforced = r.locksVersion;
                }
                // A lock whose rule became Default was dropped by the server: the switch is already off.
                return r;
            }, function (err) {
                if (err && err.status === 409) {
                    err.conflict = true;
                    if (T.conflict) {
                        err.message = ((err && err.message) || '') + ' ' + T.conflict;
                    }
                }
                throw err;
            });
        });
        var sources = function () {
            view.querySelectorAll('[data-altos-nw-plugin]').forEach(function (row) {
                var state = ui.rule(row.getAttribute('data-altos-nw-plugin'));
                var own = row.querySelector('[data-altos-nw-src="own"]');
                var def = row.querySelector('[data-altos-nw-src="default"]');
                if (own && def) {
                    own.hidden = state === 'default';
                    def.hidden = state !== 'default';
                }
                // A lock needs a rule: Default turns the switch off and disables it.
                var lock = row.querySelector('.altos-nw-lock');
                var box = lock && lock.querySelector('input[type="checkbox"]');
                if (box) {
                    var none = state === 'default';
                    if (none) {
                        box.checked = false;
                    }
                    box.disabled = none;
                    lock.title = lock.getAttribute(none ? 'data-altos-title-off' : 'data-altos-title-on') || '';
                }
            });
            ui.refresh();
        };
        document.addEventListener('altos:segment', sources);
        document.addEventListener('altos:discarded', sources);
        var scope = document.getElementById('altos-nw-scope');
        if (scope) {
            scope.addEventListener('change', function () {
                var url = new URL(scope.getAttribute('data-altos-scope-url'), window.location.href);
                url.searchParams.set('scope', scope.value);
                var ask = Object.keys(ui.changes()).length
                    ? ui.confirm({ title: T.leave, button: T.leaveButton })
                    : Promise.resolve(true);
                ask.then(function (ok) {
                    if (!ok) {
                        scope.value = R.key;
                        return;
                    }
                    ui.discard();
                    window.location.href = url.toString();
                });
            });
        }
    }

    // Export downloads the file the server builds; import reads the file in the browser, asks with the counts of
    // the server preview and imports with the version of the stored network rules (409 when they changed since).
    function download(name, text) {
        var url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.hidden = true;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }

    function exportRules(button) {
        run(button, function () {
            return ui.ajax(A.export, {}).then(function (r) {
                download(r.filename || 'altos-network-rules.json', r.json || '');
                return r;
            });
        });
    }

    function importText(p) {
        var lines = [String(T.importText || '').replace('%1$s', p.count).replace('%2$s', p.current)];
        if (p.locks) {
            lines.push(ui.fmt(T.importLocks, p.locks));
        }
        if (p.currentLocks) {
            lines.push(ui.fmt(T.importLocksNow, p.currentLocks));
        }
        if (p.unknown && p.unknown.length) {
            lines.push(ui.fmt(T.importUnknown, p.unknown.join(', ')));
        }
        if (p.skipped) {
            lines.push(ui.fmt(T.importSkipped, p.skipped));
        }
        (p.warnings || []).forEach(function (w) { lines.push(w); });
        return lines.join(' ');
    }

    function importFile(input) {
        var f = input.files && input.files[0];
        input.value = '';
        if (!f) {
            return;
        }
        if (Object.keys(ui.changes()).length) {
            ui.toast(T.unsavedFirst, 'error');
            return;
        }
        var reader = new FileReader();
        reader.onload = function () {
            var text = String(reader.result || '');
            var label = document.getElementById('altos-nw-drop');
            ui.ajax(A.import, { file: text }).then(function (p) {
                if (!p || !p.count) {
                    throw new Error(T.importEmpty);
                }
                return ui.confirm({ title: T.importTitle, text: importText(p), button: T.importButton }).then(function (ok) {
                    if (!ok) {
                        return;
                    }
                    return run(label, function () {
                        return ui.ajax(A.import, { file: text, version: p.version }).then(function (r) {
                            setTimeout(function () { window.location.reload(); }, 800);
                            return r;
                        });
                    });
                });
            }).catch(function (err) {
                ui.toast(ui.fmt(ui.text.error, (err && err.message) || ''), 'error');
            });
        };
        reader.readAsText(f);
    }

    var fileInput = document.getElementById('altos-nw-import-file');
    if (fileInput) {
        fileInput.addEventListener('change', function () { importFile(fileInput); });
    }

    view.addEventListener('click', function (e) {
        var button = e.target.closest('button');
        if (!button || button.disabled) {
            return;
        }
        if (button.hasAttribute('data-altos-loader-op')) {
            loader(button);
        } else if (button.id === 'altos-nw-refresh') {
            refresh(button);
        } else if (button.id === 'altos-nw-export') {
            exportRules(button);
        }
    });
}());
