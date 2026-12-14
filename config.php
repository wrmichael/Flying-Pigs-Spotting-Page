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
// (fpn may be positive or negative in the CSV; it is stored
// and displayed negative, e.g. -4286. Javelina/club = 0.)
fpspot_def('FPSPOT_MEMBERS_CSV', __DIR__ . '/members.csv');
// Links shown to members who need an account / a Javelina login.
fpspot_def('FPSPOT_AWARDS_URL', '/awards/');
fpspot_def('FPSPOT_CHAT_URL', '/chat/');

// Admins (callsign + FP number, negative; a positive value
// in config.local.php also works - compared by magnitude).
// Roster super/is_admin flag also grants admin, like awards.
fpspot_def('FPSPOT_ADMINS', serialize(array(
    array('N8IE', -6),      // Dan, Trustee
    array('KB9BVN', -57),   // Brian, Contest Admin
    array('W0EB', -616),    // Jim, Editor
    array('AC9HP', -4286),  // Wayne, creator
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
// Relay transport: 'telnet' = DX cluster node socket (below);
// 'spothole' = HTTPS POST to the Spothole API (below);
// 'dxsummit' = HTTPS POST to DX Summit's web-spot endpoint
// (dxsummit.fi), for hosting that blocks outbound telnet ports
// (fpqrp.org blocks 7300/8000 - proven 2026-12-13). Web spots
// propagate to the cluster network with a '-@' spotter suffix.
// Endpoint is undocumented (read from dxsummit.fi's own JS
// 2026-12-13) - a courtesy note to Radio Arcala is recommended,
// and telnet remains the fallback if ports ever open. Admins
// can switch live on admin.php (DB overrides this constant).
fpspot_def('FPSPOT_CLUSTER_TRANSPORT', 'telnet'); // 'telnet'|'dxsummit'|'spothole'
fpspot_def('FPSPOT_DXSUMMIT_URL', 'https://www.dxsummit.fi/api/v1/spots');
// Spothole API (spothole.app, verified from its OpenAPI
// 2026-12-13): POST JSON spot + X-API-Key header to the
// /api/v3 endpoint (v1 wraps the body as {"spot": body} and
// breaks our nested payload - live 422; do not use v1). The API key
// is issued by the Spothole server owner (M0TRT) - request one
// for the club page; until then the relay fails honestly with
// 'API key not configured'. Upstream propagation to the
// cluster network additionally needs Cluster credentials:
// Spothole logs in to HOME_NODE (host[:port], default port
// 7300) as CLUSTER_CALL (SSID allowed, e.g. 'W8PIG-3'; blank =
// derive the spotter call) with CLUSTER_PASSWORD - that is
// the password set on the home node for W8PIG. The credential
// base must match the spotter (de_call), so upstream needs
// FIXED spotter mode (W8PIG); member mode spots land on
// Spothole only and the relay log says so. Secrets belong in
// config.local.php ONLY (or the admin DB settings, which
// override these constants) - never commit real values.
fpspot_def('FPSPOT_SPOTHOLE_URL', 'https://spothole.app/api/v3/spot');
fpspot_def('FPSPOT_SPOTHOLE_API_KEY', '');        // config.local.php ONLY
fpspot_def('FPSPOT_SPOTHOLE_HOME_NODE', 'spothole.app:7300');
fpspot_def('FPSPOT_SPOTHOLE_CLUSTER_CALL', '');   // blank = spotter call
fpspot_def('FPSPOT_SPOTHOLE_CLUSTER_PASSWORD', ''); // config.local.php ONLY
// Host may carry an ssl:// or tls:// prefix for TLS-wrapped
// nodes (common on port 443, handy when hosting blocks the
// usual telnet ports): e.g. 'ssl://dxc.example.org' + port 443.
// Plain host = plain telnet. test_ok/sent require a verified
// cluster greeting/session, so pointing plain telnet at a TLS
// endpoint logs 'failed' with a hint, never false success.
fpspot_def('FPSPOT_CLUSTER_HOST', '');        // e.g. 'dxc.example.org' or 'ssl://dxc.example.org'
fpspot_def('FPSPOT_CLUSTER_PORT', 7300);
fpspot_def('FPSPOT_CLUSTER_CALL', 'W8PIG');   // login / spotter call (fixed mode)
// Spotter mode: 'fixed' = log in as FPSPOT_CLUSTER_CALL (club
// call W8PIG) for every spot; 'member' = log in as the member
// spotting (a self-spot on the cluster - some nodes reject club
// calls, e.g. FunkerPortal 2026-12-13, but accept members).
// Admins can change this and every relay setting below live on
// admin.php (stored in spot_cluster_settings in the DB, which
// overrides these constants); config.local.php values remain
// the fallback/defaults and 'reset' returns to them.
fpspot_def('FPSPOT_CLUSTER_SPOTTER_MODE', 'fixed'); // 'fixed'|'member'
fpspot_def('FPSPOT_CLUSTER_PASSWORD', '');    // config.local.php ONLY
// Test mode: connect + log in only, send NO spot. Safest way
// to check connectivity/credentials. (Some nodes accept a
// DXTEST command; many do not, so we never rely on it.)
fpspot_def('FPSPOT_CLUSTER_TEST_MODE', true);
// Minimum minutes between cluster relays per member (cluster
// etiquette). The FP page itself updates immediately, always.
fpspot_def('FPSPOT_CLUSTER_MIN_INTERVAL_MIN', 10);
// Callsigns exempt from the relay rate limit above,
// comma-separated (e.g. 'AC9HP' or 'AC9HP,KB9BVN').
// DEBUGGING AID (2026-12-13): AC9HP is exempt by default
// while the relay is being brought up, so test spots are
// not held for 10 minutes between tries. Remove AC9HP /
// set this to '' in config.local.php once the relay is
// proven - the limit is cluster etiquette for everyone,
// Wayne included. Exemption covers relay guards only,
// never the page's own spot rules.
fpspot_def('FPSPOT_CLUSTER_RATE_EXEMPT', 'AC9HP');
// TLS certificate verification for ssl:// / tls:// cluster
// hosts. Default FALSE: many cluster nodes use self-signed
// certificates, and spot data is public - the risk of not
// verifying is node impersonation (spots going to a fake
// node), not data disclosure. Set true in config.local.php
// if your node presents a publicly valid certificate.
fpspot_def('FPSPOT_CLUSTER_TLS_VERIFY', false);
// Socket timeouts (seconds) - keep short, the page must not hang.
fpspot_def('FPSPOT_CLUSTER_CONNECT_TIMEOUT', 5);
// Discord webhook relay defaults (admin DB overrides; webhook
// URL secret belongs in config.local.php only, never shipped).
fpspot_def('FPSPOT_DISCORD_ENABLED', false);
fpspot_def('FPSPOT_DISCORD_WEBHOOK_URL', '');
fpspot_def('FPSPOT_DISCORD_EVENTS', 'new_qsy'); // new|new_qsy|new_qsy_qrt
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

// --- PSK Reporter inbound ("Wild", digital piggies) ----------
// FT8/FT4 piggies rarely get cluster-spotted and the HamQTH RBN
// feed is CW/RTTY/PSK, so the Wild table also sweeps PSK
// Reporter reception reports across the FT8/FT4 watering holes
// (frange+mode queries, roster-filtered server-side like
// HamQTH). Ships ENABLED like the HamQTH sources - it is a
// read-only GET, fail-soft (stale cache / empty PSK rows, page
// unaffected), and the admin page shows its last status - with
// FPSPOT_PSK_ENABLED as the kill switch if the live feed ever
// misbehaves. PSK Reporter asks users to retrieve no more
// often than once every five minutes; that floor is enforced
// in code no matter what the refresh setting says. The sweep
// is also time-budgeted so a slow feed can't hang the page;
// segment queries rotate across refreshes if the budget or
// per-refresh cap cuts a sweep short. See README.
// Optional contact email PSK Reporter can use if our queries
// ever cause them trouble (their appcontact parameter). Set it
// in config.local.php ONLY - never ship an address in the repo.
fpspot_def('FPSPOT_PSK_ENABLED', true);
fpspot_def('FPSPOT_PSK_REFRESH_SECONDS', 300); // floor 300 enforced
fpspot_def('FPSPOT_PSK_APPCONTACT', '');
fpspot_def('FPSPOT_PSK_RPTLIMIT', 500);
fpspot_def('FPSPOT_PSK_MAX_QUERIES', 16);      // segment queries / refresh
fpspot_def('FPSPOT_PSK_TIME_BUDGET_SECONDS', 8);
fpspot_def('FPSPOT_PSK_QUERY_URL', 'https://retrieve.pskreporter.info/query');
