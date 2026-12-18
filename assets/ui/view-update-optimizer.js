/**
 * ALTOS view: Tools / Update Optimizer. Saves the changed settings through ALTOS_UI_Store (optimistic lock) from
 * the change bar and runs "Check for updates now". The blocked hosts list is one composite field: the switches of
 * the known updaters plus the "Other hosts to throttle" textarea.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'update-optimizer') {
        return;
    }
    var data = ui.page.data();
    var T = data.text || {};
    var OPTION = 'sapm_update_optimizer_config';

    function $(sel, ctx) { return (ctx || document).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
    function lines(el) {
        return el ? el.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean) : [];
    }
    function strategy() {
        var r = $('input[data-altos-key="strategy"]:checked');
        return r ? r.value : '';
    }

    // ---- Selected strategy card: border, inline select, metric label ------
    function syncStrategy() {
        var current = strategy();
        $$('[data-uo-card]').forEach(function (card) {
            card.classList.toggle('is-selected', card.getAttribute('data-uo-card') === current);
        });
        var note = $('#altos-uo-hosts-ttl');
        if (note) {
            note.hidden = current !== 'ttl_extension';
        }
        var name = $('[data-uo-strategy-name]');
        if (name && T.strategies && T.strategies[current]) {
            name.textContent = T.strategies[current];
        }
    }
    // A click anywhere on a strategy card selects it (the radio sits in the card's label).
    document.addEventListener('click', function (e) {
        var card = e.target.closest ? e.target.closest('[data-uo-card]') : null;
        if (!card || e.target.closest('label, select, a, button')) {
            return;
        }
        var radio = card.querySelector('input[type="radio"]');
        if (radio && !radio.checked && !radio.disabled) {
            radio.click();
        }
    });
    function syncTexts() {
        var ttl = $('#altos-uo-ttl');
        var interval = $('#altos-uo-interval');
        $$('[data-uo-ttl-text]').forEach(function (el) {
            el.textContent = ttl ? ttl.value : '';
        });
        $$('[data-uo-interval-text]').forEach(function (el) {
            el.textContent = interval && T.intervals ? (T.intervals[interval.value] || interval.value) : '';
        });
    }
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!el.matches) {
            return;
        }
        if (el.matches('input[data-altos-key="strategy"]')) {
            syncStrategy();
        } else if (el.matches('#altos-uo-ttl, #altos-uo-interval')) {
            syncTexts();
        } else if (el.matches('.altos-uo-host') && el.checked) {
            // A host on the always-allow list is never blocked, so blocking it takes it off that list.
            var endpoint = (el.getAttribute('data-uo-endpoint') || '').toLowerCase();
            var allow = $('#altos-uo-whitelist');
            if (allow && endpoint) {
                var kept = lines(allow).filter(function (p) { return endpoint.indexOf(p.toLowerCase()) === -1; });
                if (kept.length !== lines(allow).length) {
                    allow.value = kept.join('\n');
                }
            }
        }
        ui.refresh();
    });

    // ---- Blocked hosts: switches of known updaters + textarea -------------
    var blockText = $('#altos-uo-blacklist');
    function blocked() {
        var out = [];
        $$('.altos-uo-host').forEach(function (sw) {
            var ep = sw.getAttribute('data-uo-endpoint');
            if (sw.checked && ep && out.indexOf(ep) === -1) {
                out.push(ep);
            }
        });
        lines(blockText).forEach(function (l) {
            if (out.indexOf(l) === -1) {
                out.push(l);
            }
        });
        return out;
    }
    ui.field('plugin_updater_blacklist', {
        get: blocked,
        set: function (list) {
            list = Array.isArray(list) ? list : [];
            var known = [];
            $$('.altos-uo-host').forEach(function (sw) {
                var ep = sw.getAttribute('data-uo-endpoint');
                known.push(ep);
                sw.checked = list.indexOf(ep) !== -1;
            });
            if (blockText) {
                blockText.value = list.filter(function (l) { return known.indexOf(l) === -1; }).join('\n');
            }
        },
        rows: function () {
            return $$('.altos-uo-host').map(function (sw) { return sw.closest('.altos-uo-host-row'); })
                .concat([$('#altos-uo-blacklist-row')]).filter(Boolean);
        }
    });
    if (blockText) {
        blockText.addEventListener('input', function () { ui.refresh(); });
    }

    // ---- Status and update data ---------------------------------------------
    function setState(on) {
        var el = $('#altos-uo-state');
        if (el) {
            el.textContent = on ? T.on : T.off;
            el.setAttribute('data-on', on ? '1' : '0');
        }
    }
    function renderFreshness(f) {
        if (!f) {
            return;
        }
        var view = f.view || {};
        var bar = view.bar || {};
        var badge = $('#altos-uo-fresh-badge');
        if (badge && bar.tone) {
            badge.setAttribute('data-tone', bar.tone);
            var text = $('[data-uo-age-text]', badge);
            if (text) {
                text.textContent = bar.label || '';
            }
        }
        var meter = $('#altos-uo-meter');
        if (meter && Array.isArray(bar.segments)) {
            meter.setAttribute('data-tone', bar.tone || '');
            Array.prototype.forEach.call(meter.children, function (seg, i) {
                seg.style.flexGrow = String(bar.segments[i] || 0);
            });
        }
        var lim = $('#altos-uo-limit');
        if (lim && bar.limitText) {
            lim.textContent = bar.limitText;
        }
        var end = $('[data-uo-bar-end]');
        if (end && bar.endText) {
            end.textContent = bar.endText;
        }
        Object.keys(f.counts || {}).forEach(function (k) {
            var el = $('[data-uo-count="' + k + '"]');
            if (el) {
                var n = parseInt(f.counts[k], 10) || 0;
                el.textContent = String(n);
                if (k === 'core' || k === 'translations') {
                    el.parentElement.hidden = n === 0;
                }
            }
        });
        var last = $('#altos-uo-last');
        if (last) {
            last.textContent = view.last || '';
            last.title = view.title || '';
        }
    }

    // ---- Save from the change bar ----------------------------------------
    // Turn on (top bar, shown while the saved state is off): the main switch on, then the usual save.
    var turnOn = $('#altos-uo-turn-on');
    function setTurnOn(on) {
        if (turnOn) {
            turnOn.hidden = on;
            turnOn.disabled = on;
        }
    }
    ui.page.onSave(function (changes) {
        return ui.page.save(data.saveAction, changes, ui.page.version(OPTION)).then(function (r) {
            setState(!!(r && r.enabled));
            setTurnOn(!!(r && r.enabled));
            renderFreshness(r && r.freshness);
            return r;
        });
    });
    if (turnOn) {
        turnOn.addEventListener('click', function () {
            var sw = $('#altos-uo-enabled');
            if (!sw || turnOn.disabled) {
                return;
            }
            sw.checked = true;
            ui.refresh();
            turnOn.disabled = true;
            turnOn.setAttribute('aria-busy', 'true');
            ui.save().then(function () {
                turnOn.removeAttribute('aria-busy');
                if (turnOn.hidden) {
                    // the button is gone once the optimizer is on: focus goes to the switch that shows it
                    sw.focus();
                } else {
                    turnOn.disabled = false;
                }
            }, function () {
                turnOn.removeAttribute('aria-busy');
                turnOn.disabled = false;
            });
        });
    }

    // ---- Check for updates now --------------------------------------------
    var checkBtn = $('#altos-uo-check');
    if (checkBtn) {
        checkBtn.addEventListener('click', function () {
            if (checkBtn.disabled) {
                return;
            }
            checkBtn.disabled = true;
            checkBtn.setAttribute('aria-busy', 'true');
            ui.toast(T.checking);
            ui.ajax(data.checkAction, {}).then(function (r) {
                renderFreshness(r.freshness);
                ui.toast(r.message || '');
            }, function (err) {
                ui.toast(ui.fmt(ui.text.error, err && err.message), 'error');
            }).then(function () {
                checkBtn.disabled = false;
                checkBtn.removeAttribute('aria-busy');
            });
        });
    }

    document.addEventListener('altos:discarded', function () {
        syncStrategy();
        syncTexts();
    });
    syncStrategy();
    syncTexts();
}());
