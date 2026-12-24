/* Runtime checks for dashboard_poll.js (issue #32). The cold-start dashboard
 * tile is static, so this script is the only thing that can ever replace it.
 * The two ways it goes wrong are invisible in the source: it reloads while the
 * read is still running (a reload loop on Unraid's own Dashboard), or it never
 * stops polling a controller that will not answer.
 *
 *   node tests/dashboard_poll_js_test.js
 */
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

let fails = 0;
const check = (name, ok) => { console.log((ok ? 'PASS  ' : 'FAIL  ') + name); if (!ok) fails++; };

const PLUGIN = path.join(__dirname, '../source/usr/local/emhttp/plugins/hbaviewer');
const SRC = fs.readFileSync(path.join(PLUGIN, 'dashboard_poll.js'), 'utf8');

/* The reply bodies are lifted from the PHP rather than retyped, so renamed
   markup there fails here instead of misbehaving on the box. */
const ajax = fs.readFileSync(path.join(PLUGIN, 'ajax_info.php'), 'utf8');
const warming = ajax.match(/<div class="lu-loading" data-overview="[^"]*">/g) || [];
check('ajax_info.php has both warming bodies (normal and stalled)', warming.length === 2);
const cards = (fs.readFileSync(path.join(PLUGIN, 'render/overview.php'), 'utf8')
    .match(/\$out\s*=\s*'(<div class="[^"]*">)'/) || [])[1];
const error = (ajax.match(/<div class="lu-error">/) || [])[0];
check('the cards and error bodies were found', !!cards && !!error);

const res = (body, ok = true) => () => Promise.resolve({ ok, text: () => Promise.resolve(body) });
const down = () => Promise.reject(new Error('network'));

function run() {
    const s = { timers: [], urls: [], reloads: 0, answer: res(warming[0]) };
    vm.runInNewContext(SRC, {
        setTimeout: (fn, ms) => s.timers.push({ fn, ms }),
        fetch: (url) => { s.urls.push(url); return s.answer(); },
        location: { reload: () => s.reloads++ },
    });
    return s;
}
/* Fire the pending timer and let the promise chain it started settle. */
async function tick(s, answer) {
    if (answer) s.answer = answer;
    s.timers.shift().fn();
    await new Promise((done) => setImmediate(done));
}

(async () => {
    let s = run();
    check('nothing is fetched at page load', s.urls.length === 0);
    check('the first check is 4 s out', s.timers.length === 1 && s.timers[0].ms === 4000);

    await tick(s);
    check('it asks the endpoint the Monitor tab polls',
          s.urls[0] === '/plugins/hbaviewer/ajax_info.php?type=overview_html');
    check('still reading: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, res(warming[1]));
    check('stalled read: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, res('', false));
    check('HTTP error: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, down);
    check('request failure: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, res(''));
    check('empty 200: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, res('<b>Fatal error</b>: something broke in ajax_info.php'));
    check('unrecognised 200: no reload, asks again', s.reloads === 0 && s.timers.length === 1);
    await tick(s, res(cards));
    check('read landed: reloads once and stops', s.reloads === 1 && s.timers.length === 0);

    s = run();
    await tick(s, res(error));
    check('backend error: reloads so the tile shows it', s.reloads === 1 && s.timers.length === 0);

    s = run();
    for (let i = 0; i < 200 && s.timers.length; i++) await tick(s);
    check('a read that never lands stops after 45 checks, without reloading',
          s.urls.length === 45 && s.reloads === 0);

    console.log(fails ? `dashboard_poll_js: ${fails} FAILED` : 'dashboard_poll_js: all pass');
    process.exit(fails ? 1 : 0);
})();
