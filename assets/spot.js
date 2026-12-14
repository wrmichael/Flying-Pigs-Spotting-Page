// Flying Pigs Spotting Page - splash, poll Sty + Wild tables,
// band + mode filters (both tables, persisted in localStorage)
// and a live search box over every field (not persisted).
(function () {
  // --- splash: show on first visit, remember dismissal ---
  var splash = document.getElementById('splash');
  var SPLASH_KEY = 'fpspot_splash_seen';
  function splashSeen() {
    try { return window.localStorage.getItem(SPLASH_KEY) === '1'; }
    catch (e) { return false; }
  }
  function openSplash() {
    if (!splash) return;
    splash.hidden = false;
    var btn = document.getElementById('splash-close');
    if (btn) btn.focus();
  }
  function closeSplash() {
    if (!splash) return;
    splash.hidden = true;
    try { window.localStorage.setItem(SPLASH_KEY, '1'); } catch (e) {}
  }
  if (splash) {
    var closeBtn = document.getElementById('splash-close');
    if (closeBtn) closeBtn.addEventListener('click', closeSplash);
    splash.addEventListener('click', function (ev) {
      if (ev.target === splash) closeSplash();
    });
    document.addEventListener('keydown', function (ev) {
      if (!splash.hidden && (ev.key === 'Enter' || ev.key === 'Escape')) {
        closeSplash();
      }
    });
    ['splash-open', 'splash-open-footer'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('click', function (ev) {
        ev.preventDefault();
        openSplash();
      });
    });
    if (!splashSeen()) openSplash();
  }

  // --- tables ---
  var band = '';
  var modeFilter = '';
  var searchQuery = '';
  var lastData = null;
  try {
    band = window.localStorage.getItem('fpspot_filter_band') || '';
    modeFilter = window.localStorage.getItem('fpspot_filter_mode') || '';
  } catch (e) {}
  function matchesMode(m) {
    return !modeFilter || (window.FPModeFilter
      && window.FPModeFilter.matchesMode(m, modeFilter));
  }
  function matchesSearch(s) {
    return !searchQuery || (window.FPTableSearch
      && window.FPTableSearch.matchesSearch(s, searchQuery));
  }
  function visible(allSpots) {
    return allSpots.filter(function (s) {
      return matchesMode(s.mode) && matchesSearch(s);
    });
  }
  function countLabel(shown, total, noun) {
    if (!shown) return '';
    return '(' + shown + (searchQuery && shown !== total
      ? ' of ' + total : '') + ' ' + noun + ')';
  }
  function filterLabel() {
    var bits = [];
    if (band) bits.push('on ' + band);
    if (modeFilter) bits.push(modeFilter === 'DIGI' ? '(FT8/Digi)'
      : '(' + modeFilter + ')');
    return bits.length ? ' ' + bits.join(' ') : '';
  }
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
  function fpCell(s) {
    if (s.is_javelina) return '<span class="badge">Javelina</span>';
    if (s.fpn) return esc(-Math.abs(s.fpn));
    return '<span class="badge">Club</span>';
  }
  function table(headers, rows) {
    return '<table class="spots"><thead><tr>' + headers.map(function (h) {
      return '<th' + (h.num ? ' class="num"' : '') + '>' + h.label + '</th>';
    }).join('') + '</tr></thead><tbody>' + rows.join('') + '</tbody></table>';
  }
  function renderSty(allSpots) {
    var spots = visible(allSpots);
    styCount.textContent = countLabel(spots.length, allSpots.length,
      'on the air');
    if (!spots.length) {
      styEl.innerHTML = searchQuery
        ? '<p class="empty">No piggies in the Sty match &lsquo;' +
          esc(searchQuery) + '&rsquo;' + esc(filterLabel()) + '.</p>'
        : '<p class="empty">No piggies in the Sty' +
          esc(filterLabel()) +
          ' right now. Going on the air? Spot yourself at the top and be the first.</p>';
      return;
    }
    var headers = [
      { label: 'Callsign' }, { label: 'FP #', num: true }, { label: 'Name' },
      { label: 'State' }, { label: 'Freq (kHz)', num: true }, { label: 'Band' },
      { label: 'Mode' }, { label: 'Power', num: true }, { label: 'Comment' },
      { label: 'Spotted (UTC)', num: true }, { label: 'Time left', num: true }
    ];
    var rows = spots.map(function (s) {
      return '<tr>' +
        '<td class="call">' + esc(s.callsign) + '</td>' +
        '<td class="num">' + fpCell(s) + '</td>' +
        '<td>' + esc(s.name || '') + '</td>' +
        '<td>' + esc(s.state || '') + '</td>' +
        '<td class="num freq">' + fmtFreq(s.freq_khz) + '</td>' +
        '<td class="nowrap">' + esc(s.band) + '</td>' +
        '<td>' + esc(s.mode) + '</td>' +
        '<td class="num">' + (s.power_w != null ? esc(s.power_w) + ' W' : '') + '</td>' +
        '<td class="comment">' + esc(s.comment || '') + '</td>' +
        '<td class="num dim">' + esc(s.spotted_utc) + '</td>' +
        '<td class="num nowrap">' + s.minutes_left + ' min</td></tr>';
    });
    styEl.innerHTML = table(headers, rows);
  }
  function renderWild(allSpots, data) {
    var spots = visible(allSpots);
    wildCount.textContent = countLabel(spots.length, allSpots.length,
      'heard');
    wildUpd.textContent = data.external_updated_utc
      ? 'External data updated ' + data.external_updated_utc + ' UTC.' : '';
    if (!data.external_enabled) {
      wildEl.innerHTML = '<p class="empty">External spotting is switched off.</p>';
      return;
    }
    if (!spots.length) {
      wildEl.innerHTML = searchQuery
        ? '<p class="empty">No piggies in the wild match &lsquo;' +
          esc(searchQuery) + '&rsquo;' + esc(filterLabel()) +
          ' in the last ' + data.external_window_min + ' minutes.</p>'
        : '<p class="empty">No piggies heard in the wild' +
          esc(filterLabel()) +
          ' in the last ' + data.external_window_min +
          ' minutes. The skimmers are listening - be the first squeal.</p>';
      return;
    }
    var headers = [
      { label: 'Callsign' }, { label: 'FP #', num: true }, { label: 'Name' },
      { label: 'State' }, { label: 'Freq (kHz)', num: true }, { label: 'Band' },
      { label: 'Mode' }, { label: 'Source' }, { label: 'Spotted by / SNR' },
      { label: 'Comment' }, { label: 'Age', num: true }
    ];
    var rows = spots.map(function (s) {
      var badges = s.sources.map(function (src) {
        var label = src === 'rbn' ? 'RBN' : src === 'psk' ? 'PSK' : 'Cluster';
        return '<span class="badge src-' + esc(src) + '">' + label + '</span>';
      }).join(' ');
      var via = [];
      if (s.spotter) via.push(esc(s.spotter));
      if (s.skimmer) {
        via.push(esc(s.skimmer) +
          (s.snr != null ? ' (' + (s.snr > 0 ? '+' : '') + s.snr + ' dB)' : ''));
      }
      if (s.psk_rx || s.psk_heard_by) {
        var psk = 'heard by ' + (s.psk_rx || 1);
        if (s.psk_snr != null) {
          psk += ', best ' + (s.psk_snr > 0 ? '+' : '') + s.psk_snr + ' dB';
          if (s.psk_heard_by) psk += ' (' + esc(s.psk_heard_by) + ')';
        }
        via.push(psk);
      }
      var age = s.age_min === 0 ? 'just now' : s.age_min + ' min ago';
      return '<tr>' +
        '<td class="call">' + esc(s.callsign) + '</td>' +
        '<td class="num">' + fpCell(s) + '</td>' +
        '<td>' + esc(s.name || '') + '</td>' +
        '<td>' + esc(s.state || '') + '</td>' +
        '<td class="num freq">' + fmtFreq(s.freq_khz) + '</td>' +
        '<td class="nowrap">' + esc(s.band) + '</td>' +
        '<td>' + esc(s.mode) + '</td>' +
        '<td class="nowrap">' + badges + '</td>' +
        '<td class="nowrap">' + via.join(' &middot; ') + '</td>' +
        '<td class="comment">' + esc(s.comment || '') + '</td>' +
        '<td class="num nowrap">' + age + '</td></tr>';
    });
    wildEl.innerHTML = table(headers, rows);
  }
  // --- own spot panel: keep in sync with the server so an
  // expired spot stops claiming 'still listed' in an open tab
  // (KG5ZID report). Only notice/button/QRT visibility change;
  // form field values are never touched while typing. ---
  var myNotice = document.getElementById('my-spot-notice');
  var spotSubmit = document.getElementById('spot-submit');
  var qrtForm = document.getElementById('qrt-form');
  function panelState(mySpot) {
    return mySpot
      ? { noticeHidden: false, qrtHidden: false,
          submitLabel: 'Update my spot (QSY)',
          notice: "You're currently listed on " + fmtFreq(mySpot.freq_khz) +
            ' kHz (' + mySpot.band + ' ' + mySpot.mode + '), ' +
            mySpot.minutes_left + ' min left. ' +
            'Spot again to QSY / extend, or QRT to come off the list.' }
      : { noticeHidden: true, qrtHidden: true,
          submitLabel: 'Spot me', notice: '' };
  }
  function updateMySpotPanel(data) {
    if (!data || !data.logged_in || !('my_spot' in data)) return;
    if (!myNotice && !spotSubmit && !qrtForm) return;
    var st = panelState(data.my_spot || null);
    if (myNotice) {
      myNotice.hidden = st.noticeHidden;
      if (!st.noticeHidden) myNotice.textContent = st.notice;
    }
    if (spotSubmit) spotSubmit.textContent = st.submitLabel;
    if (qrtForm) qrtForm.hidden = st.qrtHidden;
  }
  if (typeof window !== 'undefined')
    window.FPSpotPanel = { panelState: panelState };
  function poll() {
    fetch('api.php' + (band ? '?band=' + encodeURIComponent(band) : ''),
      { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.ok) return;
        lastData = data;
        updEl.textContent = 'Updated ' + data.now_utc + ' UTC.';
        renderSty(data.sty || []);
        renderWild(data.wild || [], data);
        updateMySpotPanel(data);
      })
      .catch(function () { /* keep last good lists on a blip */ });
  }
  function wireChips(selector, attr, initial, onPick) {
    document.querySelectorAll(selector + ' .chip').forEach(function (chip) {
      if ((chip.getAttribute(attr) || '') === initial) {
        document.querySelectorAll(selector + ' .chip').forEach(function (c) {
          c.classList.remove('active');
        });
        chip.classList.add('active');
      }
      chip.addEventListener('click', function () {
        document.querySelectorAll(selector + ' .chip').forEach(function (c) {
          c.classList.remove('active');
        });
        chip.classList.add('active');
        onPick(chip.getAttribute(attr) || '');
      });
    });
  }
  wireChips('#band-chips', 'data-band', band, function (v) {
    band = v;
    try { window.localStorage.setItem('fpspot_filter_band', band); } catch (e) {}
    poll();
  });
  function rerender() {
    if (lastData) {
      renderSty(lastData.sty || []);
      renderWild(lastData.wild || [], lastData);
    } else poll();
  }
  wireChips('#mode-chips', 'data-mode', modeFilter, function (v) {
    modeFilter = v;
    try { window.localStorage.setItem('fpspot_filter_mode', modeFilter); } catch (e) {}
    rerender();
  });
  // Search: live as you type, both tables, combined with the
  // chips. Not persisted - a stale query would hide piggies.
  var searchEl = document.getElementById('spot-search');
  var searchClear = document.getElementById('spot-search-clear');
  if (searchEl) {
    var searchTimer = null;
    function applySearch() {
      searchQuery = searchEl.value.trim();
      if (searchClear) searchClear.hidden = !searchEl.value;
      rerender();
    }
    searchEl.addEventListener('input', function () {
      if (searchClear) searchClear.hidden = !searchEl.value;
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(applySearch, 120);
    });
    searchEl.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && searchEl.value) {
        ev.stopPropagation();
        searchEl.value = '';
        window.clearTimeout(searchTimer);
        applySearch();
      }
    });
    if (searchClear) searchClear.addEventListener('click', function () {
      searchEl.value = '';
      window.clearTimeout(searchTimer);
      applySearch();
      searchEl.focus();
    });
  }
  poll();
  // Returning to a stale tab (bfcache restore / refocus):
  // re-poll at once instead of waiting out the interval.
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) poll();
  });
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) poll();
  });
  setInterval(poll, Math.max(10, window.FPSPOT_POLL_SECONDS || 30) * 1000);
})();
