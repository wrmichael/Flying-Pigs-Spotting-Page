<?php
// ============================================================
// DX cluster relay (telnet). One spot to any node propagates
// network-wide; DXWatch/DX Summit/HamQTH pick it up from the
// network - we never post to each site. Spotter = club call
// (W8PIG by default), spotted station = the member.
//
// Safety: disabled by default, test mode = login only, short
// timeouts, failures never block the local spot, per-member
// rate limit, comment re-sanitised here (telnet injection).
// ============================================================
require_once __DIR__ . '/db.php';

// Build the cluster comment, e.g. "FP 4286 QRP CW 5W IN CQ FP"
// Kept to ~30 chars (classic cluster comment field).
function fpspot_cluster_comment($spot) {
    $parts = array();
    if ((int)$spot['fpn'] > 0) $parts[] = 'FP ' . (int)$spot['fpn'];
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
        $room = 30 - strlen($base) - 1;
        if ($room >= 4) $comment = $base . ' ' . rtrim(substr($extra, 0, $room));
    }
    return substr($comment, 0, 30);
}
// "DX 7030.0 AC9HP FP 4286 QRP CW 5W IN"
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
function fpspot_cluster_connect($host, $port, $timeout, &$errDetail) {
    $errDetail = '';
    $errno = 0; $errstr = '';
    if (preg_match('#^(ssl|tls)://#i', (string)$host)) {
        $ctx = stream_context_create(
            fpspot_cluster_tls_context_options($host));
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
    $pdo->prepare("INSERT INTO spot_relay_log
        (spot_id, callsign, status, detail, command, created_at)
        VALUES (:s,:c,:st,:d,:cmd,:now)")
        ->execute(array(':s' => isset($spot['id']) ? (int)$spot['id'] : null,
            ':c' => $spot['callsign'], ':st' => $status,
            ':d' => substr((string)$detail, 0, 300),
            ':cmd' => substr((string)$command, 0, 200), ':now' => $now));
    if (isset($spot['id'])) {
        $pdo->prepare("UPDATE spots SET relay_status=:st, relay_detail=:d,
            relayed_at=:now WHERE id=:id")
            ->execute(array(':st' => $status, ':d' => substr((string)$detail, 0, 300),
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
// Relay one spot. Returns [status, memberFacingMessage] where
// status is one of: disabled, rate_limited, test_ok, sent,
// rejected, failed. test_ok/sent require a verified cluster
// session (see fpspot_cluster_session_evidence); a silent or
// TLS-garbage endpoint logs failed, never success. The host
// may carry an ssl:// or tls:// prefix for TLS-wrapped nodes
// (common on port 443); see fpspot_cluster_connect().
// Never throws; local spot is already saved by caller.
function fpspot_cluster_relay(PDO $pdo, $spot, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $command = fpspot_cluster_command($spot);
    if (!FPSPOT_CLUSTER_ENABLED || trim((string)FPSPOT_CLUSTER_HOST) === '') {
        fpspot_relay_log($pdo, $spot, 'disabled', 'Cluster relay not enabled/configured.', $command, $now);
        return array('disabled', 'Spot is on the Flying Pigs page. (DX cluster relay is not switched on yet.)');
    }
    $minInterval = (int)FPSPOT_CLUSTER_MIN_INTERVAL_MIN;
    $since = fpspot_cluster_rate_exempt($spot['callsign'])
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
    $host = trim((string)FPSPOT_CLUSTER_HOST);
    $port = (int)FPSPOT_CLUSTER_PORT;
    $loginCall = fpspot_normalise_callsign(FPSPOT_CLUSTER_CALL);
    $password = (string)FPSPOT_CLUSTER_PASSWORD;
    $errDetail = '';
    $sock = fpspot_cluster_connect($host, $port,
        (int)FPSPOT_CLUSTER_CONNECT_TIMEOUT, $errDetail);
    if (!$sock) {
        $detail = 'Connect to ' . $host . ':' . $port . ' failed: ' . $errDetail;
        fpspot_relay_log($pdo, $spot, 'failed', $detail, $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay failed to connect. An admin can check the relay log.');
    }
    stream_set_blocking($sock, false);
    $readSecs = max(1, (int)FPSPOT_CLUSTER_READ_TIMEOUT);
    try {
        // Greeting / login prompt variants: "login:", "callsign:",
        // "Please enter your callsign", a welcome banner, or a
        // node prompt. Some nodes say nothing until they get a
        // callsign, so we send it even without a greeting - but
        // success below requires recognisable cluster text.
        $greeting = fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_greeting_stop());
        if (!fpspot_cluster_session_evidence($greeting))
            $greeting .= fpspot_cluster_read_session($sock, microtime(true) + 1, fpspot_cluster_greeting_stop());
        fwrite($sock, $loginCall . "\r\n");
        $after = fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_after_login_stop());
        if ($password !== '' && stripos($after, 'password') !== false) {
            fwrite($sock, $password . "\r\n");
            $after .= fpspot_cluster_read_session($sock, microtime(true) + $readSecs, fpspot_cluster_after_login_stop());
        }
        $session = $greeting . $after;
        if (!fpspot_cluster_session_evidence($session)) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            fpspot_relay_log($pdo, $spot, 'failed',
                fpspot_cluster_no_session_detail($host, $port, $session),
                $command, $now);
            return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay could not verify a cluster session at '
                . $host . ':' . $port . ' - no spot was sent. An admin can check the relay log.');
        }
        if (preg_match('/\b(not registered|login failed|access denied|invalid callsign|unknown callsign)\b/i', $after)) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            fpspot_relay_log($pdo, $spot, 'rejected',
                'Node refused login ' . $loginCall . ' at ' . $host . ':' . $port
                . ': ' . fpspot_cluster_quote($after), $command, $now);
            return array('rejected', 'Spot is on the Flying Pigs page, but the DX cluster node refused the '
                . $loginCall . ' login - no spot was sent. An admin can check the relay log.');
        }
        if (FPSPOT_CLUSTER_TEST_MODE) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            fpspot_relay_log($pdo, $spot, 'test_ok',
                'Test mode: verified cluster session, logged in as ' . $loginCall . ' at ' . $host . ':' . $port . '; no spot sent.',
                $command, $now);
            return array('test_ok', 'Spot is on the Flying Pigs page. Cluster relay is in test mode (cluster session verified, no spot sent to the cluster yet).');
        }
        fwrite($sock, $command . "\r\n");
        $echo = fpspot_cluster_read_echo($sock,
            fpspot_normalise_callsign($spot['callsign']),
            (float)$spot['freq_khz'], microtime(true) + 2);
        @fwrite($sock, "bye\r\n");
        fclose($sock);
        if (fpspot_cluster_echo_error($echo)) {
            fpspot_relay_log($pdo, $spot, 'rejected',
                'Node rejected the spot via ' . $host . ':' . $port . ' as '
                . $loginCall . ': ' . fpspot_cluster_quote($echo, 160),
                $command, $now);
            return array('rejected', 'Spot is on the Flying Pigs page, but the DX cluster node rejected the relayed spot. An admin can check the relay log.');
        }
        $detail = 'Sent via ' . $host . ':' . $port . ' as ' . $loginCall
            . ' (verified cluster session'
            . (fpspot_cluster_echo_is_spot($echo,
                    fpspot_normalise_callsign($spot['callsign']),
                    (float)$spot['freq_khz'])
                ? ', spot echo received).'
                : ', no echo received).');
        fpspot_relay_log($pdo, $spot, 'sent', $detail, $command, $now);
        return array('sent', 'Spot sent to the DX cluster as ' . $loginCall
            . ' - it should appear on DXWatch and friends shortly.');
    } catch (Exception $e) {
        @fclose($sock);
        fpspot_relay_log($pdo, $spot, 'failed', 'Relay error: ' . $e->getMessage(), $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay hit an error. An admin can check the relay log.');
    }
}
