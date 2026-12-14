<?php
// ============================================================
// DX cluster relay (telnet node, DX Summit web spot, or the
// Spothole API - both HTTPS, for hosting that blocks telnet
// ports). One spot propagates
// network-wide; DXWatch/DX Summit/HamQTH pick it up from the
// network - we never post to each site. Spotter = club call
// (W8PIG, fixed mode) or the member themselves (member mode,
// a self-spot), spotted station = the member. Relay settings
// are admin-editable on admin.php (spot_cluster_settings table,
// shared DB) and override the config constants, which remain
// the fallback/defaults.
//
// Safety: disabled by default, test mode = login only, short
// timeouts, failures never block the local spot, per-member
// rate limit, comment re-sanitised here (telnet injection).
// ============================================================
require_once __DIR__ . '/db.php';

// Build the cluster comment, e.g. "FP -4286 QRP CW 5W IN CQ FP"
// Kept to ~30 chars (classic cluster comment field).
function fpspot_cluster_comment($spot, $max = 30) {
    $parts = array();
    if ((int)$spot['fpn'] !== 0) $parts[] = 'FP ' . fpspot_fpn($spot['fpn']);
    $parts[] = 'QRP';
    $parts[] = $spot['mode'];
    if ($spot['power_w'] !== null && $spot['power_w'] !== '') {
        $p = (float)$spot['power_w'];
        $parts[] = (rtrim(rtrim(number_format($p, 1, '.', ''), '0'), '.')) . 'W';
    }
    if (!empty($spot['state'])) $parts[] = strtoupper($spot['state']);
    $base = implode(' ', $parts);
    $extra = fpspot_sanitise_comment(isset($spot['comment']) ? $spot['comment'] : '', 60);
    $comment = $base;
    if ($extra !== '') {
        $room = $max - strlen($base) - 1;
        if ($room >= 4) $comment = $base . ' ' . rtrim(substr($extra, 0, $room));
    }
    return substr($comment, 0, $max);
}
// "DX 7030.0 AC9HP FP -4286 QRP CW 5W IN"
function fpspot_cluster_command($spot) {
    $call = fpspot_normalise_callsign($spot['callsign']);
    $freq = number_format((float)$spot['freq_khz'], 1, '.', '');
    return 'DX ' . $freq . ' ' . $call . ' ' . fpspot_cluster_comment($spot);
}
// Minutes since this member's last successful/test relay, or
// null if never. Rate limit applies per member.
function fpspot_relay_minutes_since(PDO $pdo, $callsign, $now) {
    $stmt = $pdo->prepare("SELECT MAX(created_at) FROM spot_relay_log
        WHERE callsign = :c AND status IN ('sent','test_ok')");
    $stmt->execute(array(':c' => $callsign));
    $last = $stmt->fetchColumn();
    if ($last === false || $last === null) return null;
    return ($now - (int)$last) / 60.0;
}
// Is this callsign exempt from the relay rate limit?
// FPSPOT_CLUSTER_RATE_EXEMPT is a comma-separated list,
// default 'AC9HP' while the relay is being debugged -
// set it to '' once proven (see config.php). $list is
// overridable for tests.
function fpspot_cluster_rate_exempt($callsign, $list = null) {
    if ($list === null)
        $list = defined('FPSPOT_CLUSTER_RATE_EXEMPT')
            ? FPSPOT_CLUSTER_RATE_EXEMPT : '';
    $call = fpspot_normalise_callsign($callsign);
    if ($call === '') return false;
    foreach (explode(',', (string)$list) as $entry) {
        if (fpspot_normalise_callsign($entry) === $call) return true;
    }
    return false;
}
// TLS stream-context options for an ssl:// / tls:// host.
// SNI + peer_name use the bare hostname: without them,
// virtual-hosted endpoints (e.g. dxc.funkerportal.de:443)
// fail the handshake and fsockopen reports an empty error.
function fpspot_cluster_tls_context_options($host, $verify = null) {
    if ($verify === null)
        $verify = defined('FPSPOT_CLUSTER_TLS_VERIFY')
            ? (bool)FPSPOT_CLUSTER_TLS_VERIFY : false;
    $bare = preg_replace('#^(ssl|tls)://#i', '', trim((string)$host));
    return array('ssl' => array(
        'SNI_enabled' => true,
        'peer_name' => $bare,
        'verify_peer' => $verify,
        'verify_peer_name' => $verify,
        'allow_self_signed' => !$verify,
    ));
}
// Open the cluster socket. Plain hosts: fsockopen as before.
// ssl:// / tls:// hosts: stream_socket_client with an SNI
// context (fsockopen gives no SNI control and, on handshake
// failure, an empty errstr - "failed: (0)", seen live
// 2026-12-13). On failure returns false and sets $errDetail
// to a non-empty, human-readable reason (warning text and/or
// openssl_error_string() drained), never a bare "(0)".
function fpspot_cluster_connect($host, $port, $timeout, &$errDetail, $verify = null) {
    $errDetail = '';
    $errno = 0; $errstr = '';
    if (preg_match('#^(ssl|tls)://#i', (string)$host)) {
        $ctx = stream_context_create(
            fpspot_cluster_tls_context_options($host, $verify));
        $warning = '';
        set_error_handler(function ($no, $msg) use (&$warning) {
            $warning = $msg; return true;
        });
        $sock = stream_socket_client(
            trim((string)$host) . ':' . (int)$port,
            $errno, $errstr, max(1, (int)$timeout),
            STREAM_CLIENT_CONNECT, $ctx);
        restore_error_handler();
        if ($sock) return $sock;
        $sslErr = '';
        if (function_exists('openssl_error_string')) {
            while (($e = openssl_error_string()) !== false)
                $sslErr = $e; // keep the last (root) error
        }
        $parts = array();
        if (trim((string)$errstr) !== '') $parts[] = trim($errstr);
        if ($warning !== '') $parts[] = $warning;
        if ($sslErr !== '') $parts[] = 'OpenSSL: ' . $sslErr;
        if (!$parts) $parts[] = 'TLS handshake failed (no detail from PHP/OpenSSL - check host, port and FPSPOT_CLUSTER_TLS_VERIFY)';
        $errDetail = implode('; ', $parts) . ' (' . $errno . ')';
        return false;
    }
    $sock = @fsockopen($host, $port, $errno, $errstr,
        max(1, (int)$timeout));
    if ($sock) return $sock;
    $errDetail = (trim((string)$errstr) !== '' ? trim($errstr)
        : 'connection failed (no detail from PHP)') . ' (' . $errno . ')';
    return false;
}
function fpspot_relay_log(PDO $pdo, $spot, $status, $detail, $command, $now) {
    // 1200: detail may carry the redacted sent payload (~500).
    $pdo->prepare("INSERT INTO spot_relay_log
        (spot_id, callsign, status, detail, command, created_at)
        VALUES (:s,:c,:st,:d,:cmd,:now)")
        ->execute(array(':s' => isset($spot['id']) ? (int)$spot['id'] : null,
            ':c' => $spot['callsign'], ':st' => $status,
            ':d' => substr((string)$detail, 0, 1200),
            ':cmd' => substr((string)$command, 0, 200), ':now' => $now));
    if (isset($spot['id'])) {
        $pdo->prepare("UPDATE spots SET relay_status=:st, relay_detail=:d,
            relayed_at=:now WHERE id=:id")
            ->execute(array(':st' => $status, ':d' => substr((string)$detail, 0, 1200),
                ':now' => $now, ':id' => (int)$spot['id']));
    }
}
// Read whatever the node sends until $needle appears
// (case-insensitive) or the deadline passes. Returns text read.
function fpspot_cluster_read_until($sock, $needle, $deadline) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if ($needle !== '' && stripos($buf, $needle) !== false) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// --- Session verification -----------------------------------
// A TCP connect proves nothing: a TLS/HTTP endpoint on port
// 443 accepts plain telnet bytes and silently drops them, and
// the relay used to claim test_ok/sent anyway (2026-12-13,
// dxc.funkerportal.de:443). So test_ok/sent now require
// evidence of a real cluster session: a login/callsign prompt,
// a welcome/hello banner, DXSpider/cluster wording, a
// set/name-style profile prompt, or a node prompt line.
function fpspot_cluster_session_evidence($text) {
    $text = (string)$text;
    if (trim($text) === '') return false;
    // Mostly-binary replies (TLS handshake garbage etc.) are
    // not a cluster greeting whatever bytes they contain.
    $len = strlen($text); $bad = 0;
    for ($i = 0; $i < $len; $i++) {
        $o = ord($text[$i]);
        if (($o < 32 && $o !== 9 && $o !== 10 && $o !== 13) || $o === 127) $bad++;
    }
    if ($len > 0 && $bad / $len > 0.15) return false;
    if (preg_match('/\b(login|log in|callsign|call sign|password|welcome|hello|dxspider|dx spider|cluster|node)\b/i', $text))
        return true;
    if (preg_match('/set\/(name|qth|qra|location|homenode|home)\b/i', $text))
        return true;
    if (preg_match('/\bDX de [A-Z0-9\/-]+\s*:/i', $text)) return true;
    // Node prompt, e.g. "W8PIG de WA9PIE-2 13-Dec-2026 1112Z dxspider >"
    // or a bare "WA9PIE-2>" at line end.
    if (preg_match('/(^|\n)[^\n]*\bde [A-Z0-9-]+\b[^\n]*>\s*$/im', $text)) return true;
    if (preg_match('/(^|\n)\s*[A-Z0-9][A-Z0-9-]{2,}>\s*$/im', $text)) return true;
    return false;
}
// Printable excerpt of a node reply for the relay log.
function fpspot_cluster_quote($text, $max = 140) {
    $q = fpspot_sanitise_comment((string)$text, $max);
    return $q === '' ? '(nothing printable)' : '"' . $q . '"';
}
// Read until $stopPattern matches (login prompt in the
// greeting phase; password prompt / hello / node prompt after
// login - stopping on the first banner chunk could miss a
// password prompt arriving in the next packet) or deadline.
function fpspot_cluster_read_session($sock, $deadline, $stopPattern) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if (preg_match($stopPattern, $buf)) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// Stop patterns for the two login phases.
function fpspot_cluster_greeting_stop() {
    return '/\\b(login|log in|callsign|call sign|password)\\b/i';
}
function fpspot_cluster_after_login_stop() {
    return '/(\\b(password|hello|welcome|dxspider|dx spider|not registered|login failed|access denied)\\b|set\\/(name|qth|qra|location|homenode|home)\\b|(^|\\n)[^\\n]*>\\s*$)/im';
}
// Does an echo look like our spot coming back? DX de line, or
// spotted callsign together with the frequency.
function fpspot_cluster_echo_is_spot($echo, $call, $freqKhz) {
    if (preg_match('/\bDX de [A-Z0-9\/-]+\s*:/i', (string)$echo)
        && stripos((string)$echo, $call) !== false) return true;
    $freq = number_format((float)$freqKhz, 1, '.', '');
    return stripos((string)$echo, $call) !== false
        && strpos((string)$echo, $freq) !== false;
}
function fpspot_cluster_echo_error($echo) {
    // Ignore other stations' spot lines streaming past; only
    // the node's own reply lines count as an error.
    $own = preg_replace('/^.*\bDX de [A-Z0-9\/-]+\s*:.*$/im', '', (string)$echo);
    return (bool)preg_match('/\b(error|invalid|reject(ed)?|not allowed|not permitted|not registered|unknown command|access denied|permission denied|read[- ]only|must register|please register)\b/i',
        $own);
}
// Read the post-DX echo for up to ~2s, stopping early on a
// spot echo or an error reply. Nodes that never echo simply
// time out here; the caller decides what that means.
function fpspot_cluster_read_echo($sock, $call, $freqKhz, $deadline) {
    $buf = '';
    while (microtime(true) < $deadline) {
        $chunk = @fread($sock, 2048);
        if ($chunk === false || $chunk === '') {
            if (feof($sock)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if (fpspot_cluster_echo_error($buf)
            || fpspot_cluster_echo_is_spot($buf, $call, $freqKhz)) break;
        if (strlen($buf) > 8192) break;
    }
    return $buf;
}
// Failure detail when no cluster session could be verified.
function fpspot_cluster_no_session_detail($host, $port, $received) {
    $tlsHint = preg_match('#^(ssl|tls)://#i', (string)$host)
        ? 'check the host/port and that the node speaks telnet inside TLS'
        : 'endpoint may require TLS (try an ssl:// host, e.g. ssl://'
            . $host . ') or is not a cluster node';
    if (trim((string)$received) === '')
        return 'No greeting received from ' . $host . ':' . $port
            . ' - ' . $tlsHint . '; spot not sent.';
    return 'Unrecognised reply from ' . $host . ':' . $port
        . ' (no cluster greeting): ' . fpspot_cluster_quote($received)
        . ' - ' . $tlsHint . '; spot not sent.';
}

// --- Admin-editable relay settings ---------------------------
// Stored in spot_cluster_settings (key/value, lazily created on
// first save) in the shared was.sqlite, so Pork Hunt reads the
// same rows and the two pages cannot drift. DB values override
// the FPSPOT_CLUSTER_* constants; constants (config.local.php
// first) are the fallback/defaults, and admin 'reset' deletes
// the DB rows to return to them. The password row lives only
// in this server-side DB: it is write-only in the admin form
// (blank = keep), never displayed and never logged.
// Pasted secrets often carry surrounding whitespace/newlines.
// Trim on save and again on use (config/legacy DB values), and
// never let CR/LF reach a header line - a broken header block
// can make a server see an empty request body (live Spothole
// 422, 2026-12-13: auth accepted, spot fields 'missing').
function fpspot_secret_trim($v) { return trim((string)$v); }
function fpspot_secret_header_value($v) {
    return trim(str_replace(array("\r", "\n"), '', (string)$v));
}
function fpspot_cluster_setting_keys() {
    return array('enabled','test_mode','transport','host','port',
        'spotter_mode','fixed_call','password','min_interval',
        'rate_exempt','tls_verify','spothole_api_key',
        'spothole_home_node','spothole_cluster_call',
        'spothole_cluster_password','discord_enabled',
        'discord_webhook_url','discord_events');
}
function fpspot_cluster_config_defaults() {
    return array(
        'enabled' => (bool)FPSPOT_CLUSTER_ENABLED,
        'transport' => defined('FPSPOT_CLUSTER_TRANSPORT')
            && in_array(FPSPOT_CLUSTER_TRANSPORT,
                array('dxsummit','spothole'), true)
            ? FPSPOT_CLUSTER_TRANSPORT : 'telnet',
        'test_mode' => (bool)FPSPOT_CLUSTER_TEST_MODE,
        'host' => trim((string)FPSPOT_CLUSTER_HOST),
        'port' => (int)FPSPOT_CLUSTER_PORT,
        'spotter_mode' => defined('FPSPOT_CLUSTER_SPOTTER_MODE')
            && FPSPOT_CLUSTER_SPOTTER_MODE === 'member' ? 'member' : 'fixed',
        'fixed_call' => fpspot_normalise_callsign(FPSPOT_CLUSTER_CALL),
        'password' => (string)FPSPOT_CLUSTER_PASSWORD,
        'min_interval' => (int)FPSPOT_CLUSTER_MIN_INTERVAL_MIN,
        'rate_exempt' => defined('FPSPOT_CLUSTER_RATE_EXEMPT')
            ? (string)FPSPOT_CLUSTER_RATE_EXEMPT : '',
        'tls_verify' => defined('FPSPOT_CLUSTER_TLS_VERIFY')
            ? (bool)FPSPOT_CLUSTER_TLS_VERIFY : false,
        // Spothole secrets: config.local.php / admin DB only,
        // write-only in the form, never displayed or logged.
        'spothole_api_key' => defined('FPSPOT_SPOTHOLE_API_KEY')
            ? fpspot_secret_trim(FPSPOT_SPOTHOLE_API_KEY) : '',
        'spothole_home_node' => defined('FPSPOT_SPOTHOLE_HOME_NODE')
            && trim((string)FPSPOT_SPOTHOLE_HOME_NODE) !== ''
            ? trim((string)FPSPOT_SPOTHOLE_HOME_NODE)
            : 'spothole.app:7300',
        'spothole_cluster_call' => defined('FPSPOT_SPOTHOLE_CLUSTER_CALL')
            ? strtoupper(trim((string)FPSPOT_SPOTHOLE_CLUSTER_CALL)) : '',
        'spothole_cluster_password' =>
            defined('FPSPOT_SPOTHOLE_CLUSTER_PASSWORD')
            ? fpspot_secret_trim(FPSPOT_SPOTHOLE_CLUSTER_PASSWORD) : '',
        // Discord webhook relay (Sty self-spots + hunt Spot 'em
        // to a Discord channel). Webhook URL is a secret: admin
        // DB / config.local.php only, write-only, never logged.
        'discord_enabled' => defined('FPSPOT_DISCORD_ENABLED')
            ? (bool)FPSPOT_DISCORD_ENABLED : false,
        'discord_webhook_url' => defined('FPSPOT_DISCORD_WEBHOOK_URL')
            ? fpspot_secret_trim(FPSPOT_DISCORD_WEBHOOK_URL) : '',
        'discord_events' => defined('FPSPOT_DISCORD_EVENTS')
            ? (string)FPSPOT_DISCORD_EVENTS : 'new_qsy',
        'connect_timeout' => (int)FPSPOT_CLUSTER_CONNECT_TIMEOUT,
        'read_timeout' => (int)FPSPOT_CLUSTER_READ_TIMEOUT,
        'source' => 'config',
    );
}
function fpspot_cluster_table_exists(PDO $pdo) {
    try {
        $s = $pdo->prepare("SELECT 1 FROM sqlite_master
            WHERE type='table' AND name='spot_cluster_settings'");
        $s->execute();
        return (bool)$s->fetch();
    } catch (Exception $e) { return false; }
}
function fpspot_cluster_ensure_settings_table(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS spot_cluster_settings (
        key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '',
        updated_at INTEGER NOT NULL DEFAULT 0,
        updated_by TEXT NOT NULL DEFAULT '')");
}
// Effective settings: config defaults, DB rows on top. Reading
// never creates the table (page views stay read-only); a
// missing table simply means 'all config defaults'.
function fpspot_cluster_settings(PDO $pdo) {
    $cfg = fpspot_cluster_config_defaults();
    if (!fpspot_cluster_table_exists($pdo)) return $cfg;
    try {
        $rows = $pdo->query("SELECT key,value FROM spot_cluster_settings")
            ->fetchAll();
    } catch (Exception $e) { return $cfg; }
    $overrode = false;
    foreach ($rows as $r) {
        if (!in_array($r['key'], fpspot_cluster_setting_keys(), true))
            continue;
        $cfg[$r['key']] = $r['value'];
        $overrode = true;
    }
    if ($overrode) $cfg['source'] = 'admin (DB)';
    return fpspot_cluster_normalise_settings($cfg);
}
// Coerce a settings array to safe types/ranges (used for DB
// reads and admin saves alike; invalid pieces fall back to
// config defaults rather than breaking the relay).
function fpspot_cluster_normalise_settings($cfg) {
    $d = fpspot_cluster_config_defaults();
    $cfg = array_merge($d, is_array($cfg) ? $cfg : array());
    foreach (array('enabled','test_mode','tls_verify',
                   'discord_enabled') as $k)
        $cfg[$k] = !empty($cfg[$k]) && $cfg[$k] !== '0';
    $cfg['discord_webhook_url'] =
        fpspot_secret_trim(isset($cfg['discord_webhook_url'])
            ? $cfg['discord_webhook_url'] : '');
    if (!fpspot_discord_valid_webhook_url($cfg['discord_webhook_url']))
        $cfg['discord_webhook_url'] = '';
    $cfg['discord_events'] = fpspot_discord_clean_events(
        isset($cfg['discord_events']) ? $cfg['discord_events'] : '');
    $cfg['transport'] = isset($cfg['transport'])
        && in_array($cfg['transport'], array('dxsummit','spothole'), true)
        ? $cfg['transport'] : 'telnet';
    $cfg['host'] = trim((string)$cfg['host']);
    if (!fpspot_cluster_valid_host($cfg['host']))
        $cfg['host'] = $d['host'];
    $cfg['port'] = (int)$cfg['port'];
    if ($cfg['port'] < 1 || $cfg['port'] > 65535)
        $cfg['port'] = $d['port'];
    $cfg['spotter_mode'] = $cfg['spotter_mode'] === 'member'
        ? 'member' : 'fixed';
    $cfg['fixed_call'] = fpspot_normalise_callsign($cfg['fixed_call']);
    if (!fpspot_valid_callsign($cfg['fixed_call']))
        $cfg['fixed_call'] = $d['fixed_call'];
    $cfg['password'] = (string)$cfg['password'];
    $cfg['min_interval'] = max(0, min(1440, (int)$cfg['min_interval']));
    $cfg['rate_exempt'] = fpspot_cluster_clean_exempt($cfg['rate_exempt']);
    $cfg['spothole_api_key'] = fpspot_secret_trim($cfg['spothole_api_key']);
    $cfg['spothole_home_node'] = trim((string)$cfg['spothole_home_node']);
    if ($cfg['spothole_home_node'] === ''
        || !fpspot_spothole_valid_home_node($cfg['spothole_home_node']))
        $cfg['spothole_home_node'] = $d['spothole_home_node'];
    $cfg['spothole_cluster_call'] =
        strtoupper(trim((string)$cfg['spothole_cluster_call']));
    if (!fpspot_spothole_valid_cluster_call($cfg['spothole_cluster_call']))
        $cfg['spothole_cluster_call'] = $d['spothole_cluster_call'];
    $cfg['spothole_cluster_password'] =
        fpspot_secret_trim($cfg['spothole_cluster_password']);
    return $cfg;
}
// Hostname/IP, optionally ssl:// or tls:// prefixed. No spaces,
// slashes, ports or shell/telnet metacharacters.
function fpspot_cluster_valid_host($host) {
    $host = trim((string)$host);
    if ($host === '') return true; // blank = relay unconfigured
    return (bool)preg_match(
        '#^(ssl://|tls://)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$#',
        $host) && strpos($host, '..') === false;
}
// Spothole upstream home node: host[:port] (default port 7300
// is Spothole's; we store what the admin typed). No scheme.
function fpspot_spothole_valid_home_node($node) {
    $node = trim((string)$node);
    if ($node === '') return false;
    if (!preg_match('#^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:([0-9]{1,5}))?$#',
            $node, $m))
        return false;
    if (strpos($node, '..') !== false) return false;
    return !isset($m[3]) || ((int)$m[3] >= 1 && (int)$m[3] <= 65535);
}
// Spothole upstream credential callsign: blank (= derive the
// spotter/de_call) or a callsign with optional -SSID (W8PIG-3).
function fpspot_spothole_valid_cluster_call($call) {
    $call = strtoupper(trim((string)$call));
    if ($call === '') return true;
    return (bool)preg_match(
        '/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(-[A-Z0-9]{1,4})?$/', $call);
}
// Base callsign for the upstream match: strip -SSID / portable.
function fpspot_spothole_base_call($call) {
    $call = fpspot_normalise_callsign($call);
    $call = preg_replace('/-[A-Z0-9]+$/', '', $call);
    $call = preg_replace('#/.*$#', '', $call);
    return $call;
}
// Comma-separated exempt callsigns -> clean "CALL,CALL" list;
// entries that are not callsigns are dropped.
function fpspot_cluster_clean_exempt($list) {
    $out = array();
    foreach (explode(',', (string)$list) as $entry) {
        $c = fpspot_normalise_callsign($entry);
        if ($c !== '' && fpspot_valid_callsign($c)
            && !in_array($c, $out, true)) $out[] = $c;
    }
    return implode(',', $out);
}
// Validate admin form input against current effective settings.
// Returns [cleanSettings, errors[]]. Password: blank keeps the
// current one; 'clear_password' wipes it. The password value
// itself is never put in an error message.
function fpspot_cluster_validate_settings($in, $current) {
    $errors = array();
    $clean = $current;
    foreach (array('enabled','test_mode','tls_verify') as $k)
        $clean[$k] = !empty($in[$k]) && $in[$k] !== '0';
    $transport = isset($in['transport']) ? (string)$in['transport'] : 'telnet';
    if (!in_array($transport, array('telnet','dxsummit','spothole'), true))
        $errors[] = 'Transport must be telnet, dxsummit or spothole.';
    else $clean['transport'] = $transport;
    $host = trim(isset($in['host']) ? (string)$in['host'] : '');
    if (!fpspot_cluster_valid_host($host))
        $errors[] = 'Host must be a hostname/IP, optionally with an ssl:// or tls:// prefix (no port, no spaces).';
    else $clean['host'] = $host;
    $port = isset($in['port']) ? trim((string)$in['port']) : '';
    if (!preg_match('/^\d+$/', $port) || (int)$port < 1 || (int)$port > 65535)
        $errors[] = 'Port must be a number from 1 to 65535.';
    else $clean['port'] = (int)$port;
    $mode = isset($in['spotter_mode']) ? (string)$in['spotter_mode'] : '';
    if (!in_array($mode, array('member','fixed'), true))
        $errors[] = 'Spotter mode must be member or fixed.';
    else $clean['spotter_mode'] = $mode;
    $fixed = fpspot_normalise_callsign(
        isset($in['fixed_call']) ? $in['fixed_call'] : '');
    if (!fpspot_valid_callsign($fixed))
        $errors[] = 'Fixed spotter callsign does not look like a valid callsign.';
    else $clean['fixed_call'] = $fixed;
    $mins = isset($in['min_interval']) ? trim((string)$in['min_interval']) : '';
    if (!preg_match('/^\d+$/', $mins) || (int)$mins > 1440)
        $errors[] = 'Rate-limit minutes must be a number from 0 to 1440.';
    else $clean['min_interval'] = (int)$mins;
    $exemptRaw = isset($in['rate_exempt']) ? (string)$in['rate_exempt'] : '';
    $clean['rate_exempt'] = fpspot_cluster_clean_exempt($exemptRaw);
    foreach (explode(',', $exemptRaw) as $entry) {
        $c = fpspot_normalise_callsign($entry);
        if ($c !== '' && !fpspot_valid_callsign($c))
            $errors[] = 'Rate-exempt entry "' . $c . '" is not a valid callsign.';
    }
    if (!empty($in['clear_password'])) {
        $clean['password'] = '';
    } elseif (isset($in['password']) && (string)$in['password'] !== '') {
        // No newlines/control chars: it goes out on a telnet line.
        if (preg_match('/[\x00-\x1F\x7F]/', (string)$in['password']))
            $errors[] = 'Password must not contain control characters.';
        else $clean['password'] = (string)$in['password'];
    } // blank password field = keep current, never echoed back
    // Spothole fields. Missing keys (older callers/tests) keep
    // the current values; secrets are write-only like the node
    // password: blank keeps, clear checkbox wipes, never echoed.
    if (isset($in['spothole_home_node'])) {
        $node = trim((string)$in['spothole_home_node']);
        if ($node === '') $node = 'spothole.app:7300';
        if (!fpspot_spothole_valid_home_node($node))
            $errors[] = 'Spothole home node must be host[:port] (e.g. spothole.app:7300).';
        else $clean['spothole_home_node'] = $node;
    }
    if (isset($in['spothole_cluster_call'])) {
        $cc = strtoupper(trim((string)$in['spothole_cluster_call']));
        if (!fpspot_spothole_valid_cluster_call($cc))
            $errors[] = 'Spothole cluster callsign must be blank or a callsign with optional -SSID (e.g. W8PIG-3).';
        else $clean['spothole_cluster_call'] = $cc;
    }
    foreach (array('spothole_api_key' => 'Spothole API key',
                   'spothole_cluster_password' =>
                       'Spothole cluster password') as $k => $label) {
        if (!empty($in['clear_' . $k])) {
            $clean[$k] = '';
        } elseif (isset($in[$k])
            && fpspot_secret_trim($in[$k]) !== '') {
            $secret = fpspot_secret_trim($in[$k]);
            if (preg_match('/[\x00-\x1F\x7F]/', $secret))
                $errors[] = $label . ' must not contain control characters.';
            else $clean[$k] = $secret;
        } // blank/whitespace = keep current
    }
    // Discord fields. Missing keys (older callers/tests) keep
    // current values; webhook URL write-only like the secrets
    // above: blank keeps, clear checkbox wipes, never echoed
    // (not even in an error message).
    if (array_key_exists('discord_enabled', $in))
        $clean['discord_enabled'] = !empty($in['discord_enabled'])
            && $in['discord_enabled'] !== '0';
    if (isset($in['discord_events'])) {
        if (!in_array((string)$in['discord_events'],
                array('new','new_qsy','new_qsy_qrt'), true))
            $errors[] = 'Discord events must be new, new+QSY, or new+QSY+QRT.';
        else $clean['discord_events'] = (string)$in['discord_events'];
    }
    if (!empty($in['clear_discord_webhook_url'])) {
        $clean['discord_webhook_url'] = '';
    } elseif (isset($in['discord_webhook_url'])
        && fpspot_secret_trim($in['discord_webhook_url']) !== '') {
        $url = fpspot_secret_trim($in['discord_webhook_url']);
        if (!fpspot_discord_valid_webhook_url($url))
            $errors[] = 'Discord webhook URL must look like https://discord.com/api/webhooks/<id>/<token> (channel Settings > Integrations > Webhooks).';
        else $clean['discord_webhook_url'] = $url;
    } // blank = keep current
    return array($clean, $errors);
}
// Save admin settings (admin check inside, like hunt chat
// settings). Returns [status, message, effectiveSettings].
function fpspot_cluster_save_settings(PDO $pdo, $user, $in, $now = null) {
    if (!$user) return array('logged_out', 'Log in first.',
        fpspot_cluster_settings($pdo));
    if (!fpspot_is_admin($pdo, $user))
        return array('forbidden', 'Admins only.',
            fpspot_cluster_settings($pdo));
    $now = $now === null ? time() : (int)$now;
    list($clean, $errors) = fpspot_cluster_validate_settings(
        $in, fpspot_cluster_settings($pdo));
    if ($errors)
        return array('invalid', implode(' ', $errors),
            fpspot_cluster_settings($pdo));
    try {
        fpspot_cluster_ensure_settings_table($pdo);
        $stmt = $pdo->prepare("INSERT INTO spot_cluster_settings
            (key,value,updated_at,updated_by) VALUES (:k,:v,:now,:by)
            ON CONFLICT(key) DO UPDATE SET value=:v,
            updated_at=:now, updated_by=:by");
        foreach (fpspot_cluster_setting_keys() as $k) {
            $v = is_bool($clean[$k]) ? ($clean[$k] ? '1' : '0')
                : (string)$clean[$k];
            $stmt->execute(array(':k' => $k, ':v' => $v,
                ':now' => $now, ':by' => $user['call']));
        }
    } catch (Exception $e) {
        return array('error', 'Settings could not be saved (read-only DB?).',
            fpspot_cluster_settings($pdo));
    }
    return array('saved', 'Cluster relay settings saved - they apply '
        . 'immediately to spot and hunt/chase.',
        fpspot_cluster_settings($pdo));
}
// Delete DB rows: effective settings return to config defaults.
function fpspot_cluster_reset_settings(PDO $pdo, $user) {
    if (!$user) return array('logged_out', 'Log in first.',
        fpspot_cluster_settings($pdo));
    if (!fpspot_is_admin($pdo, $user))
        return array('forbidden', 'Admins only.',
            fpspot_cluster_settings($pdo));
    try {
        if (fpspot_cluster_table_exists($pdo))
            $pdo->exec("DELETE FROM spot_cluster_settings");
    } catch (Exception $e) {
        return array('error', 'Settings could not be reset.',
            fpspot_cluster_settings($pdo));
    }
    return array('saved', 'Cluster relay settings reset to config defaults.',
        fpspot_cluster_settings($pdo));
}
// Who logs in to the node for this actor under these settings?
function fpspot_cluster_login_call($cfg, $actorCall) {
    return $cfg['spotter_mode'] === 'member'
        ? fpspot_normalise_callsign($actorCall)
        : fpspot_normalise_callsign($cfg['fixed_call']);
}

// Connect + log in, with hardened session verification.
// Returns [sockOrNull, status, detail, sessionText] where
// status is 'ok' (verified session, sock open), 'failed' or
// 'rejected' (sock closed). Shared by the relay and the admin
// Test-connection button so both judge a node identically.
function fpspot_cluster_open_session($cfg, $loginCall) {
    $host = trim((string)$cfg['host']);
    $port = (int)$cfg['port'];
    $errDetail = '';
    $sock = fpspot_cluster_connect($host, $port,
        (int)$cfg['connect_timeout'], $errDetail,
        !empty($cfg['tls_verify']));
    if (!$sock) {
        return array(null, 'failed',
            'Connect to ' . $host . ':' . $port . ' failed: ' . $errDetail,
            '');
    }
    stream_set_blocking($sock, false);
    $readSecs = max(1, (int)$cfg['read_timeout']);
    try {
        // Greeting / login prompt variants: "login:", "callsign:",
        // "Please enter your callsign", a welcome banner, or a
        // node prompt. Some nodes say nothing until they get a
        // callsign, so we send it even without a greeting - but
        // success requires recognisable cluster text.
        $greeting = fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_greeting_stop());
        if (!fpspot_cluster_session_evidence($greeting))
            $greeting .= fpspot_cluster_read_session($sock, microtime(true) + 1, fpspot_cluster_greeting_stop());
        fwrite($sock, $loginCall . "\r\n");
        $after = fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_after_login_stop());
        if ((string)$cfg['password'] !== '' && stripos($after, 'password') !== false) {
            fwrite($sock, (string)$cfg['password'] . "\r\n");
            $after .= fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_after_login_stop());
        }
        $session = $greeting . $after;
        if (!fpspot_cluster_session_evidence($session)) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            return array(null, 'failed',
                fpspot_cluster_no_session_detail($host, $port, $session),
                $session);
        }
        // FunkerPortal answers a refused club call with
        // "[ERROR] This Callsign is invalid, please try again:"
        // - 'invalid' + 'callsign' in either order counts.
        if (preg_match('/\b(not registered|login failed|access denied|invalid callsign|unknown callsign|callsign is invalid|invalid.*callsign)\b/i', $after)) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            return array(null, 'rejected',
                'Node refused login ' . $loginCall . ' at ' . $host . ':' . $port
                . ': ' . fpspot_cluster_quote($after), $session);
        }
        return array($sock, 'ok',
            'Verified cluster session, logged in as ' . $loginCall
            . ' at ' . $host . ':' . $port . '.', $session);
    } catch (Exception $e) {
        @fclose($sock);
        return array(null, 'failed', 'Relay error: ' . $e->getMessage(), '');
    }
}

// --- DX Summit web-spot transport ----------------------------
// Verified from dxsummit.fi's own JS 2026-12-13: POST JSON
// {de_call, dx_call, frequency (kHz string), info} to
// https://www.dxsummit.fi/api/v1/spots; success = JSON
// {"status":"ok"}, any other status is an error message.
// Web-submitted spots propagate to the cluster network with a
// '-@' spotter suffix. The endpoint is undocumented, so keep
// the rate limit, identify ourselves in the User-Agent, and
// treat any surprise response as failed/rejected, never sent.
// $http is injectable for tests: callable($method,$url,$body,
// $headers,$timeout) -> [httpCode, responseBody, errorString].
function fpspot_dxsummit_url() {
    return defined('FPSPOT_DXSUMMIT_URL') && FPSPOT_DXSUMMIT_URL !== ''
        ? (string)FPSPOT_DXSUMMIT_URL
        : 'https://www.dxsummit.fi/api/v1/spots';
}
function fpspot_dxsummit_payload($spot, $deCall) {
    return array(
        'de_call' => fpspot_normalise_callsign($deCall),
        'dx_call' => fpspot_normalise_callsign($spot['callsign']),
        'frequency' => number_format((float)$spot['freq_khz'], 1, '.', ''),
        // DX Summit info field takes more than the classic
        // 30-char cluster comment; cap ~60, sanitised.
        'info' => fpspot_cluster_comment($spot, 60),
    );
}
// Generic HTTPS helper shared by DX Summit + Spothole.
// Prefer cURL when the host provides it: it sends a proper
// POST body with Content-Length. The PHP stream wrapper is
// the fallback, also with an explicit Content-Length -
// without one some servers (Spothole behind nginx, live
// 2026-12-13) authenticated the request but saw no body
// fields at all and answered 422 'must be provided'.
// $http injection in tests bypasses this entirely.
function fpspot_https_transport($curlAvailable = null) {
    if ($curlAvailable === null)
        $curlAvailable = function_exists('curl_init');
    return $curlAvailable ? 'curl' : 'stream';
}
// Normalise outgoing headers: strip CR/LF from every line
// (secret values included), drop any caller Content-Length /
// Expect, then add the exact Content-Length for a body.
// For cURL also send 'Expect:' to suppress 100-continue.
function fpspot_http_prepare_headers($body, $headers,
        $forCurl = false) {
    $out = array();
    foreach ((array)$headers as $h) {
        $h = rtrim(str_replace(array("\r", "\n"), '', (string)$h));
        if ($h === '') continue;
        if (preg_match('/^(content-length|expect)\s*:/i', $h)) continue;
        $out[] = $h;
    }
    if ($body !== null)
        $out[] = 'Content-Length: ' . strlen((string)$body);
    if ($forCurl) $out[] = 'Expect:';
    return $out;
}
function fpspot_https_http_curl($method, $url, $body, $headers,
        $timeout) {
    $ch = curl_init($url);
    if ($ch === false)
        return array(0, '', 'HTTPS request failed (cURL init)');
    $timeout = max(1, (int)$timeout);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper((string)$method),
        CURLOPT_HTTPHEADER => fpspot_http_prepare_headers(
            $body, $headers, true),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
    ));
    if ($body !== null)
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$body);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errNo = curl_errno($ch);
    $err = $errNo ? curl_error($ch) : '';
    curl_close($ch);
    if ($resp === false)
        return array($code, '', $err !== '' ? $err
            : 'HTTPS request failed (no detail from cURL)');
    return array($code, (string)$resp, '');
}
function fpspot_https_http_stream($method, $url, $body, $headers,
        $timeout) {
    $ctx = stream_context_create(array(
        'http' => array(
            'method' => $method,
            'header' => implode("\r\n",
                fpspot_http_prepare_headers($body, $headers)),
            'content' => $body === null ? '' : (string)$body,
            'timeout' => max(1, (int)$timeout),
            'ignore_errors' => true, // we read the status ourselves
        ),
        'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
    ));
    $warning = '';
    set_error_handler(function ($no, $msg) use (&$warning) {
        $warning = $msg; return true;
    });
    $resp = file_get_contents($url, false, $ctx);
    restore_error_handler();
    $code = 0;
    if (isset($http_response_header[0])
        && preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m))
        $code = (int)$m[1];
    if ($resp === false)
        return array($code, '', $warning !== '' ? $warning
            : 'HTTPS request failed (no detail from PHP)');
    return array($code, $resp, '');
}
function fpspot_https_http($method, $url, $body, $headers, $timeout) {
    if (fpspot_https_transport() === 'curl')
        return fpspot_https_http_curl(
            $method, $url, $body, $headers, $timeout);
    return fpspot_https_http_stream(
        $method, $url, $body, $headers, $timeout);
}
// Back-compat name: DX Summit + Spothole both use the generic
// helper above.
function fpspot_dxsummit_http($method, $url, $body, $headers, $timeout) {
    return fpspot_https_http($method, $url, $body, $headers, $timeout);
}
function fpspot_dxsummit_headers($contentType = 'application/json') {
    // Browser-like headers (their own page sends Referer/Origin;
    // a bare script POST may be refused) + identifying UA.
    return array(
        'Content-Type: ' . $contentType,
        'Accept: application/json, text/plain, */*',
        'Referer: https://www.dxsummit.fi/',
        'Origin: https://www.dxsummit.fi',
        'User-Agent: FlyingPigsSpot/1.0 (Flying Pigs QRP Club spotting page; https://fpqrp.org/spot/)',
    );
}
// One POST attempt. Returns [code, body, error, statusField].
function fpspot_dxsummit_attempt($http, $payload, $formEncoded) {
    $body = $formEncoded ? http_build_query($payload)
                         : json_encode($payload);
    if ($body === false || $body === '')
        return array(0, '', 'JSON encoding failed ('
            . json_last_error_msg() . ')', '', true);
    list($code, $resp, $err) = call_user_func($http, 'POST',
        fpspot_dxsummit_url(), $body,
        fpspot_dxsummit_headers($formEncoded
            ? 'application/x-www-form-urlencoded'
            : 'application/json'), 8);
    $data = json_decode((string)$resp, true);
    $status = is_array($data) && isset($data['status'])
        ? (string)$data['status'] : '';
    return array((int)$code, (string)$resp, (string)$err, $status, false);
}
// Short quoted summary of one attempt for the relay log:
// HTTP code + sanitised/truncated body or transport error.
function fpspot_dxsummit_attempt_summary($label, $att) {
    list($code, $resp, $err, $status) = $att;
    $what = $err !== '' ? $err
        : ($resp !== '' ? $resp : '(empty body)');
    return $label . ' HTTP ' . ($code > 0 ? $code : '?') . ': '
        . fpspot_cluster_quote($what, 140);
}
// Submit one spot. Returns [status, detail]:
// sent|rejected|failed. Never throws.
function fpspot_dxsummit_submit($spot, $deCall, $http = null) {
    if ($http === null) $http = 'fpspot_dxsummit_http';
    $payload = fpspot_dxsummit_payload($spot, $deCall);
    $att = fpspot_dxsummit_attempt($http, $payload, false);
    list($code, $resp, $err, $status) = $att;
    if (!empty($att[4]))
        return array('failed', 'DX Summit payload could not be '
            . 'encoded: ' . $err . '; spot not sent.');
    if ($code >= 200 && $code < 300 && $status === 'ok')
        return array('sent', 'Sent via DX Summit (dxsummit.fi) as '
            . $payload['de_call']
            . ' (web spot; propagates to the cluster network).');
    // A 4xx (or PHP's opaque "HTTP request failed!" on a
    // non-2xx) may mean the endpoint wants form encoding
    // rather than JSON - retry once form-encoded. Live
    // 2026-12-13: JSON POST died exactly that way while the
    // GET reachability check passed.
    $retryable = ($code >= 400 && $code < 500)
        || ($err !== '' && stripos($err, 'HTTP request failed') !== false);
    if ($retryable) {
        $att2 = fpspot_dxsummit_attempt($http, $payload, true);
        list($code2, $resp2, $err2, $status2) = $att2;
        if ($code2 >= 200 && $code2 < 300 && $status2 === 'ok')
            return array('sent', 'Sent via DX Summit (dxsummit.fi) as '
                . $payload['de_call'] . ' (form-encoded retry after '
                . fpspot_dxsummit_attempt_summary('JSON', $att)
                . '; web spot; propagates to the cluster network).');
        if ($status2 !== '' && $status2 !== 'ok')
            return array('rejected', 'DX Summit rejected the spot as '
                . $payload['de_call'] . ' (form-encoded retry): '
                . fpspot_cluster_quote($status2, 160) . ' ['
                . fpspot_dxsummit_attempt_summary('JSON', $att) . ']');
        return array('failed', 'DX Summit POST failed both encodings: '
            . fpspot_dxsummit_attempt_summary('JSON', $att) . '; '
            . fpspot_dxsummit_attempt_summary('form', $att2)
            . '; spot not sent.');
    }
    if ($err !== '' || $code === 0)
        return array('failed', 'DX Summit HTTPS POST failed: '
            . fpspot_dxsummit_attempt_summary('JSON', $att)
            . '; spot not sent.');
    if ($status !== '' && $status !== 'ok')
        return array('rejected', 'DX Summit rejected the spot as '
            . $payload['de_call'] . ': '
            . fpspot_cluster_quote($status, 160)
            . ' (HTTP ' . $code . ')');
    return array('failed', 'DX Summit answered '
        . fpspot_dxsummit_attempt_summary('JSON', $att)
        . ' with no recognisable status; spot not sent.');
}
// Test-mode / Test-connection check: payload is validated and
// the endpoint's reachability probed with a GET only - NO spot
// is ever submitted. Returns [status, detail, excerpt].
function fpspot_dxsummit_test($spot, $deCall, $http = null) {
    if ($http === null) $http = 'fpspot_dxsummit_http';
    $payload = fpspot_dxsummit_payload($spot, $deCall);
    if (!fpspot_valid_callsign($payload['de_call'])
        || !fpspot_valid_callsign($payload['dx_call'])
        || (float)$payload['frequency'] <= 0)
        return array('failed', 'DX Summit payload would be invalid ('
            . 'de_call ' . $payload['de_call'] . ', dx_call '
            . $payload['dx_call'] . ', frequency '
            . $payload['frequency'] . '); no spot submitted.', '');
    list($code, $resp, $err) = call_user_func($http, 'GET',
        fpspot_dxsummit_url(), null, fpspot_dxsummit_headers(), 8);
    if ($err !== '' || $code === 0)
        return array('failed', 'DX Summit endpoint unreachable: '
            . fpspot_sanitise_comment($err !== '' ? $err
                : 'no HTTP response', 180) . '; no spot submitted.', '');
    if ($code >= 200 && $code < 500)
        return array('test_ok', 'DX Summit endpoint reachable (HTTP '
            . $code . '), payload valid as ' . $payload['de_call']
            . '; no spot submitted (test).',
            fpspot_sanitise_comment($resp, 200));
    return array('failed', 'DX Summit endpoint answered HTTP ' . $code
        . '; no spot submitted.', fpspot_sanitise_comment($resp, 200));
}

// --- Spothole API transport ----------------------------------
// Verified from Spothole's OpenAPI 2026-12-13: POST JSON
// {spot:{dx_call,de_call,freq (Hz),time (epoch),mode,comment,
// activities:['QRP']}, handling:{upstream_providers:['Cluster'],
// upstream_credentials:{Cluster:{home_node,callsign,password}}}}
// to https://spothole.app/api/v3/spot with an X-API-Key header
// (key issued by the server owner). 201 "OK" = accepted;
// NOTE the /api/v3: the OpenAPI server is v3, and the v1
// compatibility handler wraps the whole request body as
// {"spot": body} - posting our nested {spot,handling} payload
// to /api/v1/spot made it spot.spot and every required field
// looked missing (live 422, 2026-12-13). Do not "fix" to v1.
// 401 = API key/CAPTCHA, 403 = not allowed, 422 = validation.
// CRITICAL: upstream propagation to the cluster network needs
// Cluster credentials - home_node host[:port] (default 7300),
// a credential callsign (SSID allowed, base must match de_call)
// and its password on that home node. Without them the spot
// still lands on Spothole but does NOT reach the cluster, and
// the log says so. That is why fixed (W8PIG) spotter mode is
// the upstream setup: in member mode de_call changes per
// member and can never match the W8PIG credential.
// $http injectable for tests, same shape as DX Summit's.
function fpspot_spothole_url() {
    return defined('FPSPOT_SPOTHOLE_URL') && FPSPOT_SPOTHOLE_URL !== ''
        ? (string)FPSPOT_SPOTHOLE_URL
        : 'https://spothole.app/api/v3/spot';
}
function fpspot_spothole_options_url() {
    $url = fpspot_spothole_url();
    if (preg_match('#/spot$#', $url))
        return preg_replace('#/spot$#', '/options', $url);
    return rtrim($url, '/') . '/options';
}
// Our modes -> Spothole mode enum (CW,SSB,AM,FM,FT8,FT4,RTTY,
// DATA,...). Anything digital/other collapses to DATA.
function fpspot_spothole_mode($mode) {
    $m = strtoupper(trim((string)$mode));
    if (in_array($m, array('CW','SSB','AM','FM','FT8','FT4','RTTY'), true))
        return $m;
    return 'DATA'; // PSK, SSTV, DIGITAL, OTHER, unknown
}
// Upstream Cluster decision for this de_call. Returns
// [included, credentialCall]. Included only when a cluster
// password is set AND the credential base matches de_call;
// blank credential call derives de_call itself.
function fpspot_spothole_upstream($cfg, $deCall) {
    $de = fpspot_normalise_callsign($deCall);
    $cred = isset($cfg['spothole_cluster_call'])
        && trim((string)$cfg['spothole_cluster_call']) !== ''
        ? strtoupper(trim((string)$cfg['spothole_cluster_call'])) : $de;
    $included = isset($cfg['spothole_cluster_password'])
        && fpspot_secret_trim($cfg['spothole_cluster_password']) !== ''
        && fpspot_spothole_base_call($cred)
            === fpspot_spothole_base_call($de);
    return array($included, $cred);
}
// Returns [payload, upstreamIncluded].
function fpspot_spothole_payload($spot, $deCall, $cfg, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $de = fpspot_normalise_callsign($deCall);
    list($upstream, $cred) = fpspot_spothole_upstream($cfg, $de);
    $payload = array('spot' => array(
        'dx_call' => fpspot_normalise_callsign($spot['callsign']),
        'de_call' => $de,
        'freq' => (int)round((float)$spot['freq_khz'] * 1000),
        'time' => $now,
        'mode' => fpspot_spothole_mode($spot['mode']),
        'comment' => fpspot_cluster_comment($spot, 60),
        'activities' => array('QRP'),
    ));
    if ($upstream) {
        $payload['handling'] = array(
            'upstream_providers' => array('Cluster'),
            'upstream_credentials' => array('Cluster' => array(
                'home_node' => trim((string)$cfg['spothole_home_node']),
                'callsign' => $cred,
                'password' => fpspot_secret_trim($cfg['spothole_cluster_password']),
            )),
        );
    }
    return array($payload, $upstream);
}
function fpspot_spothole_headers($cfg) {
    $headers = array(
        'Content-Type: application/json',
        'Accept: application/json, text/plain, */*',
        'User-Agent: FlyingPigsSpot/1.0 (Flying Pigs QRP Club spotting page; https://fpqrp.org/spot/)',
    );
    if (isset($cfg['spothole_api_key'])
        && fpspot_secret_header_value($cfg['spothole_api_key']) !== '')
        $headers[] = 'X-API-Key: '
            . fpspot_secret_header_value($cfg['spothole_api_key']);
    return $headers;
}
// Secrets must never reach the relay log, even if a server
// error body echoes them back at us.
function fpspot_spothole_redact($text, $cfg) {
    foreach (array('spothole_api_key','spothole_cluster_password') as $k) {
        if (!isset($cfg[$k])) continue;
        foreach (array_unique(array((string)$cfg[$k],
                fpspot_secret_trim($cfg[$k]),
                fpspot_secret_header_value($cfg[$k]))) as $secret) {
            if ($secret !== '')
                $text = str_replace($secret, '[redacted]', (string)$text);
        }
    }
    return (string)$text;
}
// Diagnostic for a rejected spot: payload size + key names
// only (no values, no secrets), so the log proves what shape
// was POSTed when a server claims fields were missing.
function fpspot_spothole_payload_diag($payload, $body) {
    $spotKeys = isset($payload['spot']) && is_array($payload['spot'])
        ? implode(',', array_keys($payload['spot'])) : '';
    return ' [payload ' . strlen((string)$body) . ' bytes; keys '
        . implode(',', array_keys((array)$payload))
        . '; spot keys ' . $spotKeys . ']';
}
// Full sent payload for the admin relay log (Wayne asked to
// see what was sent): JSON verbatim except secrets - cluster
// password redacted by value and by field pattern, API key is
// a header and never in the payload. Truncated ~500 chars.
function fpspot_spothole_payload_log($json, $cfg) {
    $safe = fpspot_spothole_redact((string)$json, $cfg);
    $safe = preg_replace('/"password"\s*:\s*"[^"]*"/',
        '"password":"[redacted]"', $safe);
    if (strlen($safe) > 500)
        $safe = substr($safe, 0, 500) . '...[truncated]';
    return ' [sent payload: ' . $safe . ']';
}
// Spothole answers POST /spot with a JSON string body:
// 201 "OK" = accepted AND upstream submission succeeded;
// 201 "Warning - ... The spot was saved to Spothole only."
// = upstream failed, spot kept on Spothole alone (add.py).
// A bare 201 therefore does NOT mean the spot reached the
// cluster - only the body text decides. Unwrap the JSON
// string (tolerating a bare/unquoted body) for comparison.
function fpspot_spothole_response_text($body) {
    $body = trim((string)$body);
    if ($body === '') return '';
    $decoded = json_decode($body, true);
    if (is_string($decoded)) return trim($decoded);
    return trim($body, " \t\n\r\0\x0B\"'");
}
// Submit one spot. Returns [status, detail]:
// sent|rejected|failed. Never throws, never logs secrets.
function fpspot_spothole_submit($spot, $deCall, $cfg, $now = null,
        $http = null) {
    if ($http === null) $http = 'fpspot_dxsummit_http'; // generic HTTPS
    if (!isset($cfg['spothole_api_key'])
        || fpspot_secret_header_value($cfg['spothole_api_key']) === '')
        return array('failed', 'Spothole API key not configured - '
            . 'set it in admin relay settings (key is issued by the '
            . 'Spothole server owner); spot not sent.');
    list($payload, $upstream) =
        fpspot_spothole_payload($spot, $deCall, $cfg, $now);
    $de = $payload['spot']['de_call'];
    $json = json_encode($payload);
    if ($json === false || $json === '')
        return array('failed', 'Spothole payload could not be '
            . 'JSON-encoded (' . json_last_error_msg()
            . '); spot not sent.');
    list($code, $resp, $err) = call_user_func($http, 'POST',
        fpspot_spothole_url(), $json,
        fpspot_spothole_headers($cfg), 8);
    $code = (int)$code;
    $body = fpspot_spothole_redact((string)$resp, $cfg);
    $err = fpspot_spothole_redact((string)$err, $cfg);
    $respText = fpspot_spothole_response_text($body);
    $respLog = ' [response: '
        . fpspot_cluster_quote($body !== '' ? $body : '(empty body)', 200)
        . ']';
    // Only a 2xx whose body text is exactly "OK" counts as
    // sent. A 201 "Warning - ..." means Spothole saved the
    // spot locally but upstream Cluster submission failed,
    // so the spot never reached the cluster network.
    if ($code >= 200 && $code < 300
            && strcasecmp($respText, 'OK') === 0) {
        if ($upstream)
            return array('sent', 'Sent via Spothole as ' . $de
                . ' (+ upstream Cluster via '
                . trim((string)$cfg['spothole_home_node']) . ').'
                . $respLog
                . fpspot_spothole_payload_log($json, $cfg));
        return array('sent', 'Sent via Spothole as ' . $de
            . '; sent to Spothole only, no upstream Cluster '
            . "(credentials missing/mismatch \xe2\x80\x94 member mode needs "
            . 'fixed spotter).'
            . $respLog
            . fpspot_spothole_payload_log($json, $cfg));
    }
    if ($code >= 200 && $code < 300) {
        // 201 Warning / any other 2xx body: saved on Spothole
        // at best, NOT propagated. 'failed' (not 'rejected':
        // Spothole accepted the spot itself, upstream failed),
        // so the rate limit does not block a retry.
        return array('failed', 'Spothole upstream failed as ' . $de
            . ' (HTTP ' . $code . '): '
            . fpspot_cluster_quote(
                $respText !== '' ? $respText : '(empty body)', 300)
            . $respLog
            . fpspot_spothole_payload_log($json, $cfg)
            . '; spot not sent to the cluster.');
    }
    if (in_array($code, array(401, 403, 422), true))
        return array('rejected', 'Spothole rejected the spot as ' . $de
            . ' (HTTP ' . $code . '): '
            . fpspot_cluster_quote($body !== '' ? $body : '(empty body)', 160)
            . fpspot_spothole_payload_diag($payload, $json)
            . fpspot_spothole_payload_log($json, $cfg)
            . '; spot not sent.');
    $what = $err !== '' ? $err : ($body !== '' ? $body : '(empty body)');
    return array('failed', 'Spothole POST failed (HTTP '
        . ($code > 0 ? $code : '?') . '): '
        . fpspot_cluster_quote($what, 160)
        . fpspot_spothole_payload_log($json, $cfg)
        . '; spot not sent.');
}
// Best-effort summary of a GET /options body: add_allowed,
// spot_submit_providers (Cluster present?) and activities
// (QRP present?), wherever they sit in the JSON. '' if the
// body is not parseable - reachability is the real test.
function fpspot_spothole_options_summary($resp) {
    $data = json_decode((string)$resp, true);
    if (!is_array($data)) return '';
    $found = array();
    $walk = function ($node) use (&$walk, &$found) {
        if (!is_array($node)) return;
        foreach ($node as $k => $v) {
            $key = strtolower((string)$k);
            if ($key === 'add_allowed' && !isset($found['add_allowed']))
                $found['add_allowed'] = $v;
            if (strpos($key, 'spot_submit_providers') !== false
                && !isset($found['providers']))
                $found['providers'] = $v;
            if ($key === 'activities' && !isset($found['activities']))
                $found['activities'] = $v;
            if (is_array($v)) $walk($v);
        }
    };
    $walk($data);
    $notes = array();
    if (isset($found['add_allowed']))
        $notes[] = 'add_allowed=' . ($found['add_allowed']
            ? 'true' : 'false (spots may be refused)');
    foreach (array('providers' => 'spot_submit_providers',
                   'activities' => 'activities') as $k => $label) {
        if (!isset($found[$k])) continue;
        $names = array();
        $vals = is_array($found[$k]) ? $found[$k] : array($found[$k]);
        foreach ($vals as $v) {
            if (is_string($v)) $names[] = $v;
            elseif (is_array($v)) {
                foreach (array('name','id','provider','activity') as $f)
                    if (isset($v[$f]) && is_string($v[$f])) {
                        $names[] = $v[$f]; break;
                    }
            }
        }
        if ($names)
            $notes[] = $label . ': '
                . fpspot_sanitise_comment(implode(', ', $names), 80);
    }
    return $notes ? ' Options: ' . implode('; ', $notes) . '.' : '';
}
// Test-mode / Test-connection check: GET /options reachability
// only - NO spot is ever submitted. test_ok means reachable;
// the detail always states API-key and upstream-credential
// presence so a missing key is obvious before going live.
// Returns [status, detail, excerpt].
function fpspot_spothole_test($spot, $deCall, $cfg, $http = null) {
    if ($http === null) $http = 'fpspot_dxsummit_http';
    $de = fpspot_normalise_callsign($deCall);
    $keySet = isset($cfg['spothole_api_key'])
        && fpspot_secret_header_value($cfg['spothole_api_key']) !== '';
    list($upstream, $cred) = fpspot_spothole_upstream($cfg, $de);
    $credNote = $upstream
        ? 'upstream Cluster credentials set (home node '
            . trim((string)$cfg['spothole_home_node'])
            . ', callsign ' . $cred . ')'
        : ((isset($cfg['spothole_cluster_password'])
                && fpspot_secret_trim($cfg['spothole_cluster_password']) !== '')
            ? 'upstream Cluster credential mismatch (callsign ' . $cred
                . ' base does not match spotter ' . $de
                . ' - fixed spotter mode needed for upstream)'
            : 'upstream Cluster credentials missing (no cluster '
                . 'password set - spots would go to Spothole only)');
    $keyNote = $keySet ? 'API key set'
        : 'API key NOT configured (a real relay will fail until '
            . 'the key from the Spothole server owner is saved)';
    list($code, $resp, $err) = call_user_func($http, 'GET',
        fpspot_spothole_options_url(), null,
        fpspot_spothole_headers($cfg), 8);
    $code = (int)$code;
    $body = fpspot_spothole_redact((string)$resp, $cfg);
    $err = fpspot_spothole_redact((string)$err, $cfg);
    if ($err !== '' || $code === 0)
        return array('failed', 'Spothole options endpoint unreachable: '
            . fpspot_sanitise_comment($err !== '' ? $err
                : 'no HTTP response', 180)
            . '; ' . $keyNote . '; ' . $credNote
            . '; no spot submitted.', '');
    if ($code >= 200 && $code < 400)
        return array('test_ok', 'Spothole options endpoint reachable '
            . '(HTTP ' . $code . ') as ' . $de . '; ' . $keyNote
            . '; ' . $credNote . '.'
            . fpspot_spothole_options_summary($body)
            . ' No spot submitted (test).',
            fpspot_sanitise_comment($body, 200));
    return array('failed', 'Spothole options endpoint answered HTTP '
        . $code . ': ' . fpspot_cluster_quote(
            $body !== '' ? $body : '(empty body)', 140)
        . '; ' . $keyNote . '; ' . $credNote
        . '; no spot submitted.',
        fpspot_sanitise_comment($body, 200));
}

// Admin Test-connection: connect + login only with the given
// (possibly unsaved) settings, no spot sent, no rate limit,
// nothing written to the relay log. Returns [status, detail,
// sanitisedGreeting]. Caller (admin.php) enforces admin+CSRF.
function fpspot_cluster_test_connection($cfg, $actorCall, $http = null) {
    $cfg = fpspot_cluster_normalise_settings($cfg);
    if ($cfg['transport'] === 'spothole') {
        // GET /options reachability only; never posts a spot.
        $loginCall = fpspot_cluster_login_call($cfg, $actorCall);
        return fpspot_spothole_test(
            array('callsign' => $actorCall, 'freq_khz' => 7030,
                'fpn' => 0, 'mode' => 'CW', 'power_w' => null,
                'state' => '', 'comment' => 'test'),
            $loginCall, $cfg, $http);
    }
    if ($cfg['transport'] === 'dxsummit') {
        // Reachability + payload check only; never posts a spot.
        $loginCall = fpspot_cluster_login_call($cfg, $actorCall);
        return fpspot_dxsummit_test(
            array('callsign' => $actorCall, 'freq_khz' => 7030,
                'fpn' => 0, 'mode' => 'CW', 'power_w' => null,
                'state' => '', 'comment' => 'test'),
            $loginCall, $http);
    }
    if (trim((string)$cfg['host']) === '')
        return array('failed', 'No host set - enter a cluster host first.', '');
    $loginCall = fpspot_cluster_login_call($cfg, $actorCall);
    if (!fpspot_valid_callsign($loginCall))
        return array('failed', 'Login callsign "' . $loginCall
            . '" is not a valid callsign.', '');
    list($sock, $status, $detail, $session) =
        fpspot_cluster_open_session($cfg, $loginCall);
    if ($sock) { @fwrite($sock, "bye\r\n"); fclose($sock); }
    $greeting = fpspot_sanitise_comment($session, 400);
    if ($status === 'ok')
        $detail .= ' No spot was sent (test connection).';
    return array($status === 'ok' ? 'test_ok' : $status,
        $detail, $greeting);
}

// --- Discord webhook relay -----------------------------------
// Posts Sty self-spots (new/QSY/QRT per discord_events) and
// hunt Spot 'em to a Discord channel webhook. Independent of
// the cluster relay: works while cluster relay is off/test.
// The webhook URL is a secret (anyone holding it can post to
// the channel): write-only in admin, never displayed, and
// redacted from every log line / error. allowed_mentions
// parse=[] so a comment can never ping @everyone/@here/roles.
function fpspot_discord_valid_webhook_url($url) {
    $url = trim((string)$url);
    if ($url === '') return false;
    $p = parse_url($url);
    if (!$p || !isset($p['scheme'], $p['host'], $p['path']))
        return false;
    if (strtolower($p['scheme']) !== 'https') return false;
    if (!in_array(strtolower($p['host']), array('discord.com',
            'discordapp.com','canary.discord.com',
            'ptb.discord.com'), true)) return false;
    if (isset($p['user']) || isset($p['pass'])
        || isset($p['port']) || isset($p['query'])
        || isset($p['fragment'])) return false;
    return (bool)preg_match(
        '#^/api/webhooks/[0-9]+/[A-Za-z0-9._-]+/?$#', $p['path']);
}
function fpspot_discord_clean_events($v) {
    return in_array((string)$v,
        array('new','new_qsy','new_qsy_qrt'), true)
        ? (string)$v : 'new_qsy';
}
function fpspot_discord_event_allowed($events, $event) {
    $events = fpspot_discord_clean_events($events);
    if ($event === 'new') return true;
    if ($event === 'qsy') return $events !== 'new';
    if ($event === 'qrt') return $events === 'new_qsy_qrt';
    return false;
}
// Strip the webhook URL (and its token) out of any text bound
// for a log or message.
function fpspot_discord_redact($text, $url) {
    $text = (string)$text;
    $url = trim((string)$url);
    if ($url !== '') $text = str_replace($url, '[webhook]', $text);
    $text = preg_replace('#https://[a-z.]*discord(app)?\.com/api/webhooks/\S+#i',
        '[webhook]', $text);
    return $text;
}
function fpspot_discord_message($spot, $event = 'new') {
    $call = fpspot_normalise_callsign($spot['callsign']);
    $who = $call;
    $bits = array();
    if (!empty($spot['fpn']) && (int)$spot['fpn'] !== 0)
        $bits[] = 'FP ' . fpspot_fpn($spot['fpn']);
    if (!empty($spot['state']))
        $bits[] = strtoupper(trim((string)$spot['state']));
    if ($bits) $who .= ' (' . implode(', ', $bits) . ')';
    $freq = rtrim(rtrim(number_format(
        (float)$spot['freq_khz'], 1, '.', ''), '0'), '.');
    $line = "\xF0\x9F\x90\xB7 " . $who; // pig emoji
    if ($event === 'qrt') {
        $line .= ' QRT - off the list (was ' . $freq . ' kHz '
            . strtoupper(trim((string)$spot['mode'])) . ')';
    } else {
        if ($event === 'qsy') $line .= ' QSY';
        $line .= ' on ' . $freq . ' kHz '
            . strtoupper(trim((string)$spot['mode']));
        if (isset($spot['power_w']) && $spot['power_w'] !== null
            && $spot['power_w'] !== '') {
            $line .= ', ' . rtrim(rtrim(number_format(
                (float)$spot['power_w'], 1, '.', ''), '0'), '.') . 'W';
        }
        $comment = fpspot_sanitise_comment(
            isset($spot['comment']) ? $spot['comment'] : '', 80);
        // Escape Discord markdown in member text.
        $comment = str_replace(array('\\','*','_','~','|'),
            array('\\\\','\\*','\\_','\\~','\\|'), $comment);
        if ($comment !== '') $line .= ' - ' . $comment;
    }
    return $line . ' - https://fpqrp.org/spot/';
}
function fpspot_discord_payload($spot, $event = 'new') {
    return array(
        'username' => 'W8PIG Spots',
        'content' => fpspot_discord_message($spot, $event),
        'allowed_mentions' => array('parse' => array()),
    );
}
// Log to spot_relay_log WITHOUT touching spots.relay_status
// (that column belongs to the cluster relay result).
function fpspot_discord_log(PDO $pdo, $spot, $status, $detail,
        $command, $now) {
    try {
        $pdo->prepare("INSERT INTO spot_relay_log
            (spot_id, callsign, status, detail, command, created_at)
            VALUES (:s,:c,:st,:d,:cmd,:now)")
            ->execute(array(
                ':s' => isset($spot['id']) ? (int)$spot['id'] : null,
                ':c' => $spot['callsign'], ':st' => $status,
                ':d' => substr((string)$detail, 0, 1200),
                ':cmd' => substr((string)$command, 0, 200),
                ':now' => $now));
    } catch (Exception $e) { /* never block the spot */ }
}
// Post one spot event to Discord. Returns [status, message]:
// disabled / skipped (event not selected) / deduped /
// discord_sent / discord_failed. $http injectable for tests:
// callable($method,$url,$body,$headers,$timeout) ->
// [code, body, error]. $cfg override for tests.
function fpspot_discord_post(PDO $pdo, $spot, $event = 'new',
        $now = null, $http = null, $cfg = null) {
    $now = $now === null ? time() : (int)$now;
    if ($cfg === null) $cfg = fpspot_cluster_settings($pdo);
    $url = isset($cfg['discord_webhook_url'])
        ? fpspot_secret_trim($cfg['discord_webhook_url']) : '';
    if (empty($cfg['discord_enabled'])
        || !fpspot_discord_valid_webhook_url($url))
        return array('disabled', '');
    if (!fpspot_discord_event_allowed(
            isset($cfg['discord_events']) ? $cfg['discord_events'] : '',
            $event))
        return array('skipped', '');
    $payload = fpspot_discord_payload($spot, $event);
    $command = 'DISCORD ' . strtoupper($event) . ' '
        . fpspot_normalise_callsign($spot['callsign']) . ' '
        . number_format((float)$spot['freq_khz'], 1, '.', '');
    // Dedupe: identical message already sent within 60s.
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM spot_relay_log
            WHERE status='discord_sent' AND command=:cmd
            AND detail=:d AND created_at > :since");
        $stmt->execute(array(':cmd' => $command,
            ':d' => 'Discord: ' . $payload['content'],
            ':since' => $now - 60));
        if ((int)$stmt->fetchColumn() > 0)
            return array('deduped', '');
    } catch (Exception $e) { /* log table optional */ }
    if ($http === null) $http = 'fpspot_https_http';
    $body = json_encode($payload);
    list($code, $resp, $err) = call_user_func($http, 'POST', $url,
        $body, array('Content-Type: application/json',
            'User-Agent: FlyingPigsSpot/1.0 (https://fpqrp.org/spot/)'),
        5);
    if ($code === 200 || $code === 204) {
        fpspot_discord_log($pdo, $spot, 'discord_sent',
            'Discord: ' . $payload['content'], $command, $now);
        return array('discord_sent', 'Posted to Discord.');
    }
    $why = $err !== '' ? $err
        : ('HTTP ' . (int)$code . ' '
            . fpspot_sanitise_comment((string)$resp, 160));
    fpspot_discord_log($pdo, $spot, 'discord_failed',
        'Discord post failed: '
        . fpspot_discord_redact($why, $url), $command, $now);
    return array('discord_failed', '');
}

// Relay one spot. Returns [status, memberFacingMessage] where
// status is one of: disabled, rate_limited, test_ok, sent,
// rejected, failed. test_ok/sent require a verified cluster
// session (see fpspot_cluster_session_evidence); a silent or
// TLS-garbage endpoint logs failed, never success. The host
// may carry an ssl:// or tls:// prefix for TLS-wrapped nodes
// (common on port 443); see fpspot_cluster_connect().
// Settings come from fpspot_cluster_settings(): admin DB rows
// override config constants. Spotter mode 'member' logs in as
// the spotting member (self-spot; Javelina use their own call
// too); 'fixed' logs in as the fixed/club call. The relay log
// detail always records the actual login call.
// Never throws; local spot is already saved by caller.
function fpspot_cluster_relay(PDO $pdo, $spot, $now = null, $http = null) {
    $now = $now === null ? time() : (int)$now;
    $command = fpspot_cluster_command($spot);
    $cfg = fpspot_cluster_settings($pdo);
    if (!$cfg['enabled']
        || ($cfg['transport'] === 'telnet'
            && trim((string)$cfg['host']) === '')) {
        fpspot_relay_log($pdo, $spot, 'disabled', 'Cluster relay not enabled/configured.', $command, $now);
        return array('disabled', 'Spot is on the Flying Pigs page. (DX cluster relay is not switched on yet.)');
    }
    $loginCall = fpspot_cluster_login_call($cfg, $spot['callsign']);
    $selfSpot = $cfg['spotter_mode'] === 'member';
    if (!fpspot_valid_callsign($loginCall)) {
        fpspot_relay_log($pdo, $spot, 'failed',
            'Login callsign "' . $loginCall . '" is not valid; spot not sent.',
            $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay login callsign is not valid. An admin can check the relay settings.');
    }
    $minInterval = (int)$cfg['min_interval'];
    $since = fpspot_cluster_rate_exempt($spot['callsign'], $cfg['rate_exempt'])
        ? null : fpspot_relay_minutes_since($pdo, $spot['callsign'], $now);
    if ($since !== null && $since < $minInterval) {
        $wait = (int)ceil($minInterval - $since);
        fpspot_relay_log($pdo, $spot, 'rate_limited',
            'Relay held: last relay ' . round($since, 1) . ' min ago, limit ' . $minInterval . ' min.',
            $command, $now);
        return array('rate_limited',
            'Spot updated on the Flying Pigs page. Cluster relay held for about '
            . $wait . ' more minute' . ($wait === 1 ? '' : 's')
            . ' (one cluster spot per ' . $minInterval . ' minutes keeps the cluster happy).');
    }
    if ($cfg['transport'] === 'spothole') {
        if ($cfg['test_mode']) {
            list($status, $detail) = fpspot_spothole_test(
                $spot, $loginCall, $cfg, $http);
            fpspot_relay_log($pdo, $spot, $status,
                'Test mode: ' . $detail, $command, $now);
            return array($status, $status === 'test_ok'
                ? 'Spot is on the Flying Pigs page. Cluster relay is in test mode (Spothole reachable, no spot sent yet - see admin relay log for API key / upstream status).'
                : 'Spot is on the Flying Pigs page, but the Spothole relay test failed - no spot was sent. An admin can check the relay log.');
        }
        list($status, $detail) = fpspot_spothole_submit(
            $spot, $loginCall, $cfg, $now, $http);
        fpspot_relay_log($pdo, $spot, $status, $detail, $command, $now);
        if ($status === 'sent') {
            $upstream = strpos($detail, 'no upstream Cluster') === false;
            return array('sent', 'Spot sent via Spothole as ' . $loginCall
                . ($selfSpot ? ' (self-spot under your own call)' : '')
                . ($upstream
                    ? ' - it should appear on DXWatch and friends shortly.'
                    : ' (Spothole only for now - upstream cluster relay is not configured).'));
        }
        if ($status === 'rejected')
            return array('rejected', 'Spot is on the Flying Pigs page, but Spothole rejected the relayed spot. An admin can check the relay log.');
        return array('failed', 'Spot is on the Flying Pigs page, but the Spothole relay failed - no spot was sent. An admin can check the relay log.');
    }
    if ($cfg['transport'] === 'dxsummit') {
        if ($cfg['test_mode']) {
            list($status, $detail) = fpspot_dxsummit_test(
                $spot, $loginCall, $http);
            fpspot_relay_log($pdo, $spot, $status,
                'Test mode: ' . $detail, $command, $now);
            return array($status, $status === 'test_ok'
                ? 'Spot is on the Flying Pigs page. Cluster relay is in test mode (DX Summit reachable, payload valid as '
                    . $loginCall . ', no spot sent yet).'
                : 'Spot is on the Flying Pigs page, but the DX Summit relay test failed - no spot was sent. An admin can check the relay log.');
        }
        list($status, $detail) = fpspot_dxsummit_submit(
            $spot, $loginCall, $http);
        fpspot_relay_log($pdo, $spot, $status, $detail, $command, $now);
        if ($status === 'sent')
            return array('sent', 'Spot sent via DX Summit as ' . $loginCall
                . ($selfSpot ? ' (self-spot under your own call)' : '')
                . ' - it should appear on DXWatch and friends shortly.');
        if ($status === 'rejected')
            return array('rejected', 'Spot is on the Flying Pigs page, but DX Summit rejected the relayed spot. An admin can check the relay log.');
        return array('failed', 'Spot is on the Flying Pigs page, but the DX Summit relay failed - no spot was sent. An admin can check the relay log.');
    }
    list($sock, $status, $detail, $session) =
        fpspot_cluster_open_session($cfg, $loginCall);
    if (!$sock) {
        fpspot_relay_log($pdo, $spot, $status, $detail, $command, $now);
        if ($status === 'rejected')
            return array('rejected', 'Spot is on the Flying Pigs page, but the DX cluster node refused the '
                . $loginCall . ' login - no spot was sent. An admin can check the relay log.');
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay could not verify a cluster session at '
            . $cfg['host'] . ':' . $cfg['port'] . ' - no spot was sent. An admin can check the relay log.');
    }
    try {
        if ($cfg['test_mode']) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            fpspot_relay_log($pdo, $spot, 'test_ok',
                'Test mode: verified cluster session, logged in as ' . $loginCall . ' at ' . $cfg['host'] . ':' . $cfg['port'] . '; no spot sent.',
                $command, $now);
            return array('test_ok', 'Spot is on the Flying Pigs page. Cluster relay is in test mode (cluster session verified as '
                . $loginCall . ', no spot sent to the cluster yet).');
        }
        fwrite($sock, $command . "\r\n");
        $echo = fpspot_cluster_read_echo($sock,
            fpspot_normalise_callsign($spot['callsign']),
            (float)$spot['freq_khz'], microtime(true) + 2);
        @fwrite($sock, "bye\r\n");
        fclose($sock);
        if (fpspot_cluster_echo_error($echo)) {
            fpspot_relay_log($pdo, $spot, 'rejected',
                'Node rejected the spot via ' . $cfg['host'] . ':' . $cfg['port'] . ' as '
                . $loginCall . ': ' . fpspot_cluster_quote($echo, 160),
                $command, $now);
            return array('rejected', 'Spot is on the Flying Pigs page, but the DX cluster node rejected the relayed spot. An admin can check the relay log.');
        }
        $detail = 'Sent via ' . $cfg['host'] . ':' . $cfg['port'] . ' as ' . $loginCall
            . ' (verified cluster session'
            . (fpspot_cluster_echo_is_spot($echo,
                    fpspot_normalise_callsign($spot['callsign']),
                    (float)$spot['freq_khz'])
                ? ', spot echo received).'
                : ', no echo received).');
        fpspot_relay_log($pdo, $spot, 'sent', $detail, $command, $now);
        return array('sent', 'Spot sent to the DX cluster as ' . $loginCall
            . ($selfSpot ? ' (self-spot under your own call)' : '')
            . ' - it should appear on DXWatch and friends shortly.');
    } catch (Exception $e) {
        @fclose($sock);
        fpspot_relay_log($pdo, $spot, 'failed', 'Relay error: ' . $e->getMessage(), $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay hit an error. An admin can check the relay log.');
    }
}
