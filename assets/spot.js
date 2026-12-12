// Flying Pigs Spotting Page - poll Sty + Wild lists, band filter.
(function () {
  var band = '';
  var styEl = document.getElementById('sty-list');
  var wildEl = document.getElementById('wild-list');
  var styCount = document.getElementById('sty-count');
  var wildCount = document.getElementById('wild-count');
  var updEl = document.getElementById('spot-updated');
  var wildUpd = document.getElementById('wild-updated');
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function fmtFreq(khz) {
    return (Math.round(khz * 10) / 10).toString().replace(/\.0$/, '');
  }
  function whoBadge(s) {
    if (s.is_javelina) return '<span class="badge">Javelina</span>';
    if (s.fpn) return '<span class="badge">FP ' + s.fpn + '</span>';
    return '<span class="badge">Club station</span>';
  }
  function renderSty(spots) {
    styCount.textContent = spots.length ? '(' + spots.length + ' on the air)' : '';
    if (!spots.length) {
      styEl.innerHTML = '<p class="empty">No piggies in the Sty' +
        (band ? ' on ' + esc(band) : '') +
        ' right now. Going on the air? Spot yourself below and be the first.</p>';
      return;
    }
    styEl.innerHTML = spots.map(function (s) {
      var nameState = [s.name, s.state].filter(Boolean).join(', ');
      var power = s.power_w != null ? ' &middot; ' + s.power_w + ' W' : '';
      var comment = s.comment ? ' &middot; ' + esc(s.comment) : '';
      return '<div class="spot-row">' +
        '<span class="spot-call">' + esc(s.callsign) + '</span> ' + whoBadge(s) +
        (nameState ? ' <span>' + esc(nameState) + '</span>' : '') +
        '<span class="spot-freq">' + fmtFreq(s.freq_khz) + ' kHz</span>' +
        '<span>' + esc(s.band) + ' ' + esc(s.mode) + power + comment + '</span>' +
        '<span class="minutes">spotted ' + esc(s.spotted_utc) + ' UTC &middot; ' +
        s.minutes_left + ' min left</span></div>';
    }).join('');
  }
  function renderWild(spots, data) {
    wildCount.textContent = spots.length ? '(' + spots.length + ' heard)' : '';
    wildUpd.textContent = data.external_updated_utc
      ? 'External data updated ' + data.external_updated_utc + ' UTC.' : '';
    if (!data.external_enabled) {
      wildEl.innerHTML = '<p class="empty">External spotting is switched off.</p>';
      return;
    }
    if (!spots.length) {
      wildEl.innerHTML = '<p class="empty">No piggies heard in the wild' +
        (band ? ' on ' + esc(band) : '') +
        ' in the last ' + data.external_window_min +
        ' minutes. The skimmers are listening - be the first squeal.</p>';
      return;
    }
    wildEl.innerHTML = spots.map(function (s) {
      var nameState = [s.name, s.state].filter(Boolean).join(', ');
      var badges = s.sources.map(function (src) {
        return '<span class="badge">' + (src === 'rbn' ? 'RBN' : 'Cluster') + '</span>';
      }).join(' ');
      var via = '';
      if (s.spotter) via += ' &middot; spotted by ' + esc(s.spotter);
      if (s.skimmer) {
        via += ' &middot; heard by ' + esc(s.skimmer) +
          (s.snr != null ? ' (' + (s.snr > 0 ? '+' : '') + s.snr + ' dB)' : '');
      }
      var comment = s.comment ? ' &middot; ' + esc(s.comment) : '';
      var age = s.age_min === 0 ? 'just now' : s.age_min + ' min ago';
      return '<div class="spot-row">' +
        '<span class="spot-call">' + esc(s.callsign) + '</span> ' + whoBadge(s) +
        ' ' + badges +
        (nameState ? ' <span>' + esc(nameState) + '</span>' : '') +
        '<span class="spot-freq">' + fmtFreq(s.freq_khz) + ' kHz</span>' +
        '<span>' + esc(s.band) + ' ' + esc(s.mode) + via + comment + '</span>' +
        '<span class="minutes">' + age + '</span></div>';
    }).join('');
  }
  function poll() {
    fetch('api.php' + (band ? '?band=' + encodeURIComponent(band) : ''),
      { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.ok) return;
        updEl.textContent = 'Updated ' + data.now_utc + ' UTC.';
        renderSty(data.sty || []);
        renderWild(data.wild || [], data);
      })
      .catch(function () { /* keep last good lists on a blip */ });
  }
  document.querySelectorAll('#band-chips .chip').forEach(function (chip) {
    chip.addEventListener('click', function () {
      document.querySelectorAll('#band-chips .chip').forEach(function (c) {
        c.classList.remove('active');
      });
      chip.classList.add('active');
      band = chip.getAttribute('data-band') || '';
      poll();
    });
  });
  poll();
  setInterval(poll, Math.max(10, window.FPSPOT_POLL_SECONDS || 30) * 1000);
})();
