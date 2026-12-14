<?php
// ============================================================
// Flying Pigs Spotting Page - database, session, spot logic
// PDO + SQLite (WAL). Shares was.sqlite + FPSESSION with the
// awards and chat apps; standalone fallback like chat.
// ============================================================
require_once __DIR__ . '/config.php';

define('FPSPOT_SESSION_NAME', 'FPSESSION');

function fpspot_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name(FPSPOT_SESSION_NAME);
    session_set_cookie_params(0, '/', '', false, true);
    session_start();
}
function fpspot_is_shared() {
    $p = trim((string)FPSPOT_WAS_DB_PATH);
    return $p !== '' && is_readable($p);
}
function fpspot_db_path() {
    return fpspot_is_shared() ? FPSPOT_WAS_DB_PATH : FPSPOT_DB_PATH;
}
function fpspot_db() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $path = fpspot_db_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create database directory: ' . $dir);
    }
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    fpspot_create_schema($pdo);
    return $pdo;
}
function fpspot_create_schema(PDO $pdo) {
    if (!fpspot_is_shared()) {
        // Standalone roster (seeded by install.php). Neither fpn
        // nor callsign is unique in the real roster.
        $pdo->exec("CREATE TABLE IF NOT EXISTS members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fpn INTEGER NOT NULL, callsign TEXT NOT NULL,
            firstname TEXT NOT NULL DEFAULT '',
            state TEXT NOT NULL DEFAULT '',
            is_sk INTEGER NOT NULL DEFAULT 0,
            is_admin INTEGER NOT NULL DEFAULT 0)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            callsign TEXT NOT NULL UNIQUE, email TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)");
    }
    // One row per spot session. ended_at NULL + expires_at in
    // the future = currently on the air list. Re-spotting
    // updates the active row (QSY). Expired/ended rows are
    // history for the admin view, pruned after FPSPOT_HISTORY_DAYS.
    $pdo->exec("CREATE TABLE IF NOT EXISTS spots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        callsign TEXT NOT NULL,
        fpn INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL DEFAULT '',
        state TEXT NOT NULL DEFAULT '',
        is_javelina INTEGER NOT NULL DEFAULT 0,
        freq_khz REAL NOT NULL,
        band TEXT NOT NULL,
        mode TEXT NOT NULL,
        power_w REAL,
        comment TEXT NOT NULL DEFAULT '',
        duration_min INTEGER NOT NULL DEFAULT 30,
        spotted_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        ended_at INTEGER,
        relay_status TEXT NOT NULL DEFAULT 'not_sent',
        relay_detail TEXT NOT NULL DEFAULT '',
        relayed_at INTEGER
    )");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_spots_one_active
        ON spots(callsign, fpn) WHERE ended_at IS NULL");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_spots_expires ON spots(expires_at)");
    // Inbound external spots (HamQTH cluster + RBN), FP-matched
    // only, accumulated so a busy cluster's newest-200 window
    // doesn't erase members between refreshes.
    $pdo->exec("CREATE TABLE IF NOT EXISTS external_spots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        dedupe_key TEXT NOT NULL UNIQUE,
        callsign TEXT NOT NULL,
        fpn INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL DEFAULT '',
        state TEXT NOT NULL DEFAULT '',
        source TEXT NOT NULL,
        freq_khz REAL NOT NULL,
        band TEXT NOT NULL DEFAULT '',
        mode TEXT NOT NULL DEFAULT '',
        spotter TEXT NOT NULL DEFAULT '',
        snr INTEGER,
        comment TEXT NOT NULL DEFAULT '',
        spotted_at INTEGER NOT NULL,
        last_seen INTEGER NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_external_last_seen
        ON external_spots(last_seen)");
    // PSK Reporter rows aggregate many reception reports:
    // rx_count = distinct receivers who heard the piggie.
    // Added after first release - migrate in place.
    $cols = array();
    foreach ($pdo->query("PRAGMA table_info(external_spots)") as $c) {
        $cols[] = $c['name'];
    }
    if (!in_array('rx_count', $cols, true)) {
        $pdo->exec("ALTER TABLE external_spots
            ADD COLUMN rx_count INTEGER NOT NULL DEFAULT 0");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS spot_meta (
        key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT ''
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spot_relay_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        spot_id INTEGER, callsign TEXT NOT NULL,
        status TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
        command TEXT NOT NULL DEFAULT '',
        created_at INTEGER NOT NULL
    )");
    // One-time sign migration for rows written before FP
    // numbers went negative. Guarded by a cheap existence
    // check so steady-state polls stay read-only. The shared
    // awards roster (members) is NOT touched in shared mode;
    // a standalone roster is ours, so flip that one.
    foreach (array('spots', 'external_spots') as $t) {
        if ($pdo->query("SELECT 1 FROM $t WHERE fpn > 0 LIMIT 1")->fetch()) {
            $pdo->exec("UPDATE $t SET fpn = -ABS(fpn) WHERE fpn > 0");
        }
    }
    if (!fpspot_is_shared()
        && $pdo->query("SELECT 1 FROM members WHERE fpn > 0 LIMIT 1")->fetch()) {
        $pdo->exec("UPDATE members SET fpn = -ABS(fpn) WHERE fpn > 0");
    }
}

// --- Validation / formatting helpers -------------------------

function fpspot_bands() {
    // band => [low kHz, high kHz] (US allocations, generous edges)
    return array(
        '160M' => array(1800, 2000),   '80M' => array(3500, 4000),
        '60M'  => array(5330, 5405),   '40M' => array(7000, 7300),
        '30M'  => array(10100, 10150), '20M' => array(14000, 14350),
        '17M'  => array(18068, 18168), '15M' => array(21000, 21450),
        '12M'  => array(24890, 24990), '10M' => array(28000, 29700),
        '6M'   => array(50000, 54000), '2M'  => array(144000, 148000),
    );
}
function fpspot_band_for_freq($khz) {
    foreach (fpspot_bands() as $band => $r) {
        if ($khz >= $r[0] && $khz <= $r[1]) return $band;
    }
    return null;
}
function fpspot_modes() {
    return array('CW', 'SSB', 'FT8', 'FT4', 'RTTY', 'PSK', 'SSTV', 'FM', 'OTHER');
}
// Filter-chip class for a mode: 'CW' | 'SSB' (all voice) |
// 'DIGI' (FT8/FT4/PSK/RTTY/...) | '' (unknown, All only).
// Mirrors assets/mode-filter.js - keep in sync.
function fpspot_mode_class($mode) {
    $m = strtoupper(trim((string)$mode));
    if ($m === 'CW') return 'CW';
    if (in_array($m, array('SSB','USB','LSB','AM','FM'), true)) return 'SSB';
    if (in_array($m, array('FT8','FT4','FT2','PSK','PSK31','PSK63',
        'PSK125','RTTY','DIGI','DIGITAL','DATA','JS8','JT65','JT9',
        'MSK144','SSTV','OLIVIA','CONTESTIA','MFSK','FT8/FT4'), true)
        || strpos($m, 'PSK') === 0) return 'DIGI';
    return '';
}
function fpspot_normalise_callsign($call) {
    $call = strtoupper(trim((string)$call));
    if (substr($call, -3) === '/SK') $call = substr($call, 0, -3);
    return $call;
}
function fpspot_valid_callsign($call) {
    return (bool)preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(\/[A-Z0-9]{1,4})?$/', $call);
}
// Strip anything that could break out of a telnet line or an
// HTML page: newlines, control chars, angle brackets. Applied
// to comments at save time AND again when formatting the
// cluster command (defense in depth against telnet injection).
function fpspot_sanitise_comment($s, $max = 80) {
    $s = preg_replace('/[\x00-\x1F\x7F]/', ' ', (string)$s);
    $s = str_replace(array('<', '>', '`'), '', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    if (strlen($s) > $max) $s = rtrim(substr($s, 0, $max));
    return $s;
}
function fpspot_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
// FP numbers are NEGATIVE everywhere (Wayne, 2026-12-13):
// displayed, stored in spots/external_spots, session, API.
// Javelina/club = 0. Inputs of either sign normalise via
// -abs(); roster rows may carry either sign (live roster
// negative, standalone CSV positive) and are matched by ABS.
function fpspot_fpn($v) { return -abs((int)$v); }

// --- CSRF ------------------------------------------------------
function fpspot_csrf_token() {
    fpspot_session_start();
    if (empty($_SESSION['fpspot_csrf'])) {
        $_SESSION['fpspot_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['fpspot_csrf'];
}
function fpspot_csrf_ok($token) {
    fpspot_session_start();
    return !empty($_SESSION['fpspot_csrf']) && is_string($token)
        && hash_equals($_SESSION['fpspot_csrf'], $token);
}

// --- Identity --------------------------------------------------
// Current user from this app's keys or the shared fp_user key
// (awards/chat login). Returns null when not logged in.
// fpn is NEGATIVE here (0 = Javelina), same as fp_user.
// Legacy positive session values are normalised on read.
function fpspot_current_user(PDO $pdo) {
    fpspot_session_start();
    if (!empty($_SESSION['fpspot_call'])) {
        $sessFpn = !empty($_SESSION['fpspot_javelina']) ? 0
            : fpspot_fpn(isset($_SESSION['fpspot_fpn'])
                ? $_SESSION['fpspot_fpn'] : 0);
        $_SESSION['fpspot_fpn'] = $sessFpn; // migrate legacy +
        return array(
            'call' => $_SESSION['fpspot_call'],
            'fpn' => $sessFpn,
            'is_javelina' => !empty($_SESSION['fpspot_javelina']),
            'name' => isset($_SESSION['fpspot_name']) ? $_SESSION['fpspot_name'] : '',
            'state' => isset($_SESSION['fpspot_state']) ? $_SESSION['fpspot_state'] : '',
        );
    }
    if (!empty($_SESSION['fp_user']) && is_array($_SESSION['fp_user'])
        && !empty($_SESSION['fp_user']['call'])) {
        $u = $_SESSION['fp_user'];
        $isJav = !empty($u['is_javelina']);
        $fpn = $isJav ? 0 : fpspot_fpn(isset($u['fpn']) ? $u['fpn'] : 0);
        if (!$isJav && $fpn === 0) return null;
        $call = fpspot_normalise_callsign($u['call']);
        $name = isset($u['name']) ? (string)$u['name'] : '';
        $state = '';
        if (!$isJav) {
            $m = fpspot_lookup_member($pdo, $call, $fpn);
            if ($m) {
                if ((int)$m['is_sk'] === 1) return null; // SK: no login
                $name = $m['firstname'];
                $state = $m['state'];
            }
        }
        fpspot_set_session($call, $fpn, $isJav, $name, $state, false);
        return fpspot_current_user($pdo);
    }
    return null;
}
function fpspot_set_session($call, $fpn, $isJav, $name, $state, $regen = true) {
    fpspot_session_start();
    if ($regen) session_regenerate_id(true);
    $_SESSION['fpspot_call'] = $call;
    $_SESSION['fpspot_fpn'] = $isJav ? 0 : fpspot_fpn($fpn);
    $_SESSION['fpspot_javelina'] = $isJav ? 1 : 0;
    $_SESSION['fpspot_name'] = (string)$name;
    $_SESSION['fpspot_state'] = (string)$state;
    // Shared key so awards/chat see the login too. Standalone
    // FP#-only login must NOT set it (nothing to trust) - the
    // caller passes $regen=false path via fpspot_login_local().
}
function fpspot_set_shared_session($call, $fpn, $isJav, $name, $email) {
    $_SESSION['fp_user'] = array(
        'call' => $call,
        'fpn' => $isJav ? 0 : fpspot_fpn($fpn),
        'name' => (string)$name,
        'email' => (string)$email,
        'is_javelina' => $isJav ? 1 : 0,
    );
}
function fpspot_logout() {
    fpspot_session_start();
    unset($_SESSION['fpspot_call'], $_SESSION['fpspot_fpn'],
          $_SESSION['fpspot_javelina'], $_SESSION['fpspot_name'],
          $_SESSION['fpspot_state'], $_SESSION['fp_user']);
}
function fpspot_lookup_member(PDO $pdo, $call, $fpn) {
    try {
        // Roster fpn sign varies by source; match magnitude.
        $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND ABS(fpn) = CAST(:f AS INTEGER)");
        $stmt->execute(array(':c' => $call, ':f' => abs((int)$fpn)));
        $row = $stmt->fetch();
        return $row ? $row : null;
    } catch (Exception $e) {
        return null;
    }
}
function fpspot_is_admin(PDO $pdo, $user) {
    if (!$user || $user['is_javelina']) return false;
    foreach (unserialize(FPSPOT_ADMINS) as $pair) {
        if ($pair[0] === $user['call']
            && abs((int)$pair[1]) === abs((int)$user['fpn'])) return true;
    }
    $m = fpspot_lookup_member($pdo, $user['call'], $user['fpn']);
    return $m && (int)$m['is_admin'] === 1;
}
// Login attempt. Returns [userArray|null, errorString].
// Shared: awards users + chat_users password check (same as
// chat). Standalone: callsign+FP# roster check, or Javelina
// password. Generic errors on purpose.
function fpspot_try_login(PDO $pdo, $call, $password, $fp) {
    $call = fpspot_normalise_callsign($call);
    if (!fpspot_valid_callsign($call)) return array(null, 'Enter your callsign.');
    if (fpspot_is_shared()) {
        if ($password === '') return array(null, 'Enter your callsign and your awards/chat password.');
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE callsign = :c ORDER BY fp_number ASC");
            $stmt->execute(array(':c' => $call));
            foreach ($stmt->fetchAll() as $user) {
                if (!password_verify($password, $user['password_hash'])) continue;
                $m = fpspot_lookup_member($pdo, $call, (int)$user['fp_number']);
                if (!$m) continue;
                if ((int)$m['is_sk'] === 1) return array(null, $call . ' is a Silent Key. 73 and rest easy.');
                fpspot_set_session($call, (int)$m['fpn'], false, $m['firstname'], $m['state']);
                fpspot_set_shared_session($call, (int)$m['fpn'], false, $m['firstname'], $user['email']);
                return array(fpspot_current_user($pdo), '');
            }
        } catch (Exception $e) { /* fall through to Javelina */ }
        $jav = fpspot_find_chat_user($pdo, $call);
        if ($jav && password_verify($password, $jav['password_hash'])) {
            fpspot_set_session($call, 0, true, '', '');
            fpspot_set_shared_session($call, 0, true, '', $jav['email']);
            return array(fpspot_current_user($pdo), '');
        }
        return array(null, 'Callsign or password not recognised. FP members use your awards/chat password; Javelina use your chat password.');
    }
    // Standalone.
    $fpDigits = preg_replace('/\D/', '', (string)$fp);
    if ($fpDigits !== '') {
        $m = fpspot_lookup_member($pdo, $call, (int)$fpDigits);
        if (!$m) return array(null, 'That callsign and FP number do not match the club roster.');
        if ((int)$m['is_sk'] === 1) return array(null, $call . ' is a Silent Key. 73 and rest easy.');
        fpspot_set_session($call, (int)$m['fpn'], false, $m['firstname'], $m['state']);
        return array(fpspot_current_user($pdo), '');
    }
    if ($password !== '') {
        $jav = fpspot_find_chat_user($pdo, $call);
        if ($jav && password_verify($password, $jav['password_hash'])) {
            fpspot_set_session($call, 0, true, '', '');
            fpspot_set_shared_session($call, 0, true, '', $jav['email']);
            return array(fpspot_current_user($pdo), '');
        }
        return array(null, 'Callsign or password not recognised.');
    }
    return array(null, 'Enter your callsign and FP number (members) or callsign and password (Javelina).');
}
function fpspot_find_chat_user(PDO $pdo, $call) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM chat_users WHERE callsign = :c");
        $stmt->execute(array(':c' => $call));
        $row = $stmt->fetch();
        return $row ? $row : null;
    } catch (Exception $e) {
        return null;
    }
}

// --- Spots -----------------------------------------------------
// Create or update (QSY) the member's one active spot.
// Returns [spotRow, errorString].
function fpspot_save_spot(PDO $pdo, $user, $freqKhz, $mode, $powerW, $comment, $durationMin, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $freqKhz = (float)$freqKhz;
    $band = fpspot_band_for_freq($freqKhz);
    if ($band === null) {
        return array(null, 'Frequency ' . $freqKhz . ' kHz is not in an amateur band we list (160m-2m). Check the frequency - enter it in kHz, e.g. 7030 or 14060.');
    }
    $mode = strtoupper(trim((string)$mode));
    if (!in_array($mode, fpspot_modes(), true)) return array(null, 'Pick a mode from the list.');
    $durations = unserialize(FPSPOT_DURATIONS);
    $durationMin = (int)$durationMin;
    if (!in_array($durationMin, $durations, true)) $durationMin = (int)FPSPOT_DEFAULT_DURATION;
    $powerW = ($powerW === '' || $powerW === null) ? null : (float)$powerW;
    if ($powerW !== null && ($powerW <= 0 || $powerW > 1500)) {
        return array(null, 'Power looks wrong - enter watts, e.g. 5 or 0.5 for QRPp.');
    }
    $comment = fpspot_sanitise_comment($comment);
    $expires = $now + $durationMin * 60;
    $fpn = $user['is_javelina'] ? 0 : fpspot_fpn($user['fpn']);
    // ABS match so a legacy positive active row QSYs in place
    // (and is rewritten negative below) instead of duplicating.
    $stmt = $pdo->prepare("SELECT * FROM spots WHERE callsign = :c AND ABS(fpn) = CAST(:f AS INTEGER) AND ended_at IS NULL");
    $stmt->execute(array(':c' => $user['call'], ':f' => abs($fpn)));
    $existing = $stmt->fetch();
    if ($existing) {
        $upd = $pdo->prepare("UPDATE spots SET fpn=:f, name=:n, state=:s, is_javelina=:j,
            freq_khz=:fq, band=:b, mode=:m, power_w=:p, comment=:cm,
            duration_min=:d, updated_at=:now, expires_at=:exp WHERE id=:id");
        $upd->execute(array(':f' => $fpn, ':n' => $user['name'], ':s' => $user['state'],
            ':j' => $user['is_javelina'] ? 1 : 0, ':fq' => $freqKhz, ':b' => $band,
            ':m' => $mode, ':p' => $powerW, ':cm' => $comment, ':d' => $durationMin,
            ':now' => $now, ':exp' => $expires, ':id' => $existing['id']));
        $id = (int)$existing['id'];
    } else {
        $ins = $pdo->prepare("INSERT INTO spots
            (callsign, fpn, name, state, is_javelina, freq_khz, band, mode,
             power_w, comment, duration_min, spotted_at, updated_at, expires_at)
            VALUES (:c,:f,:n,:s,:j,:fq,:b,:m,:p,:cm,:d,:now,:now,:exp)");
        $ins->execute(array(':c' => $user['call'], ':f' => $fpn,
            ':n' => $user['name'], ':s' => $user['state'],
            ':j' => $user['is_javelina'] ? 1 : 0, ':fq' => $freqKhz, ':b' => $band,
            ':m' => $mode, ':p' => $powerW, ':cm' => $comment, ':d' => $durationMin,
            ':now' => $now, ':exp' => $expires));
        $id = (int)$pdo->lastInsertId();
    }
    fpspot_prune($pdo, $now);
    return array(fpspot_get_spot($pdo, $id), '');
}
function fpspot_get_spot(PDO $pdo, $id) {
    $stmt = $pdo->prepare("SELECT * FROM spots WHERE id = :id");
    $stmt->execute(array(':id' => (int)$id));
    $row = $stmt->fetch();
    return $row ? $row : null;
}
function fpspot_end_spot(PDO $pdo, $user, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $stmt = $pdo->prepare("UPDATE spots SET ended_at = :now,
        fpn = -ABS(fpn)
        WHERE callsign = :c AND ABS(fpn) = CAST(:f AS INTEGER) AND ended_at IS NULL");
    $stmt->execute(array(':now' => $now, ':c' => $user['call'],
        ':f' => abs((int)$user['fpn'])));
    return $stmt->rowCount() > 0;
}
// Currently active spots (not ended, not expired), newest first.
function fpspot_active_spots(PDO $pdo, $band = '', $now = null) {
    $now = $now === null ? time() : (int)$now;
    $sql = "SELECT * FROM spots WHERE ended_at IS NULL AND expires_at > :now";
    $args = array(':now' => $now);
    if ($band !== '' && isset(fpspot_bands()[$band])) {
        $sql .= " AND band = :band";
        $args[':band'] = $band;
    }
    $sql .= " ORDER BY updated_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}
function fpspot_my_active_spot(PDO $pdo, $user, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $stmt = $pdo->prepare("SELECT * FROM spots WHERE callsign=:c AND ABS(fpn)=CAST(:f AS INTEGER)
        AND ended_at IS NULL AND expires_at > :now");
    $stmt->execute(array(':c' => $user['call'],
        ':f' => abs((int)$user['fpn']), ':now' => $now));
    $row = $stmt->fetch();
    return $row ? $row : null;
}
// Public my_spot for api.php poll: null when logged out or
// the spot has expired/QRT'd, else the public spot shape
// (incl. minutes_left). Lets an open tab notice expiry and
// reset its spot panel instead of claiming 'still listed'.
function fpspot_api_my_spot(PDO $pdo, $user, $now = null) {
    if (!$user) return null;
    $now = $now === null ? time() : (int)$now;
    $row = fpspot_my_active_spot($pdo, $user, $now);
    return $row ? fpspot_public_spot($row, $now) : null;
}
function fpspot_prune(PDO $pdo, $now = null) {
    $days = (int)FPSPOT_HISTORY_DAYS;
    if ($days <= 0) return;
    $now = $now === null ? time() : (int)$now;
    $cut = $now - $days * 86400;
    $pdo->prepare("DELETE FROM spots WHERE ended_at IS NOT NULL AND ended_at < :cut")
        ->execute(array(':cut' => $cut));
    $pdo->prepare("DELETE FROM spots WHERE ended_at IS NULL AND expires_at < :cut")
        ->execute(array(':cut' => $cut));
    $pdo->prepare("DELETE FROM spot_relay_log WHERE created_at < :cut")
        ->execute(array(':cut' => $cut));
}
// Public-safe shape for JSON/HTML: callsign, FP#, first name,
// state only - never email or anything private.
function fpspot_public_spot($row, $now = null) {
    $now = $now === null ? time() : (int)$now;
    return array(
        'callsign' => $row['callsign'],
        'fpn' => fpspot_fpn($row['fpn']),
        'is_javelina' => (int)$row['is_javelina'] === 1,
        'name' => $row['name'],
        'state' => $row['state'],
        'freq_khz' => (float)$row['freq_khz'],
        'band' => $row['band'],
        'mode' => $row['mode'],
        'power_w' => $row['power_w'] === null ? null : (float)$row['power_w'],
        'comment' => $row['comment'],
        'spotted_utc' => gmdate('H:i', (int)$row['updated_at']),
        'minutes_left' => max(0, (int)ceil(((int)$row['expires_at'] - $now) / 60)),
    );
}
