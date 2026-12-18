/**
 * ALTOS view: Settings. Saves the admin filtering switch and the logic fix switches through ALTOS_UI_Store
 * (optimistic lock) and the interface mode through altos_ui_mode, all from the change bar. Reference script of the page kit.
 */
(function () {
    'use strict';

    var ui = window.altosUI;
    if (!ui || !ui.page || ui.page.info.id !== 'settings') {
        return;
    }
    var data = ui.page.data();
    var FIXES = { fix_admin: 'admin', fix_frontend: 'frontend' };
    var reloadAfterSave = false;

    ui.page.onSave(function (changes) {
        var fixes = {};
        Object.keys(FIXES).forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(changes, key)) {
                fixes[FIXES[key]] = !!changes[key];
            }
        });
        var result = {};
        var steps = Promise.resolve();
        if (Object.keys(fixes).length) {
            steps = steps.then(function () {
                return ui.page.save(data.saveAction, fixes, ui.page.version('sapm_logic_fixes')).then(function (r) {
                    result = r;
                });
            });
        }
        if (Object.prototype.hasOwnProperty.call(changes, 'admin_filtering') && data.filteringAction) {
            steps = steps.then(function () {
                return ui.page.save(data.filteringAction, { value: !!changes.admin_filtering }, ui.page.version('sapm_admin_filtering')).then(function (r) {
                    result = r;
                });
            });
        }
        if (Object.prototype.hasOwnProperty.call(changes, 'ui_mode')) {
            steps = steps.then(function () {
                return ui.ajax(ui.config.modeAction || 'altos_ui_mode', { mode: changes.ui_mode }).then(function () {
                    reloadAfterSave = true;
                });
            });
        }
        return steps.then(function () { return result; });
    });

    // A new interface mode changes the navigation and every view, so the page reloads once the bar is clean.
    document.addEventListener('altos:saved', function () {
        if (reloadAfterSave) {
            window.location.reload();
        }
    });
}());
