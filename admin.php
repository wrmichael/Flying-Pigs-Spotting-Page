<?php
// Admin: active/recent spots, remove a spot, cluster relay log,
// inbound feed status (HamQTH + PSK Reporter).
require_once __DIR__ . '/external.php';
require_once __DIR__ . '/cluster.php';
fpspot_session_start();
$pdo = fpspot_db();
$user = fpspot_current_user($pdo);
if (!$user || !fpspot_is_admin($pdo, $user)) {
    http_response_code(403);
    echo '<!DOCTYPE html><title>Admin</title><p>Admins only. '
       . '<a href="index.php">Back to the spotting page</a> (log in there first).</p>';
    exit;
}
$notice = ''; $error = ''; $testResult = null;
// Relay settings form values: start from effective settings;
// after a test/save attempt, show what was submitted (except
// the password, which is never echoed back).
$relayForm = fpspot_cluster_settings($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fpspot_csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $error = 'Form expired - try again.';
    } elseif (isset($_POST['action']) && $_POST['action'] === 'remove') {
        $stmt = $pdo->prepare("UPDATE spots SET ended_at = :now WHERE id = :id AND ended_at IS NULL");
        $stmt->execute(array(':now' => time(), ':id' => (int)$_POST['id']));
        $notice = $stmt->rowCount() ? 'Spot removed.' : 'That spot was already gone.';
    } elseif (isset($_POST['action'])
        && in_array($_POST['action'],
            array('relay_save','relay_test','relay_reset'), true)) {
        if ($_POST['action'] === 'relay_reset') {
            list($st, $msg, $relayForm) =
                fpspot_cluster_reset_settings($pdo, $user);
            if ($st === 'saved') $notice = $msg; else $error = $msg;
        } else {
            $in = array(
                'enabled' => isset($_POST['enabled']) ? 1 : 0,
                'test_mode' => isset($_POST['test_mode']) ? 1 : 0,
                'tls_verify' => isset($_POST['tls_verify']) ? 1 : 0,
                'transport' => isset($_POST['transport'])
                    ? $_POST['transport'] : 'telnet',
                'host' => isset($_POST['host']) ? $_POST['host'] : '',
                'port' => isset($_POST['port']) ? $_POST['port'] : '',
                'spotter_mode' => isset($_POST['spotter_mode'])
                    ? $_POST['spotter_mode'] : '',
                'fixed_call' => isset($_POST['fixed_call'])
                    ? $_POST['fixed_call'] : '',
                'password' => isset($_POST['password'])
                    ? (string)$_POST['password'] : '',
                'clear_password' => isset($_POST['clear_password']) ? 1 : 0,
                'min_interval' => isset($_POST['min_interval'])
                    ? $_POST['min_interval'] : '',
                'rate_exempt' => isset($_POST['rate_exempt'])
                    ? $_POST['rate_exempt'] : '',
                'spothole_api_key' => isset($_POST['spothole_api_key'])
                    ? (string)$_POST['spothole_api_key'] : '',
                'clear_spothole_api_key' =>
                    isset($_POST['clear_spothole_api_key']) ? 1 : 0,
                'spothole_home_node' => isset($_POST['spothole_home_node'])
                    ? $_POST['spothole_home_node'] : '',
                'spothole_cluster_call' =>
                    isset($_POST['spothole_cluster_call'])
                    ? $_POST['spothole_cluster_call'] : '',
                'spothole_cluster_password' =>
                    isset($_POST['spothole_cluster_password'])
                    ? (string)$_POST['spothole_cluster_password'] : '',
                'clear_spothole_cluster_password' =>
                    isset($_POST['clear_spothole_cluster_password']) ? 1 : 0,
                'discord_enabled' =>
                    isset($_POST['discord_enabled']) ? 1 : 0,
                'discord_webhook_url' =>
                    isset($_POST['discord_webhook_url'])
                    ? (string)$_POST['discord_webhook_url'] : '',
                'clear_discord_webhook_url' =>
                    isset($_POST['clear_discord_webhook_url']) ? 1 : 0,
                'discord_events' => isset($_POST['discord_events'])
                    ? $_POST['discord_events'] : 'new_qsy',
            );
            if ($_POST['action'] === 'relay_save') {
                list($st, $msg, $relayForm) =
                    fpspot_cluster_save_settings($pdo, $user, $in);
                if ($st === 'saved') $notice = $msg; else $error = $msg;
                if ($st !== 'saved') {
                    // Re-show submitted values (password excluded).
                    list($relayForm) = fpspot_cluster_validate_settings(
                        $in, fpspot_cluster_settings($pdo));
                }
            } else { // relay_test: unsaved form values, no spot
                list($clean, $errs) = fpspot_cluster_validate_settings(
                    $in, fpspot_cluster_settings($pdo));
                $relayForm = $clean;
                if ($errs) {
                    $error = implode(' ', $errs);
                } else {
                    // Test ignores enabled/test_mode/rate limit;
                    // login call follows the chosen spotter mode
                    // (member = you, the admin testing).
                    $testResult = fpspot_cluster_test_connection(
                        $clean, $user['call']);
                }
            }
        }
    }
}
$relay = fpspot_cluster_settings($pdo);
$csrf = fpspot_csrf_token();
$now = time();
$active = fpspot_active_spots($pdo, '', $now);
$recent = $pdo->query("SELECT * FROM spots ORDER BY updated_at DESC LIMIT 50")->fetchAll();
$log = $pdo->query("SELECT * FROM spot_relay_log ORDER BY id DESC LIMIT 50")->fetchAll();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Spotting Page Admin</title>
<link rel="stylesheet" href="assets/spot.css">
</head>
<body>
<header class="banner"><div>
  <h1>Spotting Page Admin</h1>
  <p class="tagline">Cluster relay: <?php
    echo $relay['enabled']
        ? 'enabled, ' . ($relay['transport'] === 'spothole'
              ? 'via Spothole API (HTTPS, upstream to cluster)'
              : ($relay['transport'] === 'dxsummit'
              ? 'via DX Summit web spot (HTTPS)'
              : fpspot_h($relay['host']) . ':' . (int)$relay['port']))
          . ' as ' . ($relay['spotter_mode'] === 'member'
              ? 'each member (self-spot)'
              : fpspot_h($relay['fixed_call']))
          . ($relay['test_mode'] ? ' (TEST MODE - no spots sent)' : '')
        : 'disabled (enable in relay settings below)'; ?>
    &middot; settings source: <?php echo fpspot_h($relay['source']); ?></p>
</div></header>
<?php if ($notice !== ''): ?><p class="notice"><?php echo fpspot_h($notice); ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?php echo fpspot_h($error); ?></p><?php endif; ?>
<p><a href="index.php">&larr; Spotting page</a></p>


<details class="panel admin-collapse" data-panel="relay-settings" open>
  <summary><h2>DX cluster relay settings</h2></summary>
  <p class="fineprint">Saved settings live in the shared database
  (<code>spot_cluster_settings</code>) and override
  <code>config.local.php</code>; Pork Hunt / Flying Pig Chase
  &ldquo;Spot &rsquo;em&rdquo; uses the same settings. Reset returns
  to the config-file defaults. Changes apply immediately.</p>
  <?php if ($testResult): ?>
  <div class="spot-row"><strong>Test connection:
    <?php echo fpspot_h($testResult[0]); ?></strong> -
    <?php echo fpspot_h($testResult[1]); ?>
    <?php if ($testResult[2] !== ''): ?><br>Reply:
    <code><?php echo fpspot_h($testResult[2]); ?></code><?php endif; ?>
  </div>
  <?php endif; ?>
  <form method="post" class="grid">
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <label class="check"><input type="checkbox" name="enabled" value="1"
      <?php echo $relayForm['enabled'] ? 'checked' : ''; ?>>
      Relay enabled</label>
    <label class="check"><input type="checkbox" name="test_mode" value="1"
      <?php echo $relayForm['test_mode'] ? 'checked' : ''; ?>>
      Test mode (check only, send NO spot)</label>
    <label>Transport
      <select name="transport" id="relay-transport">
        <option value="spothole"<?php echo $relayForm['transport'] === 'spothole' ? ' selected' : ''; ?>>Spothole API (HTTPS, upstream to cluster)</option>
        <option value="dxsummit"<?php echo $relayForm['transport'] === 'dxsummit' ? ' selected' : ''; ?>>DX Summit web spot (HTTPS - works when hosting blocks telnet)</option>
        <option value="telnet"<?php echo $relayForm['transport'] === 'telnet' ? ' selected' : ''; ?>>Telnet DX cluster node (host/port below)</option>
      </select>
      <span class="fineprint">Spothole and DX Summit work over HTTPS
      when hosting blocks telnet. Host, port, node password and TLS
      fields apply to telnet only; the Spothole fields below apply
      to Spothole only.</span></label>
    <p class="fineprint spothole-field">Spothole upstream note:
      propagation to the cluster network needs the cluster
      credentials below <em>and</em> <strong>fixed spotter mode
      (W8PIG)</strong> - the credential callsign base must match
      the spotter, so in member mode spots land on Spothole only
      (the relay log says so). The cluster password is the
      password set on the home node for W8PIG; the API key is
      issued by the Spothole server owner (M0TRT).</p>
    <label class="spothole-field">Spothole API key
      <input type="password" name="spothole_api_key" value="" autocomplete="new-password"
        placeholder="<?php echo trim((string)$relay['spothole_api_key']) !== '' ? '(set - blank keeps it)' : '(none set - required for Spothole relay)'; ?>">
      <span class="fineprint">Write-only: never displayed or logged.
      Blank keeps the current key.</span></label>
    <label class="check spothole-field"><input type="checkbox" name="clear_spothole_api_key" value="1">
      Clear saved Spothole API key</label>
    <label class="spothole-field">Spothole home node (upstream Cluster)
      <input name="spothole_home_node" maxlength="120"
        value="<?php echo fpspot_h($relayForm['spothole_home_node']); ?>"
        placeholder="spothole.app:7300">
      <span class="fineprint">host[:port] Spothole logs in to for
      upstream propagation (default port 7300).</span></label>
    <label class="spothole-field">Spothole cluster callsign
      <input name="spothole_cluster_call" maxlength="16"
        value="<?php echo fpspot_h($relayForm['spothole_cluster_call']); ?>"
        placeholder="blank = spotter call, e.g. W8PIG-3">
      <span class="fineprint">SSID allowed; its base must match the
      spotter call (fixed W8PIG mode for upstream).</span></label>
    <label class="spothole-field">Spothole cluster password
      <input type="password" name="spothole_cluster_password" value="" autocomplete="new-password"
        placeholder="<?php echo trim((string)$relay['spothole_cluster_password']) !== '' ? '(set - blank keeps it)' : '(none set - Spothole only, no upstream)'; ?>">
      <span class="fineprint">Password set on the home node for
      W8PIG. Write-only: never displayed or logged. Blank keeps it.</span></label>
    <label class="check spothole-field"><input type="checkbox" name="clear_spothole_cluster_password" value="1">
      Clear saved Spothole cluster password</label>
    <label class="telnet-field">Cluster host
      <input name="host" maxlength="120"
        value="<?php echo fpspot_h($relayForm['host']); ?>"
        placeholder="dxc.funkerportal.de or ssl://dxc.example.org">
      <span class="fineprint">Plain host = plain telnet.
      <code>ssl://</code>/<code>tls://</code> prefix = TLS-wrapped node.</span></label>
    <label class="telnet-field">Port
      <input type="number" name="port" min="1" max="65535"
        value="<?php echo (int)$relayForm['port']; ?>"></label>
    <label>Spotter mode
      <select name="spotter_mode">
        <option value="member"<?php echo $relayForm['spotter_mode'] === 'member' ? ' selected' : ''; ?>>Member (each piggie self-spots under their own call)</option>
        <option value="fixed"<?php echo $relayForm['spotter_mode'] === 'fixed' ? ' selected' : ''; ?>>Fixed callsign (club call spots everyone)</option>
      </select>
      <span class="fineprint">Member mode: some nodes reject club
      calls but accept members. It is a self-spot on the cluster -
      members are told, incl. the contest self-spotting caution.</span></label>
    <label>Fixed spotter callsign
      <input name="fixed_call" maxlength="12"
        value="<?php echo fpspot_h($relayForm['fixed_call']); ?>">
      <span class="fineprint">Used only in fixed mode.</span></label>
    <label class="telnet-field">Node password
      <input type="password" name="password" value="" autocomplete="new-password"
        placeholder="<?php echo $relay['password'] !== '' ? '(set - blank keeps it)' : '(none set)'; ?>">
      <span class="fineprint">Write-only: never displayed or logged.
      Blank keeps the current password.</span></label>
    <label class="check telnet-field"><input type="checkbox" name="clear_password" value="1">
      Clear saved password</label>
    <label>Rate limit (minutes between relays per member)
      <input type="number" name="min_interval" min="0" max="1440"
        value="<?php echo (int)$relayForm['min_interval']; ?>"></label>
    <label>Rate-exempt callsigns (comma-separated)
      <input name="rate_exempt" maxlength="120"
        value="<?php echo fpspot_h($relayForm['rate_exempt']); ?>"
      ><span class="fineprint">Debugging aid - clear once the relay is proven.</span></label>
    <label class="check telnet-field"><input type="checkbox" name="tls_verify" value="1"
      <?php echo $relayForm['tls_verify'] ? 'checked' : ''; ?>>
      Verify TLS certificate (ssl:// hosts; off allows self-signed node certs)</label>
    <h3>Discord webhook relay</h3>
    <p class="fineprint">Posts Sty self-spots (and hunt/chase
    Spot &rsquo;em) to a Discord channel. In Discord: channel
    Settings &rarr; Integrations &rarr; Webhooks &rarr; New
    Webhook, copy its URL and paste it here. Independent of the
    cluster relay above.</p>
    <label class="check"><input type="checkbox" name="discord_enabled" value="1"
      <?php echo !empty($relayForm['discord_enabled']) ? 'checked' : ''; ?>>
      Discord relay enabled</label>
    <label>Discord webhook URL
      <input type="password" name="discord_webhook_url" value="" autocomplete="new-password"
        placeholder="<?php echo trim((string)$relay['discord_webhook_url']) !== '' ? '(set - blank keeps it)' : '(none set)'; ?>">
      <span class="fineprint">Write-only: never displayed or logged.
      Blank keeps the current URL. Treat it like a password -
      anyone holding it can post to the channel.</span></label>
    <label class="check"><input type="checkbox" name="clear_discord_webhook_url" value="1">
      Clear saved Discord webhook URL</label>
    <label>Post which events
      <select name="discord_events">
        <option value="new"<?php echo $relayForm['discord_events'] === 'new' ? ' selected' : ''; ?>>New spots only</option>
        <option value="new_qsy"<?php echo $relayForm['discord_events'] === 'new_qsy' ? ' selected' : ''; ?>>New spots + QSY</option>
        <option value="new_qsy_qrt"<?php echo $relayForm['discord_events'] === 'new_qsy_qrt' ? ' selected' : ''; ?>>New spots + QSY + QRT</option>
      </select></label>
    <div>
      <button type="submit" name="action" value="relay_save" class="primary">Save relay settings</button>
      <button type="submit" name="action" value="relay_test">Test connection</button>
      <span class="fineprint">Test uses the values above, saved or not:
      telnet = connect + log in only; DX Summit = endpoint
      reachability + payload check; Spothole = GET options
      reachability + API key / upstream credential status.
      No spot sent, no rate limit. In member mode it acts as you.</span>
    </div>
  </form>
  <form method="post" class="inline">
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <button type="submit" name="action" value="relay_reset" class="danger">Reset to config defaults</button>
    <span class="fineprint">Deletes the saved DB settings; config.local.php values take over again.</span>
  </form>
</details>

<details class="panel admin-collapse" data-panel="inbound-feeds" open>
  <summary><h2>Inbound feeds (Piggies in the Wild)</h2></summary>
  <?php $psk = fpspot_psk_status($pdo);
        $extLast = fpspot_meta_get($pdo, 'external_last_fetch');
        $extErr = fpspot_meta_get($pdo, 'external_last_error'); ?>
  <div class="spot-row">HamQTH cluster/RBN:
    <?php echo FPSPOT_EXTERNAL_ENABLED ? 'enabled' : 'disabled'; ?>
    &middot; last fetch <?php echo $extLast
        ? fpspot_h(gmdate('m-d H:i', (int)$extLast)) . ' UTC' : 'never'; ?>
    <?php if ($extErr) echo '&middot; last error '
        . fpspot_h(gmdate('m-d H:i', (int)$extErr)) . ' UTC'; ?></div>
  <div class="spot-row">PSK Reporter FT8/FT4 sweep:
    <?php echo $psk['enabled'] ? 'enabled' : 'disabled (FPSPOT_PSK_ENABLED)'; ?>
    &middot; last sweep <?php echo $psk['last_fetch']
        ? fpspot_h(gmdate('m-d H:i', $psk['last_fetch'])) . ' UTC' : 'never'; ?>
    <?php if ($psk['status']) echo '&middot; ' . fpspot_h($psk['status']); ?>
    <?php if ($psk['last_error']) echo '&middot; last error '
        . fpspot_h(gmdate('m-d H:i', $psk['last_error'])) . ' UTC'; ?></div>
  <p class="fineprint">PSK Reporter is swept at most every 5 minutes
  (their guidance, enforced in code). If PSK rows never appear in the
  Wild table, check this status first; the kill switch is
  <code>FPSPOT_PSK_ENABLED</code> in config.local.php.</p>
</details>

<section class="panel">
  <h2>Active spots (<?php echo count($active); ?>)</h2>
  <?php if (!$active): ?><p class="empty">Nobody on the list right now.</p><?php endif; ?>
  <?php foreach ($active as $s): $p = fpspot_public_spot($s, $now); ?>
  <div class="spot-row">
    <strong><?php echo fpspot_h($p['callsign']); ?></strong>
    <?php echo $p['is_javelina'] ? '<span class="badge">Javelina</span>'
        : '<span class="badge">FP ' . fpspot_fpn($p['fpn']) . '</span>'; ?>
    <?php echo fpspot_h($p['freq_khz']); ?> kHz <?php echo fpspot_h($p['band'] . ' ' . $p['mode']); ?>
    &middot; <?php echo (int)$p['minutes_left']; ?> min left
    &middot; relay: <?php echo fpspot_h($s['relay_status']); ?>
    <form method="post" class="inline">
      <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
      <input type="hidden" name="action" value="remove">
      <input type="hidden" name="id" value="<?php echo (int)$s['id']; ?>">
      <button type="submit" class="danger">Remove</button>
    </form>
  </div>
  <?php endforeach; ?>
</section>

<section class="panel">
  <h2>Cluster relay log (latest 50)</h2>
  <table class="log">
    <tr><th>UTC</th><th>Call</th><th>Status</th><th>Command</th><th>Detail</th></tr>
    <?php foreach ($log as $r): ?>
    <tr>
      <td><?php echo fpspot_h(gmdate('m-d H:i', (int)$r['created_at'])); ?></td>
      <td><?php echo fpspot_h($r['callsign']); ?></td>
      <td><?php echo fpspot_h($r['status']); ?></td>
      <td><code><?php echo fpspot_h($r['command']); ?></code></td>
      <td><?php echo fpspot_h($r['detail']); ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>

<section class="panel">
  <h2>Recent spots incl. expired/ended (latest 50)</h2>
  <table class="log">
    <tr><th>Updated UTC</th><th>Call</th><th>Freq</th><th>Mode</th><th>State</th><th>Relay</th></tr>
    <?php foreach ($recent as $s): ?>
    <tr>
      <td><?php echo fpspot_h(gmdate('m-d H:i', (int)$s['updated_at'])); ?></td>
      <td><?php echo fpspot_h($s['callsign']); ?></td>
      <td><?php echo fpspot_h($s['freq_khz']); ?></td>
      <td><?php echo fpspot_h($s['mode']); ?></td>
      <td><?php echo $s['ended_at'] ? 'ended' : ((int)$s['expires_at'] > $now ? 'active' : 'expired'); ?></td>
      <td><?php echo fpspot_h($s['relay_status']); ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>
<script>
// Collapsible settings panels: native <details>, open/closed
// remembered per panel. Default open (markup) on first visit;
// without JS they still collapse/expand, just unremembered.
document.querySelectorAll('details.admin-collapse').forEach(function (d) {
  var key = 'fpspot_admin_panel_' + d.getAttribute('data-panel');
  try {
    var saved = localStorage.getItem(key);
    if (saved !== null) d.open = saved === '1';
  } catch (e) {}
  d.addEventListener('toggle', function () {
    try { localStorage.setItem(key, d.open ? '1' : '0'); } catch (e) {}
  });
});
// Grey out transport-specific fields for the other transports.
(function () {
  var sel = document.getElementById('relay-transport');
  if (!sel) return;
  function apply() {
    // Opacity only: disabling inputs would drop them from
    // the POST and break validation of the saved values.
    document.querySelectorAll('.telnet-field').forEach(function (el) {
      el.style.opacity = sel.value === 'telnet' ? '' : '0.45';
    });
    document.querySelectorAll('.spothole-field').forEach(function (el) {
      el.style.opacity = sel.value === 'spothole' ? '' : '0.45';
    });
  }
  sel.addEventListener('change', apply); apply();
})();
</script>
</body>
</html>
