/* ALTOS view: Overview. The 24 h / 7 days / 30 days switch of the "Load time by admin screen" card shows the panel
   of the pressed range (the panels are rendered by the template, nothing is loaded). altos-ui.js presses the button
   and sends altos:segment. */
(function () {
    'use strict';

    document.addEventListener('altos:segment', function (e) {
        var group = e.detail && e.detail.group;
        if (!group || !group.hasAttribute || !group.hasAttribute('data-ov-range')) {
            return;
        }
        var card = group.closest('.altos-ov-chart');
        if (!card) {
            return;
        }
        var value = String(e.detail.value || '');
        var panels = card.querySelectorAll('[data-ov-panel]');
        var found = false;
        Array.prototype.forEach.call(panels, function (p) {
            if (p.getAttribute('data-ov-panel') === value) {
                found = true;
            }
        });
        if (!found) {
            return;
        }
        Array.prototype.forEach.call(panels, function (p) {
            p.hidden = p.getAttribute('data-ov-panel') !== value;
        });
    });
}());
