<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Flying Pigs Spotting Page tests. CLI: php tests/run-tests.php
// Uses a temp standalone DB and a LOCAL mock cluster only -
// never connects to a real cluster node.
error_reporting(E_ALL & ~E_DEPRECATED);
$tmp = sys_get_temp_dir() . '/fpspot-test-' . getmypid();
@mkdir($tmp, 0770, true);
// Pre-define config so config.php defaults do not win.
define('FPSPOT_WAS_DB_PATH', '');
define('FPSPOT_DB_PATH', $tmp . '/spot.sqlite');
define('FPSPOT_CLUSTER_ENABLED', true);
define('FPSPOT_CLUSTER_HOST', '127.0.0.1');
define('FPSPOT_CLUSTER_PORT', 17300);
define('FPSPOT_CLUSTER_CALL', 'W8PIG');
define('FPSPOT_CLUSTER_PASSWORD', '');
define('FPSPOT_CLUSTER_TEST_MODE', false);
define('FPSPOT_CLUSTER_MIN_INTERVAL_MIN', 10);
define('FPSPOT_CLUSTER_RATE_EXEMPT', 'AC9HP'); // debugging default
define('FPSPOT_CLUSTER_TLS_VERIFY', false);
define('FPSPOT_CLUSTER_CONNECT_TIMEOUT', 2);
define('FPSPOT_CLUSTER_READ_TIMEOUT', 2);
session_save_path($tmp);
require_once dirname(__DIR__) . '/cluster.php';
fpspot_session_start(); // before any output, avoids CLI warnings

$pass = 0; $fail = 0;
function check($name, $cond) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}
$pdo = fpspot_db();
$now = 1765500000; // fixed clock for expiry tests
$wayne = array('call' => 'AC9HP', 'fpn' => -4286, 'is_javelina' => false,
               'name' => 'Wayne', 'state' => 'IN');
$jav = array('call' => 'K0DOG', 'fpn' => 0, 'is_javelina' => true,
             'name' => '', 'state' => '');

// Band derivation / validation
check('band 7030 = 40M', fpspot_band_for_freq(7030) === '40M');
check('band 14060 = 20M', fpspot_band_for_freq(14060) === '20M');
check('band 10116 = 30M', fpspot_band_for_freq(10116) === '30M');
check('band 9999 = none', fpspot_band_for_freq(9999) === null);
check('band 146520 = 2M', fpspot_band_for_freq(146520) === '2M');

// Sanitisation / telnet injection
check('comment strips newlines', fpspot_sanitise_comment("CQ\r\nDX 14000 EVIL") === 'CQ DX 14000 EVIL');
check('comment strips control chars', strpos(fpspot_sanitise_comment("a\x00\x1bb"), "\x00") === false);
check('comment strips angle brackets', fpspot_sanitise_comment('<b>hi</b>') === 'bhi/b');

// Spot create / durations / expiry
list($spot, $err) = fpspot_save_spot($pdo, $wayne, 7030, 'CW', 5, 'CQ FP', 30, $now);
check('spot created', $spot && $err === '');
check('spot fpn stored negative', (int)$spot['fpn'] === -4286);
check('spot band derived', $spot['band'] === '40M');
check('expiry = +30min', (int)$spot['expires_at'] === $now + 1800);
check('active list has 1', count(fpspot_active_spots($pdo, '', $now + 60)) === 1);
check('expired filtered out', count(fpspot_active_spots($pdo, '', $now + 1801)) === 0);
check('band filter match', count(fpspot_active_spots($pdo, '40M', $now)) === 1);
check('band filter miss', count(fpspot_active_spots($pdo, '20M', $now)) === 0);
foreach (array(5, 10, 15, 30, 60) as $d) {
    list($s2) = fpspot_save_spot($pdo, $wayne, 7030, 'CW', 5, '', $d, $now);
    check("duration $d accepted", (int)$s2['duration_min'] === $d
        && (int)$s2['expires_at'] === $now + $d * 60);
}
list($s3) = fpspot_save_spot($pdo, $wayne, 7030, 'CW', 5, '', 999, $now);
check('bad duration falls back to default', (int)$s3['duration_min'] === 30);
list($bad, $badErr) = fpspot_save_spot($pdo, $wayne, 9999, 'CW', 5, '', 30, $now);
check('out-of-band freq rejected', $bad === null && $badErr !== '');
list($bad2) = fpspot_save_spot($pdo, $wayne, 7030, 'CW', 99999, '', 30, $now);
check('absurd power rejected', $bad2 === null);

// QSY update: one active row, fields + expiry reset
list($qsy) = fpspot_save_spot($pdo, $wayne, 14060.5, 'FT8', 2, 'QSY test', 10, $now + 120);
check('QSY same row', (int)$qsy['id'] === (int)$spot['id']);
check('QSY freq/band/mode updated', (float)$qsy['freq_khz'] === 14060.5
    && $qsy['band'] === '20M' && $qsy['mode'] === 'FT8');
check('still one active spot', count(fpspot_active_spots($pdo, '', $now + 120)) === 1);

// Javelina spot
list($jspot) = fpspot_save_spot($pdo, $jav, 7032, 'CW', 5, '', 15, $now);
check('javelina spot saved', $jspot && (int)$jspot['is_javelina'] === 1);
$pub = fpspot_public_spot($jspot, $now);
check('public shape has no email', !isset($pub['email']));
check('minutes left computed', $pub['minutes_left'] === 15);
check('javelina public fpn stays 0', $pub['fpn'] === 0);
check('public spot fpn negative (legacy + row too)',
    fpspot_public_spot(array_merge($qsy, array('fpn' => 4286)), $now)['fpn'] === -4286);

// QRT
check('QRT ends spot', fpspot_end_spot($pdo, $wayne, $now + 180) === true);
check('QRT removes from list', fpspot_my_active_spot($pdo, $wayne, $now + 180) === null);
check('second QRT is no-op', fpspot_end_spot($pdo, $wayne, $now + 180) === false);

// Cluster command formatting
$cmdSpot = array('callsign' => 'AC9HP', 'fpn' => 4286, 'freq_khz' => 7030,
    'mode' => 'CW', 'power_w' => 5, 'state' => 'IN', 'comment' => 'CQ FP');
check('cluster command format',
    fpspot_cluster_command($cmdSpot) === 'DX 7030.0 AC9HP FP -4286 QRP CW 5W IN CQ FP');
$cmdSpotNeg = $cmdSpot; $cmdSpotNeg['fpn'] = -4286;
check('cluster command no double negation',
    fpspot_cluster_command($cmdSpotNeg) === 'DX 7030.0 AC9HP FP -4286 QRP CW 5W IN CQ FP');
$evil = $cmdSpot; $evil['comment'] = "hi\r\nDX 14000.0 EVILCALL pwned";
$evilCmd = fpspot_cluster_command($evil);
check('cluster command single line', strpos($evilCmd, "\n") === false && strpos($evilCmd, "\r") === false);
check('cluster comment <=30 chars', strlen(fpspot_cluster_comment($evil)) <= 30);

// Mock cluster relay: success, password, reject, hang, refused
function start_mock($mode, $port, $tmp) {
    $log = $tmp . '/mock-' . $mode . '-' . $port . '.log';
    @unlink($log);
    $proc = proc_open(
        array(PHP_BINARY, __DIR__ . '/mock-cluster.php', (string)$port, $mode, $log),
        array(0 => array('pipe', 'r'), 1 => array('file', $tmp . '/mock.out', 'a'),
              2 => array('file', $tmp . '/mock.out', 'a')),
        $pipes);
    for ($i = 0; $i < 50; $i++) {
        if (file_exists($log) && strpos(file_get_contents($log), 'READY') !== false) break;
        usleep(100000);
    }
    return array($proc, $log);
}
function relay_spot($pdo, $user, $now) {
    list($s) = fpspot_save_spot($pdo, $user, 7030, 'CW', 5, 'CQ FP', 30, $now);
    return $s;
}
// Point relay at the mock port by re-defining via a fresh spot
// (constants are fixed at 17300 above; mock listens there).
list($proc, $log) = start_mock('ok', 17300, $tmp);
$s = relay_spot($pdo, $wayne, $now);
list($status, $msg) = fpspot_cluster_relay($pdo, $s, $now);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
check('relay success status', $status === 'sent');
check('mock got login W8PIG', strpos($logText, 'GOT: W8PIG') !== false);
check('mock got DX command', strpos($logText, 'GOT: DX 7030.0 AC9HP FP -4286 QRP CW 5W IN CQ FP') !== false);
check('relay logged in DB', fpspot_get_spot($pdo, $s['id'])['relay_status'] === 'sent');

// Rate-exempt (AC9HP, debugging): immediate second relay
// goes straight through, no 10-minute hold.
list($proc, $log) = start_mock('ok', 17300, $tmp);
list($status2) = fpspot_cluster_relay($pdo, $s, $now + 60);
proc_close($proc);
check('rate-exempt AC9HP relay not held', $status2 === 'sent');
// Non-exempt member: immediate second relay held, then
// allowed after the interval.
list($proc, $log) = start_mock('ok', 17300, $tmp);
list($statusJ) = fpspot_cluster_relay($pdo, relay_spot($pdo, $jav, $now + 60), $now + 60);
proc_close($proc);
check('non-exempt first relay sent', $statusJ === 'sent');
list($status2b, $msg2) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $jav, $now + 120), $now + 120);
check('relay rate limited', $status2b === 'rate_limited');
list($proc, $log) = start_mock('ok', 17300, $tmp);
list($status3) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $jav, $now + 60 + 11 * 60), $now + 60 + 11 * 60);
proc_close($proc);
check('relay allowed after interval', $status3 === 'sent');
// Exempt-list parsing unit checks.
check('exempt: AC9HP in default list', fpspot_cluster_rate_exempt('AC9HP'));
check('exempt: case-insensitive', fpspot_cluster_rate_exempt('ac9hp'));
check('exempt: K0DOG not exempt', !fpspot_cluster_rate_exempt('K0DOG'));
check('exempt: empty list exempts nobody',
    !fpspot_cluster_rate_exempt('AC9HP', ''));
check('exempt: multi-entry with spaces',
    fpspot_cluster_rate_exempt('KB9BVN', 'AC9HP, KB9BVN'));
check('exempt: partial call no match',
    !fpspot_cluster_rate_exempt('AC9H', 'AC9HP'));
// TLS context construction: SNI/peer_name bare host, verify
// flags follow the config constant / explicit argument.
$tlsOpts = fpspot_cluster_tls_context_options('ssl://dxc.example.org');
check('tls ctx: SNI enabled', $tlsOpts['ssl']['SNI_enabled'] === true);
check('tls ctx: peer_name is bare host',
    $tlsOpts['ssl']['peer_name'] === 'dxc.example.org');
check('tls ctx: verify off by default, self-signed allowed',
    $tlsOpts['ssl']['verify_peer'] === false
    && $tlsOpts['ssl']['verify_peer_name'] === false
    && $tlsOpts['ssl']['allow_self_signed'] === true);
$tlsOptsV = fpspot_cluster_tls_context_options('tls://dxc.example.org', true);
check('tls ctx: verify on when configured',
    $tlsOptsV['ssl']['verify_peer'] === true
    && $tlsOptsV['ssl']['verify_peer_name'] === true
    && $tlsOptsV['ssl']['allow_self_signed'] === false);

// Connection refused (nothing listening)
list($status4, $msg4) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $jav, $now + 1800), $now + 1800);
check('relay refused = failed, non-fatal', $status4 === 'failed' && $msg4 !== '');

// Hang/silent: node accepts but never prompts. Must finish
// quickly AND log failed - a silent endpoint is not a cluster
// session, so it must never claim test_ok/sent.
list($proc, $log) = start_mock('hang', 17300, $tmp);
$t0 = microtime(true);
$hangSpot = relay_spot($pdo, $jav, $now + 3600);
list($status5) = fpspot_cluster_relay($pdo, $hangSpot, $now + 3600);
$elapsed = microtime(true) - $t0;
proc_terminate($proc); proc_close($proc);
check('hang node does not hang page (<15s)', $elapsed < 15);
check('silent endpoint = failed, not sent', $status5 === 'failed');
check('silent detail hints at TLS',
    strpos(fpspot_get_spot($pdo, $hangSpot['id'])['relay_detail'], 'ssl://') !== false);

// TLS-garbage endpoint: binary junk + HTTP 403, no greeting.
list($proc, $log) = start_mock('garbage', 17300, $tmp);
$garbageSpot = relay_spot($pdo, $jav, $now + 7200);
list($status6) = fpspot_cluster_relay($pdo, $garbageSpot, $now + 7200);
proc_close($proc);
check('TLS-garbage endpoint = failed', $status6 === 'failed');
check('garbage detail quotes reply + TLS hint',
    strpos(fpspot_get_spot($pdo, $garbageSpot['id'])['relay_detail'], '403') !== false
    && strpos(fpspot_get_spot($pdo, $garbageSpot['id'])['relay_detail'], 'ssl://') !== false);

// Node rejects the spot: status rejected, reply quoted.
list($proc, $log) = start_mock('reject', 17300, $tmp);
$rejectSpot = relay_spot($pdo, $wayne, $now + 7200);
list($status7) = fpspot_cluster_relay($pdo, $rejectSpot, $now + 7200);
proc_close($proc);
check('node error reply = rejected', $status7 === 'rejected');
check('rejected detail quotes node reply',
    strpos(fpspot_get_spot($pdo, $rejectSpot['id'])['relay_detail'], 'spot rejected') !== false);

// Not-registered login refusal: rejected, never sent.
list($proc, $log) = start_mock('notregistered', 17300, $tmp);
$nrSpot = relay_spot($pdo, $wayne, $now + 7300);
list($status8) = fpspot_cluster_relay($pdo, $nrSpot, $now + 7300);
proc_close($proc);
check('not-registered login = rejected', $status8 === 'rejected');

// Verified session but node never echoes: still sent, honestly.
list($proc, $log) = start_mock('noecho', 17300, $tmp);
$noechoSpot = relay_spot($pdo, $jav, $now + 10800);
list($status9) = fpspot_cluster_relay($pdo, $noechoSpot, $now + 10800);
proc_close($proc);
check('verified session, no echo = sent', $status9 === 'sent');
check('no-echo detail is honest',
    strpos(fpspot_get_spot($pdo, $noechoSpot['id'])['relay_detail'], 'no echo received') !== false);

// Session-evidence unit checks.
check('evidence: login prompt', fpspot_cluster_session_evidence("Welcome\r\nlogin: "));
check('evidence: DXSpider prompt', fpspot_cluster_session_evidence('W8PIG de WA9PIE-2 13-Dec-2026 1112Z dxspider >'));
check('evidence: profile prompt', fpspot_cluster_session_evidence('Please enter your name, set/name <your name>'));
check('no evidence: HTTP 403', !fpspot_cluster_session_evidence("HTTP/1.1 403 Forbidden\r\nServer: nginx\r\n\r\n"));
check('no evidence: silence', !fpspot_cluster_session_evidence(''));
check('no evidence: binary garbage', !fpspot_cluster_session_evidence("\x16\x03\x01\x00\x2a\x02\x00\x00\x26\x03\x03\x9f\x8a\x77\x01\xfe"));


// --- Admin relay settings: DB overrides config, member mode ---
$cfg0 = fpspot_cluster_settings($pdo);
check('settings default from config', $cfg0['source'] === 'config'
    && $cfg0['spotter_mode'] === 'fixed' && $cfg0['fixed_call'] === 'W8PIG');
list($stSave, $msgSave) = fpspot_cluster_save_settings($pdo, $jav, array(
    'enabled'=>1,'test_mode'=>0,'host'=>'127.0.0.1','port'=>'17301',
    'spotter_mode'=>'member','fixed_call'=>'W8PIG','password'=>'',
    'min_interval'=>'10','rate_exempt'=>'AC9HP'));
check('settings save forbidden for non-admin', $stSave === 'forbidden');
list($stSave, $msgSave, $cfg1) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>0,'host'=>'127.0.0.1','port'=>'17301',
    'spotter_mode'=>'member','fixed_call'=>'W8PIG',
    'password'=>'s3cret-test','min_interval'=>'10','rate_exempt'=>'AC9HP'));
check('settings saved by admin', $stSave === 'saved');
check('DB settings override config (port/mode/source)',
    $cfg1['port'] === 17301 && $cfg1['spotter_mode'] === 'member'
    && $cfg1['source'] === 'admin (DB)');
check('save message never contains password',
    strpos($msgSave, 's3cret-test') === false);
// Member mode: login is the member, on the DB-chosen port.
list($proc, $log) = start_mock('ok', 17301, $tmp);
$memberSpot = relay_spot($pdo, $wayne, $now + 14400);
list($statusM, $msgM) = fpspot_cluster_relay($pdo, $memberSpot, $now + 14400);
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
check('member mode relay sent via DB port', $statusM === 'sent');
check('member mode login is member call', strpos($logText, 'GOT: AC9HP') !== false);
check('member mode toast says self-spot', strpos($msgM, 'self-spot') !== false);
check('relay log detail records login call, not password',
    strpos(fpspot_get_spot($pdo, $memberSpot['id'])['relay_detail'], 'as AC9HP') !== false
    && strpos(fpspot_get_spot($pdo, $memberSpot['id'])['relay_detail'], 's3cret-test') === false);
// Blank password on re-save keeps the stored one.
list($stSave, , $cfg2) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>0,'host'=>'127.0.0.1','port'=>'17301',
    'spotter_mode'=>'fixed','fixed_call'=>'W8PIG','password'=>'',
    'min_interval'=>'10','rate_exempt'=>'AC9HP'));
check('blank password keeps stored password', $cfg2['password'] === 's3cret-test');
check('fixed mode login call', fpspot_cluster_login_call($cfg2, 'AC9HP') === 'W8PIG');
// Validation: bad host/port/call/mode rejected, nothing saved.
list($stBad, $msgBad) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>0,'host'=>'bad host;rm','port'=>'99999',
    'spotter_mode'=>'bogus','fixed_call'=>'not a call','password'=>'',
    'min_interval'=>'10','rate_exempt'=>'AC9HP, NOPE!'));
check('invalid settings rejected', $stBad === 'invalid' && $msgBad !== '');
check('invalid save left settings untouched',
    fpspot_cluster_settings($pdo)['port'] === 17301);
check('host validation: ssl prefix ok',
    fpspot_cluster_valid_host('ssl://dxc.funkerportal.de'));
check('host validation: port in host rejected',
    !fpspot_cluster_valid_host('dxc.example.org:7300'));
// Test connection with unsaved values: login only, no DX sent.
list($proc, $log) = start_mock('ok', 17302, $tmp);
list($stTest, $detailTest, $greetTest) = fpspot_cluster_test_connection(
    array_merge(fpspot_cluster_settings($pdo),
        array('host'=>'127.0.0.1','port'=>17302,'spotter_mode'=>'member')),
    'AC9HP');
proc_close($proc);
$logText = file_exists($log) ? file_get_contents($log) : '';
check('test connection ok + greeting returned',
    $stTest === 'test_ok' && strpos($greetTest, 'Welcome') !== false);
check('test connection sent no spot',
    strpos($logText, 'GOT: AC9HP') !== false
    && strpos($logText, 'GOT: DX ') === false);
// Reset returns to config defaults.
list($stReset, , $cfg3) = fpspot_cluster_reset_settings($pdo, $wayne);
check('reset restores config defaults', $stReset === 'saved'
    && $cfg3['source'] === 'config' && $cfg3['port'] === 17300
    && $cfg3['spotter_mode'] === 'fixed' && $cfg3['password'] === '');
// --- DX Summit transport: mock HTTP only, never the real site ---
$dxCalls = array();
$dxOk = function ($m, $u, $b, $h, $t) use (&$dxCalls) {
    $dxCalls[] = array($m, $u, $b, $h);
    return array(200, '{"status":"ok"}', '');
};
list($stSave, , $cfgDx) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>0,'transport'=>'dxsummit','host'=>'','port'=>'7300',
    'spotter_mode'=>'member','fixed_call'=>'W8PIG','password'=>'',
    'min_interval'=>'10','rate_exempt'=>'AC9HP'));
check('dxsummit transport saved in DB settings',
    $stSave === 'saved' && $cfgDx['transport'] === 'dxsummit');
$dxSpot = relay_spot($pdo, $wayne, $now + 18000);
list($statusDx, $msgDx) = fpspot_cluster_relay($pdo, $dxSpot, $now + 18000, $dxOk);
check('dxsummit relay sent', $statusDx === 'sent'
    && strpos($msgDx, 'via DX Summit as AC9HP') !== false
    && strpos($msgDx, 'self-spot') !== false);
$dxBody = json_decode($dxCalls[0][2], true);
check('dxsummit payload shape', $dxCalls[0][0] === 'POST'
    && $dxBody['de_call'] === 'AC9HP' && $dxBody['dx_call'] === 'AC9HP'
    && $dxBody['frequency'] === '7030.0'
    && strpos($dxBody['info'], 'FP -4286 QRP CW 5W IN') === 0
    && strlen($dxBody['info']) <= 60);
check('dxsummit UA identifies the club page',
    strpos(implode(' ', $dxCalls[0][3]), 'fpqrp.org') !== false);
check('dxsummit log detail + DX command column',
    strpos(fpspot_get_spot($pdo, $dxSpot['id'])['relay_detail'],
        'Sent via DX Summit') !== false);
// Rejected: status is an error message.
$dxRej = function ($m, $u, $b, $h, $t) {
    return array(200, '{"status":"Invalid frequency"}', '');
};
list($statusDx2) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $wayne, $now + 18100), $now + 18100, $dxRej);
check('dxsummit error status = rejected', $statusDx2 === 'rejected');
// HTTP 500 with no status JSON = failed.
$dx500 = function ($m, $u, $b, $h, $t) {
    return array(500, '<html>oops</html>', '');
};
list($statusDx3) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $wayne, $now + 18200), $now + 18200, $dx500);
check('dxsummit HTTP 500 = failed', $statusDx3 === 'failed');
// Network error / timeout = failed with real error.
$dxDown = function ($m, $u, $b, $h, $t) {
    return array(0, '', 'Connection timed out');
};
$dxDownSpot = relay_spot($pdo, $wayne, $now + 18300);
list($statusDx4) = fpspot_cluster_relay($pdo, $dxDownSpot, $now + 18300, $dxDown);
check('dxsummit timeout = failed, error logged', $statusDx4 === 'failed'
    && strpos(fpspot_get_spot($pdo, $dxDownSpot['id'])['relay_detail'],
        'timed out') !== false);
// JSON 403 -> form-encoded retry succeeds = sent, noted in log.
$dxCalls = array();
$dx403thenOk = function ($m, $u, $b, $h, $t) use (&$dxCalls) {
    $dxCalls[] = array($b, implode(' ', $h));
    return count($dxCalls) === 1
        ? array(403, '<html>Forbidden</html>', '')
        : array(200, '{"status":"ok"}', '');
};
$dxRetrySpot = relay_spot($pdo, $wayne, $now + 18350);
list($statusDxR) = fpspot_cluster_relay($pdo, $dxRetrySpot, $now + 18350, $dx403thenOk);
check('dxsummit 403 JSON then form ok = sent noting form retry',
    $statusDxR === 'sent' && count($dxCalls) === 2
    && strpos($dxCalls[1][0], 'de_call=AC9HP') !== false
    && strpos($dxCalls[1][1], 'application/x-www-form-urlencoded') !== false
    && strpos($dxCalls[0][1], 'Referer: https://www.dxsummit.fi/') !== false
    && strpos(fpspot_get_spot($pdo, $dxRetrySpot['id'])['relay_detail'],
        'form-encoded retry') !== false
    && strpos(fpspot_get_spot($pdo, $dxRetrySpot['id'])['relay_detail'],
        '403') !== false);
// Both encodings fail = failed quoting both statuses/bodies.
$dxBothBad = function ($m, $u, $b, $h, $t) {
    return strpos(implode(' ', $h), 'form-urlencoded') !== false
        ? array(400, 'bad form', '')
        : array(403, 'no json here', '');
};
$dxBadSpot = relay_spot($pdo, $wayne, $now + 18360);
list($statusDxB) = fpspot_cluster_relay($pdo, $dxBadSpot, $now + 18360, $dxBothBad);
$dxBadDetail = fpspot_get_spot($pdo, $dxBadSpot['id'])['relay_detail'];
check('dxsummit both encodings fail = failed quoting both',
    $statusDxB === 'failed'
    && strpos($dxBadDetail, 'JSON HTTP 403') !== false
    && strpos($dxBadDetail, 'no json here') !== false
    && strpos($dxBadDetail, 'form HTTP 400') !== false
    && strpos($dxBadDetail, 'bad form') !== false);
// Test mode: GET reachability only, never a POST.
list($stSave) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>1,'transport'=>'dxsummit','host'=>'','port'=>'7300',
    'spotter_mode'=>'member','fixed_call'=>'W8PIG','password'=>'',
    'min_interval'=>'10','rate_exempt'=>'AC9HP'));
$dxCalls = array();
$dxGet = function ($m, $u, $b, $h, $t) use (&$dxCalls) {
    $dxCalls[] = $m;
    return array(200, '[]', '');
};
list($statusDx5, $msgDx5) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $wayne, $now + 18400), $now + 18400, $dxGet);
check('dxsummit test mode: test_ok, GET only, no post',
    $statusDx5 === 'test_ok' && $dxCalls === array('GET')
    && strpos($msgDx5, 'no spot sent') !== false);
// Test-connection button path likewise.
$dxCalls = array();
list($stTestDx, $detailDx) = fpspot_cluster_test_connection(
    fpspot_cluster_settings($pdo), 'AC9HP', $dxGet);
check('dxsummit test connection: reachable, no post',
    $stTestDx === 'test_ok' && $dxCalls === array('GET')
    && strpos($detailDx, 'no spot submitted') !== false);
// Bad transport value rejected on save.
list($stBadDx) = fpspot_cluster_save_settings($pdo, $wayne, array(
    'enabled'=>1,'test_mode'=>1,'transport'=>'carrier-pigeon','host'=>'',
    'port'=>'7300','spotter_mode'=>'member','fixed_call'=>'W8PIG',
    'password'=>'','min_interval'=>'10','rate_exempt'=>'AC9HP'));
check('invalid transport rejected', $stBadDx === 'invalid');
fpspot_cluster_reset_settings($pdo, $wayne);
check('reset clears dxsummit transport to config telnet',
    fpspot_cluster_settings($pdo)['transport'] === 'telnet');

// --- Spothole transport: mock HTTP only, never the real API ---
check('spothole mode mapping',
    fpspot_spothole_mode('CW') === 'CW'
    && fpspot_spothole_mode('SSB') === 'SSB'
    && fpspot_spothole_mode('FT8') === 'FT8'
    && fpspot_spothole_mode('FT4') === 'FT4'
    && fpspot_spothole_mode('PSK') === 'DATA'
    && fpspot_spothole_mode('DIGITAL') === 'DATA'
    && fpspot_spothole_mode('OTHER') === 'DATA');
check('spothole home node validation',
    fpspot_spothole_valid_home_node('spothole.app:7300')
    && fpspot_spothole_valid_home_node('dxc.example.org')
    && !fpspot_spothole_valid_home_node('https://spothole.app')
    && !fpspot_spothole_valid_home_node('spothole.app:99999')
    && !fpspot_spothole_valid_home_node(''));
check('spothole cluster call validation (SSID, blank ok)',
    fpspot_spothole_valid_cluster_call('W8PIG-3')
    && fpspot_spothole_valid_cluster_call('')
    && !fpspot_spothole_valid_cluster_call('not a call'));
$shBase = array(
    'enabled'=>1,'test_mode'=>0,'transport'=>'spothole','host'=>'',
    'port'=>'7300','spotter_mode'=>'fixed','fixed_call'=>'W8PIG',
    'password'=>'','min_interval'=>'10','rate_exempt'=>'AC9HP',
    'spothole_api_key'=>'test-key-123',
    'spothole_home_node'=>'spothole.app:7300',
    'spothole_cluster_call'=>'W8PIG-3',
    'spothole_cluster_password'=>'cluster-secret');
list($stSave, $msgSave, $cfgSh) =
    fpspot_cluster_save_settings($pdo, $wayne, $shBase);
check('spothole transport + fields saved in DB settings',
    $stSave === 'saved' && $cfgSh['transport'] === 'spothole'
    && $cfgSh['spothole_home_node'] === 'spothole.app:7300'
    && $cfgSh['spothole_cluster_call'] === 'W8PIG-3');
check('save message never contains spothole secrets',
    strpos($msgSave, 'test-key-123') === false
    && strpos($msgSave, 'cluster-secret') === false);
// Blank secrets on re-save keep the stored ones.
$shBlank = $shBase; $shBlank['spothole_api_key'] = '';
$shBlank['spothole_cluster_password'] = '';
list(, , $cfgSh2) = fpspot_cluster_save_settings($pdo, $wayne, $shBlank);
check('blank spothole secrets keep stored values',
    $cfgSh2['spothole_api_key'] === 'test-key-123'
    && $cfgSh2['spothole_cluster_password'] === 'cluster-secret');
// Sent with upstream Cluster (fixed W8PIG, credential W8PIG-3).
$shCalls = array();
$shOk = function ($m, $u, $b, $h, $t) use (&$shCalls) {
    $shCalls[] = array($m, $u, $b, $h);
    return array(201, 'OK', '');
};
$shSpot = relay_spot($pdo, $wayne, $now + 19000);
list($statusSh, $msgSh) =
    fpspot_cluster_relay($pdo, $shSpot, $now + 19000, $shOk);
check('spothole relay sent (fixed, upstream)',
    $statusSh === 'sent'
    && strpos($msgSh, 'via Spothole as W8PIG') !== false
    && strpos($msgSh, 'DXWatch') !== false);
$shBody = json_decode($shCalls[0][2], true);
check('spothole payload shape (Hz, epoch, QRP activity)',
    $shCalls[0][0] === 'POST'
    && strpos($shCalls[0][1], 'spothole.app/api/v3/spot') !== false
    && $shBody['spot']['dx_call'] === 'AC9HP'
    && $shBody['spot']['de_call'] === 'W8PIG'
    && $shBody['spot']['freq'] === 7030000
    && $shBody['spot']['time'] === $now + 19000
    && $shBody['spot']['mode'] === 'CW'
    && strpos($shBody['spot']['comment'], 'FP -4286 QRP CW 5W IN') === 0
    && strlen($shBody['spot']['comment']) <= 60
    && $shBody['spot']['activities'] === array('QRP'));
check('spothole upstream handling credentials',
    $shBody['handling']['upstream_providers'] === array('Cluster')
    && $shBody['handling']['upstream_credentials']['Cluster']['home_node']
        === 'spothole.app:7300'
    && $shBody['handling']['upstream_credentials']['Cluster']['callsign']
        === 'W8PIG-3'
    && $shBody['handling']['upstream_credentials']['Cluster']['password']
        === 'cluster-secret');
check('spothole X-API-Key header sent',
    strpos(implode(' ', $shCalls[0][3]), 'X-API-Key: test-key-123') !== false);
$shDetail = fpspot_get_spot($pdo, $shSpot['id'])['relay_detail'];
check('spothole log: upstream noted, payload logged redacted, secrets absent',
    strpos($shDetail, 'Sent via Spothole as W8PIG') !== false
    && strpos($shDetail, 'upstream Cluster') !== false
    && strpos($shDetail, '[sent payload: {"spot":{"dx_call":"AC9HP"') !== false
    && strpos($shDetail, '"password":"[redacted]"') !== false
    && strpos($shDetail, 'test-key-123') === false
    && strpos($shDetail, 'cluster-secret') === false
    && strpos($msgSh, 'test-key-123') === false);
// Blank cluster call derives de_call (upstream still included).
list($shPayload) = fpspot_spothole_payload($shSpot, 'W8PIG',
    array_merge($cfgSh, array('spothole_cluster_call' => '')), $now);
check('blank cluster call derives de_call for upstream',
    $shPayload['handling']['upstream_credentials']['Cluster']['callsign']
        === 'W8PIG');
// Member mode: credential base mismatch = Spothole only, honest log.
$shMember = $shBlank; $shMember['spotter_mode'] = 'member';
fpspot_cluster_save_settings($pdo, $wayne, $shMember);
$shCalls = array();
$shOnlySpot = relay_spot($pdo, $wayne, $now + 19100);
list($statusSh2, $msgSh2) =
    fpspot_cluster_relay($pdo, $shOnlySpot, $now + 19100, $shOk);
$shBody2 = json_decode($shCalls[0][2], true);
check('spothole member mismatch: sent, no handling block',
    $statusSh2 === 'sent' && !isset($shBody2['handling'])
    && $shBody2['spot']['de_call'] === 'AC9HP');
check('spothole-only log detail is honest',
    strpos(fpspot_get_spot($pdo, $shOnlySpot['id'])['relay_detail'],
        'sent to Spothole only, no upstream Cluster') !== false
    && strpos($msgSh2, 'Spothole only') !== false
    && strpos($msgSh2, 'self-spot') !== false);
// 401 = rejected quoting body, echoed secret redacted.
$sh401 = function ($m, $u, $b, $h, $t) {
    return array(401, 'bad key test-key-123', '');
};
$sh401Spot = relay_spot($pdo, $wayne, $now + 19200);
list($statusSh3) = fpspot_cluster_relay($pdo, $sh401Spot, $now + 19200, $sh401);
$sh401Detail = fpspot_get_spot($pdo, $sh401Spot['id'])['relay_detail'];
check('spothole 401 = rejected quoting body, key redacted',
    $statusSh3 === 'rejected'
    && strpos($sh401Detail, 'HTTP 401') !== false
    && strpos($sh401Detail, 'bad key') !== false
    && strpos($sh401Detail, 'test-key-123') === false);
// 500 = failed quoting body.
$sh500 = function ($m, $u, $b, $h, $t) {
    return array(500, 'server exploded', '');
};
$sh500Spot = relay_spot($pdo, $wayne, $now + 19300);
list($statusSh4) = fpspot_cluster_relay($pdo, $sh500Spot, $now + 19300, $sh500);
check('spothole 500 = failed quoting body',
    $statusSh4 === 'failed'
    && strpos(fpspot_get_spot($pdo, $sh500Spot['id'])['relay_detail'],
        'server exploded') !== false);
// Test mode: GET /options only, never a POST; key/upstream noted.
$shTestMode = $shBlank; $shTestMode['test_mode'] = 1;
$shTestMode['spotter_mode'] = 'fixed';
fpspot_cluster_save_settings($pdo, $wayne, $shTestMode);
$shCalls = array();
$shOptions = function ($m, $u, $b, $h, $t) use (&$shCalls) {
    $shCalls[] = array($m, $u);
    return array(200, '{"add_allowed":true,'
        . '"spot_submit_providers":["Cluster"],'
        . '"activities":["QRP"]}', '');
};
$shTestSpot = relay_spot($pdo, $wayne, $now + 19400);
list($statusSh5, $msgSh5) =
    fpspot_cluster_relay($pdo, $shTestSpot, $now + 19400, $shOptions);
$shTestDetail = fpspot_get_spot($pdo, $shTestSpot['id'])['relay_detail'];
check('spothole test mode: test_ok, GET options only, no post',
    $statusSh5 === 'test_ok' && count($shCalls) === 1
    && $shCalls[0][0] === 'GET'
    && strpos($shCalls[0][1], '/api/v3/options') !== false
    && strpos($msgSh5, 'no spot sent') !== false);
check('spothole test detail: key set, upstream set, options parsed',
    strpos($shTestDetail, 'API key set') !== false
    && strpos($shTestDetail, 'upstream Cluster credentials set') !== false
    && strpos($shTestDetail, 'add_allowed=true') !== false
    && strpos($shTestDetail, 'Cluster') !== false
    && strpos($shTestDetail, 'test-key-123') === false
    && strpos($shTestDetail, 'cluster-secret') === false);
// Test connection with no API key: reachable test_ok, key
// absence stated clearly, still GET only.
$shCalls = array();
list($stTestSh, $detailSh) = fpspot_cluster_test_connection(
    array_merge(fpspot_cluster_settings($pdo),
        array('spothole_api_key' => '')), 'AC9HP', $shOptions);
check('spothole test connection: missing key reported, GET only',
    $stTestSh === 'test_ok' && count($shCalls) === 1
    && $shCalls[0][0] === 'GET'
    && strpos($detailSh, 'API key NOT configured') !== false
    && strpos($detailSh, 'No spot submitted') !== false);
// Missing API key on a real relay: failed, NO POST attempted.
$shClear = $shBlank; $shClear['test_mode'] = 0;
$shClear['clear_spothole_api_key'] = 1;
list(, , $cfgSh3) = fpspot_cluster_save_settings($pdo, $wayne, $shClear);
check('clear checkbox wipes spothole API key',
    $cfgSh3['spothole_api_key'] === '');
$shCalls = array();
$shNoKeySpot = relay_spot($pdo, $wayne, $now + 19500);
list($statusSh6) =
    fpspot_cluster_relay($pdo, $shNoKeySpot, $now + 19500, $shOk);
check('spothole missing key = failed, no POST',
    $statusSh6 === 'failed' && count($shCalls) === 0
    && strpos(fpspot_get_spot($pdo, $shNoKeySpot['id'])['relay_detail'],
        'Spothole API key not configured') !== false);
// Invalid spothole fields rejected on save, settings untouched.
$shBad = $shBase; $shBad['spothole_home_node'] = 'bad node;rm';
$shBad['spothole_cluster_call'] = 'not a call';
list($stBadSh) = fpspot_cluster_save_settings($pdo, $wayne, $shBad);
check('invalid spothole home node / cluster call rejected',
    $stBadSh === 'invalid'
    && fpspot_cluster_settings($pdo)['spothole_home_node']
        === 'spothole.app:7300');
fpspot_cluster_reset_settings($pdo, $wayne);
$cfgShReset = fpspot_cluster_settings($pdo);
check('reset clears spothole to config defaults',
    $cfgShReset['transport'] === 'telnet'
    && $cfgShReset['spothole_api_key'] === ''
    && $cfgShReset['spothole_cluster_password'] === ''
    && $cfgShReset['spothole_home_node'] === 'spothole.app:7300');
// Admin form carries the spothole fields, secrets write-only.
$adminSrcSh = file_get_contents(dirname(__DIR__) . '/admin.php');
check('admin spothole option + write-only secret fields',
    strpos($adminSrcSh,
        'Spothole API (HTTPS, upstream to cluster)') !== false
    && strpos($adminSrcSh, 'name="spothole_api_key"') !== false
    && strpos($adminSrcSh, 'name="spothole_cluster_password"') !== false
    && strpos($adminSrcSh, 'name="clear_spothole_api_key"') !== false
    && strpos($adminSrcSh, 'spothole-field') !== false
    && strpos($adminSrcSh, 'fixed spotter mode') !== false);

// --- Spothole 422 regression (2026-12-13): body must arrive ---
check('https transport selection curl/stream',
    fpspot_https_transport(true) === 'curl'
    && fpspot_https_transport(false) === 'stream');
$prepBody = '{"spot":{"dx_call":"AC9HP"}}';
$prep = fpspot_http_prepare_headers($prepBody, array(
    'Content-Type: application/json',
    "X-API-Key: padded-key\r\nInjected: nope",
    'Content-Length: 999'), true);
check('http headers: exact Content-Length, stale dropped, CR/LF stripped',
    in_array('Content-Length: ' . strlen($prepBody), $prep, true)
    && !in_array('Content-Length: 999', $prep, true)
    && in_array('Expect:', $prep, true)
    && strpos(implode("\n", $prep), "\r") === false
    && strpos(implode(' ', $prep), 'Injected: nope') !== false);
check('http headers: GET body null has no Content-Length',
    strpos(implode(' ', fpspot_http_prepare_headers(
        null, array('Accept: application/json'))),
        'Content-Length') === false);
// Padded pasted secrets trim on save (trailing newline ok).
$shPadded = $shBase;
$shPadded['spothole_api_key'] = "  padded-key-123\r\n";
$shPadded['spothole_cluster_password'] = " padded-pw-123\n";
list($stPad, , $cfgPad) =
    fpspot_cluster_save_settings($pdo, $wayne, $shPadded);
check('spothole secrets trimmed on save',
    $stPad === 'saved'
    && $cfgPad['spothole_api_key'] === 'padded-key-123'
    && $cfgPad['spothole_cluster_password'] === 'padded-pw-123');
fpspot_cluster_reset_settings($pdo, $wayne);
// Mock capture of a 422: body decodes with required fields,
// key header trimmed, diag in detail, secrets absent.
$sh422Calls = array();
$sh422 = function ($m, $u, $b, $h, $t) use (&$sh422Calls) {
    $sh422Calls[] = array($m, $u, $b, $h);
    return array(422, "Error - 'time', 'dx_call', 'freq' and "
        . "'de_call' must be provided as a minimum.", '');
};
list($st422, $detail422) = fpspot_spothole_submit(
    array('callsign'=>'AC9HP','freq_khz'=>7030,'fpn'=>-4286,
        'mode'=>'CW','power_w'=>5,'state'=>'IN','comment'=>'IN TEST'),
    'W8PIG',
    array('spothole_api_key'=>"  key-422\r\n",
        'spothole_home_node'=>'spothole.app:7300',
        'spothole_cluster_call'=>'W8PIG',
        'spothole_cluster_password'=>" pw-422 \n"),
    $now, $sh422);
$body422 = json_decode($sh422Calls[0][2], true);
check('spothole 422 mock: body JSON has required spot fields',
    $st422 === 'rejected' && is_array($body422)
    && $body422['spot']['dx_call'] === 'AC9HP'
    && $body422['spot']['de_call'] === 'W8PIG'
    && $body422['spot']['freq'] === 7030000
    && $body422['spot']['time'] === $now
    && $body422['handling']['upstream_credentials']['Cluster']
        ['password'] === 'pw-422');
check('spothole 422 mock: trimmed key header, diag logged, no secrets',
    in_array('X-API-Key: key-422', $sh422Calls[0][3], true)
    && strpos($detail422, 'payload ' . strlen($sh422Calls[0][2])
        . ' bytes; keys spot,handling; spot keys dx_call,de_call,'
        . 'freq,time,mode,comment,activities') !== false
    && strpos($detail422, '[sent payload: {"spot":{"dx_call":"AC9HP","de_call":"W8PIG","freq":7030000') !== false
    && strpos($detail422, '"password":"[redacted]"') !== false
    && strpos($detail422, 'key-422') === false
    && strpos($detail422, 'pw-422') === false);
// 201 body decides (2026-12-13 live): "OK" = sent upstream,
// "Warning - ... saved to Spothole only" = upstream failed.
$shCfgResp = array('spothole_api_key'=>'key-resp',
    'spothole_home_node'=>'spothole.app:7300',
    'spothole_cluster_call'=>'W8PIG',
    'spothole_cluster_password'=>'pw-resp');
$shSpotResp = array('callsign'=>'AC9HP','freq_khz'=>7030.1,
    'fpn'=>-4286,'mode'=>'CW','power_w'=>5,'state'=>'IN',
    'comment'=>'IN TEST');
$sh201Ok = function ($m, $u, $b, $h, $t) {
    return array(201, '"OK"', '');
};
list($st201Ok, $detail201Ok) = fpspot_spothole_submit(
    $shSpotResp, 'W8PIG', $shCfgResp, $now, $sh201Ok);
check('spothole 201 "OK" (JSON string) = sent, response logged',
    $st201Ok === 'sent'
    && strpos($detail201Ok, 'Sent via Spothole as W8PIG') !== false
    && strpos($detail201Ok, '[response: ""OK""]') !== false
    && strpos($detail201Ok, 'key-resp') === false
    && strpos($detail201Ok, 'pw-resp') === false);
$sh201Warn = function ($m, $u, $b, $h, $t) {
    return array(201, '"Warning - Cluster: login failed. '
        . 'The spot was saved to Spothole only."', '');
};
list($st201Warn, $detail201Warn) = fpspot_spothole_submit(
    $shSpotResp, 'W8PIG', $shCfgResp, $now, $sh201Warn);
check('spothole 201 Warning saved-only = failed, warning+payload logged',
    $st201Warn === 'failed'
    && strpos($detail201Warn, 'Spothole upstream failed as W8PIG'
        . ' (HTTP 201)') !== false
    && strpos($detail201Warn, 'Warning - Cluster: login failed. '
        . 'The spot was saved to Spothole only.') !== false
    && strpos($detail201Warn, '[response: ""Warning - Cluster:') !== false
    && strpos($detail201Warn, '[sent payload: {"spot":') !== false
    && strpos($detail201Warn, '"password":"[redacted]"') !== false
    && strpos($detail201Warn, 'spot not sent to the cluster') !== false
    && strpos($detail201Warn, 'key-resp') === false
    && strpos($detail201Warn, 'pw-resp') === false);
$sh201Partial = function ($m, $u, $b, $h, $t) {
    return array(201, '"Warning - Cluster: partial submission, '
        . 'some providers failed."', '');
};
list($st201Partial, $detail201Partial) = fpspot_spothole_submit(
    $shSpotResp, 'W8PIG', $shCfgResp, $now, $sh201Partial);
check('spothole 201 Warning partial = failed, warning quoted',
    $st201Partial === 'failed'
    && strpos($detail201Partial, 'Warning - Cluster: partial'
        . ' submission') !== false
    && strpos($detail201Partial, 'spot not sent to the cluster') !== false);
// json_encode failure: failed, mock never called (no empty POST).
$shJsonCalls = 0;
$shJsonMock = function ($m, $u, $b, $h, $t) use (&$shJsonCalls) {
    $shJsonCalls++; return array(201, 'OK', '');
};
list($stJson, $detailJson) = fpspot_spothole_submit(
    array('callsign'=>'AC9HP','freq_khz'=>7030,'fpn'=>-4286,
        'mode'=>'CW','power_w'=>5,'state'=>'IN','comment'=>''),
    'W8PIG',
    array('spothole_api_key'=>'key-json',
        'spothole_home_node'=>'spothole.app:7300',
        'spothole_cluster_call'=>'W8PIG',
        'spothole_cluster_password'=>"\xB1\x31"),
    $now, $shJsonMock);
check('spothole json_encode failure = failed, no POST',
    $stJson === 'failed' && $shJsonCalls === 0
    && strpos($detailJson, 'JSON-encoded') !== false);
$dxJsonCalls = 0;
$dxJsonMock = function ($m, $u, $b, $h, $t) use (&$dxJsonCalls) {
    $dxJsonCalls++; return array(200, '{"status":"ok"}', '');
};
list($stDxJson, $detailDxJson) = fpspot_dxsummit_submit(
    array('callsign'=>'AC9HP','freq_khz'=>7030,'fpn'=>-4286,
        'mode'=>'CW','power_w'=>5,'state'=>"\xB1\x31",'comment'=>''),
    'W8PIG', $dxJsonMock);
check('dxsummit json_encode failure = failed, no POST',
    $stDxJson === 'failed' && $dxJsonCalls === 0
    && strpos($detailDxJson, 'could not be encoded') !== false);


// CSRF
$tok = fpspot_csrf_token();
check('csrf token verifies', fpspot_csrf_ok($tok));
check('csrf bad token rejected', !fpspot_csrf_ok('deadbeef'));
check('csrf empty rejected', !fpspot_csrf_ok(''));

// Auth gate: standalone login against seeded roster
// Roster sign varies: AC9HP positive (standalone CSV style),
// KB9BVN negative (live roster style). Both must work.
$pdo->exec("INSERT INTO members (fpn, callsign, firstname, state, is_sk, is_admin)
            VALUES (4286, 'AC9HP', 'Wayne', 'IN', 0, 0),
                   (-57, 'KB9BVN', 'Brian', 'IN', 0, 0),
                   (9999, 'W9SK', 'Silent', 'IN', 1, 0)");
list($u, $e) = fpspot_try_login($pdo, 'AC9HP', '', '-4286');
check('standalone login, negative FP input vs positive roster',
    $u && $u['call'] === 'AC9HP' && $u['fpn'] === -4286
    && $_SESSION['fpspot_fpn'] === -4286);
fpspot_logout();
list($u, $e) = fpspot_try_login($pdo, 'KB9BVN', '', '57');
check('standalone login, positive FP input vs negative roster',
    $u && $u['fpn'] === -57);
fpspot_logout();
check('lookup_member matches either roster/input sign',
    fpspot_lookup_member($pdo, 'AC9HP', -4286) !== null
    && fpspot_lookup_member($pdo, 'KB9BVN', 57) !== null
    && fpspot_lookup_member($pdo, 'KB9BVN', -57) !== null);
// Legacy positive session + shared fp_user of either sign.
$_SESSION['fpspot_call'] = 'AC9HP'; $_SESSION['fpspot_fpn'] = 4286;
$_SESSION['fpspot_javelina'] = 0;
$legacyUser = fpspot_current_user($pdo);
check('legacy positive session normalised negative',
    $legacyUser['fpn'] === -4286 && $_SESSION['fpspot_fpn'] === -4286);
fpspot_logout();
$_SESSION['fp_user'] = array('call' => 'AC9HP', 'fpn' => 4286,
    'name' => 'Wayne', 'is_javelina' => 0);
check('shared fp_user positive normalised negative',
    fpspot_current_user($pdo)['fpn'] === -4286);
fpspot_logout();
$_SESSION['fp_user'] = array('call' => 'AC9HP', 'fpn' => -4286,
    'name' => 'Wayne', 'is_javelina' => 0);
check('shared fp_user negative kept negative',
    fpspot_current_user($pdo)['fpn'] === -4286);
fpspot_logout();
list($u2, $e2) = fpspot_try_login($pdo, 'AC9HP', '', '1111');
check('wrong FP number refused', $u2 === null && $e2 !== '');
list($u3, $e3) = fpspot_try_login($pdo, 'W9SK', '', '9999');
check('Silent Key refused', $u3 === null);
check('admin pair recognised (negative user, negative config)',
    fpspot_is_admin($pdo, $wayne));
$waynePos = $wayne; $waynePos['fpn'] = 4286;
check('admin pair recognised (positive user vs config)',
    fpspot_is_admin($pdo, $waynePos));
check('javelina not admin', !fpspot_is_admin($pdo, $jav));

// --- Inbound spots (Piggies in the Wild), fixture JSON only ---
require_once dirname(__DIR__) . '/external.php';
$roster = fpspot_roster_set($pdo);
check('roster has living member', isset($roster['AC9HP']));
check('roster fpn negative from either roster sign',
    $roster['AC9HP']['fpn'] === -4286 && $roster['KB9BVN']['fpn'] === -57
    && $roster['W8PIG']['fpn'] === 0);
check('roster excludes Silent Key', !isset($roster['W9SK']));
check('roster includes W8PIG', isset($roster['W8PIG']));
check('portable /P matches', fpspot_match_roster('AC9HP/P', $roster)[0] === 'AC9HP');
check('portable /QRP matches', fpspot_match_roster('AC9HP/QRP', $roster)[0] === 'AC9HP');
check('prefix form matches', fpspot_match_roster('W1/AC9HP', $roster)[0] === 'AC9HP');
check('non-member no match', fpspot_match_roster('W1AW', $roster) === null);
check('SK call no match', fpspot_match_roster('W9SK', $roster) === null);

$clusterJson = json_encode(array('spots' => array(
    array('spotter' => 'K1ABC', 'dxcall' => 'AC9HP/P', 'freq' => 7030.2,
          'band' => '40', 'mode' => 'CW', 'comment' => 'QRP <b>fp</b>',
          'time' => gmdate('Y-m-d\TH:i:s\Z', $now - 180)),
    array('spotter' => 'K1ABC', 'dxcall' => 'W1AW', 'freq' => 14060,
          'band' => '20', 'mode' => 'CW', 'comment' => '',
          'time' => gmdate('Y-m-d\TH:i:s\Z', $now - 60)),
    array('spotter' => 'N0XYZ', 'dxcall' => 'W8PIG', 'freq' => 14061,
          'band' => '20', 'mode' => 'SSB', 'comment' => 'club station',
          'time' => gmdate('Y-m-d\TH:i:s\Z', $now - 300)),
)));
$parsed = fpspot_parse_cluster($clusterJson, $roster, $now);
check('cluster parse keeps FP only', count($parsed) === 2);
check('cluster parse portable resolved', $parsed[0]['callsign'] === 'AC9HP');
check('cluster band normalised', $parsed[0]['band'] === '40M');
check('cluster comment sanitised', strpos($parsed[0]['comment'], '<') === false);

$rbnJson = json_encode(array('rbn' => array(
    array('dxcall' => 'AC9HP', 'band' => '40', 'mode' => 'CW',
          'freq' => 7030.4, 'age' => 240,
          'skimmers' => array(array('call' => 'W3LPL', 'snr' => 18),
                              array('call' => 'K9IMM', 'snr' => 9))),
)));
$rbnParsed = fpspot_parse_rbn($rbnJson, $roster, $now);
check('rbn parse one FP row', count($rbnParsed) === 1);
check('rbn age to time', $rbnParsed[0]['spotted_at'] === $now - 240);
check('rbn best skimmer+snr', $rbnParsed[0]['spotter'] === 'W3LPL'
    && $rbnParsed[0]['snr'] === 18);

// Refresh with fixture fetcher, throttle, stale-on-failure
$fetchCount = 0;
$fetcher = function ($url) use (&$fetchCount, $clusterJson, $rbnJson) {
    $fetchCount++;
    return strpos($url, 'rbn') !== false ? $rbnJson : $clusterJson;
};
list($refreshed, $lastFetch) = fpspot_external_refresh($pdo, $now, false, $fetcher);
check('external refresh ran', $refreshed === true && $fetchCount === 2);
list($refreshed2) = fpspot_external_refresh($pdo, $now + 30, false, $fetcher);
check('cache throttle: no refetch when fresh', $refreshed2 === false && $fetchCount === 2);
$wild = fpspot_wild_spots($pdo, '', $now);
check('wild list merged count', count($wild) === 2); // AC9HP merged + W8PIG
$ac = null;
foreach ($wild as $w) if ($w['callsign'] === 'AC9HP') $ac = $w;
check('wild merge combined badges', $ac && count($ac['sources']) === 2);
check('wild merge keeps spotter+skimmer', $ac && $ac['spotter'] === 'K1ABC'
    && $ac['skimmer'] === 'W3LPL' && $ac['snr'] === 18);
check('wild age minutes', $ac && $ac['age_min'] === 3);
check('wild band filter', count(fpspot_wild_spots($pdo, '20M', $now)) === 1);
check('wild expiry window', count(fpspot_wild_spots($pdo, '', $now + 31 * 60)) === 0);
// Stale on failure: forced refresh with dead fetcher keeps rows
$dead = function ($url) { return null; };
list($refreshed3, $last3) = fpspot_external_refresh($pdo, $now + 120, true, $dead);
check('failed refresh reported', $refreshed3 === false);
check('stale cache still served', count(fpspot_wild_spots($pdo, '', $now + 120)) === 2);
// Cron guard: poll.php refuses web SAPI (simulated by source check)
$pollSrc = file_get_contents(dirname(__DIR__) . '/poll.php');
check('poll.php CLI guard present', strpos($pollSrc, "PHP_SAPI !== 'cli'") !== false);

// --- PSK Reporter sweep, fixture XML only (no network) ---
check('mode class CW/SSB/DIGI/unknown',
    fpspot_mode_class('CW') === 'CW' && fpspot_mode_class('USB') === 'SSB'
    && fpspot_mode_class('FT8') === 'DIGI' && fpspot_mode_class('PSK31') === 'DIGI'
    && fpspot_mode_class('RTTY') === 'DIGI' && fpspot_mode_class('') === '');
$pskXml = '<?xml version="1.0" encoding="UTF-8"?>'
  . '<receptionReports>'
  . '<receptionReport receiverCallsign="K1ABC" receiverLocator="FN42" senderCallsign="AC9HP" frequency="14075123" flowStartSeconds="' . ($now - 120) . '" mode="FT8" sNR="-12"/>'
  . '<receptionReport receiverCallsign="W3LPL" senderCallsign="AC9HP" frequency=14075987 flowStartSeconds=' . ($now - 60) . ' mode="FT8" sNR="-5"/>'
  . '<receptionReport receiverCallsign="K1ABC" senderCallsign="AC9HP" frequency="14075200" flowStartSeconds="' . ($now - 300) . '" mode="FT8" sNR="-18"/>'
  . '<receptionReport receiverCallsign="K1ABC" senderCallsign="W1AW" frequency="14075300" flowStartSeconds="' . ($now - 60) . '" mode="FT8" sNR="-1"/>'
  . '<receptionReport receiverCallsign="N0XYZ" senderCallsign="W9SK" frequency="14075400" flowStartSeconds="' . ($now - 60) . '" mode="FT8" sNR="-2"/>'
  . '<receptionReport receiverCallsign="DL1ABC" senderCallsign="W8PIG/P" frequency="7076123" flowStartSeconds="' . ($now - 90) . '" mode="FT8" sNR="-9"/>'
  . '<receptionReport receiverCallsign="K1ABC" senderCallsign="AC9HP" frequency="9999999" flowStartSeconds="' . ($now - 60) . '" mode="FT8" sNR="-3"/>'
  . '</receptionReports>';
$reports = fpspot_parse_psk_reports($pskXml);
check('psk xml parse count (quoted+unquoted attrs)', count($reports) === 7);
check('psk xml fields', $reports[0]['sender'] === 'AC9HP'
    && abs($reports[0]['freq_khz'] - 14075.123) < 0.001
    && $reports[0]['snr'] === -12 && $reports[0]['mode'] === 'FT8');
check('psk garbage xml parses empty',
    fpspot_parse_psk_reports('<html>nope</html>') === array()
    && fpspot_parse_psk_reports('') === array());
$agg = fpspot_psk_aggregate($reports, $roster, $now);
check('psk aggregate: FP only, SK + out-of-band dropped', count($agg) === 2);
$acPsk = null; $pigPsk = null;
foreach ($agg as $g) {
    if ($g['callsign'] === 'AC9HP') $acPsk = $g;
    if ($g['callsign'] === 'W8PIG') $pigPsk = $g;
}
check('psk aggregate rx count distinct', $acPsk && $acPsk['rx_count'] === 2);
check('psk aggregate best snr + receiver', $acPsk && $acPsk['snr'] === -5
    && $acPsk['spotter'] === 'W3LPL');
check('psk aggregate latest time/freq', $acPsk
    && $acPsk['spotted_at'] === $now - 60
    && abs($acPsk['freq_khz'] - 14075.987) < 0.001);
check('psk portable club call matched', $pigPsk && $pigPsk['band'] === '40M');
$url = fpspot_psk_query_url(array('20M', 'FT8', 14074));
check('psk query url frange/mode/params',
    strpos($url, 'mode=FT8') !== false
    && strpos($url, 'frange=14073500-14077500') !== false
    && strpos($url, 'flowStartSeconds=-1800') !== false
    && strpos($url, 'rronly=1') !== false
    && strpos($url, 'appcontact') === false); // blank default: no email shipped
check('psk segments cover 8 bands x FT8/FT4',
    count(fpspot_psk_segments()) === 16);

// Sweep refresh with fixture fetcher: stores, floor, stale.
$pskCalls = 0;
$pskFetcher = function ($u) use (&$pskCalls, $pskXml) {
    $pskCalls++;
    return strpos($u, 'mode=FT8') !== false ? $pskXml : '<receptionReports/>';
};
list($pskOk, $pskLast, $pskStatus) = fpspot_psk_refresh($pdo, $now + 600, false, $pskFetcher);
check('psk sweep ran', $pskOk === true && $pskCalls === 16);
check('psk status recorded', strpos($pskStatus, 'ok:') === 0
    && fpspot_psk_status($pdo)['status'] === $pskStatus);
$wildPsk = fpspot_wild_spots($pdo, '20M', $now + 600);
$acWild = null;
foreach ($wildPsk as $w) if ($w['callsign'] === 'AC9HP') $acWild = $w;
check('psk row in wild with badge data', $acWild
    && in_array('psk', $acWild['sources'], true)
    && $acWild['mode'] === 'FT8' && $acWild['psk_rx'] === 2
    && $acWild['psk_snr'] === -5 && $acWild['psk_heard_by'] === 'W3LPL');
// 5-minute floor: immediate re-sweep refused even when forced
// (cron), fetcher untouched.
$pskCalls = 0;
list($pskOk2, , $pskStatus2) = fpspot_psk_refresh($pdo, $now + 660, true, $pskFetcher);
check('psk 5-min floor enforced', $pskOk2 === false
    && $pskStatus2 === 'fresh' && $pskCalls === 0);
// After the floor, a dead feed keeps stale rows + records error.
list($pskOk3, , $pskStatus3) = fpspot_psk_refresh($pdo, $now + 960, false, $dead);
check('psk failure reported', $pskOk3 === false
    && strpos($pskStatus3, 'error:') === 0);
check('psk stale rows still served',
    count(fpspot_wild_spots($pdo, '20M', $now + 960)) >= 1);
check('psk error time in status', fpspot_psk_status($pdo)['last_error'] === $now + 960);
// Digi merge: cluster DIGI spot + PSK FT8 same piggie/band,
// 2.5 kHz apart (watering hole) merge, specific mode wins.
fpspot_external_store($pdo, array(array(
    'callsign' => 'AC9HP', 'fpn' => 4286, 'name' => 'Wayne', 'state' => 'IN',
    'source' => 'cluster', 'freq_khz' => 14073.5, 'band' => '20M',
    'mode' => 'FT8/FT4', 'spotter' => 'K1ABC', 'snr' => null,
    'comment' => 'digi', 'spotted_at' => $now + 900)), $now + 900);
$wildMerge = fpspot_wild_spots($pdo, '20M', $now + 960);
$acMerge = null; $acCount = 0;
foreach ($wildMerge as $w) if ($w['callsign'] === 'AC9HP') { $acMerge = $w; $acCount++; }
check('psk+cluster digi merge one row', $acCount === 1 && $acMerge
    && in_array('psk', $acMerge['sources'], true)
    && in_array('cluster', $acMerge['sources'], true));
check('specific FT8 mode beats FT8/FT4', $acMerge && $acMerge['mode'] === 'FT8');
check('wild fpn negative', $acMerge && $acMerge['fpn'] === -4286);
check('external_spots stored negative (positive input row)',
    (int)$pdo->query("SELECT MIN(fpn) FROM external_spots")->fetchColumn() === -4286
    && (int)$pdo->query("SELECT COUNT(*) FROM external_spots WHERE fpn > 0")->fetchColumn() === 0);
// Legacy positive active spot: own-spot match + QSY rewrites
// the same row negative; QRT ends a legacy row too.
$pdo->exec("DELETE FROM spots WHERE callsign='KB9BVN'");
$pdo->prepare("INSERT INTO spots (callsign,fpn,name,state,is_javelina,
    freq_khz,band,mode,power_w,comment,duration_min,spotted_at,
    updated_at,expires_at) VALUES ('KB9BVN',57,'Brian','IN',0,7030,
    '40M','CW',5,'',30,:t,:t,:e)")
    ->execute(array(':t' => $now + 900, ':e' => $now + 2700));
$brian = array('call' => 'KB9BVN', 'fpn' => -57, 'is_javelina' => false,
               'name' => 'Brian', 'state' => 'IN');
check('my_active_spot finds legacy positive row',
    fpspot_my_active_spot($pdo, $brian, $now + 960) !== null);
list($bQsy) = fpspot_save_spot($pdo, $brian, 14060, 'CW', 5, '', 30, $now + 960);
check('QSY legacy row in place, stored negative',
    $bQsy && (int)$bQsy['fpn'] === -57
    && (int)$pdo->query("SELECT COUNT(*) FROM spots WHERE callsign='KB9BVN' AND ended_at IS NULL")->fetchColumn() === 1);
$pdo->exec("UPDATE spots SET fpn=57 WHERE callsign='KB9BVN' AND ended_at IS NULL");
check('QRT ends legacy positive row',
    fpspot_end_spot($pdo, $brian, $now + 1000) === true
    && fpspot_my_active_spot($pdo, $brian, $now + 1000) === null);


// Admin settings panels collapsible (<details> + localStorage);
// active spots / relay log / recent stay plain visible sections.
$adminHtml = file_get_contents(dirname(__DIR__) . '/admin.php');
check('admin relay+feeds panels collapsible, default open',
    strpos($adminHtml, '<details class="panel admin-collapse" data-panel="relay-settings" open>') !== false
    && strpos($adminHtml, 'data-panel="inbound-feeds" open>') !== false
    && substr_count($adminHtml, '</details>') === 2);
check('admin collapse state remembered per panel',
    strpos($adminHtml, "'fpspot_admin_panel_'") !== false
    && strpos($adminHtml, "addEventListener('toggle'") !== false);
check('admin log/active panels not collapsible',
    strpos($adminHtml, '<section class="panel">' . "\n  <h2>Active spots") !== false
    && strpos($adminHtml, '<section class="panel">' . "\n  <h2>Cluster relay log") !== false);


// KG5ZID stale-panel report: api my_spot active then expired
$hardy = array('call' => 'KG5ZID', 'fpn' => -4195,
    'is_javelina' => false, 'name' => 'Hardy', 'state' => 'TX');
$t0 = $now + 100000;
list($hSpot) = fpspot_save_spot($pdo, $hardy, 10106.7, 'CW', 5, '', 10, $t0);
$hApi = fpspot_api_my_spot($pdo, $hardy, $t0 + 60);
check('api my_spot active with minutes_left',
    $hSpot && $hApi && $hApi['callsign'] === 'KG5ZID'
    && $hApi['minutes_left'] === 9 && $hApi['fpn'] === -4195);
check('api my_spot null after expiry (stale tab resets)',
    fpspot_api_my_spot($pdo, $hardy, $t0 + 3600) === null);
check('api my_spot null when logged out',
    fpspot_api_my_spot($pdo, null, $t0) === null);
$indexHtml = file_get_contents(dirname(__DIR__) . '/index.php');
check('spot panel ids for poll sync',
    strpos($indexHtml, 'id="my-spot-notice"') !== false
    && strpos($indexHtml, 'id="spot-submit"') !== false
    && strpos($indexHtml, 'id="qrt-form"') !== false);
$spotJs = file_get_contents(dirname(__DIR__) . '/assets/spot.js');
check('poll updates panel + pageshow refocus re-poll',
    strpos($spotJs, 'updateMySpotPanel(data)') !== false
    && strpos($spotJs, "addEventListener('pageshow'") !== false
    && strpos($spotJs, 'ev.persisted') !== false);

// Discord webhook relay (mock HTTP, never a real webhook)
$dcUrl = 'https://discord.com/api/webhooks/123456789/test-token_ABC-123';
check('discord webhook URL validation',
    fpspot_discord_valid_webhook_url($dcUrl)
    && fpspot_discord_valid_webhook_url(
        'https://discordapp.com/api/webhooks/42/abc')
    && !fpspot_discord_valid_webhook_url(
        'http://discord.com/api/webhooks/42/abc')
    && !fpspot_discord_valid_webhook_url(
        'https://evil.example/api/webhooks/42/abc')
    && !fpspot_discord_valid_webhook_url(
        'https://discord.com/api/webhooks/42/abc?wait=true')
    && !fpspot_discord_valid_webhook_url(''));
$dcSpot = array('id'=>null,'callsign'=>'AC9HP','fpn'=>-4286,
    'state'=>'IN','freq_khz'=>7030.1,'mode'=>'CW','power_w'=>5,
    'comment'=>'CQ FP @everyone');
$dcPayload = fpspot_discord_payload($dcSpot, 'new');
check('discord payload: username, mentions disabled, format',
    $dcPayload['username'] === 'W8PIG Spots'
    && $dcPayload['allowed_mentions'] === array('parse'=>array())
    && strpos($dcPayload['content'],
        'AC9HP (FP -4286, IN) on 7030.1 kHz CW, 5W') !== false
    && strpos($dcPayload['content'], 'https://fpqrp.org/spot/') !== false);
$dcCfg = array('discord_enabled'=>true,
    'discord_webhook_url'=>$dcUrl,'discord_events'=>'new_qsy');
$dcCalls = array();
$dcHttp = function($m,$u,$b,$h,$t) use (&$dcCalls) {
    $dcCalls[] = array($m,$u,$b,$h); return array(204,'',''); };
list($dcSt) = fpspot_discord_post($pdo,$dcSpot,'new',$now+200000,
    $dcHttp,$dcCfg);
check('discord post sent via mock webhook', $dcSt === 'discord_sent'
    && count($dcCalls) === 1 && $dcCalls[0][1] === $dcUrl
    && strpos($dcCalls[0][2], '"allowed_mentions":{"parse":[]}') !== false);
list($dcSt2) = fpspot_discord_post($pdo,$dcSpot,'new',$now+200030,
    $dcHttp,$dcCfg);
check('discord dedupe identical within 60s', $dcSt2 === 'deduped'
    && count($dcCalls) === 1);
$dcOff = $dcCfg; $dcOff['discord_enabled'] = false;
list($dcSt3) = fpspot_discord_post($pdo,$dcSpot,'new',$now+200100,
    $dcHttp,$dcOff);
check('discord disabled = no post', $dcSt3 === 'disabled'
    && count($dcCalls) === 1);
list($dcSt4) = fpspot_discord_post($pdo,$dcSpot,'qrt',$now+200100,
    $dcHttp,$dcCfg);
check('discord QRT skipped unless new_qsy_qrt', $dcSt4 === 'skipped'
    && count($dcCalls) === 1);
$dcCfgQrt = $dcCfg; $dcCfgQrt['discord_events'] = 'new_qsy_qrt';
list($dcSt5) = fpspot_discord_post($pdo,$dcSpot,'qrt',$now+200100,
    $dcHttp,$dcCfgQrt);
check('discord QRT posts when enabled in events',
    $dcSt5 === 'discord_sent' && count($dcCalls) === 2
    && strpos($dcCalls[1][2], 'QRT') !== false);
$dcFailHttp = function($m,$u,$b,$h,$t) use ($dcUrl) {
    return array(404, 'unknown webhook ' . $dcUrl, ''); };
$dcSpot2 = $dcSpot; $dcSpot2['freq_khz'] = 14060;
list($dcSt6) = fpspot_discord_post($pdo,$dcSpot2,'new',$now+200200,
    $dcFailHttp,$dcCfg);
$dcLog = $pdo->query("SELECT detail FROM spot_relay_log
    WHERE status='discord_failed' ORDER BY id DESC LIMIT 1")
    ->fetchColumn();
check('discord failure logged, webhook URL/token redacted',
    $dcSt6 === 'discord_failed' && $dcLog
    && strpos($dcLog, 'test-token') === false
    && strpos($dcLog, 'discord.com/api/webhooks') === false);
$dcAllLog = implode(' ', $pdo->query(
    "SELECT detail FROM spot_relay_log WHERE status LIKE 'discord%'")
    ->fetchAll(PDO::FETCH_COLUMN));
check('discord log never contains webhook token',
    strpos($dcAllLog, 'test-token') === false);
// Settings round-trip: write-only webhook
list($dcSaveSt,, $dcSaved) = fpspot_cluster_save_settings($pdo,
    $wayne, array('enabled'=>0,'test_mode'=>1,'transport'=>'spothole',
        'host'=>'','port'=>7300,'spotter_mode'=>'fixed',
        'fixed_call'=>'W8PIG','password'=>'','min_interval'=>10,
        'rate_exempt'=>'','discord_enabled'=>1,
        'discord_webhook_url'=>$dcUrl,'discord_events'=>'new_qsy_qrt'));
check('discord settings saved in shared DB',
    $dcSaveSt === 'saved' && $dcSaved['discord_enabled'] === true
    && $dcSaved['discord_events'] === 'new_qsy_qrt'
    && $dcSaved['discord_webhook_url'] === $dcUrl);
list(,, $dcSaved2) = fpspot_cluster_save_settings($pdo, $wayne,
    array('enabled'=>0,'test_mode'=>1,'transport'=>'spothole',
        'host'=>'','port'=>7300,'spotter_mode'=>'fixed',
        'fixed_call'=>'W8PIG','password'=>'','min_interval'=>10,
        'rate_exempt'=>'','discord_enabled'=>1,
        'discord_webhook_url'=>'','discord_events'=>'new'));
check('blank discord webhook keeps stored URL',
    $dcSaved2['discord_webhook_url'] === $dcUrl
    && $dcSaved2['discord_events'] === 'new');
list($dcBadSt, $dcBadMsg) = fpspot_cluster_save_settings($pdo,
    $wayne, array('enabled'=>0,'test_mode'=>1,'transport'=>'spothole',
        'host'=>'','port'=>7300,'spotter_mode'=>'fixed',
        'fixed_call'=>'W8PIG','password'=>'','min_interval'=>10,
        'rate_exempt'=>'','discord_enabled'=>1,
        'discord_webhook_url'=>'https://evil.example/hook/secret123',
        'discord_events'=>'new'));
check('bad discord webhook rejected, value not echoed',
    $dcBadSt === 'invalid'
    && strpos($dcBadMsg, 'secret123') === false);
check('admin discord fields write-only',
    strpos($adminHtml, 'name="discord_webhook_url"') !== false
    && strpos($adminHtml, "value=\"<?php echo fpspot_h(\$relayForm['discord_webhook_url'])") === false);


echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
