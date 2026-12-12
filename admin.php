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
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && fpspot_csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')
    && isset($_POST['action']) && $_POST['action'] === 'remove') {
    $stmt = $pdo->prepare("UPDATE spots SET ended_at = :now WHERE id = :id AND ended_at IS NULL");
    $stmt->execute(array(':now' => time(), ':id' => (int)$_POST['id']));
    $notice = $stmt->rowCount() ? 'Spot removed.' : 'That spot was already gone.';
}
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
    echo FPSPOT_CLUSTER_ENABLED
        ? 'enabled, ' . fpspot_h(FPSPOT_CLUSTER_HOST) . ':' . (int)FPSPOT_CLUSTER_PORT
          . ' as ' . fpspot_h(FPSPOT_CLUSTER_CALL)
          . (FPSPOT_CLUSTER_TEST_MODE ? ' (TEST MODE - login only, no spots sent)' : '')
        : 'disabled (see README to enable)'; ?></p>
</div></header>
<?php if ($notice !== ''): ?><p class="notice"><?php echo fpspot_h($notice); ?></p><?php endif; ?>
<p><a href="index.php">&larr; Spotting page</a></p>

<section class="panel">
  <h2>Inbound feeds (Piggies in the Wild)</h2>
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
</section>

<section class="panel">
  <h2>Active spots (<?php echo count($active); ?>)</h2>
  <?php if (!$active): ?><p class="empty">Nobody on the list right now.</p><?php endif; ?>
  <?php foreach ($active as $s): $p = fpspot_public_spot($s, $now); ?>
  <div class="spot-row">
    <strong><?php echo fpspot_h($p['callsign']); ?></strong>
    <?php echo $p['is_javelina'] ? '<span class="badge">Javelina</span>'
        : '<span class="badge">FP ' . (int)$p['fpn'] . '</span>'; ?>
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
</body>
</html>
