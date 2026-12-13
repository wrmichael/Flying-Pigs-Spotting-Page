<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Local mock DX cluster node for tests ONLY. Never a real node.
// Usage: php mock-cluster.php <port> <mode> <logfile>
// Modes: ok | password | reject | hang | garbage | noecho | notregistered
// Logs every line received to <logfile>, one per line.
$port = (int)$argv[1];
$mode = $argv[2];
$log = $argv[3];
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if (!$server) { fwrite(STDERR, "mock listen failed: $errstr\n"); exit(1); }
file_put_contents($log, "READY\n");
$conn = @stream_socket_accept($server, 20);
if (!$conn) exit(2);
stream_set_timeout($conn, 5);
function mock_log($log, $line) { file_put_contents($log, $line . "\n", FILE_APPEND); }
function mock_readline($conn, $log) {
    $line = fgets($conn, 1024);
    if ($line === false) return null;
    $line = rtrim($line, "\r\n");
    mock_log($log, 'GOT: ' . $line);
    return $line;
}
if ($mode === 'hang') {
    // Accept and say nothing; client must time out, not hang.
    sleep(8);
    fclose($conn);
    exit(0);
}
if ($mode === 'garbage') {
    // TLS/HTTP endpoint lookalike: binary junk + HTTP reply,
    // no cluster greeting ever. Client must log failed.
    fwrite($conn, "\x16\x03\x01\x00\x2a\x02\x00\x00\x26\x03\x03\x9f\x8a\x77\x01\xfe\x42\x99\x13\x37\xaa\xbb\xcc\xdd\xee\xff\x00\x11\x22\x33");
    fwrite($conn, "HTTP/1.1 403 Forbidden\r\nServer: nginx\r\nContent-Length: 0\r\n\r\n");
    while (($line = mock_readline($conn, $log)) !== null) {
        if (strcasecmp($line, 'bye') === 0) break;
    }
    fclose($conn);
    fclose($server);
    exit(0);
}
fwrite($conn, "Welcome to the mock cluster\r\nlogin: ");
$call = mock_readline($conn, $log);
if ($mode === 'password') {
    fwrite($conn, "password: ");
    mock_readline($conn, $log);
}
if ($mode === 'notregistered') {
    fwrite($conn, "Sorry, you are not registered on this node.\r\n");
    while (($line = mock_readline($conn, $log)) !== null) {
        if (strcasecmp($line, 'bye') === 0) break;
    }
    fclose($conn);
    fclose($server);
    exit(0);
}
fwrite($conn, "Hello " . $call . ", mock node ready.\r\n");
while (($line = mock_readline($conn, $log)) !== null) {
    if (strcasecmp($line, 'bye') === 0) break;
    if (stripos($line, 'DX ') === 0) {
        if ($mode === 'reject') {
            fwrite($conn, "Error: spot rejected by mock\r\n");
        } elseif ($mode === 'noecho') {
            // Verified session, spot accepted silently.
        } else {
            fwrite($conn, "DX de W8PIG: " . substr($line, 3) . "\r\n");
        }
    }
}
fclose($conn);
fclose($server);
