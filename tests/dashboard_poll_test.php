<?PHP
/* The cold-start dashboard cards (issue #32): dashboard_tiles.php renders them
 * and dashboard_poll.js swaps them into the placeholder. The swap runs in a real
 * headless browser against the real tile markup, inside a table decorated the
 * way Unraid's DashStats.page decorates it after load.
 *
 *   php tests/dashboard_poll_test.php
 */

// It rewrites the live plugin's /tmp state, like the other PHP tests (#26).
if (file_exists('/etc/unraid-version')) { fwrite(STDERR, "refusing: this is an Unraid host\n"); exit(2); }

$plugin = __DIR__ . '/../source/usr/local/emhttp/plugins/hbaviewer';
$fails  = 0;
function check(string $name, bool $ok): void {
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if (!$ok) $fails++;
}

/* dashboard.php reads through cached_read(), whose files live in /tmp. A held
   lock with no result is the cold start, and launches no producer. */
$out  = '/tmp/hbav_overview.out';
$lock = '/tmp/hbav_overview.lock';
if (!is_dir('/tmp')) mkdir('/tmp');
$saved = is_file($out) ? [file_get_contents($out), filemtime($out)] : null;
register_shutdown_function(function () use ($out, $lock, $saved) {
    @unlink($lock);
    if ($saved === null) { @unlink($out); return; }
    file_put_contents($out, $saved[0]);
    touch($out, $saved[1]);   // or a stale result would read as fresh
});
// display_errors on stderr: the endpoint discards its output buffer, warnings and all.
$render = fn(): string => (string) shell_exec(
    escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg("$plugin/dashboard_tiles.php"));

@unlink($out);
touch($lock);
$warm = $render();
file_put_contents($out, file_get_contents(__DIR__ . '/expected/storcli_multi.json'));
$ready = $render();
// A stale result, an hour old: the card must give the reading's time, not now.
$when = time() - 3600;
touch($out, $when);
check('"Last read" is when the controller was read, not when the card was drawn',
      str_contains($render(), 'Last read: <span>' . date('H:i:s', $when) . '<'));
file_put_contents($out, '{"error":"boom"}');
$broken = $render();

$ids = function (string $html): array {
    preg_match_all('~<tbody id="([^"]+)"~', $html, $m);
    return $m[1];
};
check('cold start: the endpoint returns the placeholder card only', $ids($warm) === ['tblHBAviewerWarm']);
check('read landed: it returns one card per controller', $ids($ready) === ['tblHBAviewer0', 'tblHBAviewer1']);
check('it returns cards only, not the page style or poller',
      !str_contains($warm . $ready, '<style') && !str_contains($warm . $ready, '<script'));

$browser = '';
foreach ([getenv('CHROME_BIN') ?: '',
          '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
          'C:/Program Files/Google/Chrome/Application/chrome.exe',
          'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'] as $p) {
    if ($p !== '' && is_file($p)) { $browser = $p; break; }
}
if ($browser === '' && getenv('CI')) {
    check('CI has a browser to run the card swap in', false);
} elseif ($browser === '') {
    echo "SKIP  card swap in the browser (no Chrome, Chromium or Edge)\n";
} else {
    $js = json_encode(['warm' => $warm, 'ready' => $ready, 'broken' => $broken,
                       'src' => file_get_contents("$plugin/dashboard_poll.js")],
                      JSON_HEX_TAG);
    $page = <<<HTML
<!DOCTYPE html><meta charset="utf-8"><body><table id="db_box1" class="dashboard"></table><pre id="out"></pre>
<script>
const D = $js;
const table = document.getElementById('db_box1');
let timers, calls, reply;
window.setTimeout = (fn, ms) => timers.push({ fn, ms });
window.fetch = (url) => { calls.push(url); return reply(); };
const res = (body, ok = true) => () => Promise.resolve({ ok, text: () => Promise.resolve(body) });
const down = () => Promise.reject(new Error('network'));
const check = (name, ok) => { document.getElementById('out').textContent += (ok ? 'PASS  ' : 'FAIL  ') + name + '\\n'; };
const cards = () => [...table.querySelectorAll(':scope > tbody')];
const text = (el) => el.textContent.replace(/\\s+/g, ' ').trim();

/* What Unraid does to every card once, after load. */
function start(collapsed, dismissed) {
    table.innerHTML = D.warm;
    for (const card of cards()) {
        card.classList.add('sortable');
        card.setAttribute('sort', 'unraid-sort-key');
        card.querySelector('.tile-header-right-controls').insertAdjacentHTML('beforeend',
            '<i class="openclose ' + (collapsed ? 'fa-chevron-down' : 'fa-chevron-up') + '"></i>');
        card.querySelector('td').insertAdjacentHTML('afterbegin', '<i class="control tile"></i>');
        if (collapsed) card.rows[1].style.display = 'none';
        if (dismissed) card.style.display = 'none';
        card.insertAdjacentHTML('beforebegin', '<thead class="stopgap"><tr><td></td></tr></thead>');
    }
    timers = []; calls = []; reply = res(D.warm);
    (0, eval)(D.src);
}
async function tick(next) {
    if (next) reply = next;
    const t = timers.shift();
    if (t) t.fn();
    for (let i = 0; i < 20; i++) await null;
}
const waiting = () => cards().length === 1 && cards()[0].id === 'tblHBAviewerWarm' && timers.length === 1;

(async () => {
    start(false);
    check('nothing is fetched at page load', calls.length === 0);
    check('the first check is 4 s out', timers.length === 1 && timers[0].ms === 4000);
    await tick();
    check('it asks the card endpoint', calls[0] === '/plugins/hbaviewer/dashboard_tiles.php');
    check('still reading: placeholder stays, asks again', waiting());
    await tick(res(D.ready, false));
    check('HTTP error: placeholder stays, asks again', waiting());
    await tick(down);
    check('request failure: placeholder stays, asks again', waiting());
    await tick(res(''));
    check('empty 200: placeholder stays, asks again', waiting());
    await tick(res('<form><table><tbody><tr><td>login</td></tr></tbody></table></form>'));
    check('unrecognised 200: placeholder stays, asks again', waiting());

    const served = new DOMParser().parseFromString('<table>' + D.ready + '</table>', 'text/html')
        .querySelectorAll('tbody');
    await tick(res(D.ready));
    const got = cards();
    check('one card per controller, in server order',
          got.map((c) => c.id).join() === 'tblHBAviewer0,tblHBAviewer1');
    for (const part of ['.tile-header-left', '.lu-d-head', '.lu-d-foot-mini', 'tr:nth-child(2) > td']) {
        check('each card shows its own ' + part, got.length === 2 && got.every((c, i) =>
            text(c.querySelector(part)) === text(served[i].querySelector(part))));
    }
    check("Unraid's close and collapse buttons are on every card, once", got.length === 2 && got.every((c) =>
          c.querySelectorAll('i.tile').length === 1 && c.querySelectorAll('i.openclose').length === 1));
    check("Unraid's sort key and class are on every card",
          got.every((c) => c.getAttribute('sort') === 'unraid-sort-key' && c.classList.contains('sortable')));
    check("every card has Unraid's spacer before it",
          got.every((c) => c.previousElementSibling && c.previousElementSibling.className === 'stopgap'));
    check('expanded cards stay expanded', got.every((c) => c.rows[1].style.display === ''));
    check('done: no more checks', timers.length === 0);

    start(true);
    await tick(res(D.ready));
    check('a collapsed placeholder gives collapsed cards', cards().length === 2 && cards().every((c) =>
          c.rows[1].style.display === 'none' && !!c.querySelector('i.fa-chevron-down')));

    start(false, true);
    await tick(res(D.ready));
    check('a closed placeholder gives closed cards',
          cards().length === 2 && cards().every((c) => c.style.display === 'none'));

    start(false);
    await tick(res(D.broken));
    check('a backend error replaces the placeholder with the error card',
          cards().length === 1 && cards()[0].id === 'tblHBAviewerErr' && text(cards()[0]).includes('boom'));

    start(false);
    const parked = table.innerHTML;
    table.innerHTML = '';
    await tick(res(D.ready));
    check('placeholder not on the page yet: asks again', timers.length === 1);
    table.innerHTML = parked;
    await tick();
    check('and swaps once it is', cards().length === 2);

    start(false);
    for (let i = 0; i < 200 && timers.length; i++) await tick();
    check('a read that never lands stops after 45 checks',
          calls.length === 45 && cards()[0].id === 'tblHBAviewerWarm');
    check('the run finished', true);
})();
</script>
HTML;
    $dir  = sys_get_temp_dir() . '/hbav_browser_' . getmypid();
    @mkdir($dir);
    register_shutdown_function(function () use ($dir) {
        $all = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($dir);
    });
    file_put_contents("$dir/page.html", $page);
    $url = 'file://' . (DIRECTORY_SEPARATOR === '\\' ? '/' : '') . str_replace('\\', '/', "$dir/page.html");
    $dom = (string) shell_exec((DIRECTORY_SEPARATOR === '\\' ? '' : 'timeout 60 ') . escapeshellarg($browser)
        . ' --headless=new --disable-gpu --no-sandbox --virtual-time-budget=2000 --dump-dom '
        . escapeshellarg("--user-data-dir=$dir/profile") . ' ' . escapeshellarg($url)
        . (DIRECTORY_SEPARATOR === '\\' ? ' 2>NUL' : ' 2>/dev/null'));
    preg_match('~<pre id="out">(.*?)</pre>~s', $dom, $m);
    $lines = html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5);
    echo $lines;
    // A script that throws leaves a short, all-PASS log; the last line proves it ran through.
    check('the browser run completed', str_contains($lines, 'PASS  the run finished'));
    $fails += substr_count($lines, 'FAIL  ');
}

echo $fails ? "dashboard_poll: $fails FAILED\n" : "dashboard_poll: all pass\n";
exit($fails ? 1 : 0);
