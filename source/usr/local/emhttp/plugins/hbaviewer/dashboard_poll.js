/* Cold-start poller for the dashboard tile (issue #32). Unraid draws the tile
 * once and never redraws it, so ask what the Monitor tab asks and reload when
 * the read has landed. Loaded only by the warming tile. */
(function () {
    'use strict';
    var left = 45;   // 3 min, past cached_read()'s 120 s lock; then leave the page alone

    function poll() {
        left--;
        fetch('/plugins/hbaviewer/ajax_info.php?type=overview_html')
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
            .then(function (html) {
                // Reload only for a real answer: a broken 200 would otherwise reload forever.
                if (/class="lu-(ov-grid|error)"/.test(html)) location.reload();
                else again();
            })
            .catch(again);
    }
    function again() { if (left > 0) setTimeout(poll, 4000); }

    again();
})();
