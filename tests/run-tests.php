<?php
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
$wayne = array('call' => 'AC9HP', 'fpn' => 4286, 'is_javelina' => false,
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

// QRT
check('QRT ends spot', fpspot_end_spot($pdo, $wayne, $now + 180) === true);
check('QRT removes from list', fpspot_my_active_spot($pdo, $wayne, $now + 180) === null);
check('second QRT is no-op', fpspot_end_spot($pdo, $wayne, $now + 180) === false);

// Cluster command formatting
$cmdSpot = array('callsign' => 'AC9HP', 'fpn' => 4286, 'freq_khz' => 7030,
    'mode' => 'CW', 'power_w' => 5, 'state' => 'IN', 'comment' => 'CQ FP');
check('cluster command format',
    fpspot_cluster_command($cmdSpot) === 'DX 7030.0 AC9HP FP 4286 QRP CW 5W IN CQ FP');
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
check('mock got DX command', strpos($logText, 'GOT: DX 7030.0 AC9HP FP 4286 QRP CW 5W IN CQ FP') !== false);
check('relay logged in DB', fpspot_get_spot($pdo, $s['id'])['relay_status'] === 'sent');

// Rate limit: immediate second relay held
list($status2, $msg2) = fpspot_cluster_relay($pdo, $s, $now + 60);
check('relay rate limited', $status2 === 'rate_limited');
list($proc, $log) = start_mock('ok', 17300, $tmp);
list($status3) = fpspot_cluster_relay($pdo, $s, $now + 11 * 60);
proc_close($proc);
check('relay allowed after interval', $status3 === 'sent');

// Connection refused (nothing listening)
list($status4, $msg4) = fpspot_cluster_relay($pdo,
    relay_spot($pdo, $jav, $now), $now);
check('relay refused = failed, non-fatal', $status4 === 'failed' && $msg4 !== '');

// Hang: node accepts but never prompts; must finish quickly.
// (Login is sent anyway after prompt timeout; mock then sleeps,
// echo read times out, spot counts as sent-or-failed but the
// call must return in bounded time.)
list($proc, $log) = start_mock('hang', 17300, $tmp);
$t0 = microtime(true);
list($status5) = fpspot_cluster_relay($pdo, relay_spot($pdo, $jav, $now + 3600), $now + 3600);
$elapsed = microtime(true) - $t0;
proc_terminate($proc); proc_close($proc);
check('hang node does not hang page (<15s)', $elapsed < 15);

// CSRF
$tok = fpspot_csrf_token();
check('csrf token verifies', fpspot_csrf_ok($tok));
check('csrf bad token rejected', !fpspot_csrf_ok('deadbeef'));
check('csrf empty rejected', !fpspot_csrf_ok(''));

// Auth gate: standalone login against seeded roster
$pdo->exec("INSERT INTO members (fpn, callsign, firstname, state, is_sk, is_admin)
            VALUES (4286, 'AC9HP', 'Wayne', 'IN', 0, 0),
                   (9999, 'W9SK', 'Silent', 'IN', 1, 0)");
list($u, $e) = fpspot_try_login($pdo, 'AC9HP', '', '4286');
check('standalone member login', $u && $u['call'] === 'AC9HP' && $u['fpn'] === 4286);
fpspot_logout();
list($u2, $e2) = fpspot_try_login($pdo, 'AC9HP', '', '1111');
check('wrong FP number refused', $u2 === null && $e2 !== '');
list($u3, $e3) = fpspot_try_login($pdo, 'W9SK', '', '9999');
check('Silent Key refused', $u3 === null);
check('admin pair recognised', fpspot_is_admin($pdo, $wayne));
check('javelina not admin', !fpspot_is_admin($pdo, $jav));

// --- Inbound spots (Piggies in the Wild), fixture JSON only ---
require_once dirname(__DIR__) . '/external.php';
$roster = fpspot_roster_set($pdo);
check('roster has living member', isset($roster['AC9HP']));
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

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
