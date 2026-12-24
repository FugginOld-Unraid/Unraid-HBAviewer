/* Cold-start poller for the dashboard tile (issue #32). Unraid draws the tile
 * once and never redraws it, so ask for the cards until the read has landed and
 * swap them into the placeholder. Loaded only by the warming tile. */
(function () {
    'use strict';
    var left = 45;   // 3 min, past cached_read()'s 120 s lock; then leave the page alone
    var WARM = 'tblHBAviewerWarm';
    var OURS = ['.tile-header-left', '.lu-d-head', '.lu-d-foot-mini', ':scope > tr:nth-child(2) > td'];

    function poll() {
        left--;
        fetch('/plugins/hbaviewer/dashboard_tiles.php')
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
            .then(function (html) {
                var old = document.getElementById(WARM);
                if (!old) return again();   // a slow page may not have drawn it yet
                // Anything without a card in it (still warming, a broken 200) is a retry.
                var fresh = new DOMParser().parseFromString('<table>' + html + '</table>', 'text/html')
                    .querySelectorAll('tbody.lu-d-tile:not(#' + WARM + ')');
                if (fresh.length) swap(old, Array.prototype.slice.call(fresh));
                else again();
            })
            .catch(again);
    }
    function again() { if (left > 0) setTimeout(poll, 4000); }

    /* Unraid decorates each card once, after load: close and collapse buttons,
     * sort key, row visibility, a spacer before it. So the placeholder's own
     * elements stay, extra cards are copies of it, and only our parts change. */
    function swap(old, fresh) {
        var gap = old.previousElementSibling;
        if (gap && !gap.classList.contains('stopgap')) gap = null;
        var cards = [old];
        while (cards.length < fresh.length) {
            var copy = old.cloneNode(true);
            var last = cards[cards.length - 1];
            if (gap) last.after(gap.cloneNode(true), copy);
            else last.after(copy);
            cards.push(copy);
        }
        cards.forEach(function (card, i) {
            card.id = fresh[i].id;
            OURS.forEach(function (part) {
                card.querySelector(part).innerHTML = fresh[i].querySelector(part).innerHTML;
            });
        });
    }

    again();
})();
