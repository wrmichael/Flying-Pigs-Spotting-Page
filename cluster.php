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
// Relay one spot. Returns [status, memberFacingMessage] where
// status is one of: disabled, rate_limited, test_ok, sent,
// failed. Never throws; local spot is already saved by caller.
function fpspot_cluster_relay(PDO $pdo, $spot, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $command = fpspot_cluster_command($spot);
    if (!FPSPOT_CLUSTER_ENABLED || trim((string)FPSPOT_CLUSTER_HOST) === '') {
        fpspot_relay_log($pdo, $spot, 'disabled', 'Cluster relay not enabled/configured.', $command, $now);
        return array('disabled', 'Spot is on the Flying Pigs page. (DX cluster relay is not switched on yet.)');
    }
    $minInterval = (int)FPSPOT_CLUSTER_MIN_INTERVAL_MIN;
    $since = fpspot_relay_minutes_since($pdo, $spot['callsign'], $now);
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
    $errno = 0; $errstr = '';
    $sock = @fsockopen($host, $port, $errno, $errstr,
        max(1, (int)FPSPOT_CLUSTER_CONNECT_TIMEOUT));
    if (!$sock) {
        $detail = 'Connect to ' . $host . ':' . $port . ' failed: ' . $errstr . ' (' . $errno . ')';
        fpspot_relay_log($pdo, $spot, 'failed', $detail, $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay failed to connect. An admin can check the relay log.');
    }
    stream_set_blocking($sock, false);
    $readSecs = max(1, (int)FPSPOT_CLUSTER_READ_TIMEOUT);
    try {
        // Greeting / login prompt variants: "login:", "callsign:",
        // "Please enter your callsign", or none at all.
        $greeting = fpspot_cluster_read_until($sock, 'login', microtime(true) + $readSecs);
        if (stripos($greeting, 'login') === false
            && stripos($greeting, 'callsign') === false
            && stripos($greeting, 'call sign') === false) {
            // No prompt seen yet; give it one short extra beat,
            // then send the callsign anyway (most nodes accept it).
            $greeting .= fpspot_cluster_read_until($sock, 'login', microtime(true) + 1);
        }
        fwrite($sock, $loginCall . "\r\n");
        $after = fpspot_cluster_read_until($sock, 'password', microtime(true) + $readSecs);
        if ($password !== '' && stripos($after, 'password') !== false) {
            fwrite($sock, $password . "\r\n");
            $after .= fpspot_cluster_read_until($sock, '', microtime(true) + 1);
        }
        if (FPSPOT_CLUSTER_TEST_MODE) {
            @fwrite($sock, "bye\r\n");
            fclose($sock);
            fpspot_relay_log($pdo, $spot, 'test_ok',
                'Test mode: connected and logged in as ' . $loginCall . ' at ' . $host . ':' . $port . '; no spot sent.',
                $command, $now);
            return array('test_ok', 'Spot is on the Flying Pigs page. Cluster relay is in test mode (login checked OK, no spot sent to the cluster yet).');
        }
        fwrite($sock, $command . "\r\n");
        // Brief echo read so a rejected spot is at least logged.
        $echo = fpspot_cluster_read_until($sock, '', microtime(true) + 1);
        @fwrite($sock, "bye\r\n");
        fclose($sock);
        $detail = 'Sent via ' . $host . ':' . $port . ' as ' . $loginCall . '.';
        if (preg_match('/\b(error|invalid|reject|not allowed|unknown command)\b/i', $echo)) {
            $detail .= ' Node reply mentioned a possible error: '
                . fpspot_sanitise_comment($echo, 160);
        }
        fpspot_relay_log($pdo, $spot, 'sent', $detail, $command, $now);
        return array('sent', 'Spot sent to the DX cluster as ' . $loginCall
            . ' - it should appear on DXWatch and friends shortly.');
    } catch (Exception $e) {
        @fclose($sock);
        fpspot_relay_log($pdo, $spot, 'failed', 'Relay error: ' . $e->getMessage(), $command, $now);
        return array('failed', 'Spot is on the Flying Pigs page, but the DX cluster relay hit an error. An admin can check the relay log.');
    }
}
