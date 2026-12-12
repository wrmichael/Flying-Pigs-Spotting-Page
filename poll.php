<?php
// Optional cron poller for "Piggies in the Wild" accumulation.
// Run every minute from hosting cron, e.g.:
//   * * * * * /usr/bin/php /home/you/public_html/spot/poll.php
// CLI ONLY - refuses to run over the web. Without cron, the
// page refreshes lazily on list requests instead (see README).
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}
require_once __DIR__ . '/external.php';
$pdo = fpspot_db();
list($refreshed, $last) = fpspot_external_refresh($pdo, time(), true);
// PSK Reporter sweep: its 5-minute floor applies even to cron,
// so a per-minute cron still only sweeps every 5 minutes.
list($pskRefreshed, $pskLast, $pskStatus) = fpspot_psk_refresh($pdo, time(), true);
$wild = fpspot_wild_spots($pdo);
echo gmdate('Y-m-d H:i:s') . ' UTC refreshed=' . ($refreshed ? 'yes' : 'no')
   . ' psk=' . ($pskRefreshed ? 'yes' : 'no') . ' (' . $pskStatus . ')'
   . ' wild=' . count($wild) . "\n";
