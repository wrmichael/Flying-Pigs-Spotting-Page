<?php
// ============================================================
// Inbound spots: "Piggies in the Wild" - FP members spotted
// elsewhere: DX cluster + RBN skimmers via HamQTH API v2, and
// FT8/FT4 reception reports via PSK Reporter. Data provided
// by HamQTH.com / PSKReporter.info. No login/API key. Fetched
// broad and filtered server-side against the living roster
// (the HamQTH calls= filter caps at 30 callsigns, far fewer
// than the roster; PSK Reporter is queried by frequency range
// + mode across the digital watering holes, never per-member).
// Cached/accumulated in SQLite, refreshed lazily (HamQTH at
// most every FPSPOT_EXTERNAL_REFRESH_SECONDS, never under
// 15s; PSK Reporter never under 5 minutes, per their
// guidance), or continuously via poll.php cron. Failures
// serve the stale cache.
// ============================================================
require_once __DIR__ . '/db.php';

// Living roster as callsign => [fpn, name, state], plus the
// club station. Silent Keys excluded. If a callsign is held
// by two living members (reissue), the higher FP number
// (newer holder) wins for display.
function fpspot_roster_set(PDO $pdo) {
    $set = array('W8PIG' => array('fpn' => 0, 'name' => 'Club station', 'state' => 'OH'));
    try {
        // ABS order: roster sign varies; higher magnitude
        // (newer holder of a reissued call) must win last.
        $rows = $pdo->query("SELECT fpn, callsign, firstname, state FROM members
            WHERE is_sk = 0 ORDER BY ABS(fpn) ASC")->fetchAll();
        foreach ($rows as $r) {
            $call = fpspot_normalise_callsign($r['callsign']);
            if ($call === '') continue;
            $set[$call] = array('fpn' => fpspot_fpn($r['fpn']),
                'name' => $r['firstname'], 'state' => $r['state']);
        }
    } catch (Exception $e) { /* no roster table: W8PIG only */ }
    return $set;
}
// Match a spotted callsign (possibly portable: AC9HP/P,
// AC9HP/QRP, AC9HP/4, W1/AC9HP) against the roster set.
// Returns [rosterCallsign, info] or null.
function fpspot_match_roster($dxcall, $roster) {
    $call = strtoupper(trim((string)$dxcall));
    if ($call === '') return null;
    $candidates = array($call);
    if (strpos($call, '/') !== false) {
        $parts = explode('/', $call);
        foreach ($parts as $p) $candidates[] = $p;
        // longest part is usually the base call
        usort($parts, function ($a, $b) { return strlen($b) - strlen($a); });
        array_unshift($candidates, $parts[0]);
    }
    foreach ($candidates as $c) {
        if (isset($roster[$c]) && fpspot_valid_callsign($c)) {
            return array($c, $roster[$c]);
        }
    }
    return null;
}
// Parse HamQTH cluster JSON into FP-matched rows.
function fpspot_parse_cluster($json, $roster, $now) {
    $out = array();
    $data = json_decode((string)$json, true);
    $spots = array();
    if (is_array($data)) {
        $spots = isset($data['spots']) && is_array($data['spots']) ? $data['spots'] : $data;
    }
    foreach ($spots as $s) {
        if (!is_array($s) || empty($s['dxcall'])) continue;
        $match = fpspot_match_roster($s['dxcall'], $roster);
        if (!$match) continue;
        $freq = isset($s['freq']) ? (float)$s['freq'] : 0;
        if ($freq <= 0) continue;
        $band = !empty($s['band']) ? strtoupper($s['band']) : fpspot_band_for_freq($freq);
        if (!$band) continue;
        if (substr($band, -1) !== 'M') $band .= 'M';
        $mode = !empty($s['mode']) ? strtoupper($s['mode']) : '';
        if ($mode === 'DIGI') $mode = 'FT8/FT4';
        $t = !empty($s['time']) ? strtotime($s['time']) : false;
        $out[] = array(
            'callsign' => $match[0], 'fpn' => $match[1]['fpn'],
            'name' => $match[1]['name'], 'state' => $match[1]['state'],
            'source' => 'cluster', 'freq_khz' => $freq, 'band' => $band,
            'mode' => $mode,
            'spotter' => fpspot_normalise_callsign(isset($s['spotter']) ? $s['spotter'] : ''),
            'snr' => null,
            'comment' => fpspot_sanitise_comment(isset($s['comment']) ? $s['comment'] : '', 60),
            'spotted_at' => $t ? $t : $now,
        );
    }
    return $out;
}
// Parse HamQTH RBN JSON (aggregated per signal, age seconds,
// skimmers strongest first) into FP-matched rows.
function fpspot_parse_rbn($json, $roster, $now) {
    $out = array();
    $data = json_decode((string)$json, true);
    $rows = array();
    if (is_array($data)) {
        foreach (array('rbn', 'spots', 'signals') as $k) {
            if (isset($data[$k]) && is_array($data[$k])) { $rows = $data[$k]; break; }
        }
        if (!$rows && isset($data[0])) $rows = $data;
    }
    foreach ($rows as $s) {
        if (!is_array($s) || empty($s['dxcall'])) continue;
        $match = fpspot_match_roster($s['dxcall'], $roster);
        if (!$match) continue;
        $freq = isset($s['freq']) ? (float)$s['freq'] : 0;
        if ($freq <= 0) continue;
        $band = !empty($s['band']) ? strtoupper($s['band']) : fpspot_band_for_freq($freq);
        if (!$band) continue;
        if (substr($band, -1) !== 'M') $band .= 'M';
        $age = isset($s['age']) ? (int)$s['age'] : 0;
        $bestCall = ''; $bestSnr = null;
        if (!empty($s['skimmers']) && is_array($s['skimmers'])) {
            $best = $s['skimmers'][0];
            if (is_array($best)) {
                $bestCall = fpspot_normalise_callsign(isset($best['call']) ? $best['call'] : '');
                $bestSnr = isset($best['snr']) ? (int)$best['snr'] : null;
            }
        }
        $out[] = array(
            'callsign' => $match[0], 'fpn' => $match[1]['fpn'],
            'name' => $match[1]['name'], 'state' => $match[1]['state'],
            'source' => 'rbn', 'freq_khz' => $freq, 'band' => $band,
            'mode' => !empty($s['mode']) ? strtoupper($s['mode']) : 'CW',
            'spotter' => $bestCall, 'snr' => $bestSnr, 'comment' => '',
            'spotted_at' => $now - max(0, $age),
        );
    }
    return $out;
}
function fpspot_external_store(PDO $pdo, $rows, $now) {
    $stmt = $pdo->prepare("INSERT INTO external_spots
        (dedupe_key, callsign, fpn, name, state, source, freq_khz, band,
         mode, spotter, snr, comment, spotted_at, last_seen, rx_count)
        VALUES (:k,:c,:f,:n,:s,:src,:fq,:b,:m,:sp,:snr,:cm,:t,:now,:rx)
        ON CONFLICT(dedupe_key) DO UPDATE SET
          fpn=excluded.fpn, freq_khz=excluded.freq_khz, band=excluded.band, mode=excluded.mode,
          spotter=excluded.spotter, snr=excluded.snr, comment=excluded.comment,
          spotted_at=excluded.spotted_at, last_seen=excluded.last_seen,
          rx_count=excluded.rx_count");
    foreach ($rows as $r) {
        $key = !empty($r['dedupe_key']) ? $r['dedupe_key']
            : $r['callsign'] . '|' . $r['source'] . '|' . (int)round($r['freq_khz']);
        $stmt->execute(array(':k' => $key, ':c' => $r['callsign'],
            ':f' => fpspot_fpn($r['fpn']),
            ':n' => $r['name'], ':s' => $r['state'], ':src' => $r['source'],
            ':fq' => $r['freq_khz'], ':b' => $r['band'], ':m' => $r['mode'],
            ':sp' => $r['spotter'], ':snr' => $r['snr'], ':cm' => $r['comment'],
            ':t' => $r['spotted_at'], ':now' => $now,
            ':rx' => isset($r['rx_count']) ? (int)$r['rx_count'] : 0));
    }
    // Prune anything well past the display window.
    $cut = $now - max(3600, (int)FPSPOT_EXTERNAL_WINDOW_MIN * 60 * 2);
    $pdo->prepare("DELETE FROM external_spots WHERE last_seen < :cut")
        ->execute(array(':cut' => $cut));
}
function fpspot_meta_get(PDO $pdo, $key) {
    $stmt = $pdo->prepare("SELECT value FROM spot_meta WHERE key = :k");
    $stmt->execute(array(':k' => $key));
    $v = $stmt->fetchColumn();
    return $v === false ? null : $v;
}
function fpspot_meta_set(PDO $pdo, $key, $value) {
    $pdo->prepare("INSERT INTO spot_meta (key, value) VALUES (:k,:v)
        ON CONFLICT(key) DO UPDATE SET value=excluded.value")
        ->execute(array(':k' => $key, ':v' => (string)$value));
}
function fpspot_hamqth_fetch($url) {
    $ctx = stream_context_create(array('http' => array(
        'timeout' => 5,
        'header' => "User-Agent: FlyingPigsSpottingPage/1.0 (fpqrp.org/spot)\r\n"
                  . "Accept: application/json\r\n",
        'ignore_errors' => true,
    )));
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}
// Refresh if cache is stale (or forced, e.g. cron). $fetcher is
// injectable for tests: function($url) -> string|null.
// Returns [refreshedBool, lastFetchTimestamp|null].
function fpspot_external_refresh(PDO $pdo, $now = null, $force = false, $fetcher = null) {
    $now = $now === null ? time() : (int)$now;
    if (!FPSPOT_EXTERNAL_ENABLED) return array(false, null);
    $last = fpspot_meta_get($pdo, 'external_last_fetch');
    $last = $last === null ? null : (int)$last;
    $interval = max(15, (int)FPSPOT_EXTERNAL_REFRESH_SECONDS);
    if (!$force && $last !== null && ($now - $last) < $interval) {
        return array(false, $last);
    }
    if ($fetcher === null) $fetcher = 'fpspot_hamqth_fetch';
    $roster = fpspot_roster_set($pdo);
    $ok = false;
    if (FPSPOT_EXTERNAL_CLUSTER) {
        $json = call_user_func($fetcher, FPSPOT_HAMQTH_SPOTS_URL);
        if ($json !== null) {
            fpspot_external_store($pdo, fpspot_parse_cluster($json, $roster, $now), $now);
            $ok = true;
        }
    }
    if (FPSPOT_EXTERNAL_RBN) {
        $json = call_user_func($fetcher, FPSPOT_HAMQTH_RBN_URL);
        if ($json !== null) {
            fpspot_external_store($pdo, fpspot_parse_rbn($json, $roster, $now), $now);
            $ok = true;
        }
    }
    if ($ok) {
        fpspot_meta_set($pdo, 'external_last_fetch', $now);
        return array(true, $now);
    }
    // Failure: keep stale cache, note the attempt so a down API
    // isn't hammered on every page poll.
    fpspot_meta_set($pdo, 'external_last_fetch', $now);
    fpspot_meta_set($pdo, 'external_last_error', $now);
    return array(false, $last);
}
// --- PSK Reporter (FT8/FT4 watering-hole sweep) ---------------
// Reception reports for the digital segments, queried by
// frange+mode and filtered against the roster - the API is
// built around one callsign at a time, so per-member queries
// over a 5,000+ roster are out; a segment sweep is the polite
// equivalent of the HamQTH broad fetch. Retrieval guidance:
// no more often than once every five minutes (floor enforced
// in fpspot_psk_refresh regardless of config).
function fpspot_psk_segments() {
    // [band, mode, dial kHz] - standard FT8 / FT4 watering holes.
    return array(
        array('80M','FT8',3573),   array('80M','FT4',3575),
        array('40M','FT8',7074),   array('40M','FT4',7047.5),
        array('30M','FT8',10136),  array('30M','FT4',10140),
        array('20M','FT8',14074),  array('20M','FT4',14080),
        array('17M','FT8',18100),  array('17M','FT4',18104),
        array('15M','FT8',21074),  array('15M','FT4',21140),
        array('12M','FT8',24915),  array('12M','FT4',24919),
        array('10M','FT8',28074),  array('10M','FT4',28180),
    );
}
function fpspot_psk_query_url($segment) {
    list($band, $mode, $dialKhz) = $segment;
    // Reports carry RF frequency (dial + audio offset), so the
    // range spans the ~3 kHz passband above the dial frequency.
    $lo = (int)round(($dialKhz - 0.5) * 1000);
    $hi = (int)round(($dialKhz + 3.5) * 1000);
    $params = array(
        'mode' => $mode,
        'frange' => $lo . '-' . $hi,
        'flowStartSeconds' => -1800,
        'rronly' => 1,
        'noactive' => 1,
        'rptlimit' => max(1, (int)FPSPOT_PSK_RPTLIMIT),
    );
    $contact = trim((string)FPSPOT_PSK_APPCONTACT);
    if ($contact !== '' && preg_match('/^[^\s<>]+@[^\s<>]+$/', $contact)) {
        $params['appcontact'] = $contact;
    }
    return FPSPOT_PSK_QUERY_URL . '?' . http_build_query($params);
}
// Parse PSK Reporter XML into raw reception reports. Regex on
// purpose: attribute-only elements, no SimpleXML dependency,
// no XXE surface. Defensive about quoted/unquoted values and
// missing optional fields (live shape unverified in sandbox).
function fpspot_parse_psk_reports($xml) {
    $out = array();
    if (!is_string($xml) || $xml === '') return $out;
    if (!preg_match_all('/<receptionReport\b([^>]*?)\/?>/i', $xml, $tags)) {
        return $out;
    }
    foreach ($tags[1] as $attrText) {
        $a = array();
        if (preg_match_all('/([A-Za-z]+)=(?:"([^"]*)"|\'([^\']*)\'|([^\s\/>]+))/',
                $attrText, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $v = '';
                for ($i = 2; $i <= 4; $i++) {
                    if (isset($m[$i]) && $m[$i] !== '') { $v = $m[$i]; break; }
                }
                $a[strtolower($m[1])] = $v;
            }
        }
        if (empty($a['sendercallsign']) || empty($a['frequency'])) continue;
        $freqHz = (float)$a['frequency'];
        if ($freqHz <= 0) continue;
        $snr = null;
        if (isset($a['snr']) && preg_match('/^[+-]?\d+$/', trim($a['snr']))) {
            $snr = (int)$a['snr'];
            if ($snr < -40 || $snr > 50) $snr = null;
        }
        $out[] = array(
            'sender' => strtoupper(trim($a['sendercallsign'])),
            'receiver' => isset($a['receivercallsign'])
                ? fpspot_normalise_callsign($a['receivercallsign']) : '',
            'freq_khz' => $freqHz / 1000.0,
            'mode' => isset($a['mode']) ? strtoupper(trim($a['mode'])) : '',
            'snr' => $snr,
            'time' => isset($a['flowstartseconds'])
                ? (int)$a['flowstartseconds'] : 0,
        );
    }
    return $out;
}
// Aggregate raw reports into one external_spots row per
// member+band+mode: distinct receiver count, best SNR (and
// who reported it), latest time and that report's frequency.
function fpspot_psk_aggregate($reports, $roster, $now, $fallbackMode = '') {
    $agg = array();
    foreach ($reports as $r) {
        $match = fpspot_match_roster($r['sender'], $roster);
        if (!$match) continue;
        $band = fpspot_band_for_freq($r['freq_khz']);
        if (!$band) continue;
        $mode = $r['mode'] !== '' ? $r['mode'] : strtoupper((string)$fallbackMode);
        if ($mode === '' || fpspot_mode_class($mode) !== 'DIGI') continue;
        $t = (int)$r['time'];
        if ($t <= 0 || $t > $now + 300) $t = $now;
        if ($t < $now - 3600) continue; // well past display window
        $key = $match[0] . '|' . $band . '|' . $mode;
        if (!isset($agg[$key])) {
            $agg[$key] = array(
                'callsign' => $match[0], 'fpn' => $match[1]['fpn'],
                'name' => $match[1]['name'], 'state' => $match[1]['state'],
                'source' => 'psk', 'freq_khz' => $r['freq_khz'],
                'band' => $band, 'mode' => $mode,
                'spotter' => '', 'snr' => null, 'comment' => '',
                'spotted_at' => $t, 'rx_count' => 0,
                'dedupe_key' => $match[0] . '|psk|' . $band . '|' . $mode,
                '_receivers' => array(),
            );
        }
        $g = &$agg[$key];
        if ($r['receiver'] !== '') $g['_receivers'][$r['receiver']] = true;
        if ($r['snr'] !== null && ($g['snr'] === null || $r['snr'] > $g['snr'])) {
            $g['snr'] = $r['snr'];
            $g['spotter'] = $r['receiver'];
        }
        if ($t >= $g['spotted_at']) {
            $g['spotted_at'] = $t;
            $g['freq_khz'] = $r['freq_khz'];
        }
        unset($g);
    }
    $out = array();
    foreach ($agg as $g) {
        $g['rx_count'] = count($g['_receivers']);
        unset($g['_receivers']);
        $out[] = $g;
    }
    return $out;
}
function fpspot_psk_fetch($url) {
    $ctx = stream_context_create(array('http' => array(
        'timeout' => 3,
        'header' => "User-Agent: FlyingPigsSpottingPage/1.0 (fpqrp.org/spot)\r\n"
                  . "Accept: application/xml, text/xml\r\n",
        'ignore_errors' => true,
    )));
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}
// Refresh the PSK sweep if due (or forced, e.g. cron - the
// 5-minute floor still applies unless $forceFloor is set by
// tests). Bounded by query cap + time budget; segment order
// rotates so a cut-short sweep still covers every segment
// over successive refreshes. $fetcher injectable for tests.
// Returns [refreshedBool, lastFetchTimestamp|null, statusText].
function fpspot_psk_refresh(PDO $pdo, $now = null, $force = false,
                            $fetcher = null, $forceFloor = false) {
    $now = $now === null ? time() : (int)$now;
    if (!FPSPOT_EXTERNAL_ENABLED || !FPSPOT_PSK_ENABLED) {
        return array(false, null, 'disabled');
    }
    $last = fpspot_meta_get($pdo, 'psk_last_fetch');
    $last = $last === null ? null : (int)$last;
    $interval = max(300, (int)FPSPOT_PSK_REFRESH_SECONDS);
    if (!$forceFloor && $last !== null && ($now - $last) < $interval) {
        return array(false, $last, 'fresh');
    }
    if ($fetcher === null) $fetcher = 'fpspot_psk_fetch';
    $segments = fpspot_psk_segments();
    $offset = (int)fpspot_meta_get($pdo, 'psk_segment_offset');
    $offset = (($offset % count($segments)) + count($segments)) % count($segments);
    $ordered = array_merge(array_slice($segments, $offset),
                           array_slice($segments, 0, $offset));
    $cap = max(1, (int)FPSPOT_PSK_MAX_QUERIES);
    $budget = max(1, (int)FPSPOT_PSK_TIME_BUDGET_SECONDS);
    $roster = fpspot_roster_set($pdo);
    $reports = array();
    $attempted = 0; $answered = 0;
    $t0 = microtime(true);
    foreach ($ordered as $segment) {
        if ($attempted >= $cap) break;
        if ($attempted > 0 && (microtime(true) - $t0) > $budget) break;
        $attempted++;
        $xml = call_user_func($fetcher, fpspot_psk_query_url($segment));
        if ($xml === null || stripos($xml, 'receptionReport') === false) {
            continue;
        }
        $answered++;
        foreach (fpspot_parse_psk_reports($xml) as $r) {
            if ($r['mode'] === '') $r['mode'] = $segment[1];
            $reports[] = $r;
        }
    }
    fpspot_meta_set($pdo, 'psk_segment_offset',
        ($offset + $attempted) % count($segments));
    fpspot_meta_set($pdo, 'psk_last_fetch', $now);
    if ($answered === 0) {
        // Failure: keep stale rows, note it for the admin page,
        // and don't retry until the floor passes.
        $status = 'error: no segment answered (' . $attempted . ' tried)';
        fpspot_meta_set($pdo, 'psk_last_error', $now);
        fpspot_meta_set($pdo, 'psk_last_status', $status);
        return array(false, $last, $status);
    }
    $rows = fpspot_psk_aggregate($reports, $roster, $now);
    fpspot_external_store($pdo, $rows, $now);
    $status = 'ok: ' . count($rows) . ' piggies from ' . $answered
        . '/' . $attempted . ' segments, ' . count($reports) . ' reports';
    fpspot_meta_set($pdo, 'psk_last_ok', $now);
    fpspot_meta_set($pdo, 'psk_last_status', $status);
    return array(true, $now, $status);
}
function fpspot_psk_status(PDO $pdo) {
    $get = function ($k) use ($pdo) {
        $v = fpspot_meta_get($pdo, $k);
        return $v === null ? null : $v;
    };
    return array(
        'enabled' => (bool)(FPSPOT_EXTERNAL_ENABLED && FPSPOT_PSK_ENABLED),
        'last_fetch' => $get('psk_last_fetch') === null ? null
            : (int)$get('psk_last_fetch'),
        'last_ok' => $get('psk_last_ok') === null ? null
            : (int)$get('psk_last_ok'),
        'last_error' => $get('psk_last_error') === null ? null
            : (int)$get('psk_last_error'),
        'status' => $get('psk_last_status'),
    );
}

// "Piggies in the Wild" list: external rows inside the display
// window, cluster/RBN/PSK merged per member (within ~1 kHz, or
// ~4 kHz for digital watering holes) with combined source
// badges, freshest first.
function fpspot_wild_spots(PDO $pdo, $band = '', $now = null) {
    $now = $now === null ? time() : (int)$now;
    if (!FPSPOT_EXTERNAL_ENABLED) return array();
    $cut = $now - (int)FPSPOT_EXTERNAL_WINDOW_MIN * 60;
    $sql = "SELECT * FROM external_spots WHERE last_seen >= :cut";
    $args = array(':cut' => $cut);
    if ($band !== '' && isset(fpspot_bands()[$band])) {
        $sql .= " AND band = :band";
        $args[':band'] = $band;
    }
    $sql .= " ORDER BY spotted_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    $merged = array();
    foreach ($stmt->fetchAll() as $r) {
        $found = null;
        foreach ($merged as $i => $m) {
            if ($m['callsign'] !== $r['callsign']) continue;
            $df = abs($m['freq_khz'] - (float)$r['freq_khz']);
            // Digital watering holes are ~3 kHz wide and a PSK
            // report's RF freq includes the audio offset, so
            // digi rows merge across the segment, same band.
            $digi = fpspot_mode_class($m['mode']) === 'DIGI'
                || fpspot_mode_class($r['mode']) === 'DIGI'
                || $r['source'] === 'psk'
                || in_array('psk', $m['sources'], true);
            if ($df <= 1.0 || ($digi && $m['band'] === $r['band'] && $df <= 4.0)) {
                $found = $i;
                break;
            }
        }
        $isPsk = $r['source'] === 'psk';
        $entry = array(
            'callsign' => $r['callsign'], 'fpn' => fpspot_fpn($r['fpn']),
            'name' => $r['name'], 'state' => $r['state'],
            'freq_khz' => (float)$r['freq_khz'], 'band' => $r['band'],
            'mode' => $r['mode'], 'sources' => array($r['source']),
            'spotter' => $r['source'] === 'cluster' ? $r['spotter'] : '',
            'skimmer' => $r['source'] === 'rbn' ? $r['spotter'] : '',
            'snr' => (!$isPsk && $r['snr'] !== null) ? (int)$r['snr'] : null,
            'psk_rx' => $isPsk && isset($r['rx_count']) ? (int)$r['rx_count'] : 0,
            'psk_snr' => ($isPsk && $r['snr'] !== null) ? (int)$r['snr'] : null,
            'psk_heard_by' => $isPsk ? $r['spotter'] : '',
            'comment' => $r['comment'],
            'spotted_at' => (int)$r['spotted_at'],
            'age_min' => max(0, (int)floor(($now - (int)$r['spotted_at']) / 60)),
        );
        if ($found === null) {
            $merged[] = $entry;
        } else {
            $m = &$merged[$found];
            if (!in_array($r['source'], $m['sources'], true)) $m['sources'][] = $r['source'];
            if ($entry['spotter'] !== '') $m['spotter'] = $entry['spotter'];
            if ($entry['skimmer'] !== '') { $m['skimmer'] = $entry['skimmer']; $m['snr'] = $entry['snr']; }
            if ($entry['psk_rx'] > 0 || $entry['psk_heard_by'] !== '') {
                $m['psk_rx'] = $entry['psk_rx'];
                $m['psk_snr'] = $entry['psk_snr'];
                $m['psk_heard_by'] = $entry['psk_heard_by'];
            }
            if ($m['comment'] === '' && $entry['comment'] !== '') $m['comment'] = $entry['comment'];
            // A specific mode (FT8) beats a generic one (FT8/FT4,
            // DIGI) regardless of which report is fresher.
            $generic = array('', 'FT8/FT4', 'DIGI', 'DIGITAL', 'DATA');
            if (in_array(strtoupper($m['mode']), $generic, true)
                && !in_array(strtoupper($entry['mode']), $generic, true)) {
                $m['mode'] = $entry['mode'];
            }
            if ($entry['spotted_at'] > $m['spotted_at']) {
                $m['spotted_at'] = $entry['spotted_at'];
                $m['age_min'] = $entry['age_min'];
                $m['freq_khz'] = $entry['freq_khz'];
                if ($entry['mode'] !== ''
                    && !in_array(strtoupper($entry['mode']), $generic, true)) {
                    $m['mode'] = $entry['mode'];
                } elseif ($m['mode'] === '' && $entry['mode'] !== '') {
                    $m['mode'] = $entry['mode'];
                }
            }
            unset($m);
        }
    }
    usort($merged, function ($a, $b) { return $b['spotted_at'] - $a['spotted_at']; });
    foreach ($merged as &$m) unset($m['spotted_at']);
    return $merged;
}
