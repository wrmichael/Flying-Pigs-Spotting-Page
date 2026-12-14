<?php
// Public JSON: "Piggies in the Sty" (self-spots) and
// "Piggies in the Wild" (cluster/RBN via HamQTH, FT8/FT4 via
// PSK Reporter). Polled.
require_once __DIR__ . '/external.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $pdo = fpspot_db();
    $band = isset($_GET['band']) ? strtoupper(trim($_GET['band'])) : '';
    $now = time();
    // Lazy external refresh (throttled; failure serves stale).
    list($refreshed, $lastFetch) = fpspot_external_refresh($pdo, $now);
    // PSK Reporter sweep has its own 5-minute floor.
    list($pskRefreshed, $pskLastFetch) = fpspot_psk_refresh($pdo, $now);
    $sty = array();
    foreach (fpspot_active_spots($pdo, $band, $now) as $row) {
        $sty[] = fpspot_public_spot($row, $now);
    }
    $wild = fpspot_wild_spots($pdo, $band, $now);
    // Logged-in user's own spot (null if none/expired) so an
    // open tab can reset its spot panel when the spot expires.
    $user = fpspot_current_user($pdo);
    echo json_encode(array(
        'ok' => true, 'now_utc' => gmdate('H:i'),
        'sty' => $sty, 'sty_count' => count($sty),
        'wild' => $wild, 'wild_count' => count($wild),
        'external_enabled' => (bool)FPSPOT_EXTERNAL_ENABLED,
        'external_updated_utc' => $lastFetch ? gmdate('H:i', $lastFetch) : null,
        'psk_enabled' => (bool)(FPSPOT_EXTERNAL_ENABLED && FPSPOT_PSK_ENABLED),
        'psk_updated_utc' => $pskLastFetch ? gmdate('H:i', $pskLastFetch) : null,
        'external_window_min' => (int)FPSPOT_EXTERNAL_WINDOW_MIN,
        'logged_in' => $user !== null,
        'my_spot' => fpspot_api_my_spot($pdo, $user, $now),
    ));
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('ok' => false, 'error' => 'Spot list unavailable.'));
}
