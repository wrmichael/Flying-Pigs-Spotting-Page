<?php
// ============================================================
// Flying Pigs Spotting Page - configuration
// Install as public_html/spot/ next to chat/ and awards/.
// Server-only overrides (paths, cluster password) go in
// config.local.php in this folder - it is never shipped in
// the repo/zip and must never be committed. See README.md.
// ============================================================
if (file_exists(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}
function fpspot_def($name, $value) {
    if (!defined($name)) define($name, $value);
}

// Shared awards database (was.sqlite): roster, member accounts
// (users), Javelina accounts (chat_users) and this app's spots
// tables all live there, exactly like the chat. Default is
// where awards puts it when spot/ sits beside awards/:
//   public_html/spot/, public_html/awards/,
//   database in public_html/fpwas-data/was.sqlite
// Set to '' (in config.local.php) for standalone mode.
fpspot_def('FPSPOT_WAS_DB_PATH', dirname(__DIR__) . '/fpwas-data/was.sqlite');
// Standalone fallback database (outside the spot folder).
fpspot_def('FPSPOT_DB_PATH', dirname(__DIR__) . '/fpspot-data/spot.sqlite');
// Roster CSV for standalone seeding by install.php (optional;
// NOT shipped - member privacy). Columns:
// fpn,callsign,firstname,state,is_sk,is_admin
fpspot_def('FPSPOT_MEMBERS_CSV', __DIR__ . '/members.csv');
// Links shown to members who need an account / a Javelina login.
fpspot_def('FPSPOT_AWARDS_URL', '/awards/');
fpspot_def('FPSPOT_CHAT_URL', '/chat/');

// Admins (callsign + positive FP number), same list as awards.
// Roster super/is_admin flag also grants admin, like awards.
fpspot_def('FPSPOT_ADMINS', serialize(array(
    array('N8IE', 6),      // Dan, Trustee
    array('KB9BVN', 57),   // Brian, Contest Admin
    array('W0EB', 616),    // Jim, Editor
    array('AC9HP', 4286),  // Wayne, creator
)));

// Spot durations offered (minutes) and the default.
fpspot_def('FPSPOT_DURATIONS', serialize(array(5, 10, 15, 30, 60)));
fpspot_def('FPSPOT_DEFAULT_DURATION', 30);
// Keep expired/ended spot rows this many days (admin history),
// then prune opportunistically. 0 = keep forever.
fpspot_def('FPSPOT_HISTORY_DAYS', 30);
// Public list poll interval (seconds) for the browser.
fpspot_def('FPSPOT_POLL_SECONDS', 30);

// --- DX cluster relay ---------------------------------------
// DISABLED by default. Enable only after: (1) a node is chosen
// and any account/permission it requires is arranged for the
// club callsign, and (2) outbound telnet (usually port 7300)
// is confirmed to work from this hosting - shared hosting
// often blocks it. See README "Cluster relay" section.
// One spot posted to any node propagates network-wide;
// DXWatch / DX Summit / HamQTH etc. pick it up from the
// network. Spotter shows as the login callsign (W8PIG),
// spotted station is the member.
fpspot_def('FPSPOT_CLUSTER_ENABLED', false);
fpspot_def('FPSPOT_CLUSTER_HOST', '');        // e.g. 'dxc.example.org'
fpspot_def('FPSPOT_CLUSTER_PORT', 7300);
fpspot_def('FPSPOT_CLUSTER_CALL', 'W8PIG');   // login / spotter call
fpspot_def('FPSPOT_CLUSTER_PASSWORD', '');    // config.local.php ONLY
// Test mode: connect + log in only, send NO spot. Safest way
// to check connectivity/credentials. (Some nodes accept a
// DXTEST command; many do not, so we never rely on it.)
fpspot_def('FPSPOT_CLUSTER_TEST_MODE', true);
// Minimum minutes between cluster relays per member (cluster
// etiquette). The FP page itself updates immediately, always.
fpspot_def('FPSPOT_CLUSTER_MIN_INTERVAL_MIN', 10);
// Socket timeouts (seconds) - keep short, the page must not hang.
fpspot_def('FPSPOT_CLUSTER_CONNECT_TIMEOUT', 5);
fpspot_def('FPSPOT_CLUSTER_READ_TIMEOUT', 3);

// --- Inbound spots ("Piggies in the Wild") -------------------
// FP members spotted elsewhere, via HamQTH API v2 (no login,
// JSON). Data provided by HamQTH.com. Server-side cached and
// accumulated in SQLite; refreshed lazily on list requests at
// most every FPSPOT_EXTERNAL_REFRESH_SECONDS (HamQTH guidance:
// no more often than every 15 seconds - enforced minimum).
// Optional: run poll.php from hosting cron every minute for
// continuous accumulation (cluster newest-200 can cover only
// minutes during contests). See README.
fpspot_def('FPSPOT_EXTERNAL_ENABLED', true);
fpspot_def('FPSPOT_EXTERNAL_CLUSTER', true);
fpspot_def('FPSPOT_EXTERNAL_RBN', true);
fpspot_def('FPSPOT_EXTERNAL_REFRESH_SECONDS', 60);
fpspot_def('FPSPOT_EXTERNAL_WINDOW_MIN', 30);
fpspot_def('FPSPOT_HAMQTH_SPOTS_URL', 'https://www.hamqth.com/api/v2/spots?limit=200');
fpspot_def('FPSPOT_HAMQTH_RBN_URL', 'https://www.hamqth.com/api/v2/rbn?maxAge=1800');
