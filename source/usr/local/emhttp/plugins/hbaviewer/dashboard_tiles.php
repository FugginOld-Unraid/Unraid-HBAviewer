<?PHP
/* The dashboard cards alone, for dashboard_poll.js to swap into the cold-start
 * placeholder (issue #32). dashboard.php builds them for Unraid's page and
 * echoes its style and script on the way; only the cards go back here. It reads
 * through cached_read(), so this request never waits on the controller. */

$mytiles = [];
ob_start();
require __DIR__ . '/dashboard.php';
ob_end_clean();

header('Content-Type: text/html; charset=utf-8');
echo implode('', array_column($mytiles, 'column1'));
