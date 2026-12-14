<?php
// Flying Pigs Spotting Page: who's on the air right now.
// Public list; members (and Javelina) log in to spot themselves.
require_once __DIR__ . '/cluster.php';
fpspot_session_start();
$pdo = fpspot_db();
$user = fpspot_current_user($pdo);
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    if (!fpspot_csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $error = 'That form expired - please try again.';
    } elseif ($action === 'login') {
        list($u, $err) = fpspot_try_login($pdo,
            isset($_POST['callsign']) ? $_POST['callsign'] : '',
            isset($_POST['password']) ? (string)$_POST['password'] : '',
            isset($_POST['fp']) ? $_POST['fp'] : '');
        if ($u) { $user = $u; $notice = 'Welcome, ' . $user['call'] . '. Spot yourself below.'; }
        else $error = $err;
    } elseif ($action === 'logout') {
        fpspot_logout();
        $user = null;
        $notice = 'Logged out. (Logging out here also logs you out of awards/chat - one shared login.)';
    } elseif ($action === 'spot' || $action === 'qrt') {
        if (!$user) {
            $error = 'Log in first to spot yourself.';
        } elseif ($action === 'qrt') {
            $prevSpot = fpspot_my_active_spot($pdo, $user);
            if (fpspot_end_spot($pdo, $user)) {
                $notice = 'QRT noted - you are off the list. 73!';
                if ($prevSpot) fpspot_discord_post(
                    $pdo, $prevSpot, 'qrt');
            } else {
                $notice = 'You had no active spot to remove.';
            }
        } else {
            $prevSpot = fpspot_my_active_spot($pdo, $user);
            list($spot, $err) = fpspot_save_spot($pdo, $user,
                isset($_POST['freq_khz']) ? $_POST['freq_khz'] : '',
                isset($_POST['mode']) ? $_POST['mode'] : 'CW',
                isset($_POST['power_w']) ? $_POST['power_w'] : '',
                isset($_POST['comment']) ? $_POST['comment'] : '',
                isset($_POST['duration_min']) ? $_POST['duration_min'] : FPSPOT_DEFAULT_DURATION);
            if (!$spot) {
                $error = $err;
            } else {
                list($relayStatus, $relayMsg) = fpspot_cluster_relay($pdo, $spot);
                list($discordStatus, $discordMsg) = fpspot_discord_post(
                    $pdo, $spot, $prevSpot ? 'qsy' : 'new');
                if ($discordMsg !== '') $relayMsg .= ' ' . $discordMsg;
                $notice = 'You are on the list on ' . rtrim(rtrim(number_format((float)$spot['freq_khz'], 1, '.', ''), '0'), '.')
                    . ' kHz (' . $spot['band'] . ' ' . $spot['mode'] . ') for '
                    . (int)$spot['duration_min'] . ' minutes. ' . $relayMsg;
            }
        }
    }
}
$mySpot = $user ? fpspot_my_active_spot($pdo, $user) : null;
$csrf = fpspot_csrf_token();
$shared = fpspot_is_shared();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Flying Pigs Spotting Page - Who's On The Air</title>
<link rel="stylesheet" href="assets/spot.css">
<link rel="icon" type="image/svg+xml" href="assets/flying-pigs-logo.svg">
</head>
<body>
<header class="banner">
  <img class="banner-logo" src="assets/flying-pigs-logo.svg" alt="Flying Pigs International QRP Club">
  <div class="banner-text">
    <h1>Flying Pigs Spotting Page</h1>
    <p class="tagline">Club station W8PIG &middot; who's on the air right now</p>
  </div>
  <button type="button" id="splash-open" class="about-btn"
          title="What is this page?">About&nbsp;?</button>
</header>

<?php if ($notice !== ''): ?><p class="notice"><?php echo fpspot_h($notice); ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?php echo fpspot_h($error); ?></p><?php endif; ?>

<?php if (!$user): ?>
<section class="panel spot-panel">
  <h2>Spot yourself</h2>
  <p class="fineprint">Members: callsign + the same password as the
  <a href="<?php echo fpspot_h(FPSPOT_AWARDS_URL); ?>">awards page</a> and
  <a href="<?php echo fpspot_h(FPSPOT_CHAT_URL); ?>">chat</a> - one login for all three.
  No account yet? Request a password on the awards page. Javelina accounts
  from the chat work here too, shown with a Javelina badge.</p>
  <form method="post" class="grid login-grid">
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <input type="hidden" name="action" value="login">
    <label>Callsign
      <input name="callsign" required autocomplete="off" autocapitalize="characters"
             placeholder="W8PIG">
    </label>
    <?php if ($shared): ?>
    <label>Password (awards/chat)
      <input name="password" type="password" autocomplete="current-password" required>
    </label>
    <?php else: ?>
    <label>FP number (members)
      <input name="fp" inputmode="numeric" autocomplete="off" placeholder="-4286">
    </label>
    <label>Password (Javelina only)
      <input name="password" type="password" autocomplete="current-password">
    </label>
    <?php endif; ?>
    <button type="submit" class="primary">Log in</button>
  </form>
</section>
<?php else: ?>
<section class="panel spot-panel">
  <h2>Spot yourself, <?php echo fpspot_h($user['call']); ?><?php
    echo $user['is_javelina'] ? ' <span class="badge">Javelina</span>'
        : ' <span class="badge">FP ' . fpspot_fpn($user['fpn']) . '</span>'; ?></h2>
  <p class="notice" id="my-spot-notice"<?php echo $mySpot ? '' : ' hidden'; ?>><?php if ($mySpot): ?>You're currently listed on
    <?php echo fpspot_h(rtrim(rtrim(number_format((float)$mySpot['freq_khz'], 1, '.', ''), '0'), '.')); ?> kHz
    (<?php echo fpspot_h($mySpot['band'] . ' ' . $mySpot['mode']); ?>).
    Spot again to QSY / extend, or QRT to come off the list.<?php endif; ?></p>
  <form method="post" class="grid spot-grid">
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <input type="hidden" name="action" value="spot">
    <label>Frequency (kHz) *
      <input name="freq_khz" required inputmode="decimal" autocomplete="off"
             placeholder="7030" value="<?php echo $mySpot ? fpspot_h($mySpot['freq_khz']) : ''; ?>">
    </label>
    <label>Mode
      <select name="mode">
        <?php foreach (fpspot_modes() as $m): ?>
        <option<?php echo ($mySpot && $mySpot['mode'] === $m) ? ' selected' : ''; ?>><?php echo fpspot_h($m); ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Power (watts)
      <input name="power_w" inputmode="decimal" autocomplete="off" placeholder="5"
             list="power-presets" value="<?php echo $mySpot && $mySpot['power_w'] !== null ? fpspot_h($mySpot['power_w']) : '5'; ?>">
      <datalist id="power-presets">
        <option value="0.5"></option><option value="1"></option>
        <option value="2"></option><option value="5"></option>
        <option value="10"></option>
      </datalist>
    </label>
    <label>Stay on the list
      <select name="duration_min">
        <?php foreach (unserialize(FPSPOT_DURATIONS) as $d): ?>
        <option value="<?php echo (int)$d; ?>"<?php
          $sel = $mySpot ? (int)$mySpot['duration_min'] : (int)FPSPOT_DEFAULT_DURATION;
          echo $sel === (int)$d ? ' selected' : ''; ?>><?php echo (int)$d; ?> minutes</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="wide">Comment (short - it rides along to the cluster)
      <input name="comment" maxlength="80" autocomplete="off"
             placeholder="CQ FP, calling CQ" value="<?php echo $mySpot ? fpspot_h($mySpot['comment']) : ''; ?>">
    </label>
    <button type="submit" class="primary" id="spot-submit"><?php echo $mySpot ? 'Update my spot (QSY)' : 'Spot me'; ?></button>
  </form>
  <div class="spot-actions">
  <form method="post" class="inline" id="qrt-form"<?php echo $mySpot ? '' : ' hidden'; ?>>
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <input type="hidden" name="action" value="qrt">
    <button type="submit" class="danger">QRT - remove my spot</button>
  </form>
  <form method="post" class="inline">
    <input type="hidden" name="csrf" value="<?php echo fpspot_h($csrf); ?>">
    <input type="hidden" name="action" value="logout">
    <button type="submit">Log out</button>
  </form>
  <?php if (fpspot_is_admin($pdo, $user)): ?>
  <a class="admin-link" href="admin.php">Admin: spots &amp; cluster relay log</a>
  <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<div class="table-search">
  <input type="search" id="spot-search" autocomplete="off"
         placeholder="Search call, FP#, name, state, freq&hellip;"
         aria-label="Search both tables">
  <button type="button" id="spot-search-clear" class="search-clear"
          aria-label="Clear search" hidden>&times;</button>
</div>
<div id="band-chips" class="chips" role="group" aria-label="Filter by band">
  <button type="button" data-band="" class="chip active">All bands</button>
  <?php foreach (array_keys(fpspot_bands()) as $b): ?>
  <button type="button" data-band="<?php echo fpspot_h($b); ?>" class="chip"><?php echo fpspot_h($b); ?></button>
  <?php endforeach; ?>
</div>
<div id="mode-chips" class="chips" role="group" aria-label="Filter by mode">
  <button type="button" data-mode="" class="chip active">All modes</button>
  <button type="button" data-mode="CW" class="chip">CW</button>
  <button type="button" data-mode="SSB" class="chip">SSB</button>
  <button type="button" data-mode="DIGI" class="chip">FT8 / Digi</button>
</div>

<section class="panel">
  <h2>Piggies in the Sty <span id="sty-count" class="count"></span></h2>
  <p class="fineprint">Members who spotted themselves on this page, for as
  long as they chose.</p>
  <div id="sty-list" class="table-wrap"><p class="empty">Loading&hellip;</p></div>
</section>

<section class="panel">
  <h2>Piggies in the Wild <span id="wild-count" class="count"></span></h2>
  <p class="fineprint">Flying Pigs spotted elsewhere in the last
  <?php echo (int)FPSPOT_EXTERNAL_WINDOW_MIN; ?> minutes - DX cluster spots,
  RBN skimmer reports, and FT8/FT4 reception reports, matched
  against the club roster.
  <span id="wild-updated"></span></p>
  <div id="wild-list" class="table-wrap"><p class="empty">Loading&hellip;</p></div>
  <p class="fineprint">External spot data provided by
  <a href="https://www.hamqth.com">HamQTH.com</a> and
  <a href="https://pskreporter.info">PSKReporter.info</a>.
  Lists refresh automatically. Times UTC. <span id="spot-updated"></span></p>
</section>

<footer>
  <p>Flying Pigs International QRP Club &middot; W8PIG &middot;
  <a href="<?php echo fpspot_h(FPSPOT_CHAT_URL); ?>">Chat</a> &middot;
  <a href="<?php echo fpspot_h(FPSPOT_AWARDS_URL); ?>">Awards</a> &middot;
  <a href="#" id="splash-open-footer">About this page</a></p>
</footer>

<div id="splash" class="splash" hidden role="dialog" aria-modal="true"
     aria-labelledby="splash-title">
  <div class="splash-card">
    <img class="splash-logo" src="assets/flying-pigs-logo.svg" alt="Flying Pigs International QRP Club">
    <h2 id="splash-title">Flying Pigs Spotting Page</h2>
    <p class="splash-tag">Who's on the air right now, piggie-style.</p>
    <h3>&#128055; Piggies in the Sty</h3>
    <p>Going on the air? Log in at the top of the page (same password as
    awards and chat), enter your frequency, mode and power, and pick how
    long you'll be there - 5 to 60 minutes. You stay on the list until
    the time runs out, you QSY by spotting again, or you hit QRT.
    <?php $relayCfg = fpspot_cluster_settings($pdo); ?>
    <?php if (!$relayCfg['enabled']): ?>
    Your spot shows here for the other piggies. (The DX cluster
    relay is not switched on right now.)
    <?php elseif ($relayCfg['spotter_mode'] === 'member'): ?>
    Your spot is also relayed<?php
    echo $relayCfg['transport'] === 'spothole' ? ' via Spothole'
        : ($relayCfg['transport'] === 'dxsummit'
            ? ' to the DX cluster network via DX Summit'
            : ' to the DX cluster network'); ?> under
    <strong>your own callsign</strong> - a self-spot<?php
    echo $relayCfg['transport'] === 'spothole'
        ? '.' : ', so it shows up on DXWatch and the other cluster sites.'; ?>
    Heads-up: some
    contests ban self-spotting, so if you are contesting, check
    the rules before spotting yourself here.
    <?php else: ?>
    Your spot is also relayed<?php
    echo $relayCfg['transport'] === 'spothole' ? ' via Spothole'
        : ($relayCfg['transport'] === 'dxsummit'
            ? ' to the DX cluster network via DX Summit'
            : ' to the DX cluster network'); ?> as
    <strong><?php echo fpspot_h($relayCfg['fixed_call']); ?></strong>
    spotting you<?php
    echo $relayCfg['transport'] === 'spothole'
        ? ', for the other cluster sites.'
        : ', so it shows up on DXWatch and the other cluster sites.'; ?>
    <?php endif; ?></p>
    <h3>&#127795; Piggies in the Wild</h3>
    <p>This table works the other way: it watches the DX cluster, the
    RBN skimmers, and PSK Reporter (for FT8/FT4 piggies) for Flying
    Pigs already on the air, whether or not they spotted themselves
    here - with who heard them, and how long ago. The search box
    and the band and mode chips filter both tables.</p>
    <p class="splash-fine">QRP power, honest frequencies, and one cluster
    spot per <?php echo (int)$relayCfg['min_interval']; ?> minutes
    keep everybody happy. You can reopen this any time with the
    <strong>About&nbsp;?</strong> button.</p>
    <button type="button" id="splash-close" class="primary splash-btn">Got it - show me the piggies</button>
  </div>
</div>

<script>var FPSPOT_POLL_SECONDS = <?php echo (int)FPSPOT_POLL_SECONDS; ?>;</script>
<script src="assets/mode-filter.js"></script>
<script src="assets/table-search.js"></script>
<script src="assets/spot.js"></script>
</body>
</html>
