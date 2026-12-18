/**
 * ALTOS view: Dependencies and safety. Actions: rebuild the dependency map (lock-protected build of
 * SAPM_Dependencies), run the read-only safety check, rebuild the admin menu snapshot (captured on the page
 * reload) and add or remove protected plugins (sapm_protected_plugins through the store, with its version).
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'dependencies') {
        return;
    }
    var data = ui.page.data() || {};
    var PROTECTED = 'sapm_protected_plugins';

    function busy(btn, on) {
        btn.disabled = on;
        if (on) {
            btn.setAttribute('aria-busy', 'true');
        } else {
            btn.removeAttribute('aria-busy');
        }
    }

    function fail(btn) {
        return function (err) {
            if (btn) {
                busy(btn, false);
            }
            ui.toast(err && err.message ? err.message : String(err), 'error');
        };
    }

    // Dependency map
    var holder = document.getElementById('altos-deps-map');
    if (holder && data.rebuildAction) {
        holder.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('[data-altos-deps-rebuild]') : null;
            if (!btn || btn.disabled) {
                return;
            }
            busy(btn, true);
            ui.ajax(data.rebuildAction, {}).then(function (r) {
                if (r && typeof r.html === 'string' && r.html) {
                    holder.innerHTML = r.html;
                    var next = holder.querySelector('[data-altos-deps-rebuild]');
                    if (next) {
                        next.focus();
                    }
                } else {
                    busy(btn, false);
                }
                ui.toast((r && r.message) || '');
            }, fail(btn));
        });
    }

    // Safety check: "Run safety check" sits in the top bar, the answer replaces the result strip.
    var check = document.getElementById('altos-deps-check');
    if (check && data.checkAction) {
        document.addEventListener('click', function (e) {
            var checkBtn = e.target.closest ? e.target.closest('[data-altos-deps-check]') : null;
            if (!checkBtn || checkBtn.disabled) {
                return;
            }
            busy(checkBtn, true);
            ui.ajax(data.checkAction, {}).then(function (r) {
                if (r && typeof r.html === 'string') {
                    check.innerHTML = r.html;
                }
                busy(checkBtn, false);
                ui.toast((r && r.message) || '');
            }, fail(checkBtn));
        });
    }

    // Menu snapshot: the menu exists only on a full page load, so the server marks the rebuild and the page reloads.
    var snapBtn = document.querySelector('[data-altos-deps-snapshot]');
    if (snapBtn && data.snapshotAction) {
        snapBtn.addEventListener('click', function () {
            if (snapBtn.disabled) {
                return;
            }
            busy(snapBtn, true);
            ui.ajax(data.snapshotAction, {}).then(function (r) {
                ui.toast((r && r.message) || '');
                if (r && r.reload) {
                    window.location.reload();
                } else {
                    busy(snapBtn, false);
                }
            }, fail(snapBtn));
        });
    }

    // Protected plugins: the card is replaced by the server markup after each change.
    function protectedCard() {
        var title = document.getElementById('altos-deps-protected');
        return title && title.closest ? title.closest('section') : null;
    }

    function saveProtected(changes, btn) {
        busy(btn, true);
        return ui.page.save(data.protectAction, changes, ui.page.version(PROTECTED)).then(function (r) {
            var card = protectedCard();
            if (card && r && typeof r.html === 'string' && r.html) {
                card.outerHTML = r.html;
                var next = document.querySelector('[data-altos-deps-protect-open]') || document.getElementById('altos-deps-protected');
                if (next) {
                    if (next.id === 'altos-deps-protected') {
                        next.setAttribute('tabindex', '-1');
                    }
                    next.focus();
                }
            } else {
                busy(btn, false);
            }
            ui.toast((r && r.message) || '');
        }, fail(btn));
    }

    if (data.protectAction) {
        document.addEventListener('click', function (e) {
            if (!e.target.closest) {
                return;
            }
            var open = e.target.closest('[data-altos-deps-protect-open]');
            if (open) {
                var panel = document.getElementById(open.getAttribute('aria-controls'));
                var expand = open.getAttribute('aria-expanded') !== 'true';
                open.setAttribute('aria-expanded', expand ? 'true' : 'false');
                if (panel) {
                    panel.hidden = !expand;
                    var select = expand ? document.getElementById('altos-deps-protect-select') : null;
                    if (select) {
                        select.focus();
                    }
                }
                return;
            }
            var add = e.target.closest('[data-altos-deps-protect]');
            if (add && !add.disabled) {
                var select = document.getElementById('altos-deps-protect-select');
                if (select && select.value) {
                    saveProtected({ add: select.value }, add);
                }
                return;
            }
            var remove = e.target.closest('[data-altos-deps-unprotect]');
            if (remove && !remove.disabled) {
                var file = remove.getAttribute('data-altos-deps-unprotect');
                ui.confirm({
                    title: remove.getAttribute('aria-label') || '',
                    text: (data.texts && data.texts.unprotect) || '',
                    button: remove.textContent
                }).then(function (ok) {
                    if (ok) {
                        saveProtected({ remove: file }, remove);
                    }
                });
            }
        });
    }
}());
