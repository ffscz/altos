/**
 * ALTOS view: Suggestions. Filters (status, confidence), Why panels, selection, Apply / Apply selected /
 * Apply high-confidence through altos_suggestions_apply (ALTOS_UI_Store, combined version "rules", 409 on conflict)
 * the automatic mode switch through altos_suggestions_mode (sapm_mode) and Dismiss / Restore through
 * altos_suggestions_dismiss (altos_dismissed_suggestions, 409 on conflict). Start a new sample deletes the sampled
 * requests through altos_suggestions_new_sample after a confirmation. Apply to whole group sends {group: id} to the
 * apply action after a confirmation that lists the screens the group rule reaches.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'suggestions') {
        return;
    }
    var data = ui.page.data();
    var view = document.querySelector('.altos-view[data-altos-page="suggestions"]');
    if (!view) {
        return;
    }
    var T = data.text || {};

    // Numbers in the locale of the admin page, like number_format_i18n() on the server.
    function num(value, decimals) {
        try {
            return new Intl.NumberFormat(document.documentElement.lang || undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value);
        } catch (e) {
            return value.toFixed(decimals);
        }
    }
    function $$(sel, scope) {
        return Array.prototype.slice.call((scope || view).querySelectorAll(sel));
    }
    function rows() {
        return $$('.altos-sugg');
    }
    function pressed(name) {
        var b = view.querySelector('[data-sugg-filter="' + name + '"] > [aria-pressed="true"]');
        return b ? b.getAttribute('data-altos-value') : '';
    }
    function isOpenGroup(status) {
        return status === 'open' || status === 'kept' || status === 'locked';
    }

    // ---- Filters -------------------------------------------------------------
    function applyFilters() {
        var status = pressed('status') || 'open';
        var level = pressed('level') || 'all';
        var shown = 0;
        rows().forEach(function (row) {
            var st = row.getAttribute('data-status');
            var okStatus = status === 'open' ? isOpenGroup(st) : st === status;
            var okLevel = level === 'all' || row.getAttribute('data-level') === level;
            row.hidden = !(okStatus && okLevel);
            if (!row.hidden) {
                shown++;
            }
        });
        var none = document.getElementById('altos-sugg-none');
        if (none) {
            none.hidden = shown > 0;
        }
    }
    // Status tabs and confidence chips: one pressed button per group.
    view.addEventListener('click', function (e) {
        var b = e.target.closest('[data-sugg-filter] > button[data-altos-value]');
        if (!b) {
            return;
        }
        $$('button[data-altos-value]', b.parentElement).forEach(function (x) {
            x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
        });
        applyFilters();
    });

    // ---- Counts, selection ---------------------------------------------------
    function selectedIds() {
        return $$('[data-sugg-select]:checked:not(:disabled)').map(function (box) {
            return box.closest('.altos-sugg').getAttribute('data-sugg-id');
        });
    }
    function highIds() {
        return rows().filter(function (row) {
            return row.getAttribute('data-status') === 'open' && row.getAttribute('data-level') === 'high';
        }).map(function (row) { return row.getAttribute('data-sugg-id'); });
    }
    function updateCounts() {
        var open = 0;
        var applied = 0;
        var dismissed = 0;
        var savings = 0;
        var byType = {};
        rows().forEach(function (row) {
            var st = row.getAttribute('data-status');
            if (st === 'applied') {
                applied++;
            } else if (st === 'dismissed') {
                dismissed++;
            } else {
                open++;
                if (st === 'open') {
                    var ms = parseFloat(row.getAttribute('data-savings')) || 0;
                    var kind = row.getAttribute('data-savings-type') || 'admin';
                    if (kind === 'admin') {
                        savings += ms;
                    } else {
                        byType[kind] = (byType[kind] || 0) + ms;
                    }
                }
            }
        });
        var anyType = false;
        $$('[data-sugg-type]').forEach(function (el) {
            var v = byType[el.getAttribute('data-sugg-type')] || 0;
            var out = el.querySelector('[data-sugg-type-ms]');
            var shown = Math.round(v * 10) > 0;
            if (out) {
                out.textContent = '−' + ui.fmt(T.ms, num(v, 1));
            }
            el.hidden = !shown;
            anyType = anyType || shown;
        });
        var typesBox = view.querySelector('[data-sugg-types]');
        if (typesBox) {
            typesBox.hidden = !anyType;
        }
        var counts = { open: open, applied: applied, dismissed: dismissed };
        $$('[data-sugg-count]').forEach(function (el) {
            el.textContent = String(counts[el.getAttribute('data-sugg-count')] || 0);
        });
        var sav = view.querySelector('[data-sugg-savings]');
        if (sav) {
            sav.textContent = '\u2212' + ui.fmt(T.ms, num(savings, 1));
        }
        $$('[data-sugg-tab-count]').forEach(function (el) {
            el.textContent = String(counts[el.getAttribute('data-sugg-tab-count')] || 0);
        });
        var high = highIds().length;
        var highBtn = document.querySelector('[data-sugg-apply-high]');
        if (highBtn) {
            // the label is the text after the icon of the top bar button
            var label = highBtn.lastChild;
            if (label && label.nodeType === 3) {
                label.nodeValue = ui.fmt(T.high, high);
            }
            // Nothing to apply: the button is hidden instead of showing "Apply 0".
            highBtn.disabled = high === 0;
            highBtn.hidden = high === 0;
        }
        updateSelection();
    }
    function updateSelection() {
        var n = selectedIds().length;
        var btn = view.querySelector('[data-sugg-apply-selected]');
        var count = view.querySelector('[data-sugg-selected-count]');
        if (btn) {
            btn.disabled = n === 0;
        }
        if (count) {
            count.textContent = n ? '(' + n + ')' : '';
        }
    }
    view.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('[data-sugg-select]')) {
            updateSelection();
        }
    });

    // ---- Why panels ------------------------------------------------------------
    view.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-sugg-why]');
        if (!btn) {
            return;
        }
        var panel = document.getElementById(btn.getAttribute('aria-controls'));
        var open = btn.getAttribute('aria-expanded') !== 'true';
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (panel) {
            panel.hidden = !open;
        }
        var item = btn.closest('.altos-sugg');
        if (item) {
            item.toggleAttribute('data-open', open);
        }
    });

    // ---- Apply -----------------------------------------------------------------
    function setStatus(row, status) {
        row.setAttribute('data-status', status);
        var open = status === 'open';
        var box = row.querySelector('[data-sugg-select]');
        if (box) {
            box.disabled = !open;
            if (!open) {
                box.checked = false;
            }
        }
        var apply = row.querySelector('[data-sugg-apply]');
        if (apply) {
            apply.hidden = !open;
        }
        var done = row.querySelector('[data-sugg-done]');
        if (done) {
            done.hidden = status !== 'applied';
        }
        var dismiss = row.querySelector('[data-sugg-dismiss]');
        if (dismiss) {
            dismiss.hidden = !isOpenGroup(status);
        }
        var restore = row.querySelector('[data-sugg-restore]');
        if (restore) {
            restore.hidden = status !== 'dismissed';
        }
    }
    // Apply to whole group button of a row: enabled only when the server says the plan is ready.
    function syncGroups(groups) {
        rows().forEach(function (row) {
            var plan = groups[row.getAttribute('data-sugg-id')];
            var btn = row.querySelector('[data-sugg-group]');
            if (!btn || !plan) {
                return;
            }
            btn.disabled = plan.state !== 'ready';
            if (btn.disabled) {
                btn.title = plan.reason || '';
            } else {
                btn.removeAttribute('title');
            }
            btn.setAttribute('data-sugg-group-title', plan.title || '');
            btn.setAttribute('data-sugg-group-text', plan.text || '');
        });
    }
    function refreshRows(r) {
        var status = (r && r.status) || {};
        rows().forEach(function (row) {
            var id = row.getAttribute('data-sugg-id');
            if (Object.prototype.hasOwnProperty.call(status, id)) {
                setStatus(row, status[id]);
            }
        });
        syncGroups((r && r.groups) || {});
        updateCounts();
        applyFilters();
    }
    var busy = false;
    // changes: {apply: [ids]} or {group: id} (one suggestion for its whole screen group)
    function apply(changes, trigger) {
        if (busy || (changes.apply && !changes.apply.length)) {
            return Promise.resolve();
        }
        busy = true;
        if (trigger) {
            trigger.setAttribute('aria-busy', 'true');
        }
        return ui.page.save(data.applyAction, changes, ui.page.version('rules')).then(function (r) {
            refreshRows(r);
            ui.toast(r && r.message ? r.message : ui.text.saved, 'success');
            ((r && r.skipped) || []).slice(0, 3).forEach(function (s) {
                if (s && s.reason) {
                    ui.toast(ui.fmt(T.skipped, s.reason), 'warning');
                }
            });
        }, function (err) {
            if (err && err.conflict) {
                return ui.confirm({ title: T.conflict, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        window.location.reload();
                    }
                });
            }
            ui.toast(ui.fmt(ui.text.failed, (err && err.message) || ''), 'error');
        }).then(function () {
            busy = false;
            if (trigger) {
                trigger.removeAttribute('aria-busy');
            }
        });
    }
    function applyMany(ids, trigger) {
        if (!ids.length) {
            return;
        }
        if (ids.length === 1) {
            apply({ apply: ids }, trigger);
            return;
        }
        ui.confirm({ title: ui.fmt(T.confirmTitle, ids.length), text: T.confirmText, button: T.confirmButton, danger: false }).then(function (yes) {
            if (yes) {
                apply({ apply: ids }, trigger);
            }
        });
    }
    // Apply to whole group: the confirmation lists the screens the rule reaches and the ones that keep their rule.
    function applyGroup(btn) {
        if (busy || btn.disabled) {
            return;
        }
        var id = btn.closest('.altos-sugg').getAttribute('data-sugg-id');
        ui.confirm({ title: btn.getAttribute('data-sugg-group-title'), text: btn.getAttribute('data-sugg-group-text'), button: T.groupButton, danger: false }).then(function (yes) {
            if (yes) {
                apply({ group: id }, btn);
            }
        });
    }
    // ---- Dismiss and restore ----------------------------------------------------
    function dismiss(what, row, trigger) {
        if (busy || !data.dismissAction) {
            return;
        }
        busy = true;
        trigger.setAttribute('aria-busy', 'true');
        var changes = {};
        changes[what] = [row.getAttribute('data-sugg-id')];
        ui.page.save(data.dismissAction, changes, ui.page.version('altos_dismissed_suggestions')).then(function (r) {
            refreshRows(r);
            ui.toast(r && r.message ? r.message : ui.text.saved, 'success');
        }, function (err) {
            if (err && err.conflict) {
                return ui.confirm({ title: T.conflict, button: T.reload, danger: false }).then(function (yes) {
                    if (yes) {
                        window.location.reload();
                    }
                });
            }
            ui.toast(ui.fmt(ui.text.failed, (err && err.message) || ''), 'error');
        }).then(function () {
            busy = false;
            trigger.removeAttribute('aria-busy');
        });
    }

    // ---- Start a new sample: deletes the sampled requests, then reloads --------
    function newSample(btn) {
        if (busy || !data.sampleAction) {
            return;
        }
        ui.confirm({ title: T.sampleTitle, text: T.sampleText, button: T.sampleButton, danger: true }).then(function (yes) {
            if (!yes) {
                return;
            }
            busy = true;
            btn.setAttribute('aria-busy', 'true');
            ui.ajax(data.sampleAction, { confirm: 'sample' }).then(function (r) {
                ui.toast(r && r.message ? r.message : ui.text.saved, 'success');
                window.location.reload();
            }, function (err) {
                ui.toast(ui.fmt(ui.text.failed, (err && err.message) || ''), 'error');
            }).then(function () {
                busy = false;
                btn.removeAttribute('aria-busy');
            });
        });
    }

    view.addEventListener('click', function (e) {
        var sample = e.target.closest('[data-sugg-new-sample]');
        if (sample) {
            newSample(sample);
            return;
        }
        var dis = e.target.closest('[data-sugg-dismiss]');
        if (dis) {
            dismiss('dismiss', dis.closest('.altos-sugg'), dis);
            return;
        }
        var res = e.target.closest('[data-sugg-restore]');
        if (res) {
            dismiss('restore', res.closest('.altos-sugg'), res);
            return;
        }
        var one = e.target.closest('[data-sugg-apply]');
        if (one) {
            apply({ apply: [one.closest('.altos-sugg').getAttribute('data-sugg-id')] }, one);
            return;
        }
        var grp = e.target.closest('[data-sugg-group]');
        if (grp) {
            applyGroup(grp);
            return;
        }
        var sel = e.target.closest('[data-sugg-apply-selected]');
        if (sel) {
            applyMany(selectedIds(), sel);
            return;
        }
    });
    // Apply N high-confidence sits in the top bar, outside the view: listen on the document.
    document.addEventListener('click', function (e) {
        var high = e.target.closest ? e.target.closest('[data-sugg-apply-high]') : null;
        if (high) {
            applyMany(highIds(), high);
        }
    });

    // ---- Automatic mode (saved at once, not through the change bar) ----------
    var auto = document.getElementById('altos-sugg-auto');
    if (auto) {
        auto.addEventListener('change', function () {
            var want = auto.checked ? 'auto' : 'manual';
            auto.disabled = true;
            ui.page.save(data.modeAction, { value: want }, ui.page.version('sapm_mode')).then(function (r) {
                ui.toast(r && r.message ? r.message : ui.text.saved, 'success');
            }, function (err) {
                auto.checked = !auto.checked;
                if (err && err.conflict) {
                    ui.confirm({ title: T.conflict, button: T.reload, danger: false }).then(function (yes) {
                        if (yes) {
                            window.location.reload();
                        }
                    });
                    return;
                }
                ui.toast(ui.fmt(ui.text.failed, (err && err.message) || ''), 'error');
            }).then(function () {
                auto.disabled = false;
            });
        });
    }

    // ---- Export for production (applied suggestions or all rules, file built by the server) ----
    // A menu of the top bar: altos-ui.js opens and closes it and gives focus back to the button.
    var exportBtn = document.getElementById('altos-sugg-export');
    var exportMenu = document.getElementById('altos-sugg-export-menu');
    function download(name, text) {
        var url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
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
    if (exportBtn && exportMenu) {
        exportMenu.addEventListener('click', function (e) {
            var item = e.target.closest('[data-sugg-export]');
            if (!item || item.disabled || exportBtn.disabled) {
                return;
            }
            exportBtn.disabled = true;
            ui.ajax(data.exportAction, { scope: item.getAttribute('data-sugg-export') }).then(function (r) {
                download(r.filename || 'altos-rules.json', r.json || '');
                ui.toast(r.message || T.exported || ui.text.saved, 'success');
            }, function (err) {
                ui.toast(ui.fmt(ui.text.error, (err && err.message) || ''), 'error');
            }).then(function () {
                exportBtn.disabled = false;
                // disabling the button dropped its focus: give it back unless focus moved on meanwhile
                if (!document.activeElement || document.activeElement === document.body) {
                    exportBtn.focus();
                }
            });
        });
    }

    applyFilters();
    updateCounts();
    // "Preview with this rule" (assets/ui/altos-preview.js): the one rule of the clicked suggestion.
    document.addEventListener('altos:preview-changes', function (e) {
        var op = e.detail && e.detail.button ? e.detail.button.getAttribute('data-sugg-preview-op') : null;
        if (!op) {
            return;
        }
        try {
            e.detail.changes = [JSON.parse(op)];
        } catch (err) {
            e.detail.changes = [];
        }
    });
}());
